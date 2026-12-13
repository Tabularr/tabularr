---
title: Find Mixed tasks
description: The five Find Mixed tasks compare the episodes of each season on one value, and mark the episodes that differ from the season's most common value. This page covers what they share and which to run.
order: 1
covers:
  - src/Tasks/User/Find/AbstractSeasonValueFinder.php
  - src/Tasks/User/Find/SeasonValueComparison.php
  - src/Tasks/User/Find/SpecialsPathFilter.php
---

The five Find Mixed tasks answer one question: does this season look the same from one episode to the next? Each compares a different value, and all five work the same way and change no file.

| Task | What it compares | Where the value comes from |
|---|---|---|
| {task:5b39c7e4} | The resolution, such as 1080p | The file name |
| {task:4ae5171c} | The quality, such as WEBDL-1080p | The file name, and the picture size when the name gives a source and no resolution |
| {task:7d7227cb} | The release group, such as GRP | The file name |
| {task:c3c0d7e8} | The streaming platform, such as NF | The file name |
| {task:e6079b05} | The ordered list of audio languages | The media information |

## Which one to run

Run {task:5b39c7e4} when you care only about how sharp the picture is, so a WEB-DL and a Blu-ray at 1080p count as the same.

Run {task:4ae5171c} when the source matters too, so those two count as different, and a season that holds DVD and SDTV episodes is found.

Run {task:7d7227cb} when you want one encode across a season, since two groups at one quality can still differ in color, audio, and pacing.

Run {task:c3c0d7e8} when you want a season from one streaming service, since two services can stream different cuts, audio tracks, and pictures of one show.

Run {task:e6079b05} when an episode may be missing a dub, or lists its languages in another order, which changes the track a player picks.

## How a season is compared

1. The run groups the files it selects by title and by season folder. A file outside any season folder joins the season your library places its episode in, or a group named Unknown Season when nothing places it, and a movie's files form one group. In [the task monitor](/manual/tasks/task-monitor#seasons-and-titles) each season is one row, such as "Berlin (2023): Season 01", which says whether the season is uniform or how many values it mixes, and opens to list its files.
2. The task reads one value for each file. A file it cannot read fails, and the season is compared without it.
3. A season with one value is uniform. Each of its files is listed as *Not a match*, with a line that names the value, and adds no row to the results.
4. A season with more than one value is mixed. The task finds the most common value, marks each file with another value as *Different*, and marks the rest as *Majority*.
5. When two or more values tie for the most common, there is no majority to measure against, so every file of the season is marked *Different*.

A mixed season adds one group row to the results, with a column that lists its distinct values. Every file of that season adds a file row, so the rows of the majority sit beside the rows that differ.

## What they share

Every run leaves out the files under a folder named `Specials`, through the *Excluded Paths* filter `#/Specials/#`. Specials come from other sources by nature, so they would mark nearly every season as mixed. A library that names the folder differently edits the pattern in *Run Task*.

*Skip Processed Files* starts off for all five, because a new episode can turn a uniform season into a mixed one.

A run changes no file, so there is nothing to undo, and only its result list stays.

## When a name gives no value

The four tasks that read file names have an option for a name with no value: *Ignore Unknown Resolutions*, *Ignore Unknown Quality*, *Ignore Unknown Release Groups*, and *Ignore Unknown Streaming Platforms*. The last starts on and the others start off, because a name with no platform is most often a disc rip, which comes from no streaming platform at all.

When the option is off, such a file counts as one more value, Unknown, so a season of 1080p episodes with one unnamed file is mixed and the unnamed file is marked *Different*. When it is on, the file is left out of the comparison and listed as *Skipped*, and the season is compared on the values its names do give.

{task:e6079b05} has no such option. A track with no language tag reads as Undetermined, and that is a value like any other.

## What they do not do

They compare a season only with itself. A show whose first season is 720p and whose second is 1080p passes, because each season is uniform.

They name a file for you to look at, and leave the choice to you. To replace the file, search for its episode again in Sonarr or Radarr.
