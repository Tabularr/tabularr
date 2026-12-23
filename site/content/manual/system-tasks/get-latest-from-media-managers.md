---
title: Get Latest from Media Managers
description: Get Latest from Media Managers reads Sonarr, Radarr, and Lidarr again for every title in scope, with no disk walk.
order: 6
covers:
  - task:0a44d5f0
  - src/Tasks/System/LibraryScanSystemTask.php
  - src/Connections/Servarr/Updates
help:
  - task:0a44d5f0
---

## When to use it

Use it after you fixed something in Sonarr, Radarr, or Lidarr, such as a corrected movie in Radarr. It is quicker than {task:df67aee3} because it does not go through the folders. [How the scan tasks work](scan-tasks.md) covers what it shares with the other scans.

## What it does

A change in a media manager reaches Tabularr only when Tabularr asks again. This task asks about every title the run covers and updates whatever changed.

## How it works

<!-- task:summary 0a44d5f0 -->

1. It compares every title the run covers with what the media manager holds now.
2. It records what changed, and counts each connection's tags again. A file of a series that Sonarr no longer lists, while the file stays on disk, is no longer counted as a file Sonarr manages once the run has read that series whole, so its own file name tells which episode it holds again. A file that Sonarr renamed or moved still counts as a file Sonarr manages, even before the next library scan finds it under its new file name. A series the run could not read completely keeps every file as it was. Each file Sonarr manages goes on the episode Sonarr has it on, whatever its file name says, so the *Media Table*, the renames, and the NFO files give that episode too. This includes a file whose name holds no episode number, such as a daily episode named by its air date. The file's history, its subtitles, and the episode you chose for it go along, and nothing on disk changes.
3. It applies the metadata priority order again to those titles, and queues {task:15411cb5} for each connection whose tag sync runs along with it.

### Undo

It changes no media file, so there is nothing to undo. It only updates Tabularr's own record of the library, which the next scan would read the same way.

## What it needs

<!-- task:needs 0a44d5f0 -->

It needs at least one Sonarr, Radarr, or Lidarr connection that is turned on, on {page:Settings.Connections}. A file has to be in the library already, so scan first for new files.

## Options
<!-- earlier name: include-all-libraries-and-libraries-to-cover -->
<!-- earlier name: worker-memory-limit -->

<!-- task:options 0a44d5f0 -->

*Include All Libraries*, *Libraries to Cover*, and *Worker Memory Limit* work as they do in every scan, which [Options every scan shares](scan-tasks.md#options-every-scan-shares) describes.

## What it skips

<!-- task:skips 0a44d5f0 -->

A title in a folder no media manager covers is not asked about. A title that its media manager does not have is asked about and changes nothing else in the run, which finishes normally. [What the closing line counts](scan-tasks.md#what-the-closing-line-counts) says how the run counts such titles.

## What overrides it

<!-- task:overrides 0a44d5f0 -->

It has no schedule of its own, and you can add one on {page:Settings.Schedules}.

## Pitfalls and quirks

### It needs its connection, and posters follow later
<!-- earlier name: it-cannot-start-without-a-connection -->
<!-- earlier name: posters-follow-at-your-next-look -->

It cannot start while no Sonarr, Radarr, or Lidarr connection is turned on. After a run, a new poster shows the second time a page shows it. [What the Get Latest tasks share](scan-tasks.md#what-the-get-latest-tasks-share) explains both.

### It does not ask them to rescan

It reads what they hold now. For a file renamed behind its media manager's back, run {task:eb7dd9e5} first.

The only thing it sends them is a new folder a move still owes them. When a title was moved while Sonarr or Radarr did not answer, its new folder is sent before the read, as {task:61183c70} explains, so the read finds it there.

## Examples

While no Sonarr, Radarr, or Lidarr connection is turned on, a start from a schedule, the API, or the command line is refused before any run begins.

```text title="The refusal"
Get Latest from Media Managers cannot run: no Radarr, Sonarr, or Lidarr is connected. Add one under Settings → Connections.
```
