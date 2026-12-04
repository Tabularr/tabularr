---
title: Trash
description: Trash says where trashed files go, how long they stay, and when their size raises a warning, and lists every file Tabularr put there to restore or delete.
order: 8
where:
  - Settings → Trash
covers:
  - page:Settings.Trash
  - src/Web/Views/pages/settings/trash.php
  - src/Web/Views/partials/settings/trash
  - web/assets/js/app/settings-trash.js
  - setting:trash_dir
  - setting:tasks.trash.retention_days
  - setting:tasks.trash.size_warning_gb
  - setting:trash.empty
  - task:82ba9f5d
help:
  - page:Settings.Trash
---

Come here to get back a file a task replaced, or to free up the space the trash takes. Nothing Tabularr replaces or deletes is gone right away: it goes to the trash, and [Trash](../tasks/trash.md) in the manual's task pages explains what goes there and how a restore works.

## Trash Settings

| Setting | What it does |
|---|---|
| {setting:trash_dir} | The folder trashed files go to, for every library. Blank, the default, keeps each file in a hidden `.trash` folder at the top of its own library folder, where a move is usually instant because it stays on the same drive. A file outside every library goes to a `.trash` next to it. A folder on a different drive turns every move into a full copy. A library's own folder, or one that contains a library, can't be saved. |
| {setting:tasks.trash.retention_days} | Trashed files older than this are deleted for good by {task:aa11a5b7}. 0, the default, keeps them until you empty the trash. |
| {setting:tasks.trash.size_warning_gb} | A warning shows on {page:Settings.Status} and in the top bar once the trash passes this size. 0, the default, turns it off. |
| *Folder Sizes* | The warning goes by the last measurement, which {task:aa11a5b7} takes daily, and which is taken again whenever emptying the trash deletes a file. *Measure Now* runs {task:82ba9f5d} right away and deletes nothing. |

If the folder is missing, or Tabularr can't write to it, every move to the trash is refused with a message. The file isn't put anywhere else instead.

## Trashed Files

The list shows every file Tabularr moved to the trash, and every backup copy a task kept, with buttons to view, restore, or delete each one. Files another program put in the same folder aren't listed. [Trashed Files](../tasks/trash.md#trashed-files) describes its columns, filters, and states, [Restore a file](../tasks/trash.md#restore-a-file) what *Restore* does, and [Empty the trash](../tasks/trash.md#empty-the-trash) what {setting:trash.empty} deletes.

*Find Unrecorded Files* beside it looks for files in the trash that the list doesn't name, such as those a task stopped in an older version left there, and offers to list or delete them. [Find files the trash does not list](../tasks/trash.md#find-files-the-trash-does-not-list) explains it.

## Pitfalls

### Retention deletes nothing while the library is read only

{setting:library_read_only} on {page:Settings.General} keeps the trash as it is, so retention deletes nothing either. [Read only stops the deleting](../tasks/trash.md#read-only-stops-the-deleting) explains it.
