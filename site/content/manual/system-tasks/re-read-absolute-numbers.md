---
title: Re-read Absolute Numbers
description: Re-read Absolute Numbers reads the file names again and fills the absolute episode numbers a title is missing.
order: 9
covers:
  - task:0f412423
  - src/Tasks/System/LibraryScanSystemTask.php
  - src/Library/ValueObjects/ScanGates.php
  - setting:scan.read_mediainfo
help:
  - task:0f412423
---

## When to use it

Use it when anime episodes show no absolute number even though their names include one. [How the scan tasks work](/manual/system-tasks/scan-tasks) covers what it shares with the other scans.

## What it does

A plain scan skips files that have not changed, so a name read before Tabularr understood its number stays blank. This task reads those names again.

## How it works

<!-- task:summary 0f412423 -->

1. It goes through the folders the run covers, as a scan does.
2. It reads the absolute number from each series file name, whether the file changed or not.
3. It records a number only where the episode has none, so a number already stored is never replaced.

### Undo

It changes no media file, so there is nothing to undo. It only updates Tabularr's own record of the library, which the next scan would read the same way.

## What it needs

<!-- task:needs 0f412423 -->

*Run Task* asks for folders. The numbers come from the file names, so nothing else is needed. MediaInfo reads any files the run adds along the way, unless {setting:scan.read_mediainfo} is off.

## Options

<!-- task:options 0f412423 -->

### Include All Libraries and Libraries to Cover

A run that names folders scans those folders. With none named, *Include All Libraries* covers every library, and *Libraries to Cover* covers the libraries it lists by ID. *Run Task* asks for folders, so these two matter only to a script and the scan buttons, which set them for you. A schedule cannot run this task, because it repairs the library after a change and has nothing to do until you make one. A run with no folders and neither option set does not start.

### Worker Memory Limit

The scan's process stops when it reaches this much memory, and it can never use more than the machine has free. Raise it only when a scan of a large library ends with a memory error.

## What it skips

<!-- task:skips 0f412423 -->

An episode that already has a number keeps it. A film, or a name with no absolute number, is passed over.

## What overrides it

<!-- task:overrides 0f412423 -->

{task:df67aee3} fills in the same numbers on its own schedule, so this task is for when you want them now.

## Pitfalls and quirks

### It also scans

The run adds new files and marks missing ones as a scan does, though its description mentions only the numbers. Afterwards it reads MediaInfo for each file it added, and for any file it covers that still has none, as a plain scan does. While {setting:scan.read_mediainfo} is off, it reads none and leaves those files to {task:a3596770}, as a plain scan does then too.

## Examples

On a test series whose file names include `001`, `002`, and so on.

| Run | Closing line |
|---|---|
| Two files, both known | Completed: 2 checked of 2. |
| A third file added since the last scan, then read by MediaInfo | Completed: 3 checked, 1 changed of 3. |
