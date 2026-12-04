---
title: Empty Trash
description: Empty Trash deletes for good the trash copies a Delete on Settings → Trash names, keeps any copy whose drive or share does not answer, and measures the trash again after it deletes a copy.
order: 38
covers:
  - task:a7e6fd3d
  - src/Tasks/System/TrashEmptySystemTask.php
  - src/Tasks/System/TrashEmptyLauncher.php
  - src/Library/Cleanup/TrashEmptier.php
help:
  - task:a7e6fd3d
---

## When to use it

It is the task behind {setting:trash.empty} and a row's *Delete* on {page:Settings.Trash}. It runs as a background job, because a copy on a share whose server stopped answering can hold up whatever opens it for minutes, and the page should never wait that long.

## What it does

The trash keeps every file a task replaced and every file you deleted, until the retention setting or you remove it. This task removes the copies you choose right now, and frees their space.

## How it works

<!-- task:summary a7e6fd3d -->

1. It looks up the copies that the page's filters or checked rows chose, in Tabularr's records of the trash.
2. Before it opens any copy in a trash folder, it asks the folder to answer within 3 seconds, and then gives each copy up to 30 seconds. A folder that stops answering ends the job rather than holding it up.
3. It deletes each copy in a folder that answered, and marks its row *Deleted*.
4. A copy that is already gone, or in a folder that is gone for good, is marked *Missing*. In both cases, the row of a backup copy is removed instead.
5. If it deleted anything, it queues {task:82ba9f5d}, so *Folder Sizes* shows the space it freed.

When it is done, the page says what it deleted and what stayed.

### Undo

There is none. A deleted copy is gone for good, and [File History](/manual/tasks/file-history) still lists its version, with no copy left to restore.

## What it needs

<!-- task:needs a7e6fd3d -->

Start it with *Empty Trash* or a row's *Delete* on {page:Settings.Trash}, which fill in the filters and the rows. *Run Task* does not offer it. As for any delete, {setting:library_read_only} has to allow changes.

## Options

<!-- task:options a7e6fd3d -->

The page fills in every option.

### Trash Name Search, Trash Source, and Trashed by Task

The list's search box and its *All Sources* and *All Tasks* filters, so the job deletes the rows the list was showing.

### Selected Trash Rows

The rows you checked. When none are checked, the filters decide.

## What it skips

<!-- task:skips a7e6fd3d -->

| Copy | What happens |
|---|---|
| In a folder that is not reachable | Stays with its record. The job ends with errors and the page offers *Forget Files*. |
| In a folder that did not answer within 3 seconds | Stays with its record. The job ends with errors, and *Forget Files* leaves it too. |
| Not found in a folder another drive now holds | Stays with its record, because it may be on the drive that went away |
| Not where Tabularr put it, with no drive recorded | Stays with its record, for the same reason |
| In a library that is read only | Stays with its record |
| A link, or a path outside every trash folder | Stays where it is. The job ends with errors. |
| Any file Tabularr did not put in the trash | Never touched, so a shared trash folder keeps other programs' files |

## What overrides it

<!-- task:overrides a7e6fd3d -->

Nothing overrides {setting:library_read_only}.

## Pitfalls and quirks

### A folder on a drive that took another's place

When another disk takes over a drive letter, or a share that is not mounted leaves its empty mount folder behind, something still answers at the same path. Tabularr remembers which drive or share each copy went to. A copy it finds at its path is deleted as usual. A copy it does not find keeps its record, rather than counting as gone, because it may still be on the drive that went away.

### A copy trashed before Tabularr remembered its drive

Copies trashed by an older version of Tabularr have no drive or share recorded. {task:07c478db} records one for them at the first start after the upgrade. Until then, such a copy that is not where Tabularr put it stays, and the page offers *Forget Files*, because another drive may be answering at its path.

## Examples

On a Windows machine, three checked rows whose copies went to a disk on `T:`, after another disk had taken that letter.

```text title="Closing line"
3 files stay in the trash, because T:/Lib/.trash is not reachable.
```

*Forget Files* then cleared the three rows, and the three copies were still on the first disk when it was plugged in again.
