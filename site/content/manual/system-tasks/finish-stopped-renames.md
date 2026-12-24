---
title: Finish Stopped Renames
description: Finish Stopped Renames gives each file that a stopped task left in the middle of a rename its file name, together with the subtitles and other files beside it.
order: 43
covers:
  - task:c5a94e17
  - src/Tasks/System/FinishStoppedRenamesSystemTask.php
  - src/Tasks/System/StoppedRenamesDuty.php
  - src/Tasks/Batch/Processors/StoppedSidecarMoves.php
  - src/Tasks/Batch/Processors/StoppedNameTrades.php
  - src/Tasks/Batch/Processors/StoppedFileRecords.php
help:
  - task:c5a94e17
---

## When to use it

You do not start it. It shows on the {page:Tasks} within a minute after a task that renames or moves files was stopped in the middle of a rename: it was canceled, its computer lost power, or Tabularr was restarted or updated. It also shows when Sonarr, Radarr, or Lidarr did not answer while a task renamed files it manages.

## What it does

A rename takes more than one step. A video gets its new name first, and its subtitles, NFO file, and pictures follow. When files trade names, as two episodes that swap numbers do, one of the videos waits in a hidden folder beside it until the other has its new name. A task that is stopped between two steps leaves files without the name they were getting. Tabularr writes every step down before it makes it, so this task finds those files and finishes the rename.

## How it works

<!-- task:summary c5a94e17 -->

1. It looks at each rename that a task wrote down and did not finish, once that task is over.
2. It reads from the disk how far the rename came. When no file of a trade had its new name yet, each gets its old name back. Otherwise every file gets its new name. A file whose new name differs only in letter case, on a disk or share that tells no letter case apart, passes through a temporary name ending in `.case-rename-in-progress`, and a file the stopped task left under that name gets its new name too.
3. The subtitles and other files beside a video that has its new name get that name too.
4. It changes the names in Tabularr's library, and the name of a title folder that the stopped task renamed, so each file keeps its media information, its matches, and its checked subtitles, and the next library scan has nothing to correct.
5. When {task:79c42c09} was stopped right after Sonarr or Radarr moved a folder, the title and its files get the new folder in Tabularr's library. Sonarr or Radarr can still move the folder some minutes later, so this task looks for it again for about 45 minutes. When the folder did not move by then, nothing changes. No other app is asked anything for this.
6. When the stopped task had *Ask Connections to Rescan* on, Sonarr or Radarr and the media servers are asked for a library scan of the title, as after a finished rename.
7. It gives Sonarr, Radarr, or Lidarr the details of each renamed file again, such as its quality, languages, and release group, when the stopped task could not.

It never deletes a file and never writes over one. A subtitle whose new name another file already has keeps its name.

### Files that cannot be renamed yet

A file waits while its disk or network share is away, also when the folder that the share is connected to is there but empty, while another program holds it open, while Tabularr cannot write to its folder, and while Sonarr or Radarr may still make the rename itself. Tabularr tries again by itself, after 30 seconds at first and after 15 minutes at most, for as long as it takes. Until then {page:Settings.Status} names the file, the hidden folder it waits in, the reason, and what to check: the disk, the folder, and other programs, or Sonarr or Radarr when the file waits for its rename there. The line goes by itself once the file has its name.

You can also put the file right by hand: take it out of the hidden folder and give it the name you want. Tabularr then finds nothing left to rename and leaves your files as they are.

### When Sonarr, Radarr, or Lidarr did not answer

Sonarr, Radarr, and Lidarr keep a file's quality, languages, and release group under its file name, so they need them again once the file has a new one. Tabularr writes these details down before it renames a file. While Sonarr, Radarr, or Lidarr does not answer, {page:Settings.Status} names the title whose files wait for their details, and Tabularr tries again after 30 seconds at first and after 15 minutes at most. A detail that you or Sonarr changed in the meantime stays as it is.

### Which task was stopped

The closing line of this task names the task that stopped and the files it finished. The *Run Info* panel of the stopped task lists the same files under *Finished After the Task Stopped*.

### Undo

*Undo Rename* on the stopped task puts the files back, with those this task finished, and gives each file the details it had in Sonarr, Radarr, or Lidarr before the rename.

## What it needs

<!-- task:needs c5a94e17 -->

## Options

<!-- task:options c5a94e17 -->

## What it skips

<!-- task:skips c5a94e17 -->

A rename of a task that is still running is left to that task.

## What overrides it

<!-- task:overrides c5a94e17 -->

## Pitfalls and quirks

### The video does not show for a moment

While a video waits in the hidden folder, Sonarr, Radarr, and the media servers do not find it. They list it again after the library scan that Tabularr asks them for at the end.

### A folder that was deleted

When the folder of the files was deleted, Tabularr has nothing to finish and drops the rename. When the folder is missing because its disk or share is away, the rename waits.

## Examples

```text title="Closing line"
Rename Files #412 ended while 2 files were trading file names. Tabularr finished the trade: Show - S01E01.mkv is Show - S01E02.mkv now, Show - S01E02.mkv is Show - S01E01.mkv now.
```
