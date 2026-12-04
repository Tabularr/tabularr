---
title: Find Mixed Audio Language
description: Find Mixed Audio Language lists the seasons whose episodes differ in their audio languages or in the order of those languages, and marks the episodes that differ from the rest.
order: 2
covers:
  - task:e6079b05
  - src/Tasks/User/Find/FindMixedAudioLanguage.php
  - src/Tasks/User/Find/AbstractSeasonValueFinder.php
  - src/Tasks/User/Find/SeasonValueComparison.php
  - src/Tasks/User/Find/TitleComparisonReport.php
help:
  - task:e6079b05
---

## When to use it

Use it when every episode of a season should offer the same audio, and one may be missing a dub or have its tracks in another order. It is one of the [Find Mixed tasks](/manual/find-tasks/find-mixed-tasks), which compare a season's episodes the same way.

## What it does

A season with English and Japanese tracks on most episodes can hold one episode with English only, from another release. The player then starts that episode in another language, or gives you no choice of one, and you find out only when you get there.

The task reads each episode's audio languages from its media information and compares the episodes of each season. What to do with the ones that differ is up to you, such as searching for them again.

## How it works

<!-- task:summary e6079b05 -->

1. It groups the files a run selects by title and by season folder, and leaves out the Specials folders through *Excluded Paths*.
2. It reads each file's audio tracks from the library's media information, or with MediaInfo when the library has none. The file's languages in track order make up its layout. `eng` and `en` count as one language.
3. When every file of a season has the same layout, each is listed as *Not a match*, with the line "The season's episodes share one audio layout".
4. In a mixed season, it finds the most common layout. Each file with another layout is marked *Different*, and the rest are marked *Majority*.
5. When two layouts tie for the most common, every file of the season is marked *Different*.

Under each file's line, *Audio* shows the file's layout as one chip for each audio track, in track order, and *Season layouts* shows each layout of the season as a row of its own, so English, English, and English reads as three tracks.

The run's link to the results opens the *Media Table* on the files of the mixed seasons, with the columns *Language Layout*, *Audio Tracks* and, for each season, *Distinct Layouts*.

### Undo

It changes no file, so there is nothing to undo. Its result list stays on the run's row of the {page:Tasks} until you delete the run or {setting:tasks.prune.age_days} clears it.

## What it needs

<!-- task:needs e6079b05 -->

The audio tracks come from the media information a library scan reads, and {task:3dd385ff} reads it again. A file the library holds no media information for is read with MediaInfo during the run, which is slower. A file MediaInfo cannot read fails with "Could not read the MediaInfo", and the season is compared without it.

## Options

<!-- task:options e6079b05 -->

### Compare Default Track Only

When the option is off, the layout is every language in track order, so an extra commentary or dub on one episode is enough to mark it.

When the option is on, only the language of the default audio track counts, and extra tracks no longer matter. In a file with no track marked default, the first track counts.

## What it skips

<!-- task:skips e6079b05 -->

By default the run leaves out every file under a folder named `Specials`, through the *Excluded Paths* filter `#/Specials/#`. A library that names the folder differently edits the pattern in *Run Task*.

## What overrides it

<!-- task:overrides e6079b05 -->

*Skip Processed Files* starts off, so every run compares every season again.

## Pitfalls and quirks

### The order of the tracks counts

A file with English then Japanese and a file with Japanese then English hold the same languages, but the task sees two layouts. That is on purpose, because the order can change which track a player picks. To compare only what plays by default, turn on *Compare Default Track Only*.

### A track with no language tag is a value

A track with no tag reads as Undetermined, so a season where one release left its track untagged reads as mixed, even when the audio is the same language. Tag the track with {task:c89a360c} and run this again.

### A commentary track counts

The task compares languages and ignores track titles, so a second English track for commentary makes the layout English and English. Turn on *Compare Default Track Only* to leave it out.

### A file with no audio has the layout No audio

A file with no audio track has the layout No audio, which shows as one *No audio* chip. In a mixed season its line reads "Unlike the most common audio layout in the season".

## Examples

A season of four episodes, three with English and Japanese and one with English only. *Distinct Layouts* reads "English, Japanese; English" for the season, a semicolon between two layouts.

| File | Language Layout | Result | Its line in the task monitor |
|---|---|---|---|
| `Show (2019) - S01E01.mkv` | English, Japanese | *Majority* | The most common audio layout in the season |
| `Show (2019) - S01E02.mkv` | English | *Different* | Unlike the most common audio layout in the season |
| `Show (2019) - S01E03.mkv` | English, Japanese | *Majority* | The most common audio layout in the season |
| `Show (2019) - S01E04.mkv` | English, Japanese | *Majority* | The most common audio layout in the season |

A season of two episodes with the same languages in another order ties, so both are marked.

| File | Result | Its line in the task monitor |
|---|---|---|
| `Show (2019) - S02E01.mkv` | *Different* | One of 2 audio layouts in the season, which has no most common one |
| `Show (2019) - S02E02.mkv` | *Different* | One of 2 audio layouts in the season, which has no most common one |

The same season with *Compare Default Track Only* on, where English is the default on both, is uniform.

| File | Result | Its line in the task monitor |
|---|---|---|
| `Show (2019) - S02E01.mkv` | *Not a match* | The season's episodes share the English layout |
| `Show (2019) - S02E02.mkv` | *Not a match* | The season's episodes share the English layout |
