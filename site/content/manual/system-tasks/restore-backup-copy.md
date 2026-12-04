---
title: Restore Backup Copy
description: Restore Backup Copy moves a backup copy from the trash back into the library, or returns a rejected output to Staged Files, and moves any file at that path to the trash first.
order: 37
covers:
  - task:7a631241
  - src/Tasks/System/BackupCopyRestoreSystemTask.php
  - src/Tasks/System/BackupCopyRestoreLauncher.php
  - src/Tasks/System/BackupCopyActions.php
  - src/Library/Restore/BackupCopyRestorer.php
  - src/Tasks/Staging/StagedOutputReturner.php
help:
  - task:7a631241
---

## When to use it

It is the task behind *Restore* and *Return to Staged Files* on a backup copy's row on {page:Settings.Trash}. It runs in the background, because moving a file back from a trash on another disk means copying the whole file.

## What it does

A task kept a copy of a subtitle or a file you want back, or you rejected a new file and changed your mind. This task puts the copy back without running the original task again.

## How it works

<!-- task:summary 7a631241 -->

1. It checks the copy's record and the disk, and refuses when the copy can no longer go back. The button on the page checks only the record, so a reason only the disk can show, such as a copy that is no longer in the trash, appears when the task runs.
2. A rejected output goes back to [Staged Files](/manual/tasks/staged-files), where it waits to be accepted or rejected. All files of that output return together, and the file in the library is not touched.
3. Any other copy goes back to the path it had. A subtitle track taken out of a file never had a path of its own, so it becomes a subtitle file beside its video, named the way {task:df956d14} names one, in the format it was saved in.
4. A file already at that path moves to the trash first and is listed there as a replaced file.
5. It removes the copy's record and queues {task:bb3ab062} for the folder, so the library picks up the change.

### Undo

A restore over another file can be undone, because that file is now in [the trash](/manual/tasks/trash) with a *Restore* of its own. An output you returned can be rejected again. The run that kept the copy stays in the file's [File History](/manual/tasks/file-history).

## What it needs

<!-- task:needs 7a631241 -->

Start it with the button on {page:Settings.Trash}, which fills in the copy. *Run Task* does not offer it. *Library Access* has to allow changes at the path.

## Options

<!-- task:options 7a631241 -->

### Copy to Restore

The copy to bring back, which the button fills in.

## What it skips

<!-- task:skips 7a631241 -->

It restores one copy and passes over nothing. A refused restore moves and writes nothing. A [safety policy](/manual/settings/title-tags#safety-policies) refuses a restore that would move a protected file to the trash.

## What overrides it

<!-- task:overrides 7a631241 -->

Long names are not shortened, because a restore puts back the exact old name.

## Pitfalls and quirks

### A fixed audio track has no Restore

An audio track saved before a repair has nowhere to go back to, so its button is grayed out. Its tooltip names the file's original copy, a separate row on the same page, which undoes the repair.

### A purged file has no Restore

After a purge Tabularr no longer tracks that title, so a copy of its file offers no *Restore*. The copy stays in the trash until *Delete* removes it. A rejected output is the exception: it can return, because a staged output finds its original by path.

A copy *Found in the trash*, or one a stopped task left of a file the library did not list, names no library file either, so it offers no *Restore* and says so.

### A rejected output can be refused

*Return to Staged Files* is refused when one of its files is no longer in the trash, when another output of the same task and file is already waiting, or when the original has changed since the output was made. The task says which, because only the task reads the files.

## Examples

A subtitle track that a cleaning run of the English subtitles took out of `Film (2001).mkv` and kept as `Film (2001).eng.ORIGINAL.ass.trashed`.

| Moment | In the film's folder | In the trash |
|---|---|---|
| Before the restore | `Film (2001).mkv`, `Film (2001).en.ass` | The kept track |
| After the restore | `Film (2001).mkv`, `Film (2001).en.ass`, which is the kept track | The earlier `Film (2001).en.ass`, as `BackupCopyRestoreSystemTask/Film (2001)/Film (2001).en.ass.trashed`, listed as a replaced file |

The closing line is "Restored /lib/Movies/Film (2001)/Film (2001).en.ass." The names are shortened here.
