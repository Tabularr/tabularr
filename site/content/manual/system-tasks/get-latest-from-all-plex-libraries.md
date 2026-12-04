---
title: Get Latest from All Plex Libraries
description: Get Latest from All Plex Libraries reads every enabled Plex connection whole and reapplies the metadata priority order, with no disk walk.
order: 16
covers:
  - task:e2c0a608
  - src/Tasks/System/MediaServerSyncSystemTask.php
help:
  - task:e2c0a608
---

## When to use it

Give it a schedule to keep Tabularr up to date with Plex on a timetable of its own. [How the Get Latest from All Libraries tasks work](/manual/system-tasks/media-server-sync) covers what it shares with the other two.

## What it does

A plain scan reads Plex only for the titles that changed. This task reads everything, so a change made on the server arrives without waiting for {task:df67aee3}.

## How it works

<!-- task:summary e2c0a608 -->

1. It reads every library it covers on each Plex connection that is turned on.
2. It records what it read, and removes the records of items the server no longer lists.
3. It applies the metadata priority order again to those titles.

### Undo

It changes no file, so there is nothing to undo.

## What it needs

<!-- task:needs e2c0a608 -->

*Run Task* does not offer it. Add it as a schedule on {page:Settings.Schedules} and use *Run Now*, or run `bin/run.php --run get-latest-from-all-plex-libraries` on the command line. It needs a Plex connection that is turned on, on {page:Settings.Connections}, and a library path that names it.

## Options

<!-- task:options e2c0a608 -->

### Check Files on Disk

Plex checks the file of each item on disk, which fills the *File Exists* and *File Accessible* columns of Plex's *File* group. For an episode or a track it needs *Fetch Episode Details* as well. A run takes longer with it on.

### Fetch Episode Details

Tabularr asks for the full details of every matched episode or track, which fills the *Has Intro Marker* and *Has Credits Marker* columns and, with *Check Files on Disk*, checks the file of each. It sends one request for every 50 episodes, so a run takes much longer.

## What it skips

<!-- task:skips e2c0a608 -->

A library path that does not name Plex is not read. New files are not found, because the task does not go through the folders. A Plex connection whose address answers as another server than the one its data came from is paused and not read until you clear or keep that data, as [Connections](../settings/connections.md#a-media-server-that-answers-as-another-server) says, and the closing line names it.

## What overrides it

<!-- task:overrides e2c0a608 -->

It has no schedule of its own. To read one folder or one library, use {task:035ebe58}.

## Pitfalls and quirks

### A new file stays unmatched

A file the library has not indexed yet cannot be matched, and the closing line counts it. Run a scan first.

### Markers stay blank

Intro and credits markers need *Fetch Episode Details*, which is off by default. Plex finds intros and credits only on a server with Plex Pass, so without it every marker reads *No*. A group of 50 episodes that Plex takes more than 30 seconds to answer, as it can the first time it reads files from a network share, stays blank until the next run.

## Examples

With no Plex connection, the task ends with this line.

```text title="Closing line"
No enabled Plex connections configured.
```
