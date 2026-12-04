---
title: Upload Files
description: Upload Files receives files a browser uploads into a library folder, checks every piece as it arrives, and adds each file to the library once it is whole.
order: 14
covers:
  - task:b985d9d8
  - src/Tasks/User/Manage/UploadFiles.php
  - src/Web/Controllers/UploadController.php
  - src/Web/Services/UploadPlanBuilder.php
help:
  - task:b985d9d8
  - dialog:file-upload
---

## When to use it

You never pick this task yourself. *Upload Files…*, under *File* in a folder's right-click menu on the *Media Table*, opens a dialog, and the dialog's *Upload* button starts it. *Upload Files Here…* in a file's menu opens the same dialog for the folder that holds the file. It lets you send a file from the computer in front of you to a library on another machine, through the browser.

## What it does

A browser can send a file's contents but not its path, so you cannot drop a file from a laptop into a server's library the way the desktop app does. The upload sends each file in pieces, and the task puts the pieces together in the folder and adds the file to the library.

## How it works

<!-- task:summary b985d9d8 -->

1. The dialog lists the files you choose or drop on it, and marks each name the folder already has. A dropped folder is refused, because a browser cannot send one.
2. *Upload* checks the folder, the names, and the free space, then starts the run, which waits for the files to arrive.
3. The browser sends the files one after another, in pieces of 4 MiB, each with a checksum. A piece whose checksum does not match is sent again.
4. Each file arrives in a hidden temporary file in the folder. When its last piece lands, the task gives it its real name.
5. Each file joins the library as if a scan had found it, with its own history, and shows in the *Media Table*.
6. A file that never finished arriving, such as when the browser tab was closed, is discarded and counted as failed.

The task monitor shows the bytes that have arrived for each file while the upload runs.

### Undo

An upload adds files, so send a file you no longer want to the trash with *Move to Trash*. A file the upload replaced is in [the trash](/manual/tasks/trash) if *Move Replaced Files to Trash* was on, and *Restore* there puts it back and moves the uploaded file aside. Each uploaded file starts its own [File History](/manual/tasks/file-history).

## What it needs

<!-- task:needs b985d9d8 -->

It needs write access to the folder and enough free space there for every file. No connection is needed, though the dialog offers *Ask Connections to Rescan*, as *Copy to Folder…* does.

## Options

<!-- task:options b985d9d8 -->

The dialog's three boxes decide what happens when the folder already has a file of the same name. None starts checked:

| Box | A name already in the folder |
|---|---|
| neither | *Upload* refuses with a count of the names |
| *Replace Existing Files* | The upload overwrites the file, once no task is changing it |
| *Replace Existing Files* and *Move Replaced Files to Trash* | The file goes to the trash first, then the upload takes its name |
| *Keep Both Files* | The upload takes the first free name, such as `Name (1).mkv`. A subtitle's number goes before its language and flags, such as `Name.1.en.srt`, so the copy is still read as English |

## What it skips

<!-- task:skips b985d9d8 -->

If another file takes the name between *Upload* and the file's arrival, and neither replace box is checked, the upload is discarded rather than written over the other file.

## What overrides it

<!-- task:overrides b985d9d8 -->

A replace waits for any task that is changing the file it replaces, such as a conversion, so that task cannot write its output over the upload afterwards. {setting:library_read_only} refuses an upload while the library is read only. A [safety policy](/manual/settings/title-tags#safety-policies) refuses an upload that would replace a file it protects, and if such a policy is added while the files are on their way, the existing file stays and that upload is discarded. While [script tasks](/manual/settings/script-tasks) are off, *Upload* refuses a program file, such as a `.exe`, `.cmd`, `.ps1`, or `.sh` file, before anything is sent. *Upload* also refuses a folder whose contents your computer runs or trusts when someone signs in, such as `~/Library/LaunchAgents` on a Mac or an `.ssh` folder, and says why before anything is sent, even when a linked folder in the library leads there. It refuses a file with the name of such a file in the same way, such as a shell profile named `.zshrc` or `.bash_profile`.

## Pitfalls and quirks

### A replaced file is gone without the trash box

*Replace Existing Files* on its own overwrites the file in place, and nothing keeps the old one. Its history row stays, but its contents are gone. Check *Move Replaced Files to Trash* as well to keep it.

### A file of 0 B is held

A browser reports a file inside a zip that was never extracted as 0 B. The dialog holds such a file back until you remove it or choose it again from the extracted folder.

## Examples

*Upload Files…* on a film's folder, with two files chosen, one of which has a name the folder already has, and *Keep Both Files* checked.

| Chosen | Lands as |
|---|---|
| `Arrival (2016) [Bluray-1080p].en.srt` | `Arrival (2016) [Bluray-1080p].en.srt` |
| `poster.jpg` | `poster (1).jpg` |
