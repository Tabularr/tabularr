---
title: Record File Checksums
description: Record File Checksums reads every byte of each file and records its checksum with its size and modified time, so a later check can find a file whose bytes changed when nothing should have changed them.
order: 11
covers:
  - task:1ef99d2f
  - src/Tasks/User/Check/RecordFileChecksums.php
  - src/Tasks/User/Check/AbstractChecksumTask.php
  - src/Library/Checksums/FileChecksumReader.php
  - src/Library/Checksums/FileChecksumRepository.php
help:
  - task:1ef99d2f
---

## When to use it

Run it once over a library whose files you know are good, and again after files are added, so [Check Files Against Checksums](/manual/check-tasks/check-files-against-checksums) has something to compare them with. It changes no file.

## What it does

A disk that is failing, a bad cable, or memory that corrupts what it copies can change a file's bytes without any program writing to it. The file keeps its size and its modified time, so nothing in the library shows the damage until a player reaches it.

The task reads every byte of each file and records a checksum of them, a short number that changes when any byte changes, together with the file's size and modified time. *Check Files Against Checksums* reads the file again later and compares.

<!-- fold What is a checksum? -->
A checksum is a number worked out from every byte of a file. The same bytes always give the same number, and a change to any one byte gives a different one. Tabularr uses XXH128, which is made for finding damage quickly. It is not made for security, so it proves nothing against a person who changes a file on purpose.
<!-- /fold -->

## How it works

<!-- task:summary 1ef99d2f -->

1. A file whose checksum is already recorded with the size and modified time it still has is left as it is, with "Its checksum was recorded on" and the date, unless *Record Unchanged Files Again* is on. Reading it again would record any damage it took since as its right bytes.
2. Every other file is read from its first byte to its last, one piece of 1 MiB at a time, no faster than *Read Speed Limit* allows.
3. Its checksum is recorded with its size and modified time, and the file reads "Recorded the checksum". A file whose size or modified time changed since its last checksum reads "Recorded the checksum again", with the date of the one it replaced.

A file renamed or moved, by Tabularr or another program, keeps its checksum, because the library knows it as the same file.

### When a task changes a file

A task of Tabularr that rewrites a file, such as *Remux* or *Edit Tracks*, gives it a new size and modified time. *Check Files Against Checksums* then leaves the file with "Rewritten by", the task, and the date, rather than listing it as *Changed* or *Damaged*, and the next run of this task records its new checksum.

### Undo

It changes no file, so a run leaves nothing to undo. It holds nothing in [Staged Files](/manual/tasks/staged-files), because it writes no new copy of a file, moves nothing to [the trash](/manual/tasks/trash), and adds a "Checksum recorded" line, with the checksum, to each file's [File History](/manual/tasks/file-history).

## What it needs

<!-- task:needs 1ef99d2f -->

## Options

<!-- task:options 1ef99d2f -->

### Read Speed Limit

At 0 each file is read as fast as the disk gives it. A machine that streams to a player from the same disk while the task runs can set a limit, such as 50 MB/s, so the player keeps its share. A file then takes longer, and a 50 GB file at 50 MB/s takes about 17 minutes.

### Record Unchanged Files Again

It is off, because a file whose size and modified time stayed the same may hold damage, which a new read would record as its right bytes. Turn it on for files *Check Files Against Checksums* lists as *Damaged* that you have checked play correctly, such as audio files a tag editor changed while it kept their modified time, and run it on those files alone.

## What it skips

<!-- task:skips 1ef99d2f -->

## What overrides it

<!-- task:overrides 1ef99d2f -->

*Skip Processed Files* starts off, because the task decides by each file's recorded size and modified time whether it needs a read.

*Dry Run* reads no file and lists each file that needs its checksum with "Would record the checksum".

## Pitfalls and quirks

### A first run takes as long as copying the library

Every byte is read once, so a run over 10 TB on a disk that reads 150 MB/s takes about 19 hours. Start it on a library at a time, or by a schedule at night with *Time Limit Per Run*. A run that stops partway loses nothing, because the next run reads only the files that have no checksum yet. A file whose read the time limit stopped says *Stopped at the time limit per run*, and the next run reads it from the start.

### A file being written is left for later

A file whose size or modified time changes while it is read, such as a download still arriving, reads "The file changed while it was read" and gets no checksum. The next run reads it.

### Files a scan has not read yet

A file no library scan has read is left with "No library scan has read the file yet", because the checksum is kept with the library's record of the file. Run a library scan first, or let the folder watcher find the file.

## Examples

A new movie and an episode Sonarr replaced since the last run.

| File | Its line in the task monitor |
|---|---|
| The new movie | Recorded the checksum |
| The replaced episode | Recorded the checksum again |
| An episode recorded last week | Its checksum was recorded on 2026-12-10 21:04 |
