---
title: Trash
description: A file a task replaces, or a file you delete, goes to the trash and is never deleted straight away. Settings → Trash says where the trash is and how long it keeps files, and lists every file Tabularr put there.
order: 5
where:
  - Settings → Trash
covers:
  - src/Web/Views/pages/settings/trash.php
  - src/Web/Views/partials/settings/trash
  - src/Web/Views/partials/trash-table.php
  - src/Web/Views/partials/trash-log-button.php
  - web/assets/js/app/settings-trash.js
  - src/Web/Controllers/SettingsTrashController.php
  - src/Web/Controllers/SelectionTrashController.php
  - src/Web/Services/TrashEmptyService.php
  - src/Web/Repositories/TrashLedgerRepository.php
  - src/Library/Files/TrashLedgerSource.php
  - src/Library/Cleanup/TrashSurvey.php
  - src/Library/Cleanup/TrashRootJudgment.php
  - src/Core/Files/VolumeIdentity.php
  - src/Core/Files/TrashDirectoryNames.php
  - src/Library/Cleanup/TrashLocations.php
  - src/Library/Cleanup/TrashPathProvider.php
  - src/Library/Cleanup/TrashFileMover.php
  - src/Library/Files/TrashCopyRepository.php
  - src/Library/Files/TrashCopyAdopter.php
  - src/Library/Restore/BackupCopyRestorer.php
  - src/Web/Presenters/TrashCopyRoleVocabulary.php
  - src/Tasks/Housekeeping/TrashRetentionSweeper.php
  - page:Settings.Trash
  - page:Settings.Status
  - page:Settings.Schedules
  - setting:trash_dir
  - setting:tasks.trash.retention_days
  - setting:tasks.trash.size_warning_gb
  - setting:trash.empty
  - setting:library_read_only
  - task:cb0081ea
  - task:b03d51b3
  - task:397a792f
  - task:7a631241
  - task:a7e6fd3d
  - task:8e1ef84d
  - task:aa11a5b7
  - task:82ba9f5d
  - task:ee46c31f
  - src/Tasks/System/FindUnrecordedTrashLauncher.php
  - route:/files/{id}/trash
buttons:
  - Delete
  - Record in Trash
---

## What goes to the trash

Tabularr moves files to the trash instead of deleting them, so a file a task replaced can be put back as long as its copy is still there.

- The original a task replaced, such as the file before a conversion or a track edit
- A copy of a track a task took out of the file before it changed it, such as a subtitle before a fix
- A file you move to the trash yourself, with *Move to Trash* or {task:b03d51b3}
- The newer version a restore set aside, and whatever stood at the path it restored
- A new file you rejected on [Staged Files](staged-files.md)
- A new file that {task:0add3a7e} refused because it failed a check, listed as *Failed output*
- A file that {task:180b9ff0}, {task:f3dfaf96}, or {task:df956d14} replaced, wherever it was. Outside every library and work folder it goes to the trash folder when one is set, and otherwise to a hidden `.trash` folder in its own folder

The run that put a copy there lists it under *Files* in [its task monitor](task-monitor.md), and [File History](file-history.md) shows the version it belongs to.

Tabularr records every copy it puts in the trash in the library database, so a database backup includes those records. A record stays after the run's history is cleared, and after the file is purged, until the copy itself is deleted.

A task notes each move before the file moves. When the task is canceled, reaches its time limit, or ends with a power cut before it records a file, {task:54415b89} records it within a minute as one of these:

- a *Trashed file*
- an *Unfinished move*, when the file also stayed in place
- the file's own copy

A copy of a subtitle track is deleted instead when the task was stopped before it changed the video, because the video still holds the track.

A file that an older version left in the trash with no record is found by {task:ee46c31f}, which lists it as *Found in the trash* when you choose to keep it.

## Where it lives

{setting:trash_dir} on {page:Settings.Trash} decides it.

| {setting:trash_dir} | Trashed files go to |
|---|---|
| Blank, the default | A hidden `.trash` folder at the top of the library folder that holds the file, or beside a file outside every library |
| A folder | That folder, for every library |

Inside each library, moving a file to the trash is usually instant, because the file stays on the same drive. If you set a folder on a different drive from your media, every move becomes a full copy, checked and then removed. If the folder you set is missing or Tabularr can't write to it, the move is refused with a message, and the file isn't put anywhere else instead. The message says what to do: for a folder on a drive that is read-only, make the drive writable or choose another trash folder, and for a folder Tabularr's account may not write to, give that account write access or choose another one.

Inside the trash folder, each file:

- goes in a folder named after the task that moved it
- keeps its folders from the title down
- gets `.trashed` added to its name

A file ends up as in `MoveToTrash/Show (2020)/Season 01/Show - S01E01.mkv.trashed`. The `.trashed` ending keeps media servers from listing the copy, and a library scan never reads the trash.

A file that *Accept* or *Reject* on the {page:Staged} page moves to the trash goes in the folder of the task that made the new file, so a rejected split goes in `SplitMultiEpisodeFile`. A file that a restore moves out of the way goes in the folder of the restoring task, such as `FileRestoreSystemTask` for {task:397a792f}. An older version put some of these files at the top of the trash folder, in a folder named after the title. They stay there, and *Restore* still brings them back.

## Move a file to the trash

*Move to Trash* in a file's or a folder's right-click menu, or the Delete key, opens the Delete dialog. *Files* and *Folders* there run {task:cb0081ea}, and *Titles* runs {task:b03d51b3}. The dialog can also ask your connections to rescan, and unmonitor the title so it isn't downloaded again. [The Delete dialog](../manage-tasks/move-to-trash.md#the-delete-dialog) explains the choices.

When filters hide some of a folder's files, *Files* moves only the files you can see, and *Folders* moves every file of the folder and says how many the filters hide. *Move to Trash* is unavailable while {setting:library_read_only} is *Read Only*.

## Trashed Files

*Trashed Files* on {page:Settings.Trash} lists everything Tabularr moved to the trash, but not files another program put there. Each file you or a task deleted has a row, and so does each backup copy a task kept, such as a subtitle before a fix. The filters, the search box, and the column headings stay pinned under the page's title and *Save* while you scroll down the list. In a narrow window, where each file is a block of its own with no column headings, the filters and the search box stay pinned alone.

| Column | Shows |
|---|---|
| *File* | The file's name and the folder it came from. A backup copy keeps its marker, such as `ORIGINAL` or `CLEANED`, and names the file the run worked on, after "Copy of". An NFO file that went to the trash with a video names that video after "Trashed with", whether or not the library lists NFO files as files of their own, and its *Why* says that restoring the video puts it back. |
| *Size* | The file's size, or *Unknown* for a backup copy recorded before Tabularr kept sizes |
| *Trashed* | When it went to the trash, and under that, whether the copy is still there, as below |
| *Why* | What put it there, such as a task's edit, or what the backup copy is, and under it the task that moved it |

The button at the end of the headings picks the columns, including *Checkboxes* and *Ext*. With checkboxes, {setting:trash.empty} can delete only the files you check. In a narrow window each file becomes a block of lines, and the headings above still sort the list.

Three menus narrow the list:

- *All States* to *In Trash* or *Removed*
- *All Sources* to *Deleted by User*, *Replaced by a Task*, or *Backup Copies*
- *All Tasks* to one task

The search box looks in file names and folders.

A copy still in the trash has these buttons.

| Button | Does |
|---|---|
| The play button of a video or a sound file, or the preview button of a subtitle, text, or image file | Plays or previews the copy as the {page:MediaTable} plays it, with its subtitles, and with its audio converted when the browser cannot play it |
| *Restore* | Puts it back, as below |
| *Delete This Copy* | Deletes that copy for good, after asking |
| *Open the task log for this file* | Opens the task log of the run that moved it, while the run's history lasts |

| Under the date | Means |
|---|---|
| Blank | The copy is in the trash |
| *Folder not reachable* | The drive or share that holds the copy didn't answer within 3 seconds, or a different drive now answers at its path. The copy is probably still there. Only *Delete This Copy* and *Open the task log for this file* are offered. |
| *Copy missing* | The copy the record points at is gone. Something outside Tabularr removed it. |
| *Copy not found* | The copy isn't where Tabularr put it, and Tabularr has no record of which drive it went to, so a different drive may be answering at that path. Only *Delete This Copy* and *Open the task log for this file* are offered, and *Delete This Copy* offers to forget it. |
| *Expired* | The trash retention deleted it |
| *Deleted* | It was emptied from this page |
| *Missing* | It was already gone when Tabularr came to delete it |
| *Forgotten* | You forgot its record while its trash folder was not reachable. Nothing was deleted. |
| *Put back* in *Why* | It was restored and is in the library again |

A right click on a row opens its buttons in a menu at the mouse:

- *Play Copy* or *Preview Copy*
- *View Log*
- *Restore This File*, or what the restore does
- *Delete This Copy*

The menu ends with *Copy Full Path*, which copies the path the file came from, and *Copy Folder Path*, which copies its folder. The paths for your own computer and the keys that open the menu work as on [the Task Dashboard's menu](task-dashboard.md#the-right-click-menu).

After you purge library data, the rows of its files stay, because the copies are still in the trash. They have no *Restore*, since Tabularr no longer tracks those titles, but *Delete* and {setting:trash.empty} still remove them.

## Restore a file

*Restore* asks first, then moves the file back to its path. The version that replaced it, wherever it is, and anything now at that path move to the trash, so nothing is overwritten. Subtitles and other sidecars the task renamed along with the video get their old names back. A sidecar added later keeps its name. A file that {task:cb0081ea} or {task:b03d51b3} trashed brings back the NFO files that went to the trash with it, also when you restore it right after the task ended, unless another file now stands at an NFO file's path, which then stays in the trash, where you can restore it on its own. Restoring every file of a deleted title brings back its `tvshow.nfo` and `season.nfo` files too. A video that {task:0dd0c39e} split comes back in place of its parts, which move to the trash with their subtitle files, NFO files, and thumbnails, and the subtitle files and other files that went to the trash with it come back too. A part you restore on its own afterwards brings back the subtitle files that went to the trash with it. The *Restore This File* dialog for such a video says so before you choose *Restore*. It runs {task:397a792f}, and then {task:8e1ef84d} tells Sonarr, Radarr, Lidarr, and your media servers the file is back, and turns monitoring on again where the trash had turned it off.

[File History](file-history.md) and the task monitor restore files the same way.

## Restore a backup copy

*Restore* on a backup copy runs {task:7a631241}. A file at the destination moves to the trash first and gets a row of its own, as a *Replaced file*.

| Copy | What the button does |
|---|---|
| A file or sidecar that had a path | Moves it back to that path |
| A subtitle track a task took out of a file | Saves it beside its video, named as {task:df956d14} names one, in the format it was kept in. The track does not go back inside the file. |
| An audio track after a repair | Nothing. *Restore* is grayed out, and its tooltip names the file's original copy, which undoes the fix. |
| A file you rejected on [Staged Files](staged-files.md) | *Return to Staged Files* brings it back there for review |

The page decides which button to show from Tabularr's records alone, so it never waits on a drive. A restore the disk can't do, such as a copy that has left the trash or a library that doesn't answer, is refused when the task runs. So is one that would move a file a [safety policy](../settings/title-tags.md#safety-policies) protects to the trash, or replace a file whose new file waits in [Staged Files](staged-files.md). The message says why.

## Empty the trash

{setting:trash.empty} permanently deletes the copies the list's filters match, including backup copies. With rows checked, it reads *Delete Selected*, and with a filter set, *Delete Matches*. It asks first, saying how many files and how much space, then runs {task:a7e6fd3d} in the background. The page tells you when the task is done, with what it deleted and what stayed.

It only deletes copies Tabularr recorded, so other files in a shared trash folder are left alone. A copy in a library that is offline stays, along with its record, and the message names the trash folder that didn't answer, so you can reconnect the drive or share and delete again. A copy in a read-only library stays too. The `.trash` folder itself is never removed.

When you deleted a copy's library and its folder is gone, there is nothing left to delete. Delete clears its record, and the row reads *Missing*. If that folder was on a drive or share that isn't answering, the copy may still be there, so it stays, with its record, as offline until the drive or share is back. If a drive or share stops answering while the trash is being emptied, the copies not yet reached stay, and the message names it.

Tabularr remembers which drive or share each copy went to, because the same path can lead somewhere else: another disk can take a drive letter, and a share mounted by hand can leave files in its folder while it is unmounted. A copy found at its path is listed and deleted as usual. A copy missing there stays as offline, because it may be on the drive that went away, and the daily retention keeps its record too.

The page never opens a trash folder itself. Small helper processes check each one, and the page waits at most 3 seconds for all of them together, so a share whose server has gone quiet holds the page up for 3 seconds instead of minutes. That only happens once: until the share answers again, every later page, in any tab, treats it as not answering straight away. If the computer is too busy to start a helper within those 3 seconds, that page shows its rows as *Folder not reachable*, and the next page checks again. Delete answers at once, and its task waits for the share.

When some copies stayed because their folder wasn't reachable, *Delete* then offers *Forget Files*. Use it for a drive that is gone for good, such as a disk you threw away or a drive letter that no longer exists. It only clears the records of those copies, marks their rows *Forgotten*, and deletes nothing on any disk. *Keep Files* leaves them for when the drive is back. If a copy turns up at its path by the time you choose, it is kept, and the message says to use *Delete* instead.

A folder that didn't answer within the 3 seconds, such as a share whose disks are still spinning up, is never forgotten. Neither is a folder on a server that stopped answering, which Windows reports as missing straight away after the first long wait. Its copies stay, and the message says to try again once it answers. For a share that is gone for good but still mounted, unmount it first, and then its copies can be forgotten.

<!-- fold How can I tell a drive that is away from one that is gone? -->
A drive that is away comes back: a USB disk you unplugged, a NAS that is switched off, or a network share whose server is restarting. Plug it in or start it, and the rows look as they did before.

A drive that is gone doesn't come back: the disk failed, was wiped, or now holds other files. Only forget the copies when you are sure, because a forgotten copy that turns up later sits in its `.trash` folder with no row to delete it from.
<!-- /fold -->

> [!CAUTION]
> **An emptied file is gone for good.** *File History* still lists its version, with no copy left to restore.

## Find files the trash does not list

A task stopped in an older version could leave files in the trash that this page does not list. *Find Unrecorded Files* in the *Trashed Files* heading runs {task:ee46c31f} to look for them. It looks through the trash folder and each library's `.trash` folder, takes only names that end in `.trashed`, and changes nothing. The line under the heading says what it found.

When it found files, the line offers two buttons.

| Button | Does |
|---|---|
| *Record in Trash* | Lists the files on this page. A file that was a library file Tabularr knows of gets *Restore*, and any other file is listed as found in the trash. *Delete*, {setting:trash.empty}, and the retention reach them from then on |
| *Delete* | Deletes the files for good, after asking. A file in a read-only library stays |

Each runs the task again, because a file may have come or gone since the look. The line follows the run and says what it did.

## Keep the trash small

| Setting | Does |
|---|---|
| {setting:tasks.trash.retention_days} | Deletes trashed files older than this many days. 0, the default, keeps them until you delete them. |
| {setting:tasks.trash.size_warning_gb} | Raises a warning on {page:Settings.Status} and in the top bar once the trash passes this size. 0, the default, turns it off. |

{task:aa11a5b7} applies the retention every day, on the *Clean Up Tabularr Data* schedule of {page:Settings.SystemSchedules}. It works from Tabularr's records and never searches a trash folder, and it leaves alone a copy in a library that doesn't answer.

*Folder Sizes* on the same page shows the size the warning goes by. *Measure Now* runs {task:82ba9f5d} to measure it again. It doesn't delete anything.

---

## Read only stops the deleting

The trash holds your files, so while {setting:library_read_only} is *Read Only* it isn't emptied, by hand or on its schedule. A library set to read only keeps its trash the same way. *Find Unrecorded Files* still looks, and its *Delete* leaves each file where it is.
