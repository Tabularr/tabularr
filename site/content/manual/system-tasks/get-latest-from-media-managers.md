---
title: Get Latest from Media Managers
description: Get Latest from Media Managers reads Sonarr, Radarr, and Lidarr again for every title in scope, with no disk walk.
order: 5
covers:
  - task:0a44d5f0
  - src/Tasks/System/LibraryScanSystemTask.php
  - src/Connections/Servarr/Updates
help:
  - task:0a44d5f0
---

## When to use it

Use it after you fixed something in Sonarr, Radarr, or Lidarr, such as a corrected movie in Radarr. It is quicker than {task:df67aee3} because it does not go through the folders. [How the scan tasks work](/manual/system-tasks/scan-tasks) covers what it shares with the other scans.

## What it does

A change in a media manager reaches Tabularr only when Tabularr asks again. This task asks about every title the run covers and updates whatever changed.

## How it works

<!-- task:summary 0a44d5f0 -->

1. It compares every title the run covers with what the media manager holds now.
2. It records what changed, and counts each connection's tags again.
3. It applies the metadata priority order again to those titles, and queues {task:15411cb5} for each connection whose tag sync runs along with it.

### Undo

It changes no media file, so there is nothing to undo. It only updates Tabularr's own record of the library, which the next scan would read the same way.

## What it needs

<!-- task:needs 0a44d5f0 -->

It needs at least one Sonarr, Radarr, or Lidarr connection that is turned on, on {page:Settings.Connections}. A file has to be in the library already, so scan first for new files.

## Options

<!-- task:options 0a44d5f0 -->

### Include All Libraries and Libraries to Cover

A run that names folders scans those folders. With none named, *Include All Libraries* covers every library, and *Libraries to Cover* covers the libraries it lists by ID. *Run Task* asks for folders, so these two matter only to a schedule, a script, and the scan buttons, which set them for you. A run with no folders and neither option set does not start.

### Worker Memory Limit

The scan's process stops when it reaches this much memory, and it can never use more than the machine has free. Raise it only when a scan of a large library ends with a memory error.

## What it skips

<!-- task:skips 0a44d5f0 -->

A title in a folder no media manager covers is not asked about.

## What overrides it

<!-- task:overrides 0a44d5f0 -->

It has no schedule of its own, and you can add one on {page:Settings.Schedules}.

## Pitfalls and quirks

### It cannot start without a connection

While no Sonarr, Radarr, or Lidarr connection is turned on, *Run Task* shows *Get Latest from Media Managers* as unavailable and says why. A schedule for it is refused each time it comes due, with a warning on {page:Settings.Events} each time, so the schedule never shows a run that did nothing.

### It does not ask them to rescan

It reads what they hold now. For a file renamed behind its media manager's back, run {task:eb7dd9e5} first.

The only thing it sends them is a new folder a move still owes them. When a title was moved while Sonarr or Radarr did not answer, its new folder is sent before the read, as [Move Files](/manual/manage-tasks/move-files) explains, so the read finds it there.

### Posters follow at your next look

After a run over chosen titles, Tabularr checks whether their posters and other pictures changed the next time a page shows one. Until then the page shows the picture it already has, so a new picture appears the time after. After a run over a whole library, each picture waits for its weekly check.

## Examples

While no Sonarr, Radarr, or Lidarr connection is turned on, a start from a schedule, the API, or the command line is refused before any run begins.

```text title="The refusal"
Get Latest from Media Managers cannot run: no Radarr, Sonarr, or Lidarr is connected. Add one under Settings → Connections.
```
