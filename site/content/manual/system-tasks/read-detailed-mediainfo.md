---
title: Read Detailed MediaInfo
description: Read Detailed MediaInfo reads in detail the files a fast library scan read only the start of, several at once, in the background.
order: 26
covers:
  - task:344efb6d
  - src/Tasks/System/ReadDetailedMediaInfoSystemTask.php
  - src/Scheduling/DetailedMediaInfoScheduleSkips.php
  - src/Tasks/Jobs/ActiveLibraryScans.php
  - src/Tasks/Batch/DetailedMediaInfoCheck.php
help:
  - task:344efb6d
---

## When to use it

You rarely start it yourself. While {setting:scan.detailed_mediainfo} on {page:Settings.Scanning} is *Automatic*, which is the default, a library scan that finds up to 100 new files reads their *Detailed MediaInfo* itself. After a scan that finds more, this task's schedule runs it whenever files wait and no library scan runs.

Start it yourself on chosen files when a task tells you that it needs the *Detailed MediaInfo* of a file, or when {setting:scan.detailed_mediainfo} is *Fast Scan Only* and you want the full details of some files.

## What it does

A library scan that finds more than 100 new files reads them with a fast MediaInfo read, which takes only the start of each file. That shows your files several times sooner, and it stores every track, language, codec, resolution, and duration. For some video files it leaves a few audio and video details empty or reads them differently, such as DTS for a DTS-HD Master Audio track. *What a Fast Read Can Get Wrong*, under {setting:scan.detailed_mediainfo}, lists them all.

This task reads those files again in detail and stores what it reads. An open *Media Table* shows each file's new values as it is read.

## How it works

<!-- task:summary 344efb6d -->

1. It lists every file whose stored MediaInfo comes from a fast read, in every library, or in the files and folders you chose.
2. It reads them the file with the newest modified date first, so the files you added last are done first, and it reads as many files at once as a library scan's MediaInfo reads do, which {setting:mediainfo_workers} sets. Its line on the {page:Tasks} says how many reads run at once.
3. While it reads, it checks every second whether a library scan runs or waits to run. If one does, the task ends the reads it has started and says how far it got, so the scan has the drives to itself. Its schedule starts it again after the scan, and it goes on with the files that are left.
4. When a network share stops answering, the task waits for it for at most 2 minutes in the whole run. A share whose reads keep finishing is busy rather than silent, so a slow answer from it does not count toward the 2 minutes. After that it leaves every other file on that share as it is, goes on with the files on your other drives, and names the share in its closing line. The next run reads the files it left.
5. A file whose detailed read fails keeps everything the fast read found. The task counts it as failed, and the background read leaves it alone until the file changes or you run the task on it. A read that runs out of time while other reads run beside it can be slowed by them, as on a slow network link, so the task first reads that file once more on its own, and counts it as failed only when that read runs out of time too.

It runs beside every other task. It does not count toward {setting:tasks.max_parallel_workers}, so it never makes a task you start wait. On a server with little memory, such as 1 GB, it waits while another task runs, and when another task starts it stops after the file it reads and goes on by itself later, so the two do not use up the memory together. A task that waited an hour gets a few minutes beside the others.

### Undo

It changes no file, so there is nothing to undo.

## What it needs

<!-- task:needs 344efb6d -->

MediaInfo must be installed. To run it on chosen files, select them in the *Media Table*, open *Run Task*, and choose *Read Detailed MediaInfo*. A run you start on chosen files reads them whatever {setting:scan.detailed_mediainfo} says, does not stop for a library scan, and tries again a file whose detailed read failed before.

## Options

<!-- task:options 344efb6d -->

## What it skips

<!-- task:skips 344efb6d -->

A file that was already read in detail is left as it is, and so is a file that left the library since the run listed it. A file that was renamed, moved, or deleted on disk stays in the library until the next library scan finds the change, so the task leaves it as it is too, rather than count it as failed. On a network share, where no folder watcher reports such a change, that is the next scan you or a schedule starts.

## What overrides it

<!-- task:overrides 344efb6d -->

Its schedule asks every 15 minutes and starts nothing while {setting:scan.detailed_mediainfo} is *Fast Scan Only*, while no file waits, and while a library scan runs or waits. It also starts nothing while every file that waits is on a network share that stopped answering in an earlier run and has not answered since, such as a NAS that is switched off, so the share does not cost a run of 2 minutes and a warning every 15 minutes. Once the share answers again, the next run reads its files. While the server has too little memory to run it beside another task, its row on {page:Settings.SystemSchedules} says that it waits, and it starts within a minute of the other task's end. A skipped run reads nothing and leaves no run behind.

A task you started that leaves files out because their *Detailed MediaInfo* was not read yet offers *Read Detailed MediaInfo and Run Again* on the {page:Tasks}, in the run's menu and in its task monitor. It runs the task again on those files and reads each one in detail right before the task works on it.

## Pitfalls and quirks

### A task says it cannot act on a file yet

A task that acts on a file by one of the details a fast read can get wrong checks the file first. {task:edf12298} with an audio codec token is the usual case: a fast read gives DTS for a DTS-HD Master Audio track, so the new name would be wrong. A run's file filters check the same way: a file that a filter on such a detail would leave out or let in only because of a fast read, such as a filter for DTS-HD Master Audio or one that keeps every track but DTS-HD Master Audio, is treated as below rather than as excluded or processed by the filter.

- A run a trigger started, such as one your media manager starts after an import, reads the file in detail itself and then acts. When the file is replaced while it is read, the run leaves it out, because the new file's *Detailed MediaInfo* is not read yet.
- A run you started, and a dry run, leave the file out and say why. Run this task on the file, or try again once the background read has reached it.
- A schedule leaves the file out and takes it on a later run, once this task has read it. While {setting:scan.detailed_mediainfo} is *Fast Scan Only*, nothing reads it by itself, so the file's row says to run this task on it or to choose *Automatic*.

A file whose tracks read the same either way never waits. An AAC or Opus track is one of those.

### A first scan of a large library leaves many files waiting

The background read never runs while a library scan runs, so it never slows a scan. With {setting:mediainfo_workers} on *Automatic*, it starts with 2 reads at once and adds a read only while that reads the files clearly faster, so a single spinning drive, which reads fastest with one or two reads at a time, is not slowed by more. There a detailed read takes about a third of a second per file, so a library of 100,000 files takes about nine hours of reading, spread over the time no scan runs. Storage that serves several reads at once, such as a RAID array or a NAS, finishes sooner.

## Examples

```text title="Closing line"
3,125 files read.
```

```text title="Closing line of a run during which a network share stopped answering"
The others were left as they were. /media/share stopped answering for 2 minutes, so what is under it waits for the next run. 33 of 378 files read.
```

```text title="Closing line of a run a library scan interrupted"
Paused for a library scan. The next run goes on after the scan. 412 files read.
```

```text title="Closing line of a run another task interrupted on a server with little memory"
Paused to leave memory for another task. The next run goes on by itself once there is room. 412 files read.
```
