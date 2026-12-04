---
title: Rename from MediaInfo
description: Rename from MediaInfo corrects the video codec, resolution, audio, and language tags in a file's name to match what the file holds, after a conversion or a remux changed it.
order: 3
covers:
  - task:fa5b0d84
  - src/Tasks/User/Rename/RenameFromMediaInfo.php
  - src/MediaProcessing/Metadata/Analyzers/MediaInfoAnalyzer.php
help:
  - task:fa5b0d84
---

## When to use it

Use it after a conversion, a remux, or a track edit, when a name still says `[x264]`, `720p`, or `[AAC 2.0]` but the file now holds something else. It rewrites only the tags already in the name and leaves the rest alone.

## What it does

Sonarr and Radarr write the codec, the resolution, and the audio into a name when they import a file. When the file changes later, the name does not: an episode converted to HEVC still says `[x264]`, and one whose English dub was removed still says `[EN+JA]`.

The task reads the file's media information and puts the right values into the tags the name already has. This example has *HEVC Filename Label* set to `x265`:

| Before | After |
|---|---|
| `Show (2019) - S01E01 - 001 - [HDTV-720p][8bit][x264][AAC 2.0][EN+JA] - Pilot.mkv` | `Show (2019) - S01E01 - 001 - [HDTV-1080p][8bit][x265][EAC3 5.1][JA] - Pilot.mkv` |

## How it works

<!-- task:summary fa5b0d84 -->

1. It reads the file's media information from the library, or reads the file itself when no scan has.
2. With *Update Video Codec Tag* on and an *HEVC Filename Label* set, such as `x265`, an HEVC file's codec tag, such as `[x264]` or `[h264]`, becomes that label. The label is empty until you set it. While it is empty, a codec tag that names another codec, such as `[x264]` on an HEVC file, becomes `[HEVC]`, a tag that already names HEVC, such as `[x265]`, stays, and no tag is added to a name without one. With a label set, an HEVC file whose name has no codec tag gets one after its bit depth tag, such as `[10bit]`, and gets none when there is no bit depth tag either. Only HEVC is written. A file with another codec keeps its tag, and when its name carries the *HEVC Filename Label*, the log shows an error.
3. With *Update Resolution Tag* on, a `480p`, `576p`, `720p`, `1080p`, or `2160p` in the name becomes the video's resolution. The resolution comes from the frame size, so a 1920 by 800 film reads as 1080p.
4. With *Update Audio Tag* on, an audio tag such as `[AAC 2.0]` or `[DTS-HD MA 5.1]` becomes the codec and channels of the track *Track for Audio Tag* picks. A name with no audio tag does not get one.
5. For a file in one of the *Language-Tag Folders* and outside every *Folders Without Language Tags* folder, the language tag, such as `[JA+EN]`, becomes the file's audio languages in track order. When the only audio is in the *Language Left Untagged* language, the tag is removed. The language tag is the last tag whose codes are all languages, of two letters or three, so a platform tag such as `[CR]`, `[NF]`, or `[DVD]` stays. A changed tag is replaced where it stands, and a missing one is added right after the audio tag.
6. When nothing needs to change, the file is left alone with "The name already matches MediaInfo".
7. It brings a version tag already in the name into the style the version tag settings ask for, shortens the name if *Long Name Handling* says so, and renames the file together with its sidecars, such as `.en.srt` subtitles, its `.nfo`, and its pictures. A sidecar is never a file of its own in a run of this task, so it is never read with MediaInfo, and the task monitor lists it under its video, in a row called *Sidecars* with its new name and its old name on hover. A dry run lists the same row, so it names every sidecar the real run would rename.

### Undo

The task keeps no list of its renames, so it has no *Undo Rename*. Each file's [File History](/manual/tasks/file-history) shows it as *Renamed*, with the old name on the version before, and the *Bulk Rename* dialog in *List* mode can give a name back. Nothing goes to [the trash](/manual/tasks/trash).

## What it needs

<!-- task:needs fa5b0d84 -->

It needs the media information a scan read, or reads the file itself with MediaInfo when no scan has. It needs no connection.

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

A file whose video format or resolution cannot be read is not skipped but fails, with "Could not read the video format" or "Could not read the video resolution".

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

With *Track for Audio Tag* set, this task writes the audio codec of a track into the name. A library scan that finds more than 100 new files reads them with a fast MediaInfo read, which can leave the commercial name of a DTS, TrueHD, or Dolby Digital track empty, so this task checks each file before it acts on it. A file whose stored values a detailed read could change is left out, with a line that says why, until {task:344efb6d} has read it. A run that a trigger started reads the file in detail itself and then acts on it. A run you started that left files out this way offers *Read Detailed MediaInfo and Run Again* on the {page:Tasks} and in [the task monitor](/manual/tasks/task-monitor), which reads those files in detail and runs the task on them again. A file with only AAC, Opus, or FLAC audio never waits. The page of {task:344efb6d} has the whole rule.

### Folders beside a video

A folder with the video's name and `.trickplay` after it, where Jellyfin keeps its seek previews, is renamed with the video, and so is a folder with the video's name inside `Subs`, such as `Subs/Lanternfish - S02E01 - Deep Water`, as {task:3b3ffe32} renames them. A folder that two videos with the same name share, such as an `.mkv` and an `.mp4`, stays. A folder is renamed completely or not at all, so one that a program has a file open in keeps its name until a later run can rename it. On Windows, a folder inside `Subs` keeps its name when the video's new name ends in a dot or a space, because Windows keeps no folder name that ends in one.

### A run stopped between a video and its subtitles

The task renames the video first and its subtitles, NFO file, and pictures after it. When Tabularr or the computer stops in between, the video already has its new name and the files beside it still have the old one. Tabularr writes those files down before it renames the video, so the next run of any task that changes files gives each of them the video's new name before it starts on its own files. A file whose new name another file already has keeps its name, because nothing is overwritten. A file that another program holds open, or a file on a network share that is away at that moment, keeps its old name until a later run can move it, and the log of the first run that cannot move it names the file and says why. When Tabularr still cannot move it after 30 days, it stops trying, and the log of that run names each file it leaves at the old name. Tabularr also changes the names in its library, so the next library scan has nothing to correct. With *Ask Connections to Rescan* on, that run asks the media servers to read the folder, as a finished rename does. A run that starts while another run moves those files leaves them out of its own files and says so in its log, and a dry run names each move the real run would make first, in its log, and changes nothing.

## Examples

Each example is the name the task gives a file whose media information holds what the *Before* block lists, with *Language-Tag Folders* set to `ANIME`, *HEVC Filename Label* set to `x265`, and the other options at their defaults. A test holds these examples to the task.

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
