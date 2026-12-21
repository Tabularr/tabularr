---
title: Move Files
description: Move Files carries out a move you start with Move to Folder or a drag between folders, and keeps each file's history, artwork, and library record under its new path.
order: 11
covers:
  - task:61183c70
  - src/Tasks/User/Manage/MoveFiles.php
  - src/MediaServer/Plexmatch/PlexmatchCarry.php
  - src/Web/Controllers/PathActionController.php
help:
  - task:61183c70
  - dialog:move-to-folder
---

## When to use it

You never pick this task yourself. *Move to Folder…* on a file, a folder, or a selection starts it, and so does dragging rows onto a folder in the desktop app. *Move Title* in the media panel's menu starts it for the whole title. This page explains what happens once you choose the destination.

The dialog moves only files that are in the library. A choice of *Files*, *Folders*, or *Titles* that covers none of them is unavailable, with the reason under it, and the dialog opens on the first choice that can run. A selection with no such file says there is nothing to move. When the library database doesn't answer, Tabularr says so and offers nothing to move, rather than taking the folder for an empty one. The dialog opens on at most 10,000 selected files, and a larger selection says so and asks you to select the folders instead, which move whole. *Copy to Folder…* has the same limit.

The dialog follows the table's filters as the *Delete* dialog does. *Files* moves exactly the checked files the table shows, and never a file its filters hide, so a checked folder the filters show part of stands for the files the table shows of it. *Folders* moves the selected folders and the folders the selected files are in, each whole with the files the filters hide, and only from a title folder down, because a folder above a title would take other titles too. The dialog opens on *Files* whenever the selection holds files. The button says what it moves, such as Move 15 Files or Move 5 Folders (66 Files), and the button for *Folders* is red. The list under the paths names the files or the folders, and in *Folders* it marks each file the filters hide, with a line that says how many there are and of what kind. A long list shows its first 1,000 files, and a warning below it says how many more files are not listed and that they are moved too.

## What it does

When you move a file in a file manager, the library loses track of it: the scan sees a new file and a missing one, and the history, artwork, and tags stay with the old path until the scan pairs the two up again.

A move made here keeps the file's library record. Its history, its tags, and its place in Sonarr or Radarr follow it to the new path, and a whole folder that moves keeps its title.

## How it works

<!-- task:summary 61183c70 -->

1. The dialog lists the files and the destination, and refuses to start a run in which a file would land on a name already taken.
2. The run skips a file it can no longer find, a file that is already in the destination folder, and a file whose name the destination already has. Nothing is overwritten. A file whose name the destination has with the same size, date, and bytes is the copy of a move that was stopped before it removed the original, so the run finishes that move. A move to another disk that was stopped during its copy left a partial copy in a hidden `.tmp` folder in the destination, and the run removes that partial copy before it copies the file again.
3. It shortens a name that is too long for the destination, following {setting:library.long_names}.
4. It moves the file. On the same disk a move is a rename and takes a moment. To another disk it copies the file, checks the copy, and then removes the original. A video's subtitles and other sidecars move with it and are named to match. A folder renamed in letter case alone, such as `the office` to `The Office`, is renamed itself on a drive that ignores letter case, with everything in it.
5. When the run ends it updates the title folder the library records. If you checked *Ask Connections to Rescan* in the dialog, it also tells Sonarr or Radarr the title's new path and asks your media servers to rescan. A run that you cancel, or that stops because Tabularr or its worker was closed, does the same once it is over for each title whose files it had all moved, before Tabularr scans the folders. A title it moved in part keeps its old path in Sonarr or Radarr, which is asked to rescan it there, and your media servers are asked to rescan the folders its files left and went to.

### Undo

The run's row on the {page:Tasks} and its *Run Info* panel in [the task monitor](../tasks/task-monitor.md) offer *Undo Move*, which starts one more run of this task that moves every file back to the folder it came from, in its own title folder and library, with its subtitles and other sidecars. A folder the run moved whole goes back whole, so with *Ask Connections to Rescan* on, Sonarr or Radarr gets the title's old path back, and your media servers are asked for the same library scans as after the move. The undo removes a folder it leaves empty only when the run made that folder. It checks each file as a move does, so a file that was moved or deleted since, or whose old name another file now has, is skipped and stays where it is. A file that the run moved out of every library comes back too, as the same file, with its *File Added* date, its MediaInfo, and its history, as long as it is still the file that was moved. So does a file the run had just moved when you canceled it. If you changed or replaced it there, it stays where it is, and its row says why. Nothing goes to [the trash](../tasks/trash.md), because a move keeps every file, and each file's [File History](../tasks/file-history.md) shows each move as *Moved*, with the old path on the version before. *Undo Move* works as long as the run's file list is kept, until {setting:tasks.prune.age_days} clears it.

## What it needs

<!-- task:needs 61183c70 -->

It needs write access to the source folder and the destination, and free space on the destination's disk when it is a different disk. The destination can be any folder Tabularr can reach. A destination outside every library takes the files out of the library.

## Options

<!-- task:options 61183c70 -->

The run's choices come from the dialog: the destination, *Skip Files in Use*, and *Ask Connections to Rescan* under it.

## What it skips

<!-- task:skips 61183c70 -->

A skipped file stays where it is, and the run goes on with the rest.

## What overrides it

<!-- task:overrides 61183c70 -->

*Skip Files in Use* starts from {setting:tasks.default_check_file_use}. {setting:library_read_only} refuses a move while the library is read only. *Run Task*'s other options do not apply, because the dialog's list is the whole run.

## Pitfalls and quirks

### A scheduled refresh waits for the move

A run that tells Sonarr or Radarr the new path first waits for any scheduled refresh of theirs to finish before it moves the first file, because the refresh would put the old folder back in the library's records. The run can sit in the queue for that long.

### Sonarr or Radarr does not answer

The files still move, and the run log warns that Sonarr or Radarr did not accept the new folder. Tabularr remembers the folder and sends it the next time Sonarr or Radarr answers, before anything else it sends about the title, or when the next scan reads them. Until then Sonarr or Radarr shows the title at its old folder, but you have nothing to fix by hand.

The run ends *Completed with errors*, and its closing line names Sonarr, Radarr, or Lidarr first and says why, as it also does when that program answered every request of the run with an error of its own.

### A share stops answering during the move

When the server of a share at either end of the move stops answering while a file is copied, the file fails with "The share stopped answering", and the sentence under it names the share and its folder and says that the original is untouched. Each file after it fails with a sentence that says the share does not answer and names it, because the folder on the share does not open either. A move to another disk copies the file first and removes the original only once the copy is complete, so the original stays where it was, whole.

Before the file fails, the run can wait for many minutes, because the computer's own system waits for the share's server to come back before it gives up the bytes that it has not sent yet. On Linux a share that comes back within that wait lets the move finish as if nothing happened. *Cancel Task* in the task monitor ends that wait at once. Once the share answers again, run the same move again: the run removes the partial copy that the stopped copy left on the share, and moves the files that are left.

### A read-only file on Windows is not moved to another drive

On Windows, a file with the read-only attribute cannot be deleted by a program, so a move to another drive or share could copy the file and then not remove the original. The run therefore refuses such a file before it copies anything, and its sentence says that the file has the read-only attribute and how to clear it: open the file's Properties in File Explorer and uncheck "Read-only" on the "General" tab, or run the `attrib -r` command the sentence gives in a Command Prompt. Then run the same move again. A video and its subtitles and other sidecars are refused together when any one of them has the attribute, so the video never arrives in the new folder without its subtitles. A move to another folder on the same drive moves a read-only file as it is.

### Sidecars go with their video

A video's subtitles, images, and other sidecars move with it, as they do when Sonarr and Radarr move files, and are renamed to match when the video's name is shortened. A sidecar you also selected moves only once. One whose name the destination already has stays where it is, and the run log names it. A move that stopped before its sidecars followed is covered under [A run stopped between a video and its subtitles](#a-run-stopped-between-a-video-and-its-subtitles).

While a video moves, no other task can change one of its sidecars. When another task, such as {task:dca621c0}, is already changing a subtitle of the video, the move waits until it is done, up to {setting:tasks.file_lock_timeout_seconds}. The same holds for every file below a folder link the move renames.

### A .plexmatch goes with a whole series

When every episode of a series moves to the same new folder, the `.plexmatch` that {task:1708a5da} wrote goes along, and arrives in the new folder before the first episode. If it cannot be written there, no file of the series moves. A `.plexmatch` another program wrote stays in the old folder, like every file the library does not track. If the new folder already has one that Tabularr did not write, both `.plexmatch` files stay where they are and the episodes move.

### Folders beside a video

A folder with the video's name and `.trickplay` after it, where Jellyfin keeps its seek previews, goes with the video, and so does a folder with the video's name inside `Subs`, such as `Subs/Lanternfish - S02E01 - Deep Water`, which goes into a `Subs` folder in the destination. A folder that two videos with the same name share, such as an `.mkv` and an `.mp4`, stays. A folder is only ever renamed, never copied, so on a move to another disk or share it stays in the old folder, and the run log names it.

### A run stopped between a video and its subtitles

The task moves the video first and its subtitles, NFO file, and pictures after it. When Tabularr or the computer stops in between, the video is already in its new folder and the files beside it are still in the old one. Tabularr writes those files down before it moves the video, so {task:c5a94e17} moves each of them beside the video by itself within a minute. A file whose name another file in the new folder already has stays where it is, because nothing is overwritten. [A run stopped between a video and its subtitles](../rename-tasks/rename-from-template.md#a-run-stopped-between-a-video-and-its-subtitles) on the page of {task:edf12298} says what happens to a file that another program holds open or that sits on a network share that is away, and how another run and a dry run treat such files. For a move, a file that cannot follow stays in the old folder where that page says it keeps its old name.

## Examples

*Move to Folder…* on two episodes, to a season folder where another program writes a file of the second one's name after the move starts. The first episode's subtitle goes with it. Had that file been there when you chose the folder, the dialog would have named it and moved nothing.

| File | Destination | Result |
|---|---|---|
| `/tv/Incoming/Shrinking (2023) - S02E01 - Fight or Flight.mkv` | `/tv/Shows/Shrinking (2023)/Season 02` | Moved, with `Shrinking (2023) - S02E01 - Fight or Flight.en.srt` |
| `/tv/Incoming/Shrinking (2023) - S02E02 - Psychopath Bitch.mkv` | `/tv/Shows/Shrinking (2023)/Season 02` | Skipped: A file with the same name already exists at the destination |
