---
title: Deep Scan & Update
description: Deep Scan & Update checks everything Tabularr holds against every source again, except MediaInfo, and corrects only what is out of date.
order: 4
covers:
  - task:46b98506
  - src/Tasks/System/LibraryScanSystemTask.php
  - src/Library/ValueObjects/ScanGates.php
help:
  - task:46b98506
---

## When to use it

Run it when anything still looks out of date after {task:df67aee3}: a title Sonarr or Radarr renamed, a Jellyfin or Emby record the server's own list of changes left out, a title TMDB or TVDB corrected, or an NFO file a tool edited without changing its size or modified time. It takes hours on a large library, so its built-in schedule runs it once a month. [How the scan tasks work](/manual/system-tasks/scan-tasks) covers what it shares with the other scans.

## What it does

{task:df67aee3} reads what is new or changed, and trusts each source's own record of what changed for the rest. This task is the fallback for anything that record misses. It checks everything Tabularr holds about the titles in scope against every source again, except MediaInfo, which {task:3dd385ff} covers, and it corrects only what is out of date or wrong. A run over a library where nothing changed writes nothing to the database.

## How it works

<!-- task:summary 46b98506 -->

1. It does everything {task:df67aee3} does, which already reads every title from Sonarr, Radarr, Lidarr, and Plex.
2. For Jellyfin and Emby it ignores the date of the last read and reads every item of every library the run covers.
3. From TMDB and TVDB it fetches every title the run covers again, not only the ones with no data, and compares each answer with what Tabularr holds. A title whose answer is the same is left as it was, and only a title whose answer differs is written.
4. It reads every NFO file Tabularr has read before and compares its content with what was read last time, so it finds a file edited in place, which {task:df67aee3} misses when the file kept its size and modified time.
5. When each source is done, its row on the task monitor says how many titles it corrected. The closing line says how many files it found on disk and how many of them changed, and then for each source how many titles or files it checked and how many it corrected.

### Undo

It changes no media file, so there is nothing to undo. It only updates Tabularr's own record of the library, which the next scan would read the same way.

## What it needs

<!-- task:needs 46b98506 -->

The same as {task:df67aee3}. Without a Jellyfin or Emby connection, it does exactly what {task:df67aee3} does.

## Options

<!-- task:options 46b98506 -->

### Include All Libraries and Libraries to Cover

A run that names folders scans those folders. With none named, *Include All Libraries* covers every library, and *Libraries to Cover* covers the libraries it lists by ID. *Run Task* asks for folders, so these two matter only to a schedule, a script, and the scan buttons, which set them for you. A run with no folders and neither option set does not start.

### Worker Memory Limit

The scan's process stops when it reaches this much memory, and it can never use more than the machine has free. Raise it only when a scan of a large library ends with a memory error.

## What it skips

<!-- task:skips 46b98506 -->

It leaves out what {task:bb3ab062} leaves out.

## What overrides it

<!-- task:overrides 46b98506 -->

Its built-in schedule runs it on the 1st of every month at 05:00. {page:Settings.SystemSchedules} can move it to another day of the month, or set its *Interval Mode* to *Automatic*, which runs it every 7 to 30 days depending on the library's size. While it runs over all the folders of the scheduled {task:df67aee3}, or is due within a day, that scheduled run is skipped. A run of a single library does not stop {task:df67aee3} from running after it. A scheduled run leaves out a library whose first scan has not started, which [Library Scan](library-scan.md#a-library-waits-for-its-first-scan-to-start) describes.

## Pitfalls and quirks

### It sends one request to TMDB or TVDB for every title

A library of 9,400 titles takes about 11,400 TMDB requests to check again, which TMDB answers well within its limits but which still adds time to the run. {task:dd26fdf5} keeps the provider data current between runs from each provider's list of changes, so a monthly run is usually enough.

### A clean library still takes the full time

Comparing is cheaper than writing, but every source is still read in full, so a run that corrects nothing takes about as long as one that corrects a lot. The closing line is how you see that it found nothing to correct.

### TMDB or TVDB can stop answering partway

A provider that keeps answering that it has too many requests, or that stops answering, ends its part of the run early. Every title it did not reach keeps what Tabularr held, with nothing marked as failed, and the next {task:df67aee3} asks the provider for none of them. The closing line names the provider and why it stopped, as in "60 titles checked against TMDB, none corrected, 12 could not be checked, and the rest were not checked, because TMDB still answered that it had too many requests after every retry, so the next Deep Scan & Update checks them". Only the next {task:46b98506} checks those titles again, so run it once more by hand when you want them checked sooner.

### It does not read MediaInfo again

A file whose MediaInfo looks wrong needs {task:3dd385ff}, because reading every file again takes far longer than this run and is rarely needed.

## Examples

A run on a small test library with no connection.

```text title="Closing line"
Completed: 4 files checked on disk, none changed; no source had anything to check.
```
