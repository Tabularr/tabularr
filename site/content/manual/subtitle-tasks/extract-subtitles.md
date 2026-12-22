---
title: Extract Subtitles
description: Extract Subtitles copies the subtitle tracks inside a video out to files beside it, named with the track's language and type, so you can edit them, share them, or use them in a player that reads files only.
order: 13
covers:
  - task:df956d14
  - src/Tasks/User/Subtitles/ExtractSubtitles.php
  - src/MediaProcessing/Subtitles/Extraction
help:
  - task:df956d14
---

## When to use it

Reach for it when you want to:

- edit an embedded subtitle
- check it in *Edit Subtitles* as a file
- keep a copy before a remux
- give a player the subtitle beside the video

The video itself is never changed. {task:22da6dcb} does the opposite.

## What it does

A subtitle track inside a video can only be edited by writing the whole video again, and some players and tools read subtitle files only. A copy beside the video, named after it, is a file every tool reads and a media server pairs with the video by name.

## How it works

<!-- task:summary df956d14 -->

A run you start on a library or a folder looks in the library database for its files, so a file copied in since the last scan is found only by a run that reads the disk: one that names the file, one that a trigger or an API call starts, or one with *File List Source* set to *Disk*. A folder outside every library, and a library whose first scan has not finished, is read from the disk.

1. It reads the video's subtitle tracks. An MKV is read with mkvmerge, and another video from FFprobe's subtitle streams, with the track names from its media information. It keeps the tracks in a language of *Track Languages to Extract* and a format of *Subtitle Formats to Extract* that the *Tracks* options select, English and Middle English SRT and ASS by default.
2. It plans each file's name: the video's name, the track's language with *Add Language Suffix*, `.forced` or `.sdh` with *Add Subtitle Type Suffixes*, and the format's extension. A name that two tracks would share gets the track number, as `Movie.track3.en.srt`. A track whose name a file already holds is left out and named in the report as "Already extracted", unless *Replace Existing Output Files* is on.
3. It extracts the tracks. From an MKV, a WebVTT track goes through FFmpeg and every other is written as mkvextract writes it, a tool that reads Matroska files only. A PGS, VobSub, SRT, ASS, or SSA track of an MKV that mkvmerge wrote is read from the places the MKV's index gives for its lines or pictures, on Windows as on Linux and macOS, which takes seconds where reading a whole video of many gigabytes takes minutes on a slow disk or a network share, and any other track is read by mkvextract from the whole video. From an MP4, M4V, or another container, every track goes through FFmpeg, and the timed text of an MP4, M4V, or MOV is written as SRT. Every time in the files it writes counts from the start of the video, as players such as Plex, Jellyfin, and mpv read a subtitle file beside a video. An MKV cut out of a longer recording can keep that recording's clock, so its picture starts at 10 minutes, and mkvextract would write each line 10 minutes late. For such an MKV, mkvmerge first copies the chosen tracks into a temporary file with that start taken off, and mkvextract reads them from there. A line that would start before the video does is left out.
4. With *Clean Extracted Subtitles* on, it cleans each extracted SRT, ASS, and SSA file in a language of *Subtitle Languages to Clean*, as {task:4b48ea81} cleans a file. A WebVTT file is placed as it was extracted, because the cleaner writes SRT, ASS, and SSA only, and so is a file the cleaning would empty.
5. It places each file beside the video. With *Replace Existing Output Files* on, a file that holds the name goes to the trash first. When one file cannot be placed, the run puts every file of that video back.

A video that cannot be read to its end, as from a share that drops, fails, and leaves no file.

The task monitor's line says "Extracted 2 subtitles", with a tag for each track and the name of its file, and a "Replaced" tag for each file that made way.

### Undo

The task never holds its output in *Staged Files*, and deleting the extracted files undoes the run. With *Replace Existing Output Files* on, a file that held a planned name is in [the trash](/manual/tasks/trash), and *Restore* in {page:Settings.Trash} puts it back. A subtitle the library lists has a [File History](/manual/tasks/file-history) that shows the extraction.

## What it needs

<!-- task:needs df956d14 -->

For an MKV it needs mkvmerge to read the tracks, mkvextract to extract them, FFmpeg for a WebVTT track, and FFprobe to read when the video's clock starts. For another container it needs the media information, FFprobe, and FFmpeg. {page:Settings.Tools} shows where Tabularr finds each tool.

## Options

<!-- task:options df956d14 -->

### File names

*Add Language Suffix* and *Add Subtitle Type Suffixes* are on by default, so a forced English track becomes `Movie.en.forced.srt`, the name a media server reads as English and forced. *Hide Output Files* starts each name with a dot, which hides the file from a file browser, and from the {page:MediaTable} and every scan while {setting:skip_hidden} is on. *Add Track Number Suffix* puts the track number in every name, not only in a name two tracks would share.

### Replace Existing Output Files

The option is off by default. When it is off, an existing file keeps its name, and the track that would take that name is not extracted. A video whose tracks all have their files is skipped with "Already extracted". When it is on, the existing file moves to the trash and the extracted file takes its name. Outside every library and work folder, the trash is the trash folder set in {page:Settings.Trash}, or a hidden `.trash` folder in the folder that held the file. A video whose replaced file could not go to the trash fails before anything is extracted.

## What it skips

<!-- task:skips df956d14 -->

A video left with a reason gets no file.

## What overrides it

<!-- task:overrides df956d14 -->

The run's file types start as every video type, so a run over a folder passes over the subtitle files already in it. *Skip Processed Files* starts off, so a second run looks at every video again. It extracts the tracks that have no file yet, as after you deleted one, and leaves the others as "Already extracted". A run from *Edit Subtitles* names its tracks, which replace the language and format lists, and it extracts each of them, under a name with the track number when the plain name is taken.

## Pitfalls and quirks

### Media information older than the file skips an MP4

An MP4's tracks are numbered from FFprobe's subtitle streams and named from the stored media information. When the file changed after that information was read, as a share can show for a minute after a write, the video is skipped with "The stored media information is older than the file", because the stored tracks may not be the file's. A later run reads it again.

### Replace Existing Output Files replaces any file at the name

*Replace Existing Output Files* replaces whatever file holds a planned name, a subtitle you fixed by hand as well as a copy an earlier run extracted. A [safety policy](/manual/settings/title-tags#safety-policies) keeps a file it protects, and the run skips that video. Leave it off to keep the file you have. To have the extracted track beside it as well, turn on *Add Track Number Suffix*, which gives the extracted file a name of its own, such as `Movie.track3.en.srt`.

### A file with a track's name counts as that track

The task tells an extracted track by the name of its file and does not compare what the file holds. A subtitle you downloaded as `Movie.en.srt` therefore keeps the video's English track from being extracted, as the first run's own file does on a second run. *Add Track Number Suffix* gives the extracted file another name, and *Replace Existing Output Files* moves the file that is there to the trash.

## Examples

### A movie with three subtitle tracks

`Movie (2020).mkv` holds an English SRT track, an English forced SRT track, and a French PGS track. With the defaults, the two English tracks are extracted, and the PGS track is outside *Subtitle Formats to Extract*:

| Track | File |
|---|---|
| 3, English SRT | `Movie (2020).en.srt` |
| 4, English SRT, forced | `Movie (2020).en.forced.srt` |
| 5, French PGS | none |

The task monitor's line says "Extracted 2 subtitles".

### An MP4 with two timed text tracks

`Show - S01E01.mp4` holds an English and a French timed text track. With *Track Languages to Extract* set to English and French, FFmpeg writes both as SRT:

| Track | File |
|---|---|
| English timed text | `Show - S01E01.en.srt` |
| French timed text | `Show - S01E01.fr.srt` |

mkvextract reads Matroska files only and refuses an MP4 with "Not a valid Matroska file", so the task extracts from an MP4 with FFmpeg.
