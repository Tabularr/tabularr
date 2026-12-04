---
title: Read Missing MediaInfo
description: Read Missing MediaInfo reads MediaInfo for the live files that have none, with no disk walk.
order: 20
covers:
  - task:a3596770
  - src/Tasks/System/MediaInfoSyncSystemTask.php
  - src/MediaInfo/Services/MediaInfoSyncRunner.php
  - bin/mediainfo-sync.php
  - src/MediaInfo/Services/MediaInfoReadFollowUp.php
  - src/Library/Scanner/ScanOwedTitleReads.php
help:
  - task:a3596770
---

## When to use it

Use it to catch up on files a canceled scan left unread, and on the files the scans leave unread while {setting:scan.read_mediainfo} on {page:Settings.Scanning} is off. A plain scan does the same on its next run with that setting on, so you rarely need a schedule for this.

## What it does

A scan stopped before its MediaInfo step, or one that ran with {setting:scan.read_mediainfo} off, leaves files with blank track columns. This task reads only those files, and finishes each one as a scan would.

## How it works

<!-- task:summary a3596770 -->

1. It starts `bin/mediainfo-sync.php` as a separate process.
2. That process checks every file on disk under the folders the run names, or in every library, and finds those with no media information or whose size or date changed.
3. It reads each of them with MediaInfo. Every 10 seconds it writes how many files it has checked to the run's log, and the run's progress moves with that line. An open *Media Table* shows each file's new values as it is read.
4. It finishes the files it read as a scan does after it reads MediaInfo: a song moves to the album its tags name, the people its tags credit are linked to it, and the subtitle tracks of a video a scan noted are listed on the *New Subtitles* page while *List Embedded Subtitles* is on. It also notes the albums of the songs it read, and the next {task:bb3ab062} over them asks Lidarr and the media servers about those albums, as a scan that reads MediaInfo itself does.
5. Its summary, the last line it writes, becomes the run's closing line, and every line it logs is kept in the run's log.

### Undo

It changes no file, so there is nothing to undo.

## What it needs

<!-- task:needs a3596770 -->

*Run Task* does not offer it. While {setting:scan.read_mediainfo} is off, the notice on {page:Settings.Libraries} has a *Read Missing MediaInfo* button that starts it. Otherwise add it as a schedule on {page:Settings.Schedules} and use *Run Now*, or run `bin/run.php --run read-missing-mediainfo` on the command line. It refuses to start, from Tabularr, the API, or the command line, when MediaInfo is not installed.

## Options

<!-- task:options a3596770 -->

Its one option is the time limit, which starts at no limit.

## What it skips

<!-- task:skips a3596770 -->

A file that already has media information counts as skipped, and so does one marked unreadable. To read those again, use {task:3dd385ff}. {task:df67aee3} also reads once more a file that was marked because its MediaInfo reads timed out.

A file that is gone by the time its turn comes, while its folder is still there, counts as skipped too. Sonarr and Radarr replace files like that during a long run, and the closing line counts them separately. The next scan indexes whatever replaced them.

## What overrides it

<!-- task:overrides a3596770 -->

It has no schedule.

## Pitfalls and quirks

### A large library takes a while even with nothing to read

Checking a file means asking the disk for its size and date, so on a large library a run over every library takes a while even when every file is up to date. The progress and the log's "Checked" lines show that it is moving.

### Cancel Task ends it at once

*Cancel Task* ends the run and every process it started straight away. Each file read before then keeps what was read. The closing line gives the percentage done and the last "Checked" line, and the run's log keeps every line written until then.

## Examples

When every file was already read, the task ends with this line.

```text title="Closing line"
MediaInfo sync complete: processed 4 files, refreshed 0, skipped 4 and failed 0.
```

```text title="Closing line of a run that met a replaced file"
MediaInfo sync complete: processed 4 files, refreshed 3, skipped 1 and failed 0. 1 file was replaced or removed before it was read.
```

```text title="A line in the log of a long run"
Checked 24,000 of 134,000 files.
```
