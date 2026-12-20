---
title: Purge Scanned Data
description: Purge Scanned Data deletes for good what the scans recorded about one library, one library path, a work folder, or the files no library claims, a batch at a time, and keeps the libraries and the files on disk.
order: 61
covers:
  - task:b4631100
  - src/Tasks/System/PurgeScannedDataSystemTask.php
  - src/Tasks/System/PurgeScannedDataLauncher.php
  - src/Library/Cleanup/LibraryDataPurger.php
  - src/Library/Cleanup/PurgeWorkTables.php
  - src/Library/Libraries/LibraryRemoval.php
help:
  - task:b4631100
---

## When to use it

It is the task behind *Purge Scanned Data* in the menu of a library or a path on {page:Settings.Libraries}, *Delete Library* and *Delete Path* when you check the box that also deletes the scanned data, such as *Also permanently delete all scanned data for this library*, *Remove* on a work folder, and *Purge Orphaned Files*, *Remove Empty Titles*, and *Remove Albums Without Audio or Video* on {page:Settings.Database}, which purge only the titles you checked in their dialogs. It runs in the background, because the purge of a library with hundreds of thousands of files takes minutes, and a page should never wait that long.

## What it does

A purge is a restart from scratch for what it purges. Every file record goes, with its MediaInfo, its release details, its history, its checksum, and what your media managers and media servers reported about it, and so does every title, with its episodes or tracks, its tags, and its metadata. The library and its paths stay, and they fill up again at the next scan. The files on disk and the copies in the trash are never touched.

## How it works

<!-- task:summary b4631100 -->

1. It waits while a scan or a read of a connection runs, and none of them starts while it runs, so a scan never adds a file to a library while its purge removes them.
2. It finds the files and the titles it purges, reading only those under the library's own folders, so it starts at once however many files the other libraries hold, and keeps their numbers in a list of its own.
3. It deletes the files 10,000 at a time, each batch in one step, and then the titles 1,000 at a time, each title with its episodes or tracks in one step. The dialog that started it and {page:Tasks} show how many it has removed.
4. It removes the people who are credited on no title anymore.
5. When you asked to remove the library, the path, or the work folder with its data, it removes it from the settings once the whole purge succeeded.

When it is done, the dialog and {page:Tasks} say how many files and titles it removed.

### Undo

There is none. A purged title loses its tags and its metadata for good, and the next scan finds its files as new ones. A [database backup](../settings/backups.md) from before the purge is the only way back.

## What it needs

<!-- task:needs b4631100 -->

Start it from one of the buttons above, which fill in what it purges. *Run Task* does not offer it.

## Options

<!-- task:options b4631100 -->

The page fills in every option, and a run purges exactly one of a library, a path, the orphaned files, or the titles you checked.

### Library to Purge, Path to Purge, and Purge Orphaned Files

What the run purges. A path purges the files under it, which is how a work folder is purged too.

### Titles to Purge and Titles Checked

The titles that *Remove Empty Titles* and *Remove Albums Without Audio or Video* purge. *Titles to Purge* names the kind, *Empty Titles* or *Albums Without Audio or Video*, and *Titles Checked* holds the titles you checked in the dialog. The *Run Info* panel of the *Task Monitor* shows both in words, with the checked titles as a count, such as "6,000 titles".

### Remove After the Purge and Key of What Is Removed

The library, the path, or the work folder that the run removes from the settings once its purge succeeded, which *Delete Library*, *Delete Path*, and *Remove* ask for. The *Run Info* panel names the choice in words: *The Library*, *The Library Path*, or *The Work Folder*.

## What it skips

<!-- task:skips b4631100 -->

It deletes only what its library, path, or work folder holds, and leaves the rest of the database alone. A title that also holds files in another library keeps those files and stays. *Purge Orphaned Files* keeps the titles, episodes, and tracks of the files it deletes, because a file outside every library says nothing about whether its title is gone.

## What overrides it

<!-- task:overrides b4631100 -->

A scan that is running holds it until the scan ends.

## Pitfalls and quirks

### A purge that stops partway

When you stop the purge on {page:Tasks}, or Tabularr stops while it runs, the batches it finished are gone and everything else stays whole: each title it had not reached keeps all its episodes or tracks and its tags. The library, the path, or the work folder stays in the settings too. Purge it again to remove the rest.

### The space comes back later

A purge frees space inside the database file without making the file smaller. [Optimize Databases](optimize-databases.md) makes it smaller at its next weekly run, or right away when you start it.

## Examples

A purge of a music library with 317,000 files, closed with *Close* while it ran and finished on {page:Tasks}.

```text title="Closing line"
The scanned data of Music is gone, along with 22,852 titles. 317,117 files purged.
```
