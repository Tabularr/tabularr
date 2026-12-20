---
title: Record Trash Drives
description: Record Trash Drives notes which drive or share each trash copy is on, for every copy that has none, so a drive that takes another's place is never read as the copies being gone.
order: 44
covers:
  - task:07c478db
  - src/Tasks/System/FindTrashFoldersSystemTask.php
  - src/Tasks/System/FindTrashFoldersLauncher.php
  - src/Library/Cleanup/TrashVolumeRecorder.php
help:
  - task:07c478db
---

## When to use it

Tabularr runs it by itself at the first start after an upgrade. It only reads the trash and changes no file.

## What it does

Tabularr remembers which drive or share each copy in the trash went to. Copies trashed by an older version of Tabularr have no such record, and without one {page:Settings.Trash} cannot tell a trash folder whose drive is gone from one whose drive letter another drive has taken over. Until a copy has its drive recorded, the page never treats it as gone.

## How it works

<!-- task:summary 07c478db -->

1. It reads the copies in the trash that have no drive recorded.
2. It asks each trash folder to answer within 3 seconds, and then gives each copy up to 30 seconds.
3. For each copy it finds, it records the drive or share that copy is on.

A copy it cannot find, or one in a folder that does not answer, gets no drive. {task:aa11a5b7} tries those again every day.

### Undo

There is nothing to undo. It changes no file, only what Tabularr knows about the trash.

## What it needs

<!-- task:needs 07c478db -->

It needs nothing. *Run Task* does not offer it, because Tabularr starts it when it is needed.

## Options

<!-- task:options 07c478db -->

It has no options of its own.

## What it skips

<!-- task:skips 07c478db -->

| Copy | What happens |
|---|---|
| Not where Tabularr put it | Gets no drive. The *Trash* page lists it as *Copy not found*, and *Delete* offers to forget it. |
| In a folder that does not answer | Gets no drive until a later run finds it |
| Already has a drive recorded | Left as it is |

## What overrides it

<!-- task:overrides 07c478db -->

Nothing.

## Pitfalls and quirks

### A copy whose drive was replaced before the upgrade

A copy on a drive that was replaced before this task ran cannot be found, so it never gets a drive. It stays on {page:Settings.Trash} as *Copy not found* until you forget it, because Tabularr cannot tell whether the old drive will come back.

## Examples

After an upgrade, with three copies in a trash folder on a share and none recorded yet.

```text title="Closing line"
Tabularr knows the drive of each one in the trash now. 3 files recorded.
```

The same start while the share does not answer. The *Trash* page lists the copies as *Folder not reachable*.

```text title="Closing line"
3 files wait for a trash folder that did not answer, and Clean Up Tabularr Data records them once it does.
```
