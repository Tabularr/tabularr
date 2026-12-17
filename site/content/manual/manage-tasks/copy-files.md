---
title: Copy Files
description: Copy Files carries out a copy you start with Copy to Folder, writes each copy whole before it takes its name, and adds a copy inside a library as a file of its own.
order: 12
covers:
  - task:24498c2a
  - src/Tasks/User/Manage/CopyFiles.php
help:
  - task:24498c2a
  - dialog:copy-to-folder
---

## When to use it

You never pick this task yourself. *Copy to Folder…* on a file, a folder, or a selection starts it, and so does *Copy Here* when you drag rows onto a folder in the desktop app. This page explains what happens once you choose the destination.

The dialog copies only files that are in the library. A choice of *Files*, *Folders*, or *Titles* that covers none of them is unavailable, with the reason under it, and a selection with no such file says there is nothing to copy.

The dialog follows the table's filters as the *Delete* dialog does. *Files* copies exactly the checked files the table shows, and never a file its filters hide, and *Folders* copies the selected folders and the folders the selected files are in, each whole with the files the filters hide, and only from a title folder down. The button says what it copies, such as Copy 15 Files or Copy 5 Folders (66 Files), and the button for *Folders* is red. The list under the paths names the files or the folders, and in *Folders* it marks each file the filters hide, with a line that says how many there are and of what kind. A long list shows its first 1,000 files, and a warning below it says how many more files are not listed and that they are copied too.

## What it does

A copy for a friend's drive, a second library, or a backup folder should leave the original alone, and should never leave half a file under a real name. The task copies each file into the destination folder under its own name. It writes to a hidden temporary file first and gives the copy its name only once it is complete.

## How it works

<!-- task:summary 24498c2a -->

1. The dialog lists the files and the destination, and refuses to start a run in which a file would land on a name already taken.
2. The run skips a file it can no longer find, a file that is already in the destination folder, and a file whose name the destination already has. Nothing is overwritten.
3. It shortens a name that is too long for the destination, following {setting:library.long_names}.
4. It creates the destination folder if needed, copies the file into a temporary file there, and gives the copy its name once it is complete. The copy keeps the original's modified time. A video's subtitles and other sidecars are copied with it and named to match.
5. A copy inside a library becomes a library file with its own history, as if a scan had found it. A copy outside every library is not tracked.
6. If you checked *Ask Connections to Rescan* in the dialog, the run asks the connections that cover the copies' titles to rescan them when it ends.

### Undo

The original is never touched, so there is nothing to put back. Move a copy you no longer want to [the trash](../tasks/trash.md) with *Move to Trash*. A copy inside a library starts its own [File History](../tasks/file-history.md), with the copy as its first version.

## What it needs

<!-- task:needs 24498c2a -->

It needs read access to the files, write access to the destination, and enough free space there for every copy.

## Options

<!-- task:options 24498c2a -->

The run's choices come from the dialog: the destination, *Skip Files in Use*, and *Ask Connections to Rescan* under it.

## What it skips

<!-- task:skips 24498c2a -->

A skipped file is not copied, and the run goes on with the rest.

## What overrides it

<!-- task:overrides 24498c2a -->

*Skip Files in Use* starts from {setting:tasks.default_check_file_use}, so a file another program is still writing is not copied half done. A copy only reads its source, so it can run at the same time as tasks that change files.

## Pitfalls and quirks

### A copy in the same library is a second file

A copy inside a library is a separate file with its own history, so the title then holds two copies. The *Media Table* lists both, and Sonarr or Radarr picks one of them on its next rescan.

### Sidecars go with their video

A video's subtitles, images, and other sidecars are copied with it, and each copy is a file of its own. A sidecar you also selected is copied only once. One whose name the destination already has is not copied, and the run log names it.

### A share stops answering during the copy

When the server of a share at either end stops answering while a file is copied, the file fails with "The share stopped answering", and the original is untouched. Once the share answers again, run the same copy again, which removes the partial copy and copies the files that are left. [A share stops answering during the move](move-files.md#a-share-stops-answering-during-the-move) explains the wait before the file fails.

## Examples

*Copy to Folder…* on a film, to a folder on a USB drive, then the same copy again. Its subtitle goes with it.

| File | Result of the first copy | Result of the second |
|---|---|---|
| `/movies/Arrival (2016)/Arrival (2016) [Bluray-1080p].mkv` | Copied to `/media/usb/Films`, with `Arrival (2016) [Bluray-1080p].en.srt` | Skipped: A file with the same name already exists at the destination |
