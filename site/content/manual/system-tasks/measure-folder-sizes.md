---
title: Measure Folder Sizes
description: Measure Folder Sizes records the size and file count of Tabularr's data folders, for Settings → Status and the trash size warning.
order: 50
covers:
  - task:82ba9f5d
  - src/Tasks/System/MeasureFolderSizesSystemTask.php
  - src/Tasks/Housekeeping/DirectorySizeMeter.php
help:
  - task:82ba9f5d
---

## When to use it

Press *Measure Now* after changing the warning threshold, when you want the numbers now rather than after the next {task:aa11a5b7}.

## What it does

The sizes on {page:Settings.Status} and the trash size warning are only as fresh as the last measurement, because going through a trash as large as a library is too slow to do while a page loads. This task measures Tabularr's folders again.

## How it works

<!-- task:summary 82ba9f5d -->

1. It goes through the databases, logs, backups, runtime, temp, transcode, cache, and trash folders.
2. It writes their sizes and file counts to a report file. It deletes nothing.

### Undo

It changes no file, so there is nothing to undo.

## What it needs

<!-- task:needs 82ba9f5d -->

Start it with *Measure Now* on {page:Settings.Status} or {page:Settings.Trash}. *Run Task* does not offer it.

## Options

<!-- task:options 82ba9f5d -->

Its one option is the time limit.

## What it skips

<!-- task:skips 82ba9f5d -->

A folder that does not exist yet is left out.

## What overrides it

<!-- task:overrides 82ba9f5d -->

It has no schedule of its own, because {task:aa11a5b7} measures every day.

## Pitfalls and quirks

### The count changes with what exists

On a new install the results can count fewer than the eight folders listed above, because a cache that has never been written does not exist yet.

## Examples

On a new install, the {page:Tasks} shows "7 data folders measured" under the run's bar and nothing under the task's name, and the *Events* page reads this line.

```text title="Events page"
'Measure Folder Sizes' finished: 7 data folders measured.
```
