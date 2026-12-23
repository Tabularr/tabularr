---
title: Get Latest from Emby
description: Get Latest from Emby reads Emby again for every library in scope that overlaps a Tabularr library, with no disk walk.
order: 9
covers:
  - task:b299c95a
  - src/Tasks/System/LibraryScanSystemTask.php
  - src/Library/ValueObjects/ScanGates.php
help:
  - task:b299c95a
---

## When to use it

Use it after you changed something in Emby, such as a corrected match. [How the scan tasks work](scan-tasks.md) covers what it shares with the other scans.

## What it does

Tags, cast, and matches you change in Emby reach Tabularr only when it reads them again. A plain scan reads only what changed, while this task reads every title.

## How it works

<!-- task:summary b299c95a -->

1. It picks the Emby libraries that overlap a library path set to that server.
2. It reads every item of every library the run covers, ignoring the date of the last read, and removes the records of items the server no longer lists under those paths.
3. It reads the cast and crew of each movie and series it read, with the photos the server holds.
4. It applies the metadata priority order again to the titles it updated.

### Undo

It changes no media file, so there is nothing to undo. It only updates Tabularr's own record of the library, which the next scan would read the same way.

## What it needs

<!-- task:needs b299c95a -->

It needs a Emby connection that is turned on, on {page:Settings.Connections}, and a library path on {page:Settings.Libraries} that names it. Its menu items appear only where a library path names the server.

## Options
<!-- earlier name: include-all-libraries-and-libraries-to-cover -->
<!-- earlier name: worker-memory-limit -->

<!-- task:options b299c95a -->

*Include All Libraries*, *Libraries to Cover*, and *Worker Memory Limit* work as they do in every scan, which [Options every scan shares](scan-tasks.md#options-every-scan-shares) describes.

## What it skips

<!-- task:skips b299c95a -->

A library path that does not name Emby is never read, and no Plex or Jellyfin work runs.

## What overrides it

<!-- task:overrides b299c95a -->

It has no schedule of its own, and you can add one on {page:Settings.Schedules}.

## Pitfalls and quirks

### It needs its connection, and posters follow later
<!-- earlier name: it-cannot-start-without-a-connection -->
<!-- earlier name: posters-follow-at-your-next-look -->

It cannot start while no Emby connection is turned on. After a run, a new poster shows the second time a page shows it. [What the Get Latest tasks share](scan-tasks.md#what-the-get-latest-tasks-share) explains both.

### It overlaps Get Latest from All Emby Libraries

{task:17fdcb5c} also reads the whole server. This task can be limited to a folder or a library, while that one always reads every connection that is turned on, [as its family's page explains](media-server-sync.md).

## Examples

While no Emby connection is turned on, a start from a schedule, the API, or the command line is refused before any run begins.

```text title="The refusal"
Get Latest from Emby cannot run: no Emby is connected. Add one under Settings → Connections.
```
