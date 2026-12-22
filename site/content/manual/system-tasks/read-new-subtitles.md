---
title: Read New Subtitles
description: Read New Subtitles reads each subtitle the New Subtitles page lists, in the background, so the page shows its alerts as soon as you open it and its Alerts filter finds it.
order: 62
covers:
  - task:ea79ef4f
  - src/Tasks/System/ReadNewSubtitlesSystemTask.php
  - src/Tasks/SubtitleChecks/ReadNewSubtitlesDuty.php
  - src/MediaProcessing/Subtitles/Checks/NewSubtitleAlertRepository.php
  - src/MediaProcessing/Subtitles/Checks/NewSubtitleAlertKind.php
help:
  - task:ea79ef4f
---

## When to use it

You never start it yourself. Tabularr starts it whenever a subtitle is listed on the [New Subtitles](../media-table/new-subtitles.md) page, whatever listed it: a library scan, the folder watcher, an upload, Bazarr, or *List Existing Subtitles*. It reads each new subtitle once, so the page already shows the subtitle's alerts when you open it, and the page's *Alerts* filter finds it by them.

## What it does

Each subtitle it reads gets the alerts the page shows for it, such as *Ads found*, *Long lines*, or Reads as French, worked out the same way the page works them out. An open *New Subtitles* page draws each row again as soon as the task has read it, with no reload.

Before the task reaches a subtitle, the page reads it itself when it shows its row, as it always has, so a subtitle you look at right away is never left without its alerts.

## How it works

<!-- task:summary ea79ef4f -->

1. It reads the subtitles that wait for a check first, the newest first, and then the checked and the ignored ones, ten at a time.
2. After each ten, every open *New Subtitles* page draws those rows again with their alerts.
3. A subtitle whose alerts need the subtitle tracks inside its video, for the track's own lines or to compare its timing with one of them, starts the reading of that video, as the page does. Reading a video's tracks means reading the whole video once. At its end, the task waits for those readings and works out each subtitle's alerts as its reading ends, for as long as a reading ends at least every 5 minutes. A subtitle whose reading takes longer is under *Not Read* in the *Alerts* filter until the next run reads it, and so is a subtitle Tabularr could not read, such as one on a drive that did not answer.
4. Before each ten, it checks whether a library scan runs or waits to run. If one does, it stops and says how far it got, so the scan has the drives to itself, and it starts again after the scan with the subtitles that are left.

It runs beside every other task. It does not count toward {setting:tasks.max_parallel_workers}, so it never makes a task you start wait. On a server with little memory, such as 1 GB, it waits while another task runs, and when another task starts it stops after the ten subtitles it reads and goes on by itself later, so the two do not use up the memory together. A task that waited an hour gets a few minutes beside the others.

<!-- fold What happens to the subtitles it already read if it stops? -->
Each subtitle's alerts are kept as soon as they are read, so a canceled run, or one a library scan stopped, keeps every subtitle it read, and the next run reads only the rest.
<!-- /fold -->

### Undo

It changes no file and no check, so there is nothing to undo.

## What it needs

<!-- task:needs ea79ef4f -->

{setting:new_subtitles.enabled} must be on, and *Run Task* does not offer it.

## Options

<!-- task:options ea79ef4f -->

## What it skips

<!-- task:skips ea79ef4f -->

A subtitle it read already is not read again until it is listed again, such as when its file changes or a checked subtitle waits again. An update of Tabularr that changes how the alerts are worked out makes it read every listed subtitle again, so the new alerts reach the rows it read before. After the update that brought it, it also reads the languages inside each VobSub file the page listed before, once. When it cannot open such a file, as on a drive that is away, the run says so, the page goes on showing the language in the file name, and the next run tries the file again. A subtitle whose file is gone, and one of a language the page does not list, are left as they are.

## What overrides it

<!-- task:overrides ea79ef4f -->

Tabularr starts it only while no run of it is going, no library scan runs or waits, and the server has memory for it beside the tasks that run. When a run leaves subtitles it could not read and nothing new was listed since, such as those on a drive that did not answer, the next run waits a minute, then two, and so on up to an hour, so the same subtitles do not start one run after another. A newly listed subtitle starts a run at once, except in the first five minutes after Tabularr started, when the run waits until those minutes have passed and {page:Tasks} shows when it starts. A dry run reads nothing.

## Pitfalls and quirks

### A first List Existing Subtitles takes a while

*List Existing Subtitles* can list every subtitle of a library at once, and the task reads them all, ten at a time, newest first. Until it has read a subtitle, the *Alerts* filter counts it under *Not Read*, and the page reads the rows you look at itself, so the page works as before while the task catches up.

## Examples

```text title="Closing line"
1,240 new subtitles read.
```

```text title="Closing line of a run a library scan interrupted"
Paused for a library scan. The next run goes on after the scan. 320 new subtitles read.
```
