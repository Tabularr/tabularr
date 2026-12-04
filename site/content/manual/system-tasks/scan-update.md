---
title: Scan & Update
description: Scan & Update does what a scan does, then asks every media manager and media server about every title in scope again.
order: 3
covers:
  - task:df67aee3
  - src/Tasks/System/LibraryScanSystemTask.php
  - src/Library/ValueObjects/ScanGates.php
help:
  - task:df67aee3
---

## When to use it

Use it when a column from Sonarr, Radarr, or Plex looks out of date. It takes longer the larger the library is, so it runs on a schedule of its own. [How the scan tasks work](/manual/system-tasks/scan-tasks) covers what it shares with the other scans.

## What it does

A change made in a connected app, such as a corrected movie in Radarr, reaches the library only when that app is asked again. This task asks about every title.

A plain scan fills in new titles by itself. This task picks up what changed in the connected apps since then.

## How it works

<!-- task:summary df67aee3 -->

1. It goes through the folders and fills in missing MediaInfo, as {task:bb3ab062} does, unless {setting:scan.read_mediainfo} is off. It also reads once more each file whose MediaInfo reads timed out in an earlier scan, which a plain scan skips until the file changes. A file that times out again stays marked as unreadable and costs the run one time limit of up to a minute, and a file MediaInfo could not describe at all, such as a text file with a video's name, is not read again. A file that an older version of Tabularr marked unreadable is read once more as well, because its mark does not say whether its reads timed out, and the read then marks it for one reason or the other.
2. It fills in any missing absolute episode numbers from the file names.
3. It compares every title it covers with each media manager and updates what changed.
4. It reads each media server it covers. Jellyfin and Emby are asked what changed since the last read, and Plex is read in full. Before that, it reads what each server says it changed since {task:8f33f57a} or the last scan read it, as {task:bb3ab062} does, and reads those titles too. On Jellyfin it also asks again about the intro and credits markers of each episode that had neither, because Jellyfin makes them when its Media Segment Scan reaches the episode, which can be after Tabularr first asked.
5. It fetches from TMDB and TVDB each title it covers that has no data from them, whose last fetch failed, or that got a new ID. [Get Recent Changes from Metadata Providers](/manual/system-tasks/get-recent-changes-from-metadata-providers) keeps the rest up to date.
6. It applies the metadata priority order again, and queues {task:15411cb5} for each connection whose tag sync runs along with it.

### Undo

It changes no media file, so there is nothing to undo. It only updates Tabularr's own record of the library, which the next scan would read the same way.

## What it needs

<!-- task:needs df67aee3 -->

The same as {task:bb3ab062}. A connection that is turned off is passed over, and with none turned on the task does no more than a plain walk of the folders.

## Options

<!-- task:options df67aee3 -->

### Include All Libraries and Libraries to Cover

A run that names folders scans those folders, and asks every media server, media manager, and metadata provider only about the titles in them, as [Library Scan](library-scan.md#a-scan-of-some-folders-reads-only-those-folders) describes. When the folders hold every folder of a library, it reads that library from the media servers and the media managers as a scan of every library does, as [Library Scan](library-scan.md#a-scan-of-a-whole-library-reads-it-as-a-scan-of-every-library-does) describes. With none named, *Include All Libraries* covers every library, and *Libraries to Cover* covers the libraries it lists by ID. *Run Task* asks for folders, so these two matter only to a schedule, a script, and the scan buttons, which set them for you. A run with no folders and neither option set does not start.

### Worker Memory Limit

The scan's process stops when it reaches this much memory, and it can never use more than the machine has free. Raise it only when a scan of a large library ends with a memory error.

## What it skips

<!-- task:skips df67aee3 -->

It leaves out what {task:bb3ab062} leaves out. A media server is read only for the library paths that name it.

## What overrides it

<!-- task:overrides df67aee3 -->

Its built-in schedule runs it every Monday at 03:00. {page:Settings.SystemSchedules} can move it to other weekdays or a number of days, or set its *Interval Mode* to *Automatic*, which runs it every 1 to 7 days depending on the library's size and its recent runs. A scheduled run is skipped while {task:46b98506} runs over all of its folders, or when that schedule is due within a day. A {task:46b98506} of a single library does not stop it from running afterwards. A scheduled run leaves out a library whose first scan has not started, which [Library Scan](library-scan.md#a-library-waits-for-its-first-scan-to-start) describes.

## Pitfalls and quirks

### Something still looks out of date

This task trusts what Jellyfin and Emby report as changed, fetches from TMDB and TVDB only the titles that have no data yet, and reads an NFO file again only when its size or modified time changed. When anything still looks out of date after it, run {task:46b98506}, which checks everything Tabularr holds against every source again, except MediaInfo, and corrects only what is out of date.

### It does not ask a media manager to rescan

It reads what the media manager already knows. A file the media manager has not found yet stays unmatched until it rescans, which {task:eb7dd9e5} asks for.

## Examples

On a small test library of four files with no connection, so the run only walks the folders.

```text title="Closing line"
Completed: 4 checked of 4.
```
