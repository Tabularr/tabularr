---
title: Rename from MediaInfo
description: Rename from MediaInfo corrects the video codec, resolution, audio, and language tags in a file's name to match what the file holds, after a conversion or a remux changed it.
order: 3
covers:
  - task:fa5b0d84
  - src/Tasks/User/Rename/RenameFromMediaInfo.php
  - src/MediaProcessing/Metadata/Analyzers/MediaInfoAnalyzer.php
  - src/MediaInfo/VideoResolution.php
  - src/MediaInfo/ServarrQuality.php
  - src/MediaManager/RenamedFileQualities.php
help:
  - task:fa5b0d84
---

## When to use it

Use it after a conversion, a remux, or a track edit, when a name still says `[x264]`, `720p`, or `[AAC 2.0]` but the file now holds something else. It rewrites only the tags already in the name and leaves the rest alone.

## What it does

Sonarr and Radarr write the codec, the resolution, and the audio into a name when they import a file. When the file changes later, the name does not: an episode converted to HEVC still says `[x264]`, and one whose English dub was removed still says `[EN+JA]`.

The task reads the file's media information and puts the right values into the tags the name already has. It reads only video files, through *Required Extensions* `@video`, because its tags describe a video, so a run on a folder passes over the music beside the episodes. This example has *HEVC Filename Label* set to `x265` and the show's folder in *Language-Tag Folders*:

| Before | After |
|---|---|
| `Show (2019) - S01E01 - 001 - [HDTV-720p][8bit][x264][AAC 2.0][EN+JA] - Pilot.mkv` | `Show (2019) - S01E01 - 001 - [HDTV-1080p][8bit][x265][EAC3 5.1][JA] - Pilot.mkv` |

## How it works

<!-- task:summary fa5b0d84 -->

1. It reads the file's media information from the library, or reads the file itself when no scan has.
2. With *Update Video Codec Tag* on, the codec tag of an HEVC file changes. Only HEVC is written, so a file with another codec keeps its tag, and when its name carries the *HEVC Filename Label*, the log shows an error. What an HEVC file's tag becomes depends on *HEVC Filename Label*, which is empty until you set it:
   - With a label set, such as `x265`, a codec tag such as `[x264]` or `[h264]` becomes that label. A name with no codec tag gets one after its bit depth tag, such as `[10bit]`, and none when it has no bit depth tag either.
   - With the label empty, a tag that names another codec, such as `[x264]`, becomes `[HEVC]`, a tag that already names HEVC, such as `[x265]`, stays, and a name without a codec tag gets none.
3. With *Update Resolution Tag* on, two kinds of tag change:
   - A resolution on its own, such as `720p`, becomes the video's resolution, the same one the *Resolution* column shows. It comes from the frame size of the main video, never from a cover image, so a 1920 by 800 film reads as 1080p and a DVD encode of 720 by 540 reads as 480p, or as 576p when its frame rate is the 25 frames a second of a PAL source.
   - A quality, such as `[HDTV-720p]`, becomes the quality Sonarr gives that source at the video's size for a series, and the one Radarr gives for a movie, because Sonarr and Radarr read the quality back from the name. Their thresholds and their quality lists differ from Tabularr's labels, so an HDTV episode of 576 lines becomes `[SDTV]`, and a WEB-DL under 720 lines becomes `[WEBDL-480p]`. A file in a library of another kind keeps its quality.
4. With *Update Audio Tag* on, an audio tag such as `[AAC 2.0]` or `[DTS-HD MA 5.1]` becomes the codec and channels of the track *Track for Audio Tag* picks. A name with no audio tag does not get one.
5. For a file in one of the *Language-Tag Folders* and outside every *Folders Without Language Tags* folder, the language tag, such as `[JA+EN]`, becomes the file's audio languages in track order. When the only audio is in the *Language Left Untagged* language, the tag is removed. The language tag is the last tag whose codes are all languages, of two letters or three, so a platform tag such as `[CR]`, `[NF]`, or `[DVD]` stays. A changed tag is replaced where it stands, and a missing one is added right after the audio tag.
6. When the new name carries a quality and the file's Sonarr or Radarr holds another quality for it, the task gives the file the new quality there after renaming it, so a rename in Sonarr or Radarr does not put the old quality back in the name. It does so only when *Allow Changing File Qualities* is on in that connection's dialog on {page:Settings.Connections}, under its permissions, such as Sonarr Permissions. While the permission is off, the quality in the new file name stays as it is, which is usually the quality Sonarr or Radarr holds, and its resolution tag stays too, because Sonarr and Radarr read the quality from the file name when they read the renamed file again, so a new quality in the name would change it there. The rest of the name still follows the media information, and a file whose only change would be its quality is left alone with a reason that names the connection that holds the file, such as "The name keeps the quality Sonarr 4K holds". When Sonarr or Radarr holds another quality than the one in the name, the name still keeps its own quality and the reason reads "The name keeps its own quality, not the one Sonarr 4K holds". The line under either reason says that the file keeps its name with the quality in it, names the quality Sonarr or Radarr keeps, and says where to turn the permission on. A file that is renamed for another change, such as its codec, keeps the quality in its name too, and its line says that Sonarr or Radarr can take that quality when it reads the renamed file. A dry run lists the quality it would set for each file, and a real run lists the quality it set. Either one says why a file keeps its quality: the permission is off, the qualities could not be read from Sonarr or Radarr, or Sonarr or Radarr has no quality of that name.
7. When nothing needs to change, the file is left alone with "The name already matches MediaInfo".
8. It brings a version tag already in the name into the style the version tag settings ask for, shortens the name if *Long Name Handling* says so, and renames the file together with its sidecars, such as `.en.srt` subtitles, its `.nfo`, and its pictures. A sidecar is never a file of its own in a run of this task, so it is never read with MediaInfo, and the task monitor lists it under its video, in a row called *Sidecars* with its new name and its old name on hover. A dry run lists the same row, so it names every sidecar the real run would rename.

### Undo

The run's row on the {page:Tasks} and its *Run Info* panel in [the task monitor](/manual/tasks/task-monitor) offer *Undo Rename*, which gives every file and its sidecars their previous names back. Each file's [File History](/manual/tasks/file-history) shows it as *Renamed*, with the old name on the version before. Nothing goes to [the trash](/manual/tasks/trash).

## What it needs

<!-- task:needs fa5b0d84 -->

It needs the media information a scan read, or reads the file itself with MediaInfo when no scan has. It needs no connection to rename a file. To give a renamed file its new quality in Sonarr or Radarr, it needs that connection with *Allow Changing File Qualities* turned on.

## Options

<!-- task:options fa5b0d84 -->

### Language-Tag Folders and Folders Without Language Tags

Both match whole folder names anywhere in the path, in any letter case, so `ANIME` matches `Videos/Anime`. *Language-Tag Folders* starts empty, so no file gets a language tag until you add a folder, such as the one that holds your dual-audio shows. *Folders Without Language Tags* starts with `Specials`.

### Track for Audio Tag

*Default Track* describes the track marked default, or the first track when none is. *First Track* always describes the first audio track.

### Long Name Handling

*File Naming Setting* follows {setting:library.long_names}. *Refuse* skips a file whose new name is too long, and the other two choices shorten the title part of the name until it fits.

## What it skips

<!-- task:skips fa5b0d84 -->

A file whose video format cannot be read is not skipped but fails, with "Could not read the video format". Every frame size has a resolution, so a file fails over its resolution only when MediaInfo gives its video no width or height, with "MediaInfo gives the video no width or height, so the resolution is unknown".

## What overrides it

<!-- task:overrides fa5b0d84 -->

*Skip Processed Files* starts off, so a run after a conversion reads every file again. *Ask Connections to Rescan* asks the connections that cover each renamed title to rescan it, so they find the file under its new name.

## Pitfalls and quirks

### The tag follows MediaInfo, not the release

The new tag lists the languages MediaInfo finds on the audio tracks, whatever the old tag said. A name tagged `[EN+JA]` on a file with one English track loses its tag, and a seven-language tag on a file with an English and a Japanese track becomes `[EN+JA]`. A track tagged with the wrong language gives the wrong tag, so correct the track's language with {task:c89a360c} first.

### A tag that is not a language

A tag counts as the language tag only when every code in it is a language Tabularr knows: a two-letter code Tabularr lists, or a three-letter ISO 639-2 code such as `FIL`, `UND`, `MUL`, or `ZXX`. `[CR]`, `[NF]`, `[DVD]`, and `[VIU]` are not languages, so they stay where they are. A tag such as `[EN]` that a release wrote for some other reason is still read as the language tag and rewritten. A tag of three-letter codes is rewritten in two letters, so `[FIL+EN]` becomes `[TL+EN]`.

### Tags outside the known forms stay

The audio tag is replaced only when it looks like `[CODEC 5.1]` with a codec the task knows, such as AAC, AC3, EAC3, DTS, DTS-HD MA, FLAC, Opus, or TrueHD. A `[PCM 2.0]`, or audio written as `DDP5.1` in a scene name, stays as it is. So does a resolution such as `1080i`.

### A file can wait for its Detailed MediaInfo

With *Update Audio Tag* on, as it is by default, this task writes the audio codec of the track *Track for Audio Tag* picks into the name. A library scan that finds more than 100 new files reads them with a fast MediaInfo read, which can leave the commercial name of a DTS, TrueHD, or Dolby Digital track empty, so this task leaves out a file whose stored values a detailed read could change until {task:344efb6d} has read it, and a run that a trigger started reads such a file in detail itself. A file with only AAC, Opus, or FLAC audio never waits. The page of {task:344efb6d} has the whole rule and the button that reads the files left out and runs the task again.

### Folders beside a video

A folder with the video's name and `.trickplay` after it, where Jellyfin keeps its seek previews, and a folder with the video's name inside `Subs` are renamed with the video, as {task:3b3ffe32} renames them. [Folders beside a video](/manual/rename-tasks/rename-from-template#folders-beside-a-video) on the page of {task:edf12298} says when such a folder keeps its name.

### A run stopped between a video and its subtitles

The task renames the video first and its subtitles, NFO file, and pictures after it. When Tabularr or the computer stops in between, {task:c5a94e17} gives those files the video's new name by itself within a minute. [A run stopped between a video and its subtitles](/manual/rename-tasks/rename-from-template#a-run-stopped-between-a-video-and-its-subtitles) on the page of {task:edf12298} says what happens to a file that another program holds open or whose new name is taken.

## Examples

Each example is the name the task gives a file whose media information holds what the *Before* block lists, with *Language-Tag Folders* set to `ANIME`, *HEVC Filename Label* set to `x265`, and the other options at their defaults.

An episode from Crunchyroll, converted to HEVC, whose English dub was removed in a track edit. The `[CR]` platform tag stays, and the languages are written once.

```text title="Before"
File:  /tv/ANIME/BLUE LOCK (2022)/Season 02/BLUE LOCK (2022) - S02E01 - 025 - [CR][WEBDL-1080p][8bit][x264][AAC 2.0][EN+JA] - Tryouts -GRP.mkv
Video: HEVC 1920x1080
Audio: AAC 2.0 Japanese (default)
```

```text title="After"
BLUE LOCK (2022) - S02E01 - 025 - [CR][WEBDL-1080p][8bit][x265][AAC 2.0][JA] - Tryouts -GRP.mkv
```

A film with no language tag gets one after its audio tag, as an episode does.

```text title="Before"
File:  /movies/ANIME/Porco Rosso (1992)/Porco Rosso (1992) [Bluray-1080p][AAC 2.0][8bit][x265] -GRP.mkv
Video: HEVC 1920x1080
Audio: AAC 2.0 Japanese (default), AAC 2.0 English
```

```text title="After"
Porco Rosso (1992) [Bluray-1080p][AAC 2.0][JA+EN][8bit][x265] -GRP.mkv
```

A file whose name says 720p and AAC, which holds 1080p video and E-AC-3 5.1 audio. It sits outside the language-tag folders, so its languages are not written.

```text title="Before"
File:  /tv/Shows/Slow Horses (2022)/Season 01/Slow Horses (2022) - S01E03 - Bad Tradecraft [WEBDL-720p][AAC 2.0][x265].mkv
Video: HEVC 1920x1080
Audio: E-AC-3 5.1 English (default)
```

```text title="After"
Slow Horses (2022) - S01E03 - Bad Tradecraft [WEBDL-1080p][EAC3 5.1][x265].mkv
```

A name that already says what the file holds is left alone.

```text title="Before"
File:  /tv/Shows/Slow Horses (2022)/Season 01/Slow Horses (2022) - S01E04 - Fresh Blood [WEBDL-1080p][EAC3 5.1][x265].mkv
Video: HEVC 1920x1080
Audio: E-AC-3 5.1 English (default)
```

```text title="After"
Unchanged: The name already matches MediaInfo
```
