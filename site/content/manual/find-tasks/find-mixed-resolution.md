---
title: Find Mixed Resolution
description: Find Mixed Resolution lists the seasons whose episodes name different resolutions in their file names, such as one 720p episode among 1080p ones, and marks the episodes that differ from the rest.
order: 4
covers:
  - task:5b39c7e4
  - src/Tasks/User/Find/FindMixedResolution.php
  - src/Tasks/User/Find/AbstractSeasonValueFinder.php
  - src/Tasks/User/Find/SeasonValueComparison.php
  - src/Tasks/User/Find/SpecialsPathFilter.php
  - src/Tasks/Facts/ReleaseNames.php
  - src/Library/Release/ReleaseFactsParser.php
help:
  - task:5b39c7e4
---

## When to use it

Use it when a show should look the same from one episode to the next and a few episodes were grabbed at another quality. It points out the episodes to search for again. It is one of the [Find Mixed tasks](/manual/find-tasks/find-mixed-tasks), which compare a season's episodes the same way.

## What it does

A season fills up over months, from different releases. Most episodes may be 1080p while one came in as 720p before a better release existed, and you only notice when you watch it.

The task reads each episode's resolution from its file name and compares the episodes of each season. When a season holds more than one resolution, the task marks the episodes that differ from the most common one. What to do about them is up to you, such as searching for them again in Sonarr.

## How it works

<!-- task:summary 5b39c7e4 -->

1. It groups the files a run selects by title and by season folder. A file outside any season folder joins a group named Unknown Season, and a movie's files form one group.
2. It reads the resolution from each file name: 480p, 576p, 720p, 1080p, or 2160p. A name that says `4K` or `UHD` reads as 2160p, and one that says `DVD` or `SDTV` with no other resolution reads as 480p, as Sonarr and Radarr rate them. A name with none of these reads as Unknown.
3. When every file of a group has the same resolution, each is listed as *Not a match*, with a line such as "The season's episodes are all 1080p".
4. In a mixed group, it finds the most common resolution. Each file with another resolution is marked *Different*, and the rest are marked *Majority*.
5. When two resolutions tie for the most common, there is no majority to measure against, so every file of the group is marked *Different*.

The run's link to the results opens the *Media Table* on the files it found, with the columns *Resolution*, *Release Group*, *Platform* and, for each season, *Distinct Resolutions*.

The *Platform* column names the streaming platform the file name gives, such as NF or AMZN, read from every platform Tabularr knows, and it plays no part in the comparison. {task:c3c0d7e8} compares the platforms themselves.

### Undo

It changes no file, so there is nothing to undo. Its result list stays on the run's row of the {page:Tasks} until you delete the run or {setting:tasks.prune.age_days} clears it.

## What it needs

<!-- task:needs 5b39c7e4 -->

It reads file names only, so a file needs no scan of its media information first. It needs no connection either.

## Options

<!-- task:options 5b39c7e4 -->

### Ignore Unknown Resolutions

When the option is off, an episode with no resolution in its name counts as one more resolution, Unknown. A season of 1080p episodes with one unnamed file is then mixed, and the unnamed file is marked *Different*.

When the option is on, such a file is left out of the comparison and listed as *Skipped*, with the line "No resolution in the filename, so Ignore Unknown Resolutions leaves the file out of the comparison". The season is compared on the resolutions its names do give, whether it turns out mixed or uniform.

A season in which no file name gives a resolution has nothing to compare, so it reads the same with the option on or off: each file is listed as *Not a match*, with the line "The season's episodes have no resolution in their filenames".

## What it skips

<!-- task:skips 5b39c7e4 -->

By default the run leaves out every file under a folder named `Specials`, through the *Excluded Paths* filter `#/Specials/#`. Specials come from other sources by nature, so they would mark nearly every season as mixed. A library that names the folder differently edits the pattern in *Run Task*.

## What overrides it

<!-- task:overrides 5b39c7e4 -->

*Skip Processed Files* starts off, so every run compares every season again. That matters, because a new episode can make a season mixed.

## Pitfalls and quirks

### A season reads mixed when one name lacks its resolution

With *Ignore Unknown Resolutions* off, a file named without a resolution, such as one renamed by hand, counts as Unknown. Turn the option on, or rename the file so it carries its resolution.

### A DVD episode and an SDTV episode read alike

A name with `[DVD]` or `[SDTV]` and no resolution reads as 480p, the rating Sonarr and Radarr give both. A season that mixes DVD and SDTV episodes therefore has one resolution and is not listed, and neither is a season of 480p episodes with one DVD episode. {task:4ae5171c} tells the two sources apart.

### Release facts keep the old reading until they are read again

This task reads each file name as it runs. The release facts the *Media Table* and rename templates use are read once, when the scan adds a file, so a `[DVD]`, `[SDTV]`, `4K`, or `UHD` file added by an older version of Tabularr may show no resolution there. Run {task:05b7ea32} from *Run Task* to read them again. Facts you changed in *Release Info* are kept.

### The name is trusted, not the video

The task believes the file name. A file named 1080p that holds 720p video counts as 1080p. The *Media Table*'s *Resolution* column for the video track shows what the video really holds, once a scan has read its media information.

### Two seasons in one folder are one group

The task groups the files by their season folder, so each season folder is one season. A show that keeps every episode in its title folder forms one group named Unknown Season, so its seasons are compared together.

## Examples

A season of four episodes, three at 1080p and one at 720p, is mixed with a majority. *Distinct Resolutions* reads 1080p, 720p for the season.

| File | Result | Its line in the task monitor |
|---|---|---|
| `Show (2019) - S02E01 - Arrival [WEBDL-1080p].mkv` | *Majority* | 1080p, the most common resolution in the season |
| `Show (2019) - S02E02 - Signal [WEBDL-1080p].mkv` | *Majority* | 1080p, the most common resolution in the season |
| `Show (2019) - S02E03 - Static [HDTV-720p].mkv` | *Different* | 720p, unlike the most common resolution 1080p in the season |
| `Show (2019) - S02E04 - Return [WEBDL-1080p].mkv` | *Majority* | 1080p, the most common resolution in the season |

A season of one 1080p and one 720p episode ties, so both are marked.

| File | Result | Its line in the task monitor |
|---|---|---|
| `Show (2019) - S03E01 - Thaw [WEBDL-1080p].mkv` | *Different* | 1080p, one of 2 resolutions in the season |
| `Show (2019) - S03E02 - Melt [HDTV-720p].mkv` | *Different* | 720p, one of 2 resolutions in the season |

A season whose episodes all read 1080p, apart from one unnamed file, with *Ignore Unknown Resolutions* on, is uniform.

| File | Result | Its line in the task monitor |
|---|---|---|
| `Show (2019) - S04E01 - Bloom [WEBDL-1080p].mkv` | *Not a match* | The season's known resolutions are all 1080p |
| `Show (2019) - S04E02.mkv` | *Skipped* | No resolution in the filename, so Ignore Unknown Resolutions leaves the file out of the comparison |

A season of 1080p episodes with one DVD episode is mixed, with *Ignore Unknown Resolutions* on or off.

| File | Result | Its line in the task monitor |
|---|---|---|
| `Show (2019) - S05E01 - Frost [WEBDL-1080p].mkv` | *Majority* | 1080p, the most common resolution in the season |
| `Show (2019) - S05E02 - Fog [DVD].mkv` | *Different* | 480p, unlike the most common resolution 1080p in the season |
| `Show (2019) - S05E03 - Rain [WEBDL-1080p].mkv` | *Majority* | 1080p, the most common resolution in the season |
