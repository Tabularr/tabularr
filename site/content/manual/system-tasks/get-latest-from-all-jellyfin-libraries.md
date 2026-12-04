---
title: Get Latest from All Jellyfin Libraries
description: Get Latest from All Jellyfin Libraries reads every enabled Jellyfin connection whole and reapplies the metadata priority order, with no disk walk.
order: 17
covers:
  - task:506e6fc9
  - src/Tasks/System/MediaServerSyncSystemTask.php
help:
  - task:506e6fc9
---

## When to use it

Give it a schedule to keep Tabularr up to date with Jellyfin on a timetable of its own. [How the Get Latest from All Libraries tasks work](/manual/system-tasks/media-server-sync) covers what it shares with the other two.

## What it does

A plain scan reads Jellyfin only for the titles that changed. This task reads everything, so a change made on the server arrives without waiting for {task:df67aee3}.

## How it works

<!-- task:summary 506e6fc9 -->

1. It reads every library it covers on each Jellyfin connection that is turned on.
2. It records what it read, and removes the records of items the server no longer lists.
3. It applies the metadata priority order again to those titles.

### Undo

It changes no file, so there is nothing to undo.

## What it needs

<!-- task:needs 506e6fc9 -->

*Run Task* does not offer it. Add it as a schedule on {page:Settings.Schedules} and use *Run Now*, or run `bin/run.php --run get-latest-from-all-jellyfin-libraries` on the command line. It needs a Jellyfin connection that is turned on, on {page:Settings.Connections}, and a library path that names it.

## Options

<!-- task:options 506e6fc9 -->

Its one option is the time limit.

## What it skips

<!-- task:skips 506e6fc9 -->

A library path that does not name Jellyfin is not read. New files are not found, because the task does not go through the folders. A Jellyfin connection whose address answers as another server than the one its data came from is paused and not read until you clear or keep that data, as [Connections](../settings/connections.md#a-media-server-that-answers-as-another-server) says, and the closing line names it.

## What overrides it

<!-- task:overrides 506e6fc9 -->

It has no schedule of its own. To read one folder or one library, use {task:73a56416}.

## Pitfalls and quirks

### A new file stays unmatched

A file the library has not indexed cannot be matched, and the closing line counts it. Run a scan first.

## Examples

With no Jellyfin connection, the task ends with this line.

```text title="Closing line"
No enabled Jellyfin connections configured.
```
