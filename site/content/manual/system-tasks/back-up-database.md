---
title: Back Up Database
description: Back Up Database writes a copy of the database beside it with VACUUM INTO, compresses it by default, moves it to the backup folder, and applies the retention count.
order: 28
covers:
  - task:8edff3d9
  - src/Tasks/System/BackUpDatabaseSystemTask.php
  - src/Backup/BackupService.php
  - setting:backups.export_library_list
help:
  - task:8edff3d9
---

## When to use it

It runs by itself every three days at 01:00, on the same nights on every installation, because the days are counted from January 1, 2026. When {task:a5f0a296} is still running at 01:00, the backup waits for it to finish and then runs, so the two never work on the database at once. Press *Create Backup* on {page:Settings.Backups} to make one before a risky change. Restoring a backup is a separate step on that page.

## What it does

Your library's titles, history, and settings live in one database, and a failed disk or a bad upgrade can take them with it. This task saves a copy of that database to the backup folder.

## How it works

<!-- task:summary 8edff3d9 -->

1. It checks that the disk that holds the database has room for the copy. When it does not, the task fails before it writes anything, and its message names:
   - the disk
   - how much room the copy needs
   - how much room is free
2. It writes a copy of the running database, without stopping Tabularr, in a hidden `.backup-working` folder beside the database.
3. It checks the copy for damage. A damaged copy is deleted, no older backup is removed, the task fails, and {page:Settings.Status} reports the damage. If the check cannot run because another program has the new file open, the copy is kept and no older backup is removed that time.
4. It compresses the copy, unless {setting:backups.compress} is off.
5. It moves the copy into the backup folder. To a folder on another disk or a network share, Tabularr:
   1. Copies it.
   2. Reads all of the copy back to compare it with the original.
   3. Deletes the original.

   The backup takes its name only once it is whole. When another backup took that name meanwhile, as one from the schedule and one from *Create Backup* started in the same second do, or a backup of that name was stopped before it finished, it takes the next free name, such as `_1` after the name.
6. It removes the oldest backups past {setting:backups.retention_count}. The newest backup made before an update isn't counted and isn't removed, because an older version of Tabularr offers to restore it. A file in the backup folder that a restore would refuse isn't counted and isn't removed. A restore refuses a file that:
   - can't be read
   - has no schema version
   - comes from a version too old or too new
7. It writes a library list with {task:f1a3180f} when {setting:backups.export_library_list} is on.

The copy is made beside the database because the database engine writes a copy only where it can lock the file, and a folder on a network share mounted on Linux with its default options refuses that lock.

The copy includes Tabularr's records of what is in [the trash](/manual/tasks/trash) and of the values each track edit changed, so after restoring a backup you can still put those files and values back.

### Undo

It changes no media file. An older backup it removes under the retention setting is gone for good.

## What it needs

<!-- task:needs 8edff3d9 -->

It needs room for the copy on the disk that holds the database, about the size of the database less its free pages while the copy is being written, and more while it is compressed, and room for the compressed copy in the backup folder that {page:Settings.Backups} names.

## Options

<!-- task:options 8edff3d9 -->

Its one option is the time limit.

## What it skips

<!-- task:skips 8edff3d9 -->

It copies all of the main database. The runtime database, which holds only what Tabularr can afford to lose, is not part of the backup.

## What overrides it

<!-- task:overrides 8edff3d9 -->

{page:Settings.Backups} sets how many backups to keep and whether to compress them, and {page:Settings.SystemSchedules} sets when it runs.

## Pitfalls and quirks

### A stopped backup leaves nothing in the backup folder

A backup stopped partway, by *Cancel* on the *Tasks* page, a restart, an upgrade, a crash, or a power cut, leaves its copy in the `.backup-working` folder beside the database and nothing under a backup's name, so no half backup is ever offered for a restore. Once no other backup is running, Tabularr removes that copy and marks the backup *Stopped* in *Backup History*, at its next start or the next time the list is shown. The backup that Tabularr makes before an update changes the database removes that copy first as well, so a stopped backup never holds the disk space the next one needs. The `.backup-working` folder goes too once nothing is left in it, so you find it only while a backup runs or while a stopped one waits to be cleaned up. A backup that had already finished its copy is marked *Created* instead. A copy to another disk stopped while it was being written waits in the backup folder's hidden `.tmp` folder, which *Clean Up Tabularr Data* empties after a day.

An older beta wrote the copy straight into the backup folder, so a backup stopped there can have left a half file under its name, listed as *Creating*. The first start after the update marks the row *Stopped* if the file is cut short. A file that looks whole stays *Creating*, with no *Restore*, until the background runner, which starts with Tabularr, has checked it, and then it is marked *Created* if it passes or *Stopped* if not. A *Stopped* backup has no *Restore*, and it counts toward none of the backups kept, so it is deleted once that many newer backups exist.

### A failed backup is a failed task

It ends red rather than passing quietly, because a backup schedule that fails without a word is worse than none.

A library list that fails after the backup is different: the backup still passes, its closing line says the list was not written and why, and {page:Settings.Events} shows a warning.

## Examples

A backup of a small database, compressed as it is by default, ends with this line.

```text title="Closing line"
Database backup created (41.67 KB, compressed); retention applied.
```
