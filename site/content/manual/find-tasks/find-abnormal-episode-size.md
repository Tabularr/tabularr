---
title: Find Abnormal Episode Size
description: Find Abnormal Episode Size compares each episode's file size with its season's average and lists the episodes far smaller than it, such as a sample or a starved encode among full episodes.
order: 13
covers:
  - task:3c52d11c
  - src/Tasks/User/Find/FindAbnormalEpisodeSize.php
  - src/Tasks/User/Find/AbstractEpisodeMetricFinder.php
help:
  - task:3c52d11c
---

## When to use it

Use it to find an episode file much smaller than its neighbors, which is often a weak encode, a sample, or a file that did not finish downloading. It works like {task:fb40e011}, with the file size in place of the bitrate.

## What it does

Episodes of one season are usually close in size. A file a third the size of the others is a different release, a shorter cut, or a broken download, and its name rarely says so.

The task reads each episode's size, works out the season's average, and lists the episodes far below it, so you can look at them or search for them again.

## How it works

<!-- task:summary 3c52d11c -->

1. It groups the files a run selects by season, and leaves out the Specials folders through *Excluded Paths*. A season with fewer episodes than *Minimum Season Episodes* is skipped whole, and its episodes are listed as *Skipped*.
2. It reads each episode's file size from the library's media information, or from MediaInfo when the library has none.
3. It averages the sizes of the season.
4. An episode is abnormal when its size differs from the average by more than *Deviation from Season Average* times that average. At the default 0.5, that is an episode under half the average, or with *Flag Larger Episodes Too* on, over one and a half times it.
5. An abnormal episode is listed as *Abnormal*, with how far it is from the average. The other episodes of that season are listed as *Season peer*, and the episodes of seasons with nothing abnormal as *Normal*.

The results add the columns *Season Avg Bitrate*, *Season Avg Size*, *Season Avg Duration*, and *Size Deviation %*.

### Undo

It changes no file, so there is nothing to undo.

## What it needs

<!-- task:needs 3c52d11c -->

The sizes come from the media information a library scan reads, and {task:3dd385ff} reads it again. A file the library holds none for is read with MediaInfo during the run.

## Options

<!-- task:options 3c52d11c -->

### Deviation from Season Average

The limit is a share of the season's average, as in {task:b7aeb8e3}, and a smaller share lists more episodes. At 1.0 or above no small episode is listed, because a size cannot fall more than the whole average below it.

### Flag Larger Episodes Too

The option is off by default, so only small episodes are listed, as {task:b7aeb8e3} lists only short ones. Turn it on to list an episode far above the average too, such as a double-length finale. Most of what that adds is simply longer or better encoded.

## What it skips

<!-- task:skips 3c52d11c -->

By default the run leaves out every file under a folder named `Specials`, through the *Excluded Paths* filter `#/Specials/#`, because specials vary in length by nature. A library that names the folder differently edits the pattern in *Run Task*.

## What overrides it

<!-- task:overrides 3c52d11c -->

## Pitfalls and quirks

### An episode far above the average is not flagged

With *Flag Larger Episodes Too* off, an episode above the average by more than *Deviation from Season Average* is not flagged, and its line says only that it is above the average, such as "Size 2.40 GB, above the season's 1.16 GB". An episode nearer the average reads as within the limit, whichever way the option is set. Its result is *Season peer* or *Normal*.

### A double-length episode drags the average

A finale twice the usual size raises the average, so a short episode looks smaller against it. With *Flag Larger Episodes Too* on, a season of four or more episodes lists the finale itself as large. {task:b7aeb8e3} trims such episodes out of its average.

### Size follows length and resolution

A shorter episode, such as a recap, is smaller for a good reason. Compare its duration with the *Season Avg Duration* column before you replace it.

### A run on part of a season is measured on that part

A season counts only the episodes the run selects, so a run on one episode's file is skipped with "The run selects 1 episode of the season, fewer than the minimum of 3". Select the season's folder to compare it.

## Examples

A season of four episodes, one from a starved release, at the default settings.

| File | Size | Result | Its line in the task monitor |
|---|---|---|---|
| `Show (2019) - S02E01.mkv` | 1.40 GB | *Season peer* | Size 1.40 GB, within 50% of the season's 1.16 GB |
| `Show (2019) - S02E02.mkv` | 450.00 MB | *Abnormal* | Size 450.00 MB, 62.11% under the season's 1.16 GB |
| `Show (2019) - S02E03.mkv` | 1.50 GB | *Season peer* | Size 1.50 GB, within 50% of the season's 1.16 GB |
| `Show (2019) - S02E04.mkv` | 1.30 GB | *Season peer* | Size 1.30 GB, within 50% of the season's 1.16 GB |
