---
title: Compress Update Backups
description: Compress Update Backups compresses the backup Tabularr makes before an update changes the database, once the update has finished, so the update page does not wait for it.
order: 46
covers:
  - task:54e25720
  - src/Tasks/System/CompressUpdateBackupsSystemTask.php
  - src/Tasks/System/CompressUpdateBackupsLauncher.php
  - src/Tasks/System/CompressUpdateBackupsDuty.php
  - src/Backup/PreUpdateBackupCompression.php
  - bin/migrate.php
help:
  - task:54e25720
---

## When to use it

Tabularr starts it by itself five minutes after an update that changed the database, and five minutes after each start while a backup from before an update is still not compressed, so you never need to start it. Start it from *Run Task* when you stopped a run before it finished and want the backup compressed before Tabularr starts again.

## What it does

Before an update changes the database, Tabularr saves a copy of it in the backup folder, so you can go back to the version you had. Compressing a large database takes minutes, so the update leaves the copy uncompressed and serves its pages again at once. This task compresses the copy five minutes after the update, so the pages you open first are not slowed by it, and the {page:Tasks} shows when it starts and then how far it is. A copy that stays uncompressed, because you turned on {setting:backups.compress} after the update or stopped the run, is compressed five minutes after Tabularr next starts. A run you start from *Run Task* starts at once.

## How it works

<!-- task:summary 54e25720 -->

1. It looks in the backup folder that {page:Settings.Backups} names for the backups an update made that are not compressed yet.
2. It compresses each one in turn, and the task monitor says which backup it is compressing and how much of it has been read.
3. Once a backup is compressed, the uncompressed copy is deleted, and *Backup History* on {page:Settings.Backups} lists the compressed file in its place.

A backup that still waits beside the database, because the backup folder is on another disk, is left alone until Tabularr has moved it to the backup folder. The run after the next start compresses it.

### Undo

It changes no media file. A compressed backup restores just as the uncompressed one would.

## What it needs

<!-- task:needs 54e25720 -->

It needs room in the backup folder for the compressed backup while the uncompressed one is still there.

## Options

<!-- task:options 54e25720 -->

Its one option is the time limit, which is off, because a stopped run throws away the work it did on the backup it was compressing.

## What it skips

<!-- task:skips 54e25720 -->

It skips a backup that already has a compressed copy, and every backup that Tabularr did not make before an update.

## What overrides it

<!-- task:overrides 54e25720 -->

When {setting:backups.compress} is off, an update does not start it, and a run you start compresses nothing.

## Pitfalls and quirks

### A stopped run leaves the backup uncompressed

When you press *Cancel Task* on the {page:Tasks}, or Tabularr restarts while the task runs, the backup it was compressing stays as it was, beside the part of the compressed copy the run had written. The next run of the task removes that part and compresses the backup, whether the next update starts it or you start it from *Run Task*.

### A backup that could not be compressed stays uncompressed

When the disk is full, the backup stays uncompressed and the run ends with errors. {page:Settings.Events} says why.

## Examples

The {page:Tasks} shows a run's line under the task's name and its count under the run's bar.

| Run | Under the task's name | Under the run's bar |
|---|---|---|
| After an update of a large library | The size on disk went from 1.40 GB to 312.50 MB. | 1 update backup compressed |
| With nothing to compress | Nothing | No changes needed |

With *Compress Backups* off, the line under the task's name reads "Compress Update Backups compressed nothing, because Compress Backups is off on the Settings → Backups page."
