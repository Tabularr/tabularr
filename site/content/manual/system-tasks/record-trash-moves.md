---
title: Record Trash Moves
description: Record Trash Moves records each file a stopped task left in the trash, so the trash lists it and Restore can put it back, and puts back the files of a title Delete Title did not finish and a file an edit or a restore set aside.
order: 42
covers:
  - task:54415b89
  - src/Tasks/System/RecordTrashMovesSystemTask.php
  - src/Tasks/System/OwedTrashRecordDuty.php
  - src/Tasks/System/OwedTrashRecordOwners.php
  - src/Library/Files/OwedTrashRecordSettler.php
help:
  - task:54415b89
---

## When to use it

You do not start it. It shows on the {page:Tasks} within a minute after a task that moved files to the trash was canceled, reached its time limit, or ended because its computer lost power.

## What it does

A task notes each move into the trash before the file moves, and records the file in the trash once it is there. A task that is stopped between the two cannot record it. This task finds those files and records them, so [the trash](../tasks/trash.md) lists each one and *Restore* can put it back. That includes the NFO files that {task:cb0081ea} and {task:b03d51b3} take to the trash with a file, which their run records itself when it is not stopped, so restoring that file brings them back. The only files it deletes are copies of subtitle tracks that a stopped task made for a change it never finished.

## How it works

<!-- task:summary 54415b89 -->

1. It looks at each move a task noted and never recorded, once that task is over.
2. A file that never reached the trash is left where it is, and the note goes. When the task was stopped while it copied the file to a trash on another disk, the unfinished copy it left in the trash is removed.
3. A file of a title that {task:b03d51b3} had not yet removed from Sonarr, Radarr, or Lidarr goes back where it was, so nothing of the title is deleted. A file that cannot go back, because another file took its place, stays in the trash and is listed there.
4. A file that a task's edit or a restore moved aside, to put a new version in its place, goes back when the new version never arrived, so the library is as it was and the next run does the work again. Once the new version is in place, the old one is listed as *Replaced file*.
5. A file that left its place in the library is recorded as moved to the trash, as the task would have done.
6. A file that a row in [Staged Files](../tasks/staged-files.md) names, because a join or a split stopped while it put its output in place, is left alone, because *Accept* of that row finishes the move and *Reject* puts the file back.
7. A copy of a subtitle track that a task took out of a video is deleted when the task was stopped before it changed that video, because the video still holds the track. When the task had changed the video, or its new version waits in [Staged Files](../tasks/staged-files.md), the copy is listed.
8. Any other copy is listed as a backup copy, with the place it came from.

<!-- fold Why does a stopped task leave files to record? -->
A task that is stopped ends at once, in the middle of whatever it does. The note written before each move is what lets Tabularr find a file the task never got to record. The note is on the disk before the file moves, so a power cut finds it too. A drive or share that does not answer when this task runs is left for its next run, because a missing file there says nothing.
<!-- /fold -->

### Undo

Each file it records can be restored from {page:Settings.Trash}. A file it put back is in the library again, as it was before the task that moved it.

## What it needs

<!-- task:needs 54415b89 -->

## Options

<!-- task:options 54415b89 -->

A run that stops at its time limit ends as *Canceled*, says what it did, and leaves the rest to the next run, which goes on from there.

## What it skips

<!-- task:skips 54415b89 -->

A move of a task that is still running waits until that task is over.

## What overrides it

<!-- task:overrides 54415b89 -->

## Pitfalls and quirks

### A file in the library and in the trash

A task stopped while it copied a file to a trash on another drive can leave the file in the library and a copy in the trash. The copy is listed as *Unfinished move*, and the file stays in the library. Delete the copy from {page:Settings.Trash}, or let retention remove it.

## Examples

```text title="Closing line"
Move to Trash #412 ended before it recorded 407 files it had moved to the trash. They are recorded now, so Trash lists them and Restore can put them back.
Delete Title #413 ended before it removed "Show (2020)" from its media manager, so the 12 files it had moved to the trash went back. Nothing of the title was deleted, and no list exclusion was added.
Clean Embedded Subtitles #414 ended before it changed a video, so the 2 copies of subtitle tracks it had put in the trash were deleted.
```
