---
title: Update Library Statistics
description: Update Library Statistics computes the counts shown in a library header in the background, so a page never waits for them.
order: 51
covers:
  - task:02abd637
  - src/Tasks/System/UpdateLibraryStatisticsSystemTask.php
  - src/Tasks/System/UpdateLibraryStatisticsTaskLauncher.php
help:
  - task:02abd637
---

## When to use it

Tabularr starts it when a library header has no recent numbers, and after a first scan. When you turn a connection on or off or delete it on {page:Settings.Connections}, or change what *MediaInfo and Matching* covers on {page:Settings.Scanning}, the stored numbers are marked out of date, because they count a source only while its connection is in use, and the statistics panel starts this task the next time it shows them. You rarely need to start it yourself.

## What it does

Counting titles, files, and tracks takes a while on a large library, too long for a page to wait. This task does the counting in the background and stores the numbers.

## How it works

<!-- task:summary 02abd637 -->

1. It counts one library, or each library in turn, with a row per library in the task monitor.
2. It stores the numbers and tells open pages to refresh. A library whose numbers could not be read or stored shows *done with errors* on its row and keeps the numbers it had, and the run ends with errors and names that library.

### Undo

It changes no file, so there is nothing to undo.

## What it needs

<!-- task:needs 02abd637 -->

*Run Task* does not offer it. Add it as a schedule on {page:Settings.Schedules} and use *Run Now* on its row there.

## Options

<!-- task:options 02abd637 -->

### Library to Measure

The library to count, chosen by name. Empty counts every library.

## What it skips

<!-- task:skips 02abd637 -->

A start from a page is held back while a run is going, and for 30 seconds after one finishes.

## What overrides it

<!-- task:overrides 02abd637 -->

It has no schedule.

## Pitfalls and quirks

This task has no pitfalls of its own.

## Examples

Each row is a run and the line it ends with.

| Run | Closing line |
|---|---|
| Every library | Updated the statistics of all libraries, with 4 files. 3 titles counted. |
| The library Movies | Updated the statistics of the library Movies, with 2 files. 1 title counted. |
