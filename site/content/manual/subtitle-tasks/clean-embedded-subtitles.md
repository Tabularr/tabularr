---
title: Clean Embedded Subtitles
description: Clean Embedded Subtitles removes the advertisements and credits from the SRT and ASS tracks inside an MKV or MP4, repairs their text, and puts each track back where it was with its name, language, and flags.
order: 4
covers:
  - task:d306d14d
  - src/Tasks/User/Subtitles/CleanEmbeddedSubtitles.php
  - src/Tasks/User/Subtitles/SubtitleConversionReport.php
  - src/MediaProcessing/Subtitles/Conversion/TrackLeftReason.php
help:
  - task:d306d14d
---

## When to use it

Reach for it when the subtitles a video carries inside open with a credit for whoever made them, or close with a web address. It cleans each SRT and ASS track with the same patterns and text corrections as {task:4b48ea81}, whose page explains how a cue is scored, and writes the tracks back into the video in one pass.

## What it does

A release often carries its subtitles as tracks inside the MKV or MP4, and a player reads them from there before any file beside the video. Those tracks carry the same advertisements as a downloaded subtitle file: a credit in the first seconds, the address of a subtitle site, or a release tag. They carry the same broken text too, such as `â€™` where an apostrophe belongs.

For each selected track, the task:

1. Takes the track out of the video.
2. Cleans it.
3. Puts it back in its own position, with its own name and language and its default and forced flags.

A track the cleaning does not change stays as it was, and when no track changes, the video is not rewritten.

## How it works

<!-- task:summary d306d14d -->

1. It looks in the library database for videos with an SRT, ASS, or MP4 timed text track in a language of *Subtitle Languages to Clean*, and the run's file filters narrow that list. A video the scan has not read yet is missed, unless the run reads the disk: a run a trigger or an API call starts, or one with *File List Source* set to *Disk*.
2. It reads the video's subtitle tracks and keeps the ones the *Tracks* options select. A Matroska file is read with mkvmerge. An MP4 is read from FFprobe's subtitle streams, with the track names from the stored media information.
3. Of those, it extracts each track of a type in *Subtitle Formats to Clean* and in a language of *Subtitle Languages to Clean* to a working copy, with mkvextract for Matroska and FFmpeg for MP4. The track's language tag decides, as a file's name does for {task:4b48ea81}.
4. It cleans each track as the *Clean* step of *Edit Subtitles* previews it, and a cue you edited there with its pencil keeps your text. *Advertisements*, the text corrections, the two string lists, and the pattern switches are this task's options. The threshold, the gap, and the grace are always the defaults: 3 points, 1 second, and 2 seconds.
5. A track that extracts empty, whose every cue scores as an advertisement, or whose cleaning removes nothing and corrects nothing, is kept as it is and listed under a tag that says why, such as *Already clean* or *Every cue scores as an ad*. The other tracks are still cleaned.
6. When no track changes, the video is not rewritten. It is left with one reason, such as "2 subtitles are already clean", and the details name every track under its own reason.
7. It writes every cleaned track back in one pass, as {task:2b024fe0} does: mkvmerge for Matroska, which copies every other track as it is, or FFmpeg for MP4. It then checks that the new video holds the same tracks in the same positions with the same properties before it goes further. When no track differs from the one the video holds, it stops, and the video is left with "1 subtitle is the same as in the video" or its count.
8. It keeps the original video and installs the new one in its place, or holds it in *Staged Files*.

The task monitor's line says "Cleaned 2 subtitles", with a *Cleaned* tag for each cleaned track such as "Track 3, eng, SRT", and a tag for each track left as it was.

### Undo

With *Finished Output* at *Always Wait*, the new video waits in [Staged Files](/manual/tasks/staged-files), and the original stays in place and in use. *Accept* installs it, and *Reject* moves it to the trash, so nothing has changed. At *Wait When Unsure*, a new video waits there only when the cleaner removed a cue whose score is exactly the *Removal Score Threshold*, the closest call it makes, and its row names the cue by its time, its track, and its words. Every other new video is installed at once.

*Open in Edit Subtitles*, in the *Outputs* of the row in [Staged Files](/manual/tasks/staged-files#adjust-a-tasks-output), opens [Edit Subtitles](/manual/media-table/edit-subtitles) on the original, on the *Clean* step with the options of the run, so you can change an option or keep a cue the cleaner removed and apply it again. The new video takes the place of the one that waits in *Staged Files*.

Unless *Finished Output* is *Always Wait*, the original video moves to [the trash](/manual/tasks/trash) and the new one takes its path. [File History](/manual/tasks/file-history) records the new video as the next version, and *Restore* there, or *Restore Original* in the run's task monitor, puts the original back while the trash keeps it. The trash holds a whole copy of the video for each cleaned file, so a run over a season takes as much room in the trash as the season.

Either way, the trash also keeps a copy of each cleaned track as it was before the cleaning and after it. When the task leaves the video as it was, because writing it failed, nothing in it changed, or you stopped the run, those copies are deleted.

With {setting:tasks.version_tag.enabled} on {page:Settings.FileNaming}, the new video's name carries a version tag, such as `[TBv1]`. The run option of the same name decides it for one run.

## What it needs

<!-- task:needs d306d14d -->

It needs mkvmerge and mkvextract for a Matroska file, and FFmpeg for an MP4. Each video needs only the tools of its own container, so a video whose tool cannot run is skipped with a reason that names the tool, such as "mkvmerge is not installed, or not on this machine's PATH", and the run goes on. A run in which every video needs a tool that cannot run stops before its first video and names the tool. {page:Settings.Tools} shows where Tabularr finds each tool.

It needs the media information of each video, which a library scan reads, both to find the video and, for an MP4, to read its tracks.

A Bazarr trigger names the subtitle it downloaded, and the task runs on the video in the same folder. [Bazarr](/guides/connections/bazarr) covers it.

## Options

<!-- task:options d306d14d -->

These are the options of the same name in {task:4b48ea81}, with the same defaults:

- *Subtitle Languages to Clean*
- every switch under *Text Corrections*, with *Advertisements* first
- *Strings to Keep* and *Strings to Remove*
- the pattern switches under *Removal Patterns*, *Warning Patterns*, *Always Warn Patterns*, and *Keep List Patterns*

Its [Options](/manual/subtitle-tasks/clean-subtitle-files#options) section explains each.

### Subtitle Formats to Clean

It names the track formats the task cleans, SRT and ASS by default, in every search mode. An ASS track stays ASS. An image track, such as PGS or VobSub, holds no text, and the task never touches it.

### Tracks

*Required Track Roles*, *Excluded Track Roles*, and *Required Track Positions* choose which tracks of a video are cleaned. Left blank, every track is. A role is what a track is for, such as forced or for the hearing impaired, and a position counts the video's subtitle tracks from 1. A track the choices leave out stays as it is, and the task monitor's details say why each was left out.

## What it skips

<!-- task:skips d306d14d -->

A MOV video with a track in a language that QuickTime's own list of languages does not hold, such as Filipino, is skipped with that reason in a dry run and in a real run, because the rewritten video would lose the language. Run {task:4c0462e8} on it first.

The run starts with *Skip Files in Use* on for this task, because it rewrites a whole video, which fails while a player or an encoder holds it.

## What overrides it

<!-- task:overrides d306d14d -->

*Skip Processed Files* starts off for it, so a video whose subtitles were replaced after the last run is cleaned again, and a video already cleaned normally comes out the same and is left with "1 subtitle is already clean" or its count.

## Pitfalls and quirks

### Media information older than the file skips an MP4

An MP4's tracks are numbered from FFprobe's subtitle streams and named from the stored media information. When the file changed after that information was read, as a share can show for a minute after a write, the video is skipped with "The stored media information is older than the file", because the stored tracks may not be the file's. A later run reads it again.

### The quirks of the cleaning apply here

The scoring is the same as in {task:4b48ea81}, and so are its [pitfalls](/manual/subtitle-tasks/clean-subtitle-files#pitfalls-and-quirks). In particular:

- A line between an advertisement and the dialogue stays.
- The last line goes with a closing credit.
- Dialogue with three credit words is removed.

### The threshold is always the default

The task has no *Removal Score Threshold*, *Adjacent Cue Removal Gap*, or *Opening Ad Window*. It always scores with 3 points, 1 second, and 2 seconds, so a track can come out differently from the same subtitle cleaned as a file with other numbers.

### A track of advertisements alone is kept

When every cue of one track scores as an advertisement, the cleaning would leave it empty, so the task keeps the track as it is under *Every cue scores as an ad*, and cleans the other tracks. A video with nothing else to clean is left with "1 subtitle would lose every cue". {task:4b48ea81} fails such a file instead.

### The library database lists videos Subtitle Formats to Clean leaves out

A run that reads the library database finds every video with an SRT, ASS, or MP4 timed text track, whatever *Subtitle Formats to Clean* lists, and reads its tracks. A video whose only text track is of a type outside the list is then left with "No English or undetermined SRT subtitle to clean" under the default languages, which names the languages and types of the run.

### The whole video is written again

Changing one track means writing the whole video: the task needs room for a second copy of the video while it works, and the original then takes the same room in the trash. The tracks other than the cleaned subtitles are copied as they are, never encoded again.

## Examples

### A Matroska file with two subtitle tracks

`Show - S01E01.mkv` holds an English SRT track with the subtitle of [the first example of Clean Subtitle Files](/manual/subtitle-tasks/clean-subtitle-files#a-downloaded-subtitle), and a French SRT track. With the defaults, the English track loses its two credits and the last line after them, as there. The French track is outside *Subtitle Languages to Clean*, so it is never extracted. The task monitor's line says "Cleaned 1 subtitle", with a *Cleaned* tag for the English track.

### A video already clean

A video holds two English tracks, a full one and a forced one, and neither carries an advertisement or broken text. The cleaning removes nothing from either, so the video is not rewritten. The task monitor's line says "2 subtitles are already clean", with an *Already clean* tag for each track.
