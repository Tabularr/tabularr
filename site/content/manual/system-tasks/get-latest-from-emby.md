---
title: Get Latest from Emby
description: Get Latest from Emby reads Emby again for every library in scope that overlaps a Tabularr library, with no disk walk.
order: 8
covers:
  - task:b299c95a
  - src/Tasks/System/LibraryScanSystemTask.php
  - src/Library/ValueObjects/ScanGates.php
help:
  - task:b299c95a
---

## When to use it

Use it after you changed something in Emby, such as a corrected match. [How the scan tasks work](/manual/system-tasks/scan-tasks) covers what it shares with the other scans.

## What it does

Labels and matches you change in Emby reach Tabularr only when it reads them again. A plain scan reads only what changed, while this task reads every title.

## How it works

<!-- task:summary b299c95a -->

1. It picks the Emby libraries that overlap a library path set to that server.
2. It reads every item of every library the run covers, ignoring the date of the last read, and removes the records of items the server no longer lists under those paths.
3. It applies the metadata priority order again to the titles it updated.

### Undo

It changes no media file, so there is nothing to undo. It only updates Tabularr's own record of the library, which the next scan would read the same way.

## What it needs

<!-- task:needs b299c95a -->

It needs a Emby connection that is turned on, on {page:Settings.Connections}, and a library path on {page:Settings.Libraries} that names it. Its menu items appear only where a library path names the server.

## Options

<!-- task:options b299c95a -->

### Include All Libraries and Libraries to Cover

A run that names folders scans those folders. With none named, *Include All Libraries* covers every library, and *Libraries to Cover* covers the libraries it lists by ID. *Run Task* asks for folders, so these two matter only to a schedule, a script, and the scan buttons, which set them for you. A run with no folders and neither option set does not start.

### Worker Memory Limit

The scan's process stops when it reaches this much memory, and it can never use more than the machine has free. Raise it only when a scan of a large library ends with a memory error.

## What it skips

<!-- task:skips b299c95a -->

A library path that does not name Emby is never read, and no Plex or Jellyfin work runs.

## What overrides it

<!-- task:overrides b299c95a -->

It has no schedule of its own, and you can add one on {page:Settings.Schedules}.

## Pitfalls and quirks

### It cannot start without a connection

While no Emby connection is turned on, *Run Task* shows *Get Latest from Emby* as unavailable and says why. A schedule for it is refused each time it comes due, with a warning on {page:Settings.Events} each time, so the schedule never shows a run that did nothing.

### It overlaps Get Latest from All Emby Libraries

{task:17fdcb5c} also reads the whole server. This task can be limited to a folder or a library, while that one always reads every connection that is turned on, [as its family's page explains](/manual/system-tasks/media-server-sync).

### Posters follow at your next look

After a run over chosen titles, Tabularr checks whether their posters and other pictures changed the next time a page shows one. Until then the page shows the picture it already has, so a new picture appears the time after. After a run over a whole library, each picture waits for its weekly check.

## Examples

While no Emby connection is turned on, a start from a schedule, the API, or the command line is refused before any run begins.

```text title="The refusal"
Get Latest from Emby cannot run: no Emby is connected. Add one under Settings → Connections.
```
