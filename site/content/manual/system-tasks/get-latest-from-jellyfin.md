---
title: Get Latest from Jellyfin
description: Get Latest from Jellyfin reads Jellyfin again for every library in scope that overlaps a Tabularr library, with no disk walk.
order: 7
covers:
  - task:73a56416
  - src/Tasks/System/LibraryScanSystemTask.php
  - src/Library/ValueObjects/ScanGates.php
help:
  - task:73a56416
---

## When to use it

Use it after you changed something in Jellyfin, such as a corrected match. [How the scan tasks work](/manual/system-tasks/scan-tasks) covers what it shares with the other scans.

## What it does

Labels and matches you change in Jellyfin reach Tabularr only when it reads them again. A plain scan reads only what changed, while this task reads every title.

## How it works

<!-- task:summary 73a56416 -->

1. It picks the Jellyfin libraries that overlap a library path set to that server.
2. It reads every item of every library the run covers, ignoring the date of the last read, and removes the records of items the server no longer lists under those paths.
3. It applies the metadata priority order again to the titles it updated.

### Undo

It changes no media file, so there is nothing to undo. It only updates Tabularr's own record of the library, which the next scan would read the same way.

## What it needs

<!-- task:needs 73a56416 -->

It needs a Jellyfin connection that is turned on, on {page:Settings.Connections}, and a library path on {page:Settings.Libraries} that names it. Its menu items appear only where a library path names the server.

## Options

<!-- task:options 73a56416 -->

### Include All Libraries and Libraries to Cover

A run that names folders scans those folders. With none named, *Include All Libraries* covers every library, and *Libraries to Cover* covers the libraries it lists by ID. *Run Task* asks for folders, so these two matter only to a schedule, a script, and the scan buttons, which set them for you. A run with no folders and neither option set does not start.

### Worker Memory Limit

The scan's process stops when it reaches this much memory, and it can never use more than the machine has free. Raise it only when a scan of a large library ends with a memory error.

## What it skips

<!-- task:skips 73a56416 -->

A library path that does not name Jellyfin is never read, and no Plex or Emby work runs.

## What overrides it

<!-- task:overrides 73a56416 -->

It has no schedule of its own, and you can add one on {page:Settings.Schedules}.

## Pitfalls and quirks

### It cannot start without a connection

While no Jellyfin connection is turned on, *Run Task* shows *Get Latest from Jellyfin* as unavailable and says why. A schedule for it is refused each time it comes due, with a warning on {page:Settings.Events} each time, so the schedule never shows a run that did nothing.

### It overlaps Get Latest from All Jellyfin Libraries

{task:506e6fc9} also reads the whole server. This task can be limited to a folder or a library, while that one always reads every connection that is turned on, [as its family's page explains](/manual/system-tasks/media-server-sync).

### Posters follow at your next look

After a run over chosen titles, Tabularr checks whether their posters and other pictures changed the next time a page shows one. Until then the page shows the picture it already has, so a new picture appears the time after. After a run over a whole library, each picture waits for its weekly check.

## Examples

While no Jellyfin connection is turned on, a start from a schedule, the API, or the command line is refused before any run begins.

```text title="The refusal"
Get Latest from Jellyfin cannot run: no Jellyfin is connected. Add one under Settings → Connections.
```
