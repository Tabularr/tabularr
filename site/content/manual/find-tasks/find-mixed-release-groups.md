---
title: Find Mixed Release Groups
description: Find Mixed Release Groups lists the seasons whose episodes name different release groups in their file names, and marks the episodes that differ from the rest.
order: 3
covers:
  - task:7d7227cb
  - src/Tasks/User/Find/FindMixedReleaseGroups.php
  - src/Tasks/User/Find/AbstractSeasonValueFinder.php
  - src/Tasks/User/Find/SeasonValueComparison.php
  - src/Tasks/Facts/ReleaseNames.php
  - src/Library/Release/ReleaseFactsParser.php
help:
  - task:7d7227cb
---

## When to use it

Use it when you want the same encode across a season and a few episodes came from another group. It is one of the [Find Mixed tasks](/manual/find-tasks/find-mixed-tasks), which compare a season's episodes the same way.

## What it does

Two groups at the same quality can still differ in color, audio tracks, and subtitles. A season collected over months can hold both, and you only notice the change as you watch.

The task reads each episode's release group from its file name and compares the episodes of each season. Which episodes to search for again is up to you.

## How it works

<!-- task:summary 7d7227cb -->

1. It groups the files a run selects by title and by season folder, and leaves out the Specials folders through *Excluded Paths*.
2. It reads the release group from each file name, such as `GRP` from `Show.2019.S01E01.1080p.WEB-DL.x264-GRP.mkv`. A codec before the group is left out, so a name that ends in `-x265-GRP` reads `GRP` too. A name with none reads as Unknown.
3. When every file of a season has the same group, each is listed as *Not a match*, with a line such as "The season's episodes are all from GRP".
4. In a mixed season, it finds the most common group. Each file with another group is marked *Different*, and the rest are marked *Majority*.
5. When two groups tie for the most common, every file of the season is marked *Different*.

The run's link to the results opens the *Media Table* on the files of the mixed seasons, with the columns *Release Group*, *Platform*, and, for each season, *Distinct Release Groups*.

The *Platform* column names the streaming platform the file name gives, such as NF or AMZN, read from every platform Tabularr knows, and it plays no part in the comparison. {task:c3c0d7e8} compares the platforms themselves.

### Undo

It changes no file, so there is nothing to undo. Its result list stays on the run's row of the {page:Tasks} until you delete the run or {setting:tasks.prune.age_days} clears it.

## What it needs

<!-- task:needs 7d7227cb -->

It reads file names only, so a file needs no scan of its media information first. It needs no connection either.

## Options

<!-- task:options 7d7227cb -->

### Ignore Unknown Release Groups

When the option is off, an episode with no group in its name counts as one more group, Unknown. A season of GRP episodes with one unnamed file is then mixed, and the unnamed file is marked *Different*.

When the option is on, such a file is left out of the comparison and listed as *Skipped*, with the line "No release group in the filename, so Ignore Unknown Release Groups leaves the file out of the comparison". The season is compared on the groups its names do give.

A season in which no file name gives a release group has nothing to compare, so it reads the same with the option on or off: each file is listed as *Not a match*, with the line "The season's episodes have no release group in their filenames".

## What it skips

<!-- task:skips 7d7227cb -->

By default the run leaves out every file under a folder named `Specials`, through the *Excluded Paths* filter `#/Specials/#`. A library that names the folder differently edits the pattern in *Run Task*.

## What overrides it

<!-- task:overrides 7d7227cb -->

*Skip Processed Files* starts off, so every run compares every season again.

## Pitfalls and quirks

### A name with a quality tag and no group reads a wrong group

When a name with spaces ends in a quality tag and has no group after it, the task takes the word before the tag as the group. `Show (2019) - S02E04 - Return [HDTV-1080p].mkv` reads `Return`, and `Show (2019) - S02E04 [Bluray-1080p].mkv` reads `S02E04`. Every episode of such a season then has a group of its own, so the season ties and every file is marked *Different*. A Sonarr or Radarr naming format that keeps the group, as in `[WEBDL-1080p][x264]-GRP`, reads correctly.

### Upper and lower case are two groups

`GRP` and `Grp` are compared as written, so a season that spells one group both ways reads as mixed.

### A file renamed by hand can lose its group

With *Ignore Unknown Release Groups* off, a file with no group in its name counts as Unknown, and it reads as different from the rest of its season. Turn the option on, or rename the file so it keeps its group.

### The name is trusted

The task believes the file name. A file someone else renamed has whatever group its new name gives.

### One group can still mean different encodes

A season from one group is not listed, even when the group put out both a 720p and a 1080p release of it. {task:4ae5171c} catches that.

## Examples

A season of four episodes, three from GRP and one from GROUP. *Distinct Release Groups* reads GRP, GROUP for the season.

| File | Result | Its line in the task monitor |
|---|---|---|
| `Show.2019.S01E01.1080p.WEB-DL.x264-GRP.mkv` | *Majority* | GRP, the most common release group in the season |
| `Show.2019.S01E02.1080p.WEB-DL.x264-GROUP.mkv` | *Different* | GROUP, unlike the most common release group GRP in the season |
| `Show.2019.S01E03.1080p.WEB-DL.x264-GRP.mkv` | *Majority* | GRP, the most common release group in the season |
| `Show.2019.S01E04.1080p.WEB-DL.x264-GRP.mkv` | *Majority* | GRP, the most common release group in the season |

A season of two episodes from two groups ties, so both are marked.

| File | Result | Its line in the task monitor |
|---|---|---|
| `Show.2019.S02E01.1080p.WEB-DL.x264-GRP.mkv` | *Different* | Release group GRP, one of 2 release groups in the season |
| `Show.2019.S02E02.1080p.WEB-DL.x264-GROUP.mkv` | *Different* | Release group GROUP, one of 2 release groups in the season |

A season from one group, apart from one unnamed file, with *Ignore Unknown Release Groups* on, is uniform.

| File | Result | Its line in the task monitor |
|---|---|---|
| `Show.2019.S03E01.1080p.WEB-DL.x264-GRP.mkv` | *Not a match* | The season's known release groups are all GRP |
| `Show.2019.S03E02.mkv` | *Skipped* | No release group in the filename, so Ignore Unknown Release Groups leaves the file out of the comparison |
