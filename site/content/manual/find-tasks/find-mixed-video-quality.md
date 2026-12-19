---
title: Find Mixed Video Quality
description: Find Mixed Video Quality lists the seasons whose episodes name different qualities in their file names, such as a WEB-DL among Blu-rays at the same resolution, and marks the episodes that differ from the rest.
order: 5
covers:
  - task:4ae5171c
  - src/Tasks/User/Find/FindMixedVideoQuality.php
  - src/Tasks/User/Find/AbstractSeasonValueFinder.php
  - src/Tasks/User/Find/SeasonValueComparison.php
  - src/Tasks/Facts/ReleaseNames.php
  - src/Library/Release/ReleaseFactsParser.php
help:
  - task:4ae5171c
---

## When to use it

Use it when the source of a season's episodes matters as well as their resolution, such as one HDTV episode among Blu-rays at 1080p. It is one of the [Find Mixed tasks](/manual/find-tasks/find-mixed-tasks), which compare a season's episodes the same way.

## What it does

{task:5b39c7e4} sees nothing wrong with a season of 1080p episodes where some came from a broadcast and the rest from a disc, yet those look different on screen. The same goes for a season of DVD and SDTV episodes, which both read as 480p.

This task reads each episode's quality, the source and the resolution together, from its file name and compares the episodes of each season. Which episodes to search for again is up to you.

## How it works

<!-- task:summary 4ae5171c -->

1. It groups the files a run selects by title and by season folder, and leaves out the Specials folders through *Excluded Paths*.
2. It reads the quality from each file name, such as `WEBDL-1080p`, `HDTV-720p`, `Bluray-1080p Remux`, `DVD`, or `SDTV`. A scene name such as `1080p.WEB-DL` reads as `WEBDL-1080p`. A name with no source reads as Unknown.
3. A name with a source and no resolution, such as a bare `WEB-DL`, takes its resolution from the picture size in the file's media information, so a 1920x1080 or a cropped 1920x800 picture reads `WEBDL-1080p`. When the media information gives no picture size, the file is left out of the comparison and listed as *Skipped* with "WEBDL with no resolution in the filename or the media information".
4. When every file of a season has the same quality, each is listed as *Not a match*, with a line such as "The season's episodes are all WEBDL-1080p".
5. In a mixed season, it finds the most common quality. Each file with another quality is marked *Different*, and the rest are marked *Majority*.
6. When two qualities tie for the most common, every file of the season is marked *Different*.

The run's link to the results opens the *Media Table* on the files of the mixed seasons, with the columns *Quality*, *Release Group*, *Platform*, and, for each season, *Distinct Qualities*.

The *Platform* column names the streaming platform the file name gives, such as NF or AMZN, read from every platform Tabularr knows, and it plays no part in the comparison. {task:c3c0d7e8} compares the platforms themselves.

### Undo

It changes no file, so there is nothing to undo. Its result list stays on the run's row of the {page:Tasks} until you delete the run or {setting:tasks.prune.age_days} clears it.

## What it needs

<!-- task:needs 4ae5171c -->

It reads file names, and looks at the media information only for a name with a source and no resolution. It uses the library's copy, or reads the file with MediaInfo when the library has none. It needs no connection.

## Options

<!-- task:options 4ae5171c -->

### Ignore Unknown Quality

When the option is off, an episode with no quality in its name counts as one more quality, Unknown. A season of WEBDL-1080p episodes with one unnamed file is then mixed, and the unnamed file is marked *Different*.

When the option is on, such a file is left out of the comparison and listed as *Skipped*, with the line "No quality in the filename, so *Ignore Unknown Quality* leaves the file out of the comparison". The season is compared on the qualities its names do give.

A season in which no file name gives a quality has nothing to compare, so it reads the same with the option on or off: each file is listed as *Not a match*, with the line "The season's episodes have no quality in their filenames".

## What it skips

<!-- task:skips 4ae5171c -->

By default the run leaves out every file under a folder named `Specials`, through the *Excluded Paths* filter `#/Specials/#`. A library that names the folder differently edits the pattern in *Run Task*.

## What overrides it

<!-- task:overrides 4ae5171c -->

*Skip Processed Files* starts off, so every run compares every season again.

## Pitfalls and quirks

### A resolution alone is not a quality

A name with `1080p` and no source, such as `Show.2019.S01E01.1080p.mkv`, reads as Unknown here, where {task:5b39c7e4} reads it as 1080p. A season of such names reads "The season's episodes have no quality in their filenames".

### A source alone takes the picture's resolution

`Show.2019.S01E01.WEB-DL.mkv` takes its resolution from the picture, so a 1080p picture makes it `WEBDL-1080p`, the same as the rest of a season of them. The width or the height alone is enough, so a cropped 1920x800 picture is 1080p and a 1280x534 one is 720p. A file whose picture size is unknown is listed as *Skipped* and left out of the comparison.

### Remux and WEBRip count as their own qualities

`Bluray-1080p` and `Bluray-1080p Remux` are two qualities, and so are `WEBDL-1080p` and `WEBRip-1080p`. A season upgraded over time often reads as mixed for that reason, even when you would call the episodes equal.

### The name is trusted, not the video

The task believes the file name, and looks at the picture only for a missing resolution. A file named `Bluray-1080p` that holds a re-encoded broadcast counts as `Bluray-1080p`.

## Examples

A season of four episodes, three from Blu-ray and one from a broadcast. *Distinct Qualities* reads Bluray-1080p, HDTV-1080p for the season.

| File | Result | Its line in the task monitor |
|---|---|---|
| `Show (2019) - S01E01 - Arrival [Bluray-1080p][x264]-GRP.mkv` | *Majority* | Bluray-1080p, the most common quality in the season |
| `Show (2019) - S01E02 - Signal [HDTV-1080p][x264]-GRP.mkv` | *Different* | HDTV-1080p, unlike the most common quality Bluray-1080p in the season |
| `Show (2019) - S01E03 - Static [Bluray-1080p][x264]-GRP.mkv` | *Majority* | Bluray-1080p, the most common quality in the season |
| `Show (2019) - S01E04 - Return [Bluray-1080p][x264]-GRP.mkv` | *Majority* | Bluray-1080p, the most common quality in the season |

A season of one DVD and one SDTV episode ties, so both are marked. {task:5b39c7e4} reads both as 480p and lists neither.

| File | Result | Its line in the task monitor |
|---|---|---|
| `Show (2019) - S02E01 - Thaw [DVD][x264]-GRP.mkv` | *Different* | DVD, one of 2 qualities in the season |
| `Show (2019) - S02E02 - Melt [SDTV][x264]-GRP.mkv` | *Different* | SDTV, one of 2 qualities in the season |

A season whose names all give WEBDL-1080p, apart from one unnamed file, with *Ignore Unknown Quality* on, is uniform.

| File | Result | Its line in the task monitor |
|---|---|---|
| `Show (2019) - S03E01 - Bloom [WEBDL-1080p][x264]-GRP.mkv` | *Not a match* | The season's known qualities are all WEBDL-1080p |
| `Show (2019) - S03E02.mkv` | *Skipped* | No quality in the filename, so *Ignore Unknown Quality* leaves the file out of the comparison |

A season of WEBDL-1080p episodes with one bare `WEB-DL` file. A 1080p picture makes the season uniform, and a 720p one marks the file.

| File | Picture | Result | Its line in the task monitor |
|---|---|---|---|
| `Show (2019) - S04E01 - Drift [WEBDL-1080p][x264]-GRP.mkv` | 1920x1080 | *Majority* | WEBDL-1080p, the most common quality in the season |
| `Show (2019) - S04E02 - Ember [WEBDL-1080p][x264]-GRP.mkv` | 1920x1080 | *Majority* | WEBDL-1080p, the most common quality in the season |
| `Show (2019) - S04E03 - Flood [WEBDL-1080p][x264]-GRP.mkv` | 1920x1080 | *Majority* | WEBDL-1080p, the most common quality in the season |
| `Show (2019) - S04E04 - Grove [WEB-DL][x264]-GRP.mkv` | 1280x720 | *Different* | WEBDL-720p, unlike the most common quality WEBDL-1080p in the season |

With no picture size for S04E04, it reads "WEBDL with no resolution in the filename or the media information" under *Skipped*, and the other three read "The season's episodes are all WEBDL-1080p".
