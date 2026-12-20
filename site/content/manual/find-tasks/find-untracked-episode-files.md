---
title: Find Untracked Episode Files
description: Find Untracked Episode Files compares the videos in a series folder with the files Sonarr lists for it, and lists the ones Sonarr does not track.
order: 26
covers:
  - task:15b5854f
  - src/Tasks/User/Find/FindUntrackedEpisodeFiles.php
help:
  - task:15b5854f
---

## When to use it

Use it after upgrades or a copy by hand, to find the old copies and strays Sonarr no longer knows about.

## What it does

When Sonarr upgrades an episode, or someone copies a file in by hand, a video can sit in the folder with no record in Sonarr. It takes up room, and Tabularr and your media server may show it as a duplicate. The task lists those files, and names the file Sonarr does track for the same episode when there is one. Then you delete the stray or import it in Sonarr.

## How it works

<!-- task:summary 15b5854f -->

1. It groups the files a run selects by title, and skips a title that is not a series.
2. It asks the library's media manager for the title's files.
3. A file outside *Extensions to Compare* is skipped.
4. A video Sonarr does not list is listed as *Untracked*. When Sonarr tracks another file for the same episode, the line says so and the *Tracked File* column names that file. For a file of several episodes, it does so only when Sonarr tracks a file for each of them, because you would lose the others with the file.
5. A video Sonarr lists is listed as *Tracked*.

The comparison ignores letter case, because Sonarr on another machine may spell a name differently. When a folder holds two files whose names differ only in case, the one spelled as Sonarr spells it is tracked and the other is untracked, even when the run selects only one of them.

### Undo

It changes no file, so there is nothing to undo.

## What it needs

<!-- task:needs 15b5854f -->

The library needs Sonarr set on its library settings, and Sonarr has to answer. A folder Sonarr holds no series for fails with "Sonarr has no series for this folder", and an unanswered request with "Sonarr could not be asked about this series".

A copy of a series in a second root folder is skipped, not failed. Sonarr tracks the episodes in the folder where it holds the series, so each file of the copy is skipped with "Sonarr holds this title at another folder", followed by that folder.

## Options

<!-- task:options 15b5854f -->

## What it skips

<!-- task:skips 15b5854f -->

A run selects only video files, through *Required Extensions* `@video`, so the task never sees a folder's subtitles and images.

## What overrides it

<!-- task:overrides 15b5854f -->

## Pitfalls and quirks

### Extensions to Compare and Required Extensions both narrow the run

*Required Extensions* decides which files the run selects, and *Extensions to Compare* which of those the task compares. A file type you add to only one of them either reads "The file is outside Extensions to Compare" under *Skipped*, or never reaches the task.

### Movies are not checked

A movie title is skipped with "This task checks episode files only", even when Radarr covers it.

## Examples

A season where Sonarr upgraded one episode and left the old file behind.

| File | Result | Its line in the task monitor |
|---|---|---|
| `Show (2019) - S01E01 [WEBDL-1080p].mkv` | *Tracked* | Sonarr tracks this file |
| `Show (2019) - S01E02 [HDTV-720p].mkv` | *Untracked* | Sonarr tracks another file for this episode |
| `Show (2019) - S01E02 [WEBDL-1080p].mkv` | *Tracked* | Sonarr tracks this file |
| `Show (2019) - S01E03.proper.mkv` | *Untracked* | Sonarr does not track this file |

The second row carries "Tracked file: Show (2019) - S01E02 [WEBDL-1080p].mkv" below it.
