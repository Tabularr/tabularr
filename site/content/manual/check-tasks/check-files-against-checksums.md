---
title: Check Files Against Checksums
description: Check Files Against Checksums reads each file again and lists the files whose bytes changed while their size and modified time did not, which is damage no program reported.
order: 12
covers:
  - task:874df7b5
  - src/Tasks/User/Check/CheckFilesAgainstChecksums.php
  - src/Tasks/User/Check/AbstractChecksumTask.php
  - src/Library/Checksums/FileChecksumReader.php
  - src/Library/Checksums/FileChecksumRepository.php
help:
  - task:874df7b5
---

## When to use it

Run it now and then, such as once a month by a schedule, on files whose checksums [Record File Checksums](/manual/check-tasks/record-file-checksums) recorded, and after a disk reported errors or a copy between disks. It finds damage and changes no file.

## What it does

A failing disk, a bad cable, or memory that corrupts what it copies can change a file's bytes without any program writing to it. Such damage keeps the file's size and modified time, so the library cannot see it.

The task reads each file again and compares its checksum with the recorded one. It lists each file as one of three results.

| Result | What it means |
|---|---|
| *Damaged* | The bytes changed, while the size and the modified time are what they were, which a program's write almost never leaves, so replace the file from a backup or download it again |
| *Changed* | The size or the modified time changed, as a program's write changes them, such as an upgrade by Sonarr. The file is not read |
| *Intact* | The bytes are the ones recorded |

## How it works

<!-- task:summary 874df7b5 -->

1. A file with no recorded checksum is left with "No checksum is recorded for the file". With *Check Again After* above 0, a file a check found intact within that many days is left too.
2. A file whose size or modified time is not what was recorded, because a task of Tabularr rewrote it and nothing else changed it since, is left with "Rewritten by", the task, and the date, such as "Rewritten by *Remux* on 2026-12-20 09:00, after its checksum was recorded". The run counts it apart from the three results, with the files it skipped.
3. Any other file whose size or modified time is not what was recorded is listed as *Changed*, with "Changed since its checksum was recorded on" and the date, and below it the size and the modified time it had then and has now.
4. Every other file is read from its first byte to its last, no faster than *Read Speed Limit* allows, and its checksum is compared with the recorded one.
5. A file whose checksum matches is *Intact*, with "The bytes match the checksum recorded on" and the date. A file whose checksum differs is *Damaged*, with "The bytes changed while the size and modified time stayed the same", and below it both checksums.

The results list shows each file's size and modified time beside the size and the date recorded with its checksum.

### Recording a changed file again

The results of a run offer *Record File Checksums* for the rows you select. Select the *Changed* files you expect to have changed, and it records their new checksums. A file a task of Tabularr rewrote needs no choice, because the next run of *Record File Checksums* records it. A *Damaged* file keeps its old checksum, because *Record File Checksums* leaves a file whose size and modified time did not change, so the damage stays found until the file is replaced. Its *Record Unchanged Files Again* option records such a file too, for a file you checked plays correctly.

### Undo

It changes no file, so a run leaves nothing to undo. It holds nothing in [Staged Files](/manual/tasks/staged-files), because it writes no new copy of a file, moves nothing to [the trash](/manual/tasks/trash), and adds no version to a file's [File History](/manual/tasks/file-history).

## What it needs

<!-- task:needs 874df7b5 -->

## Options

<!-- task:options 874df7b5 -->

### Check Again After

A large library takes longer to read than one night. With *Time Limit Per Run* set and *Check Again After* at 30, each night's run reads the files not checked in the last 30 days, and a month of runs covers the library. At 0 every run starts again from the first file.

### Read Speed Limit

At 0 each file is read as fast as the disk gives it. Set a limit, such as 50 MB/s, when a player streams from the same disk while the task runs.

## What it skips

<!-- task:skips 874df7b5 -->

## What overrides it

<!-- task:overrides 874df7b5 -->

*Skip Processed Files* starts off, so each run checks every file again, which is the point of the check.

*Dry Run* reads no file. A file with a recorded checksum reads "Would check the file against its checksum", and a *Changed* file is listed as a real run lists it, because telling it apart needs no read.

## Pitfalls and quirks

### A run takes as long as copying the files

Every byte of every intact file is read, so a run over 10 TB on a disk that reads 150 MB/s takes about 19 hours. Use *Check Again After* with *Time Limit Per Run* to spread it over several nights.

### Damage in a file a program then rewrote

A file that was damaged and then rewritten by a program, such as a media manager's upgrade, gets a new modified time and reads *Changed*. The check can only find damage that happened since the last write.

### A program that keeps the modified time

Some programs change a file and then set its modified time back, such as a music tag editor with its option to keep file times on, which can write new tags into room an audio file keeps for them, so its size stays the same too. Such a file reads *Damaged* although a program changed it. Once you have checked that it plays, select it in the results and run *Record File Checksums* with *Record Unchanged Files Again* on, which records its bytes as they are now.

## Examples

A library checked a month after its checksums were recorded.

| File | Result | Its line in the task monitor |
|---|---|---|
| An episode on a disk with a bad sector | *Damaged* | The bytes changed while the size and modified time stayed the same |
| A movie Radarr upgraded | *Changed* | Changed since its checksum was recorded on 2026-11-17 22:10 |
| An episode *Remux* rewrote | Left, and counted apart | Rewritten by *Remux* on 2026-12-02 03:00, after its checksum was recorded |
| Every other file | *Intact* | The bytes match the checksum recorded on 2026-11-17 22:10 |
