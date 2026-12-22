---
title: Find Unrecorded Trash Files
description: Find Unrecorded Trash Files lists the files in the trash that Tabularr has no record of, and records or deletes them when you choose.
order: 41
covers:
  - task:ee46c31f
  - src/Tasks/System/FindUnrecordedTrashSystemTask.php
  - src/Library/Files/UnrecordedTrashFinder.php
  - src/Tasks/System/FindUnrecordedTrashLauncher.php
help:
  - task:ee46c31f
---

## When to use it

Start it with *Find Unrecorded Files* on {page:Settings.Trash}, which lists and then offers to record or delete what it found, or from *Run Task* on the {page:Tasks}. It lists what it finds and changes nothing, unless *Found Files* says otherwise.

## What it does

A task that was stopped in an older version could leave files in the trash that Tabularr has no record of. [The trash](../tasks/trash.md) does not list them, *Restore* cannot put them back, and retention never removes them. This task finds them, so you can keep them where the trash lists them, or delete them.

## How it works

<!-- task:summary ee46c31f -->

1. It looks through the folder that {setting:trash_dir} names, and the `.trash` folder of each library.
2. It takes only names that end in `.trashed`, which Tabularr gives every file it trashes. A trash folder shared with Sonarr's or Radarr's own recycle bin keeps their files out of it.
3. It skips each file a record names, and each file a running task is moving.
4. With *Record in Trash*, a file that was a library file Tabularr knows of becomes that file's copy in the trash, so *Restore* puts it back where it was. Any other file is listed as *Found in the trash*.
5. With *Delete*, each file is deleted for good. A file in a library that is read only, or every file while {setting:library_read_only} is *Read Only*, stays, and the closing line says why.

<!-- fold How does it tell which file a copy was? -->
The trash keeps a file's folders below its title, so Tabularr can tell which library file a copy was from its path. When more than one file could be meant, it lists the copy without naming one. A link is never followed, and a trash folder on a drive that does not answer is named in the closing line and left alone.
<!-- /fold -->

### Undo

*List Only* changes nothing. A file it recorded can be deleted or restored from {page:Settings.Trash}. A file it deleted is gone.

## What it needs

<!-- task:needs ee46c31f -->

## Options

<!-- task:options ee46c31f -->

A run that records or deletes and stops at its time limit ends as *Canceled* and says how many files it recorded or deleted, and the next run goes on with the rest. It records or deletes at least one file before it stops, even when looking through a large trash takes longer than the limit, so every run gets further. A run that only lists starts again from the first file, so it fails at its time limit.

## What it skips

<!-- task:skips ee46c31f -->

## What overrides it

<!-- task:overrides ee46c31f -->

## Pitfalls and quirks

### It takes no folders

*Run Task* names every trash folder as its target and asks for no folders, because it always looks through every trash. Files you selected in the {page:MediaTable} change nothing.

## Examples

```text title="Closing line"
3 files in the trash have no record. The log names each one. A run with Record in Trash lists them in Trash, and one with Delete removes them.
```
