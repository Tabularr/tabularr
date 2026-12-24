---
title: Convert to MKV
description: Convert to MKV copies a video's tracks into an MKV file without encoding them again, so an MP4, AVI, or other container becomes Matroska with every track it had.
order: 1
covers:
  - task:4c0462e8
  - src/Tasks/User/Convert/ConvertToMkv.php
  - src/Tasks/User/Convert/ConversionReport.php
  - src/MediaProcessing/Pipeline/Processors/MkvMergeProcessor.php
  - src/MediaProcessing/Pipeline/Services/MkvSourceTracks.php
  - src/MediaProcessing/Conversion/DurationToleranceValidator.php
  - src/MediaProcessing/Conversion/Mp4VideoEnd.php
help:
  - task:4c0462e8
---

## When to use it

Reach for it when the tasks you want to run need an MKV, such as {task:0add3a7e} or {task:229f8faa}, or when you want a library in one container. The video and audio are copied as they are, so nothing loses quality.

## What it does

A library gathers files in many containers: MP4 from one source, AVI from an old rip, M2TS from a disc. Some players handle Matroska best, and some of Tabularr's tasks work only on MKV files.

The task rewrites each such file as an MKV with mkvmerge. Every video and audio track keeps its codec, and every track its language, its title, and its default, forced, and other flags, as far as the source's container holds them. An MKV has no track for the timecode a camera can write into a MOV or an MP4, from which an editing program numbers the frames, so the MKV does not have it. The file takes the `.mkv` extension in place of its own.

## How it works

<!-- task:summary 4c0462e8 -->

1. It finds the files to convert. By default it asks the library for every video that is not already an MKV, so the files must have been scanned.
2. It reads the source's duration from the library's MediaInfo, or from the file when no scan has read it.
3. It reads the tracks' titles, languages, and flags with mkvmerge and FFprobe, and with MediaInfo too for an MP4, M4V, or MOV file. mkvmerge alone misses many of them in a container other than Matroska, and gets some wrong. When they cannot be read, the file fails with "Could not remux the file".
4. mkvmerge copies every track it can read into a new MKV in the `.tmp` folder beside the source, and writes in the titles, languages, and flags from step 3. mkvmerge reads no subtitles from a VOB file, so Tabularr reads those of a DVD folder itself and hands them to mkvmerge as files in its temp folder, which it deletes afterwards. If the source cannot be read to the end, as on a share that drops or a failing disk, it stays as it was.
5. For an MP4, M4V, or MOV file, it checks that the MKV holds every frame of the video. mkvmerge 92 leaves out the last seconds of an H.265 video when a subtitle or audio track ends earlier than the video does, as the subtitles of a film do before its credits. When frames are missing, mkvmerge reads the video again by itself and writes a second MKV with it, so for that time the `.tmp` folder holds two copies of the file. When frames are missing after that too, the file fails with "The new MKV does not hold the whole video", its row says how many frames are missing, and the source stays. The frames of an H.265 video before its first keyframe do not count, because no player can show them and mkvmerge leaves them out. The file's row then says how many frames the MKV leaves out.
6. It reads the new file's duration with MediaInfo and compares the two. When they differ by more than *Output Duration Tolerance* times the source's duration, or by more than *Minimum Output Duration Tolerance* on a short file, the new file is refused and the source stays.
7. It counts the video, audio, and subtitle tracks of both. An MKV with fewer waits in *Staged Files* whatever *Finished Output* says, and its row says how many are missing, such as "mkvmerge left out 1 subtitle track".
8. Unless *Finished Output* is *Always Wait*, the MKV takes the source's place under the `.mkv` extension, and the source goes to the trash. At *Always Wait*, the MKV waits in *Staged Files*.

The task monitor reports each file as "Converted MP4 to MKV", with the sizes before and after, such as "1.4 GB to 1.4 GB, about the same size". A row in *Staged Files* shows both sizes itself, so the report there leaves out that sentence.

### Undo

With *Finished Output* at *Always Wait*, nothing in the library changes until you accept. The MKV waits in [Staged Files](/manual/tasks/staged-files), and *Reject* moves it to the trash.

Once the MKV is installed, the source is in [the trash](/manual/tasks/trash) under its old name and extension. Its [File History](/manual/tasks/file-history) shows the change from the old file to the MKV. *Restore* on the old version puts the source back and moves the MKV to the trash.

## What it needs

<!-- task:needs 4c0462e8 -->

It reads both durations with MediaInfo, so {setting:tools.mediainfo_path} has to work as well. A run on a library or a folder looks in the library database, so a video copied in since the last scan is found only by a run that reads the disk: one that names the file, one a trigger or an API call starts, or one with *File List Source* set to *Disk*.

## Options

<!-- task:options 4c0462e8 -->

### Output Duration Tolerance and Minimum Output Duration Tolerance

Together they set how far the new file's duration may drift before it is refused, and the larger of the two applies. 1% of a 44-minute episode is 26 seconds, so the 1-second minimum matters only for a clip shorter than 100 seconds. A remux keeps the duration within a fraction of a second, so a refusal usually means mkvmerge could read only part of the source.

An MP4 can also hide seconds at its start, as [An MP4 that hides its start](#an-mp4-that-hides-its-start) describes, and its row then says so.

## What it skips

<!-- task:skips 4c0462e8 -->

A default run never reaches an MKV, because *Excluded Extensions* holds `mkv` and the library search leaves MKV files out. You see the task's own reason only when a run clears both extension lists.

## What overrides it

<!-- task:overrides 4c0462e8 -->

To remux existing MKV files on purpose, such as to rebuild a damaged container, add `mkv` by name to *Required Extensions* and remove it from *Excluded Extensions*. `@video` does not count, though it holds `mkv`. {task:48523bc2} remuxes MKV files without touching the extension lists. A schedule and a trigger refuse a preset with `mkv` in *Required Extensions*. Each run of a schedule would convert every MKV file again, and Sonarr and Radarr call a trigger at the import, an upgrade, and a rename of the same video, so each call would convert that video again, and each conversion puts a whole copy of the file in the trash.

Up to three runs of this task can go at once, and a run can start while another is still going.

## Pitfalls and quirks

### Some subtitles change form, and some cannot be kept

| Subtitle in the source | In the MKV |
|---|---|
| MP4 and M4V timed text | SRT. The language, the title, and the flags stay, and the styling does not |
| WebVTT in WebM, PGS in M2TS, DVB in TS | As it was |
| VobSub in a VOB file with its DVD's IFO file beside it | As it was, with the language and the colors from the IFO file |
| QuickTime text and captions in MOV, TTML in MP4, VobSub in an MPG file or in a VOB file without its IFO file, XSUB in AVI | Left out, so the MKV waits in *Staged Files* |
| Captions inside the video | Copied with the video |

mkvmerge prints no warning for a track it leaves out. The source keeps it, so *Reject* the MKV to keep the subtitle, or extract it first with {task:df956d14}.

### The VOB files of a DVD folder

A DVD keeps the language and the colors of its subtitles in its `.IFO` files. In a DVD folder copied whole, `VTS_01_0.IFO` is beside `VTS_01_1.VOB` and the other files whose names start with `VTS_01`, and the MKV of each of those VOB files gets the subtitles that the VOB file holds. The subtitles are off until you turn one on in the player. When the IFO file is missing, damaged, or from another disc, the MKV has no subtitles and waits in *Staged Files*, and its row names the IFO file, such as "mkvmerge left out 1 subtitle track. A DVD keeps the language and the colors of its subtitles in its IFO file, and VTS_01_0.IFO is not beside the VOB file."

A DVD spreads a long film over several VOB files. With the IFO file beside them, each VOB file becomes an MKV of its own. mkvmerge otherwise joins the VOB files that follow, such as `VTS_01_2.VOB`, to `VTS_01_1.VOB`, and the task then refuses the MKV, because it is longer than the one file it was made from.

The task leaves the VOB files in the `VIDEO_TS` folder of a movie as they are, because a player plays that folder only while it is whole.

### An MP4 that hides its start

A program that cuts the start off an MP4 without encoding it again often keeps the seconds before the cut in the file and writes a list into it that tells a player not to show them. mkvmerge does not follow such a list, so the MKV would show those seconds. When they are more than the two tolerances allow, the file fails with "The file hides its start, which an MKV would show", its row says how many seconds the file hides, and the source stays.

### What each container holds

A track has what its container can say about it, and no more.

| Source | Titles | Languages | Default and forced flags | Other roles |
|---|---|---|---|---|
| MP4 and M4V | Kept | Kept | Kept | Commentary, SDH, and audio description kept |
| MOV | Kept | Kept | Default kept. QuickTime has no forced flag that FFmpeg reads | None to read |
| WebM | Kept | Kept | Kept | Kept |
| OGM | Kept | Kept | None to read, so every track is a default one | None to read |
| AVI | Kept | None to read | None to read, so every track is a default one | None to read |
| TS and M2TS | None to read | Kept | None to read, so every track is a default one | Audio description and SDH kept |
| FLV, MPG, and VOB | None to read | None to read, but for the subtitles of a VOB file with its IFO file | None to read, so every track is a default one but for those subtitles, which are not | None to read |

The title of the file itself is kept too, unless it starts with `@` and the file is no MP4, because mkvmerge takes such a title for the name of a file. A region or a script is kept where the container has it, and an MP4 holds three letters, so `pt-BR` was `por` there already. Set flags of your own with {task:c89a360c} afterwards. An OGM file is converted only when *Required Extensions* lists `ogm`, because `@video` does not hold it.

### WMV and ASF files fail

mkvmerge cannot read them, so each one fails with "Could not remux the file" and stays as it was.

### The file's name and its sidecars change extension

The MKV is installed under the source's name with `.mkv` in place of the old extension. Subtitle files and other sidecars beside it are renamed to match, and with {setting:tasks.version_tag.enabled} on the name also takes the next version tag.

### A run finds only scanned files

The default search reads the library database, so a video copied into a folder since its last scan is not found. Scan the folder first, name the file when you start the run, or set *File List Source* to *Disk* under *Advanced* on the *Run Options* tab. A run a trigger starts reads the disk already.

### Sonarr and Radarr see a new file

The MKV is a new file with a new extension. Turn on *Ask Connections to Rescan* for the run, or Sonarr and Radarr list the old file as missing until their own next scan. The MKV keeps the quality, languages, release group, and edition that Sonarr or Radarr had for the old file, and its episode or movie, at *Install* and when you accept it in *Staged Files*.

## Examples

A run on one MP4. The *Before* block is the source as the library lists it, and the *After* block is the task monitor's report and the installed name.

```text title="Before"
Show (2019) - S01E03 - Third.mp4    1.21 GB    Video H.264, Audio AAC English, Subtitles timed text English
```

```text title="After"
Converted MP4 to MKV
1.21 GB to 1.21 GB, about the same size

Show (2019) - S01E03 - Third.mkv    Video H.264, Audio AAC English, Subtitles SRT English
Trash:  Show (2019) - S01E03 - Third.mp4
```
