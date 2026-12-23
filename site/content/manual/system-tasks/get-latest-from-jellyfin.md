---
title: Get Latest from Jellyfin
description: Get Latest from Jellyfin reads Jellyfin again for every library in scope that overlaps a Tabularr library, with no disk walk.
order: 8
covers:
  - task:73a56416
  - src/Tasks/System/LibraryScanSystemTask.php
  - src/Library/ValueObjects/ScanGates.php
help:
  - task:73a56416
---

## When to use it

Use it after you changed something in Jellyfin, such as a corrected match. [How the scan tasks work](scan-tasks.md) covers what it shares with the other scans.

## What it does

Tags, cast, and matches you change in Jellyfin reach Tabularr only when it reads them again. A plain scan reads only what changed, while this task reads every title.

## How it works

<!-- task:summary 73a56416 -->

1. It picks the Jellyfin libraries that overlap a library path set to that server.
2. It reads every item of every library the run covers, ignoring the date of the last read, and removes the records of items the server no longer lists under those paths.
3. It reads the cast and crew of each movie and series it read, with the photos the server holds.
4. It applies the metadata priority order again to the titles it updated.

### Undo

It changes no media file, so there is nothing to undo. It only updates Tabularr's own record of the library, which the next scan would read the same way.

## What it needs

<!-- task:needs 73a56416 -->

It needs a Jellyfin connection that is turned on, on {page:Settings.Connections}, and a library path on {page:Settings.Libraries} that names it. Its menu items appear only where a library path names the server.

## Options
<!-- earlier name: include-all-libraries-and-libraries-to-cover -->
<!-- earlier name: worker-memory-limit -->

<!-- task:options 73a56416 -->

*Include All Libraries*, *Libraries to Cover*, and *Worker Memory Limit* work as they do in every scan, which [Options every scan shares](scan-tasks.md#options-every-scan-shares) describes.

## What it skips

<!-- task:skips 73a56416 -->

A library path that does not name Jellyfin is never read, and no Plex or Emby work runs.

## What overrides it

<!-- task:overrides 73a56416 -->

It has no schedule of its own, and you can add one on {page:Settings.Schedules}.

## Pitfalls and quirks

### It needs its connection, and posters follow later
<!-- earlier name: it-cannot-start-without-a-connection -->
<!-- earlier name: posters-follow-at-your-next-look -->

It cannot start while no Jellyfin connection is turned on. After a run, a new poster shows the second time a page shows it. [What the Get Latest tasks share](scan-tasks.md#what-the-get-latest-tasks-share) explains both.

### It overlaps Get Latest from All Jellyfin Libraries

{task:506e6fc9} also reads the whole server. This task can be limited to a folder or a library, while that one always reads every connection that is turned on, [as its family's page explains](media-server-sync.md).

## Examples

While no Jellyfin connection is turned on, a start from a schedule, the API, or the command line is refused before any run begins.

```text title="The refusal"
Get Latest from Jellyfin cannot run: no Jellyfin is connected. Add one under Settings → Connections.
```
