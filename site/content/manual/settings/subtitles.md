---
title: Subtitles
description: Subtitles holds the strings every task that cleans subtitles always keeps or always removes, in every run.
order: 10
where:
  - Settings → Subtitles
covers:
  - page:Settings.Subtitles
  - src/Web/Views/pages/settings/subtitles.php
  - src/Web/Views/partials/settings/subtitles
  - src/MediaProcessing/Subtitles/Cleaning/SavedCleaningStrings.php
  - setting:subtitles.strings_to_keep
  - setting:subtitles.strings_to_remove
help:
  - page:Settings.Subtitles
---

Come here to tell every subtitle clean about a line it gets wrong, such as a fan club's name the cleaner takes for an ad, or a release group's line it misses. A string you save here counts in every run of every task that cleans subtitles, such as {task:4b48ea81}, {task:d306d14d}, {task:dca621c0}, and {task:2b024fe0}, and in the *Clean* step of [Edit Subtitles](../media-table/edit-subtitles.md).

## Subtitle Cleaning

| Setting | What it does |
|---|---|
| {setting:subtitles.strings_to_keep} | A cue that holds one of these strings is never removed, even when it matches an ad pattern. Write one string per line. |
| {setting:subtitles.strings_to_remove} | A whole cue that holds one of these strings is removed, unless it also holds a string to keep. Write one string per line. |

A string matches anywhere in a cue, and capital and small letters are the same. A cue's lines are joined by a space first, so a string can run across a line break.

Each task's own *Strings to Keep* and *Strings to Remove*, set in its options, a preset, or a run, count too: a run uses the strings saved here and its own together, and a string in both lists counts once. *Always Keep* and *Always Remove* on a cue in the *Clean* step of *Edit Subtitles* add the cue's text to these lists.

## Pitfalls

- A short string matches more than you mean. "Lights" keeps every cue that says lights, while "Harbor Lights Fan Club" keeps only that line.
- A string to keep beats a string to remove, so a cue that holds both stays.
