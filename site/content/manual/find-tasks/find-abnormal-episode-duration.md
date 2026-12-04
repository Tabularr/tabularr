---
title: Find Abnormal Episode Duration
description: Find Abnormal Episode Duration compares each episode's running time with its season's trimmed average and lists the episodes far shorter than the rest, which often marks a cut-short or wrong file.
order: 12
covers:
  - task:b7aeb8e3
  - src/Tasks/User/Find/FindAbnormalEpisodeDuration.php
help:
  - task:b7aeb8e3
---

## When to use it

Use it to find an episode that runs far shorter than the rest of its season, such as a 21-minute file among 43-minute episodes. That is often a broken download, a recap, or the wrong episode under the right name.

## What it does

The episodes of a season usually run close to the same length. A file that runs half as long is worth a look: it may stop early, hold the wrong episode, or be one part of a double episode.

The task reads each episode's duration, works out the season's average with the longest and shortest left out, and lists the episodes far below it.

## How it works

<!-- task:summary b7aeb8e3 -->

1. It groups the files a run selects by season, and leaves out the Specials folders through *Excluded Paths*. A season with fewer episodes than *Minimum Season Episodes* is skipped whole, and its episodes are listed as *Skipped*.
2. It reads each episode's duration from the library's media information, or from MediaInfo when the library has none. An episode with no duration is left out of the average and listed as *Normal* with "The file has no duration".
3. It sorts the durations and leaves out *Excluded Outlier Share* of them at each end, then averages the rest. At the default 0.1, a season of 10 to 19 episodes leaves out its longest and shortest one.
4. An episode is abnormal when it is shorter than the average by more than *Deviation from Season Average* times that average. At the default 0.5, that is an episode under half the average.
5. An abnormal episode is listed as *Abnormal*, with how far under the average it is, and the other episodes as *Normal*.

The results add the columns *Trimmed Mean Duration*, per season, and *Duration Deviation %*.

### Undo

It changes no file, so there is nothing to undo.

## What it needs

<!-- task:needs b7aeb8e3 -->

The durations come from the media information a library scan reads, and {task:3dd385ff} reads it again. A file the library holds none for is read with MediaInfo during the run.

## Options

<!-- task:options b7aeb8e3 -->

### Deviation from Season Average

The limit is a share of the season's average. At 0.5, an episode is listed when it is shorter than half the average.

### Flag Longer Episodes Too

The option is off by default, so only short episodes are listed. Turn it on to list an episode that runs longer than the average by more than the same share, such as a double episode.

## What it skips

<!-- task:skips b7aeb8e3 -->

By default the run leaves out every file under a folder named `Specials`, through the *Excluded Paths* filter `#/Specials/#`, because specials vary in length by nature.

## What overrides it

<!-- task:overrides b7aeb8e3 -->

## Pitfalls and quirks

### A small season is not trimmed

The share left out at each end is rounded down to whole episodes. A season of fewer than 10 episodes at the default 0.1 leaves none out, so a double-length finale raises its average. Raise *Excluded Outlier Share* to 0.2 to trim one episode at each end from 5 episodes on.

### A two-part episode in one file looks long, and each part alone looks short

A file that holds two episodes is twice the length, and a season that splits one episode over two files lists each half. {task:0dd0c39e} handles the first case.

### A run on part of a season is measured on that part

A season counts only the episodes the run selects, so a run on one episode's file is skipped with "The run selects 1 episode of the season, fewer than the minimum of 3". Select the season's folder to compare it.

## Examples

A season of six episodes with one half-length file and a double-length finale, at the default settings. Six episodes leave none out of the average, which the finale raises to 46:50.

| File | Duration | Result | Its line in the task monitor |
|---|---|---|---|
| `Show (2019) - S03E01.mkv` | 43:00 | *Normal* | Duration 43:00, within 50% of the season's 46:50 |
| `Show (2019) - S03E02.mkv` | 43:30 | *Normal* | Duration 43:30, within 50% of the season's 46:50 |
| `Show (2019) - S03E03.mkv` | 21:30 | *Abnormal* | Duration 21:30, 54.09% under the season's 46:50 |
| `Show (2019) - S03E04.mkv` | 43:15 | *Normal* | Duration 43:15, within 50% of the season's 46:50 |
| `Show (2019) - S03E05.mkv` | 43:20 | *Normal* | Duration 43:20, within 50% of the season's 46:50 |
| `Show (2019) - S03E06.mkv` | 1:26:30 | *Normal* | Duration 1:26:30, above the season's 46:50 |

The finale is not flagged, because *Flag Longer Episodes Too* is off, so its line says only that it runs longer than the average. An episode a little longer than the average, such as 47:10, reads as within 50% of it.
