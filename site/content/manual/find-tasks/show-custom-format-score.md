---
title: Show Custom Format Score
description: Show Custom Format Score asks Sonarr or Radarr for each file's custom format score and shows it with the formats that add or take points, without judging it.
order: 28
covers:
  - task:4517b819
  - src/Tasks/User/Find/ShowCustomFormatScore.php
help:
  - task:4517b819
---

## When to use it

Use it to see how Sonarr or Radarr scores a set of files, such as to check a new custom format before you rely on it. {task:c15d4521} reads the same scores and compares them with a target.

## What it does

A file's custom format score is the sum of the points of the formats it matches, and Sonarr shows it one file at a time. This task shows it for every file a run selects in one list, with the formats behind each score.

## How it works

<!-- task:summary 4517b819 -->

1. It groups the files a run selects by title, and asks the library's media manager for the scores of the title's files.
2. Each file's line reads "Score" and its total, and the formats that add or take points are listed under *Scoring formats*, such as "x265: 100".
3. A file that matches no custom format reads "No custom format matches", with its score.

The run log also names the formats worth zero points.

The run's *View Results* button opens the *Media Table* on every file the media manager scored, with the columns *Total Score* and *Scoring Formats*. *Scoring Formats* holds the formats that add or take points in one cell, each with its points and separated by a vertical bar, such as "Anime Web Tier 04: 1,350 | AAC: 100 | CR: 6", which no column of the *Media Table* shows on its own. A file that matches no custom format has an empty cell.

### Undo

It changes no file and no setting in Sonarr or Radarr, so there is nothing to undo. Its result list stays on the run's row of the {page:Tasks} until you delete the run or {setting:tasks.prune.age_days} clears it.

## What it needs

<!-- task:needs 4517b819 -->

The library needs a media manager, Sonarr for a series library or Radarr for a movie library, set on its library settings.

## Options

<!-- task:options 4517b819 -->

The task has no options of its own.

## What it skips

<!-- task:skips 4517b819 -->

A run selects only video files and disc images, through *Required Extensions* `@video` and `@disc`, so the task never sees a folder's subtitles and images.

## What overrides it

<!-- task:overrides 4517b819 -->

## Pitfalls and quirks

### A file the media manager does not track reads as having no score

A video Sonarr or Radarr does not track, such as an old copy left beside its upgrade, reads "Sonarr has no score for this file". {task:15b5854f} lists such files. So does every file of a title Sonarr or Radarr does not hold at all.

### A failed answer fails the title

When Sonarr or Radarr cannot be asked for the title's scores, every file of the title fails with "The custom format scores of this title could not be read", and the line under it names the connection and why. When a connection did not answer, the task asks it nothing more in the run and names it once at the start of its message. When the run ends, {page:Settings.Events} gets one warning for each connection that left titles unread, which says how many and why, such as "The custom format scores of 12 titles could not be read, because Lab Radarr has been unavailable since 2026-12-10 20:03:36."

A copy of a title in a second root folder is skipped instead, with "Sonarr holds this title at another folder" followed by that folder.

## Examples

A title whose files Sonarr scores.

| File | Its line in the task monitor | Scoring formats |
|---|---|---|
| `Show (2019) - S01E01 [WEBDL-1080p].mkv` | Score 2,150 | WEB Tier 01: 2,000, x265: 100, DD+: 50 |
| `Show (2019) - S01E02 [HDTV-720p].mkv` | No custom format matches, score 0 | |
| `Show (2019) - S01E03.proper.mkv`, which Sonarr does not track | Sonarr has no score for this file | |

A title in a library with no media manager reads "No media manager is set for this library" for each file, under *Skipped*.
