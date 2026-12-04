---
title: Find Abnormal Episode Bitrate
description: Find Abnormal Episode Bitrate compares each episode's bitrate with its season's average and lists the episodes far below it, such as one low-quality episode in a season of good ones.
order: 11
covers:
  - task:fb40e011
  - src/Tasks/User/Find/FindAbnormalEpisodeBitrate.php
  - src/Tasks/User/Find/AbstractEpisodeMetricFinder.php
  - src/Tasks/User/Find/TitleComparisonReport.php
help:
  - task:fb40e011
---

## When to use it

Use it to find the one episode of a season that came from a weaker release while its file name looks like the others. It measures each season against itself, so you need no target bitrate.

## What it does

A season grabbed over time can mix a good release with a starved one, such as a 1.2 Mb/s episode among 5 Mb/s ones. The name may still say 1080p, and the episode looks worse only when you watch it.

The task reads each episode's overall bitrate, works out the season's average, and lists the episodes far below it, so you know which ones to search for again.

## How it works

<!-- task:summary fb40e011 -->

1. It groups the files a run selects by season, and leaves out the Specials folders through *Excluded Paths*. A season with fewer episodes than *Minimum Season Episodes* is skipped whole, and its episodes are listed as *Skipped*.
2. It reads each episode's overall bitrate from the library's media information, or from MediaInfo when the library has none. An episode with no bitrate is left out of the average.
3. It averages the bitrates of the season.
4. An episode is abnormal when its bitrate differs from the average by more than *Deviation from Season Average* times that average. At the default 0.5, that is an episode under half the average, or with *Flag Higher Bitrates Too* on, over one and a half times it.
5. An abnormal episode is listed as *Abnormal*, such as "Bitrate 1.2 Mb/s, 71.93% under the season's 4.28 Mb/s". The other episodes of that season are listed as *Season peer*, so you can compare, and the episodes of seasons with nothing abnormal as *Normal*.

The results add the columns *Season Avg Bitrate*, *Season Avg Size*, *Season Avg Duration*, and *Bitrate Deviation %*.

### Undo

It changes no file, so there is nothing to undo.

## What it needs

<!-- task:needs fb40e011 -->

The bitrates come from the media information a library scan reads, and {task:3dd385ff} reads it again. A file the library holds no media information for is read with MediaInfo during the run, which is slower.

## Options

<!-- task:options fb40e011 -->

### Deviation from Season Average

The limit is a share of the season's average, as in {task:b7aeb8e3}, and a smaller share lists more episodes. At 1.0 or above no low episode is listed, because a bitrate cannot fall more than the whole average below it.

### Flag Higher Bitrates Too

The option is off by default, so only low episodes are listed, as {task:b7aeb8e3} lists only short ones. Turn it on to list an episode far above the average too, such as one 8 Mb/s episode in a season of 4 Mb/s ones. Most of what that adds is a better release in a season of weaker ones.

## What it skips

<!-- task:skips fb40e011 -->

By default the run leaves out every file under a folder named `Specials`, through the *Excluded Paths* filter `#/Specials/#`, because specials come from other sources by nature. A library that names the folder differently edits the pattern in *Run Task*.

## What overrides it

<!-- task:overrides fb40e011 -->

*Skip Processed Files* starts off, so a second run compares every season again.

## Pitfalls and quirks

### An episode far above the average is not flagged

With *Flag Higher Bitrates Too* off, an episode above the average by more than *Deviation from Season Average* is not flagged, and its line says only that it is above the average, such as "Bitrate 9 Mb/s, above the season's 4.28 Mb/s". An episode nearer the average reads as within the limit, whichever way the option is set. Its result is *Season peer* or *Normal*.

### A season mixing 720p and 1080p lists its 720p episodes

A 720p episode has a lower bitrate by nature, so a season that mixes resolutions lists its 720p episodes. {task:5b39c7e4} finds that case directly.

### One episode can drag the average

The average includes the abnormal episodes too. One very low episode in a short season pulls the average down, which can hide a second low one.

### A run on part of a season is measured on that part

A season counts only the episodes the run selects, so a run on one episode's file is skipped with "The run selects 1 episode of the season, fewer than the minimum of 3". Select the season's folder to compare it.

## Examples

A season of four 1080p episodes, one from a starved release, at the default settings.

| File | Bitrate | Result | Its line in the task monitor |
|---|---|---|---|
| `Show (2019) - S01E01.mkv` | 5.4 Mb/s | *Season peer* | Bitrate 5.4 Mb/s, within 50% of the season's 4.28 Mb/s |
| `Show (2019) - S01E02.mkv` | 1.2 Mb/s | *Abnormal* | Bitrate 1.2 Mb/s, 71.93% under the season's 4.28 Mb/s |
| `Show (2019) - S01E03.mkv` | 5.1 Mb/s | *Season peer* | Bitrate 5.1 Mb/s, within 50% of the season's 4.28 Mb/s |
| `Show (2019) - S01E04.mkv` | 5.4 Mb/s | *Season peer* | Bitrate 5.4 Mb/s, within 50% of the season's 4.28 Mb/s |

A season of two episodes is listed as *Skipped* for both, with "The run selects 2 episodes of the season, fewer than the minimum of 3".
