---
title: Clean Up Tabularr Data
description: Clean Up Tabularr Data deletes what Tabularr no longer needs from its data directories, applies trash retention, and measures the directory sizes.
order: 26
covers:
  - task:aa11a5b7
  - src/Tasks/System/FileCleanupSystemTask.php
  - src/Tasks/Housekeeping
help:
  - task:aa11a5b7
---

## When to use it

It runs by itself every day at 03:30. Every step deletes files, which is why it has a schedule of its own, apart from {task:748b6b6d}. It never deletes a file a library lists. Inside a library it deletes only the unfinished output a crashed task left in a hidden `.tmp` folder, and the only media it deletes is in the trash, once it is older than {setting:tasks.trash.retention_days}.

## What it does

Over time, crashed tasks leave scratch folders behind, streams leave session files, and caches and logs grow. This task clears them out.

## How it works

<!-- task:summary aa11a5b7 -->

Each step runs even when an earlier one fails, and the task then ends as failed and names the step.

1. It trims Tabularr's raw runtime logs and deletes per-run logs past their age.
2. It deletes files left behind by parts of Tabularr that no longer exist.
3. It deletes abandoned sign-in session files, drops the keys of any connection sign-in that a closed browser left unsaved, and signs out of Jellyfin or Emby any sign-in of theirs that was left unsaved.
4. It removes artwork and icon cache entries past their age, and the list of online presets when it is older than a day or {setting:ui.online_presets} no longer allows it.
5. It removes scratch folders whose process is gone, unfinished task output more than a day old whose process is gone, and streaming sessions with no transcode running. It recognizes each by the name Tabularr gave it or by its own record of it, so your own files and folders in {setting:temp_dir} and {setting:transcode_dir} stay, however old they are. Output waiting in [Staged Files](/manual/tasks/staged-files) stays too. A move to another disk that was stopped at its last step can leave the original beside its old name, under a name that ends in `.move-finishing`. *Clean Up Tabularr Data* deletes that file only when the copy at the destination is whole, and otherwise gives the file its old name back.
6. It deletes trash items older than {setting:tasks.trash.retention_days}, which is off by default. The first run after an upgrade also lists again, on {page:Settings.Trash}, the backup copies still in the trash whose record was lost but that a file's history still names.
7. For an item trashed by an older version of Tabularr that {task:07c478db} could not place, it records which drive or share the item is on. {page:Settings.Trash} can then tell a trash folder whose drive is gone for good from one whose drive is only away, as [The trash](/manual/tasks/trash) explains.
8. It measures the data folders, as {task:82ba9f5d} does.

### Undo

What it deletes is gone for good. That includes a trash item past retention, whose *Restore* then no longer works, so raise {setting:tasks.trash.retention_days} before anything you may want back expires. It moves nothing to [the trash](/manual/tasks/trash) and adds no version to a file's [File History](/manual/tasks/file-history).

## What it needs

<!-- task:needs aa11a5b7 -->

*Run Task* does not offer it. To run it now, use *Run Now* on its row on {page:Settings.SystemSchedules}, or run `bin/run.php --run clean-up-tabularr-data` on the command line.

## Options

<!-- task:options aa11a5b7 -->

Its one option is the time limit.

## What it skips

<!-- task:skips aa11a5b7 -->

A scratch folder whose process is still running, and a streaming session with a transcode still running, are kept. Unfinished output in a read-only library stays until the library can be written again. Everything in the trash stays while retention is off.

## What overrides it

<!-- task:overrides aa11a5b7 -->

{page:Settings.SystemSchedules} sets when it runs, or turns it off.

## Pitfalls and quirks

### It waits for a silent trash

When a trash on a network share does not answer, the run waits before the retention step and says so. A trash folder that still does not answer within 3 seconds after that is skipped for this run, and its copies wait for the next one.

## Examples

A new install has nothing to clean up yet, so the task ends with this line.

```text title="Closing line"
File cleanup finished; there was nothing to clean up.
```
