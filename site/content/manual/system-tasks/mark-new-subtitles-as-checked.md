---
title: Mark New Subtitles as Checked
description: Mark New Subtitles as Checked marks every subtitle that waits on the New Subtitles page and matches its filters as checked, for a selection too large to mark at once.
order: 30
covers:
  - task:d6082dac
  - src/Tasks/System/MarkNewSubtitlesCheckedSystemTask.php
  - src/Web/Services/NewSubtitlesMarkTask.php
help:
  - task:d6082dac
---

## When to use it

It is the task behind *Mark as Checked* on the [New Subtitles](../media-table/new-subtitles.md) page when *Select All Shown* takes more than 2,000 subtitles. Up to 2,000, the page marks them itself and answers at once. Above that, marking them inside the page's own request would keep the page waiting for many seconds, so the page starts this task instead and answers straight away.

## What it does

Every subtitle that waits on the *New Subtitles* page and matches the page's filters is marked as checked, as *Mark as Checked* marks one, and *New Subtitles* then lists it on *Checked*. A subtitle that someone ignored is not marked, because *Select All Shown* takes only the subtitles that wait.

## How it works

<!-- task:summary d6082dac -->

1. It reads the subtitles that wait and match the filters when it starts, so a subtitle that arrived after you pressed *Mark as Checked* and matches them is marked too.
2. It marks them a thousand at a time, and each thousand is saved before the next one starts.
3. While it runs, the line above the list on the *New Subtitles* page says how many it has marked so far, and so does the *Task Monitor*.
4. When it ends, the page draws its list again and says how many subtitles were marked, and the top bar's count of waiting subtitles follows.

<!-- fold What happens to the subtitles it already marked if it stops? -->
Each thousand is saved as it is marked, so a canceled or failed run keeps every subtitle it marked, and the rest still wait. Press *Mark as Checked* again to mark the rest.
<!-- /fold -->

### Undo

There is no undo, because a checked subtitle waits again only when its file or its video changes from outside Tabularr, as with a mark made on the page.

## What it needs

<!-- task:needs d6082dac -->

Start it with *Mark as Checked* on the *New Subtitles* page, after checking *Select All Shown*, which fills in the filters. *Run Task* does not offer it.

## Options

<!-- task:options d6082dac -->

A run that stops at its time limit ends as *Canceled*, says what it did, and leaves the rest to the next run, which goes on from there.

### Page Filters

The filters of the *New Subtitles* page whose waiting subtitles are marked, which *Mark as Checked* fills in.

## What it skips

<!-- task:skips d6082dac -->

It skips a subtitle whose file is gone or whose video is gone, which keeps waiting, as on the page.

## What overrides it

<!-- task:overrides d6082dac -->

Nothing overrides it. A dry run marks nothing.

## Pitfalls and quirks

### A second press waits for the first run

Pressing *Mark as Checked* again while a run goes queues a second run, which starts when the first one ends and marks only what still waits then, usually nothing.

### Subtitle files take longer than tracks

Tabularr reads each subtitle file again as it marks it, so the check belongs to the subtitle as it is on disk. Tracks inside videos are marked without a read, so a run of tracks takes seconds, while a run of thousands of subtitle files on a network share takes as long as reading them.

## Examples

| Moment | New Subtitles | Task Monitor |
|---|---|---|
| You check *Select All Shown* on 335,000 subtitles and press *Mark as Checked* | "Mark as Checked runs as a task for 335,000 subtitles, because that is more than it marks at once." | The run starts |
| It runs | "Mark as Checked runs as a task. Marked 120,000 of 335,000 subtitles as checked." | The same, with its percent |
| It ends | The list is drawn again with "335,000 subtitles marked." | The run closes with the same sentence |
