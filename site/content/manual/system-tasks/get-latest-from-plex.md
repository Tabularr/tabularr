---
title: Get Latest from Plex
description: Get Latest from Plex reads Plex again for every library in scope that overlaps a Tabularr library, with no disk walk.
order: 7
covers:
  - task:035ebe58
  - src/Tasks/System/LibraryScanSystemTask.php
  - src/Library/ValueObjects/ScanGates.php
help:
  - task:035ebe58
---

## When to use it

Use it after you changed something in Plex, such as a corrected match. [How the scan tasks work](scan-tasks.md) covers what it shares with the other scans.

## What it does

Labels and matches you change in Plex reach Tabularr only when it reads them again. A plain scan reads only what changed, while this task reads every title.

## How it works

<!-- task:summary 035ebe58 -->

1. It picks the Plex libraries that overlap a library path set to that server.
2. It reads every Plex library the run covers, and removes the records of items the server no longer lists under those paths.
3. It applies the metadata priority order again to the titles it updated.

### Undo

It changes no media file, so there is nothing to undo. It only updates Tabularr's own record of the library, which the next scan would read the same way.

## What it needs

<!-- task:needs 035ebe58 -->

It needs a Plex connection that is turned on, on {page:Settings.Connections}, and a library path on {page:Settings.Libraries} that names it. Its menu items appear only where a library path names the server.

## Options
<!-- earlier name: include-all-libraries-and-libraries-to-cover -->
<!-- earlier name: worker-memory-limit -->

<!-- task:options 035ebe58 -->

*Include All Libraries*, *Libraries to Cover*, and *Worker Memory Limit* work as they do in every scan, which [Options every scan shares](scan-tasks.md#options-every-scan-shares) describes.

## What it skips

<!-- task:skips 035ebe58 -->

A library path that does not name Plex is never read, and no Jellyfin or Emby work runs.

## What overrides it

<!-- task:overrides 035ebe58 -->

It has no schedule of its own, and you can add one on {page:Settings.Schedules}.

## Pitfalls and quirks

### It needs its connection, and posters follow later
<!-- earlier name: it-cannot-start-without-a-connection -->
<!-- earlier name: posters-follow-at-your-next-look -->

It cannot start while no Plex connection is turned on. After a run, a new poster shows the second time a page shows it. [What the Get Latest tasks share](scan-tasks.md#what-the-get-latest-tasks-share) explains both.

### It overlaps Get Latest from All Plex Libraries

{task:e2c0a608} also reads the whole server. This task can be limited to a folder or a library, while that one always reads every connection that is turned on, [as its family's page explains](media-server-sync.md).

## Examples

While no Plex connection is turned on, a start from a schedule, the API, or the command line is refused before any run begins.

```text title="The refusal"
Get Latest from Plex cannot run: no Plex is connected. Add one under Settings → Connections.
```
