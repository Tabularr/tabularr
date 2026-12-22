---
title: Move to Trash
description: Move to Trash moves files to the trash, where they can be restored, and can unmonitor them in Sonarr, Radarr, or Lidarr first so they are not downloaded again.
order: 16
covers:
  - task:cb0081ea
  - src/Tasks/User/Manage/MoveToTrash.php
  - src/Web/Services/FileTrashLauncher.php
  - src/Web/Services/SelectionTrashDialog.php
  - src/Web/Views/partials/ctx-dialog-trash.php
  - web/assets/js/app/trash-dialog.js
help:
  - task:cb0081ea
  - dialog:delete
---

## When to use it

You never pick this task yourself. *Move to Trash* on a file or a folder, or the Delete key, opens the Delete dialog, and the dialog starts it. [The trash](../tasks/trash.md) page explains where trashed files go and how to restore them.

## What it does

A file deleted in a file manager is gone, and Sonarr or Radarr download it again on their next search. A file moved to the trash here can be restored with its history, and with *Unmonitor in Media Manager* on, Sonarr, Radarr, or Lidarr stop looking for it.

### The Delete dialog

Like the *Move to Folder…* dialog, the *Delete* dialog first asks what the selection stands for, with three choices at the top.

| Choice | What goes | Task |
|---|---|---|
| *Files* | The selected files the table shows, and never a file its filters hide | This one |
| *Folders* | Every file in the folders that hold them, the files the filters hide included | This one |
| *Titles* | Every file of each title the selection touches, and the title in Sonarr, Radarr, or Lidarr if you ask | {task:b03d51b3} |

The dialog opens on *Files* whenever your selection holds files, on *Folders* only when you picked whole folders, or on *Titles*. The media panel's *Delete Title* opens it on *Titles* only, without *Files* or *Folders*. {page:NewSubtitles} opens it on *Files* only, because *Folders* or *Titles* there would also delete the videos beside the subtitles, and for a subtitle Bazarr downloaded it says that Bazarr may download the same subtitle again unless you blacklist it on Bazarr's *History* page. When every file the dialog covers belongs to one title, its header shows that title's artwork, name, year, and how many files the chosen choice covers. A movie is usually one file, so choose *Titles* for a film you want gone from Radarr too. A show has many files, so choose *Files* for an episode you mean to replace.

A checked folder stands for the whole folder only while the table shows every file it holds. When the table's filters, its search, or a task's results hide some of the folder's files, checking the folder, its files one by one, or every row checks the files the table shows, and the folder's box shows a bar rather than a check, so *Files* takes those files and *Folders* the whole folder. Each choice's button says what it does, such as Trash 15 Files or Trash 5 Folders (66 Files), and the button for *Folders* is red. A list you can open under the question names those files, grouped by folder, and in *Folders* and *Titles* it marks each file the filters hide. In *Folders* a line also says how many there are and of what kind, such as “The 5 folders also hold 51 files the filters hide, 12 of them videos.” A long list shows its first 1,000 files, counted across every title in *Titles*, and a warning below the list, which shows whether the list is open or closed, says how many more files are not listed and that they move to the trash too.

*Folders* is unavailable when a folder would hold more than one title, such as a library root. *Titles* lists each title with its file count, and under each title the files it trashes, grouped by folder, so selecting a single episode shows how much of its series would go. It ignores the table's filters, because a title always goes as a whole, so its list marks the files the filters hide. A choice that covers no file in the library shows why in place of its question and has no button, so a folder whose files are not in the library says there is nothing to delete. When Tabularr's database does not answer while the dialog reads the files or the titles of your selection, the dialog does not open and a message says that nothing was changed, so no title is left out of *Titles* without a word. Try again once the database answers. When the library changes while the dialog is open, such as a scan that finds a new file in a selected folder, the dialog reads your selection again within a second and keeps the mode, the boxes you checked, and where you scrolled. The dialog opens on at most 10,000 selected files, and a larger selection says so and asks you to select the folders instead, which go to the trash whole.

The *Dry Run* button, beside the button that trashes or deletes, starts a dry run, which lists what would go to the trash and moves, deletes, and removes nothing, while the red button beside it always runs for real. Every row of the table stays, and the dry run's task monitor opens. *Edit Options…* in that task monitor opens the *Delete* dialog again on the same files, or on the same titles for {task:b03d51b3}, with the dry run's choices, so you change a choice and press *Dry Run* again. *Confirm Removal* is unchecked again, so a removal from Sonarr, Radarr, or Lidarr asks to be confirmed once more.

## How it works

<!-- task:summary cb0081ea -->

1. It runs one title at a time.
2. With *Unmonitor in Media Manager* on, it first unmonitors what the files hold:
   - each episode in Sonarr
   - each movie in Radarr
   - an album in Lidarr, when every track of it is in the run

   A file that cannot be unmonitored stays where it is, and its result says why.
3. It moves each file to the trash and records the move in the file's history. A video takes along the NFO files that belong to it, which Kodi, Jellyfin, and Emby read: an NFO file with the video's file name, in other letters too on a drive that ignores letter case, as Windows and macOS drives usually do, and the folder's `movie.nfo` when no other video or disc image stays in the folder. A disc image takes its NFO files the same way. An NFO file beside a video that stays, and a `tvshow.nfo` or `season.nfo`, which describe a series or a season, stay where they are. This happens with *Allow Tabularr to Write NFO Files* off too, because a move does not change what an NFO file says. On a library that lists NFO files as files of their own, the run can hold an NFO file before its video, as the *Delete* dialog's *Folders* mode does, and that NFO file waits and goes to the trash with its video, so restoring the video brings it back too. Its result says "Moved to the trash with" and the video's file name, and in a dry run "Would move to the trash with" it. When the video then stays, because it could not be moved, or is gone, because another app deleted it before the run got to it, the NFO file goes to the trash on its own, as it does when the video is refused, and you restore it on its own. When you stop the run, or it reaches its time limit, before it gets to the video, the NFO file stays in its folder, and its result says so.
4. Anything unmonitored for a file that then did not move, such as when the trash refused it, is monitored again when the batch ends, unless another trashed file holds the same episode or movie.

### Undo

*Restore* on {page:Settings.Trash}, or on the file's version in its [File History](../tasks/file-history.md), brings the file back from [the trash](../tasks/trash.md) to its old path. A video brings back the NFO files that went to the trash with it, each to a path no other file holds now. Whatever the option unmonitored is monitored again, unless its connection is turned off or its *Scan Requests* is *Off*.

## What it needs

<!-- task:needs cb0081ea -->

It needs a trash for the library: the library's own `.trash` folder, or the folder {setting:trash_dir} names. *Unmonitor in Media Manager* also needs a Sonarr, Radarr, or Lidarr connection with a root folder that holds the title.

## Options

<!-- task:options cb0081ea -->

### Unmonitor in Media Manager

Leave it off for a file you want replaced, such as a bad release Sonarr should grab again. Turn it on for an episode or a film you never want back.

## What it skips

<!-- task:skips cb0081ea -->

A file the trash refuses fails with "Could not choose the trash destination" or "Could not move the file to the trash", and the cause follows.

## What overrides it

<!-- task:overrides cb0081ea -->

*Skip Processed Files* starts off. {setting:tasks.trash.retention_days} decides how long trashed files stay, and {setting:library_read_only} refuses the move while the library is read only. A [safety policy](../settings/title-tags.md#safety-policies) keeps the files of the titles it protects, whatever its effect.

## Pitfalls and quirks

### Sonarr still monitors the episode

With *Unmonitor in Media Manager* off, the episode or movie stays monitored, and Sonarr or Radarr looks for the missing file on its next search. Turn the option on, or use {task:b03d51b3} to remove the whole title.

### Some tracks of an album are not trashed with the option on

Lidarr monitors whole albums. With *Unmonitor in Media Manager* on, tracks trashed without the rest of their album fail and stay put, with the reason "Lidarr unmonitors whole albums". Trash the whole album, or trash the tracks with the option off, in which case the album stays monitored.

### A copy under another folder of the Plex library

Sonarr or Radarr can be set to delete a folder the trash left empty. When another copy of what it held sits in a different folder of the same Plex library, Plex is asked to scan that whole library once when the task ends. A scan of the emptied folder alone could make Plex drop the remaining copy too.

### A run that is canceled

The files already moved stay in the trash, and the trash lists each one within a minute, so *Restore* can put it back. A run that reached its time limit, or whose computer lost power, leaves its files listed the same way once it is over. The background service records them with {task:54415b89}, whose log says how many each run left.

Plex is still told about the files that stay in the trash within a minute: the background service sends what the stopped run still owed, and keeps trying for an hour if Plex does not answer. A request the run was in the middle of sending is sent again. Jellyfin and Emby were told about each title as it was finished, and find out about the title the run stopped in at their own next scan.

## Examples

*Move to Trash* on two episodes with *Unmonitor in Media Manager* on, in the library `/tv/Shows`, which uses its own `.trash` folder. Each file keeps its folders below the title, inside a folder named after the task, and gets `.trashed` added to its name, so a media server never lists it.

| File | Goes to |
|---|---|
| `/tv/Shows/Lost (2004)/Season 06/Lost (2004) - S06E17 - The End (1).mkv` | `/tv/Shows/.trash/MoveToTrash/Lost (2004)/Season 06/Lost (2004) - S06E17 - The End (1).mkv.trashed` |
| `/tv/Shows/Lost (2004)/Season 06/Lost (2004) - S06E18 - The End (2).mkv` | `/tv/Shows/.trash/MoveToTrash/Lost (2004)/Season 06/Lost (2004) - S06E18 - The End (2).mkv.trashed` |

Sonarr unmonitors both episodes before the files move.
