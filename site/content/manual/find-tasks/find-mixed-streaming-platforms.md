---
title: Find Mixed Streaming Platforms
description: Find Mixed Streaming Platforms lists the seasons whose episodes name different streaming platforms in their file names, and marks the episodes that differ from the rest.
order: 6
covers:
  - task:c3c0d7e8
  - src/Tasks/User/Find/FindMixedStreamingPlatforms.php
  - src/Tasks/User/Find/AbstractSeasonValueFinder.php
  - src/Tasks/User/Find/SeasonValueComparison.php
  - src/Tasks/Facts/ReleaseNames.php
  - src/Library/Release/ReleaseFactsParser.php
help:
  - task:c3c0d7e8
---

## When to use it

Use it when you want a season to come from one streaming service and a few episodes came from another. It is one of the [Find Mixed tasks](/manual/find-tasks/find-mixed-tasks), which compare a season's episodes the same way.

## What it does

Two services can stream the same show with different cuts, different audio tracks, and a different picture, so a season collected from both can change from one episode to the next. A release name says which service the episode came from, with a code such as NF for Netflix or AMZN for Prime Video.

The task reads each episode's streaming platform from its file name and compares the episodes of each season. Which episodes to search for again is up to you.

## How it works

<!-- task:summary c3c0d7e8 -->

1. It groups the files a run selects by title and by season folder, and leaves out the Specials folders through *Excluded Paths*.
2. It reads the platform code from each file name, such as `NF` from `Show.2019.S01E01.1080p.NF.WEB-DL.x264-GRP.mkv` or `AMZN` from `Show (2019) - S01E01 - [AMZN][WEBDL-1080p] -GRP.mkv`. A name with no platform code, such as a Blu-ray rip's, reads as Unknown.
3. When every file of a season has the same platform, each is listed as *Not a match*, with a line such as "The season's known streaming platforms are all NF".
4. In a mixed season, it finds the most common platform. Each file with another platform is marked *Different*, and the rest are marked *Majority*.
5. When two platforms tie for the most common, every file of the season is marked *Different*.

The run's link to the results opens the *Media Table* on the files of the mixed seasons, with the columns *Platform*, *Release Group*, and, for each season, *Distinct Platforms*.

### Undo

It changes no file, so there is nothing to undo. Its result list stays on the run's row of the {page:Tasks} until you delete the run or {setting:tasks.prune.age_days} clears it.

## What it needs

<!-- task:needs c3c0d7e8 -->

It reads file names only, so a file needs no scan of its media information first. It needs no connection either.

## Options

<!-- task:options c3c0d7e8 -->

### Streaming Platforms

Left blank, the task reads every platform Tabularr knows, which is what most runs want. When you click the box, it offers each of those platforms with its name, and typing narrows the list.

Pick some platforms when only those matter to you. A file from a platform you did not pick then reads as Unknown, so with *Ignore Unknown Streaming Platforms* on, a season of Netflix episodes with one from Hulu is not listed when you picked only NF.

### Ignore Unknown Streaming Platforms

The option starts on, because a name with no platform code is most often a Blu-ray or DVD rip, which comes from no streaming platform at all. Such a file is left out of the comparison and listed as *Skipped*, with the line "No streaming platform in the filename, so *Ignore Unknown Streaming Platforms* leaves the file out of the comparison".

A season in which no file name gives a streaming platform has nothing to compare, so it reads the same with the option on or off: each file is listed as *Not a match*, with the line "The season's episodes have no streaming platform in their filenames".

Turn it off to count such a file as one more platform, Unknown. A season of Netflix episodes with one Blu-ray episode is then mixed, and the Blu-ray episode is marked *Different*.

## What it skips

<!-- task:skips c3c0d7e8 -->

By default the run leaves out every file under a folder named `Specials`, through the *Excluded Paths* filter `#/Specials/#`. A library that names the folder differently edits the pattern in *Run Task*.

## What overrides it

<!-- task:overrides c3c0d7e8 -->

*Skip Processed Files* starts off, so every run compares every season again.

## Pitfalls and quirks

### A code that is also a word counts only as a tag

Some platform codes are everyday words or language codes, such as IT for iTunes, NOW, RED for YouTube Red, and IP for BBC iPlayer. An episode title such as "And Now There Are None", or a list of audio languages such as `[EN+IT]`, would otherwise give a platform. So these codes count only where they stand as a tag: inside square brackets, alone or beside other tags, as in `[CMv2 MAX]`, or just before the WEB source, as in `.MAX.WEB-DL`.

### Two codes in one name

A name that carries two platform codes reads as the one Tabularr lists first, so `[CMv1 IP VIU]` reads as VIU.

### The name is trusted

The task believes the file name. A file someone else renamed has whatever platform its new name gives, and a name that leaves out the platform reads as Unknown even when the episode was streamed.

## Examples

A season of three episodes, two from Netflix and one from Prime Video. *Distinct Platforms* reads NF, AMZN for the season.

| File | Result | Its line in the task monitor |
|---|---|---|
| `Show.2019.S01E01.1080p.NF.WEB-DL.x264-GRP.mkv` | *Majority* | NF, the most common streaming platform in the season |
| `Show.2019.S01E02.1080p.NF.WEB-DL.x264-GRP.mkv` | *Majority* | NF, the most common streaming platform in the season |
| `Show.2019.S01E03.1080p.AMZN.WEB-DL.x264-GRP.mkv` | *Different* | AMZN, unlike the most common streaming platform NF in the season |

A season of Netflix episodes and one Blu-ray episode, with *Ignore Unknown Streaming Platforms* on, as it starts, is uniform.

| File | Result | Its line in the task monitor |
|---|---|---|
| `Show.2019.S02E01.1080p.NF.WEB-DL.x264-GRP.mkv` | *Not a match* | The season's known streaming platforms are all NF |
| `Show.2019.S02E02.1080p.BluRay.x264-GRP.mkv` | *Skipped* | No streaming platform in the filename, so *Ignore Unknown Streaming Platforms* leaves the file out of the comparison |
