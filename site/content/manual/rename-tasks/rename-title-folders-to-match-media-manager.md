---
title: Rename Title Folders to Match Media Manager
description: Rename Title Folders to Match Media Manager asks Sonarr or Radarr to move a series or movie folder to the name their folder format gives, so the folder on disk matches what they would name it today.
order: 8
covers:
  - task:79c42c09
  - src/Tasks/User/Rename/SyncTitleFolderName.php
  - src/Connections/Servarr/Updates/ServarrFolderRenameProcessor.php
  - src/MediaManager/TitleFolders/WrongTitleHeldNotice.php
  - src/Tasks/User/Rename/TitleFolderFileUse.php
help:
  - task:79c42c09
---

## When to use it

Use it when a series or movie folder still has an old name, such as after the title was renamed upstream or after you changed the folder format in Sonarr or Radarr. Sonarr and Radarr move the folder themselves, so their records and Tabularr's stay in step. For a title that neither manages, use {task:dc7f9e6d}.

To see first which folders would change and why, run [Find Renamed Title Folders](/manual/find-tasks/find-renamed-title-folders). It renames nothing, and from its results you can start this task on the folders you select.

## What it does

Sonarr and Radarr name a title's folder when the title is added. When a network renames a show, a year is added to tell two shows apart, or you change the folder format, the folder keeps its old name.

The task reads the folder name Sonarr or Radarr would give the title today, and asks them to move the title to it:

| Before | After |
|---|---|
| `/tv/Shows/Star Trek Strange New Worlds/` | `/tv/Shows/Star Trek - Strange New Worlds (2022)/` |

## How it works

<!-- task:summary 79c42c09 -->

1. It works one title at a time and asks Sonarr or Radarr once for each title, however many of its files the run selected. [The task monitor](/manual/tasks/task-monitor#seasons-and-titles) shows the title on one row, named after the title folder, with the new folder name when the folder is renamed. The row opens to list the title's files, and each file says that it moves with the title folder. The run's summary counts title folders, as in "2 of 12 title folders would be renamed", rather than the files it read.
2. A folder that still has a name you kept on purpose in [Find Renamed Title Folders](/manual/find-tasks/find-renamed-title-folders), a name that {task:180674e4} shortened, or a name that an option of this task gave, is skipped before Sonarr or Radarr is asked, unless *Rename Kept Folder Names* is on. The result says which task or option gave the name.
3. It finds the Sonarr or Radarr connection whose root folder holds the title folder, and the title there.
4. It asks Sonarr or Radarr which folder name they would give the title.
5. It uses that name as Sonarr or Radarr spell it, accents and symbols included, but writes a year that appears twice, such as `(2019) (2019)`, only once, and leaves out an ID tag with no ID in it, such as `{tmdb-}`, which Sonarr writes for a series whose TMDB ID it does not know. Once Sonarr knows the ID, the next run gives the folder the whole tag. [Replace Special Characters](#replace-special-characters) and [Shorten Long Titles](#shorten-long-titles) then change that name when you turn them on. A name that is not a single folder name, such as one with a slash or `..`, is refused, and the folder keeps its name. A backslash counts as a slash only when Sonarr, Radarr, or Tabularr runs on Windows, so on Linux a name such as `AC\DC` stays one folder name.
6. When the ID in the folder's name differs from the title Sonarr or Radarr holds, it looks that ID up too. If it finds a different, live title, it refuses the folder and explains how to fix the title there, because the suggested name belongs to the other title and would name the folder after the wrong show.
7. A folder that already has the name is left alone. So is a title whose path in Sonarr or Radarr already is the new one, while it waits for them to move it. A folder whose new name another folder or a file beside it already has keeps its name too, and Sonarr or Radarr is not asked, because they would move the files into the folder that is there and replace any file of the same name. The result names the folder in the way, so you can merge or rename the two yourself. A dry run says the same.
8. When another task is changing a file in the folder, such as a conversion of the whole library that has reached this title, the run waits for that file, up to {setting:tasks.file_lock_timeout_seconds}, and keeps every other file of the title free of other tasks until the folder has moved. When the file is not done by then, every file of the title is deferred with a reason that names it, and Sonarr or Radarr is not asked.
9. Before it asks, it checks every file in the folder for use by another program, the files outside the run's selection included, because the whole folder moves. When one is in use, every file of the title is deferred with a reason that names it, and Sonarr or Radarr is not asked. *Retry Deferred* asks them once the file is free.
10. It sends Sonarr or Radarr the new path, tells them to move the files, and waits up to 10 minutes for them to finish. They move the whole folder with every file in it, whether or not the run selected that file. A folder that holds a file protected by a [safety policy](/manual/settings/title-tags#safety-policies) is skipped.
11. With *Ask Connections to Rescan* on, and a media server whose *Scan Requests* accepts Tabularr's changes, it then sends Plex a library scan of the new folder, after it sets the modified time of the new folder and the folders inside it, unless *Allow Setting Folder Times* is off, so the library scan reads the subtitle files beside the videos again and they keep playing. Where the time was not set, Plex is asked to refresh that one title's metadata once the task is over and Plex lists the title at its new folder. Jellyfin and Emby reach a renamed folder only through a library scan of the whole library, so each library that holds one is sent that library scan once, when the task ends.

Tabularr's records of the title and its files follow the folder as soon as the move is done, so each file keeps its history. With *Keep Watch History* on, the watch history of the run's series was saved before Sonarr or Radarr was asked about the first folder, and {task:6f3d725e} puts it back once the media servers list the new folders.

### Undo

The task keeps no record to undo. To go back, change the folder back in the title's edit dialog in Sonarr or Radarr and let them move the files. Nothing goes to [the trash](/manual/tasks/trash). Each file's [File History](/manual/tasks/file-history) shows the run, with the folder's new name.

## What it needs

<!-- task:needs 79c42c09 -->

It needs a Sonarr connection for series or a Radarr connection for movies, with a root folder that holds the title, and the title added there. The connection's path mappings have to map the new folder to a single path in Sonarr or Radarr.

## Options

<!-- task:options 79c42c09 -->

The folder name follows the folder format in Sonarr or Radarr, under their Media Management settings.

### Replace Special Characters

This option starts off. Turned on, the task replaces the special characters in the name Sonarr or Radarr gives with plain ones, as {task:d40f1014} does in file names, and its three options below it work as they do [there](/manual/rename-tasks/replace-special-characters-in-filenames#options). An ID tag such as `{tvdb-371980}` is never changed.

### Shorten Long Titles

This option starts off. Turned on, the task cuts a title that is longer than *Most Characters in the Title*, which starts at 50 and counts the three dots the cut ends in. The cut comes after a whole word, or after a whole character in a title written without spaces, such as a Japanese one. The year, the ID tag, and any other tag are never cut and do not count.

A title can hold braces or brackets itself, such as the series title `Lord El-Melloi II's Case Files {Rail Zeppelin} Grace note`. The task asks Sonarr or Radarr where the title ends, so it cuts such a title as any other, and a cut never ends inside the braces or the brackets.

When a folder name holds no ID, a media server matches the folder by its name, so it could match the shorter name to another series or movie: in a test, Plex matched a folder named `Garden... (2019)` to the series Hatton Garden. [Shorten the Title Folder](/manual/rename-tasks/shorten-long-paths-for-windows#shorten-the-title-folder) lists the tags each media server reads.

### The name an option gave stays

With both options on, the special characters are replaced first, so the length counts the characters the folder ends up with. A name that one of them gave is kept as a name you kept on purpose: later runs and schedules of this task leave it alone, and [Find Renamed Title Folders](/manual/find-tasks/find-renamed-title-folders) lists it only with *Include Kept Folder Names* on. Sonarr and Radarr leave it alone too, but when you move the title to another root folder there, they give the folder its full name again. To give the folder its full name back, run this task on it with the two options off and *Rename Kept Folder Names* on. A run with an option on again works the name out anew from what Sonarr or Radarr gives today. Two titles of one run that would get the same folder name both keep their names, and the result of each names the other.

### Rename Kept Folder Names

[Find Renamed Title Folders](/manual/find-tasks/find-renamed-title-folders) lets you keep a folder's name on purpose, such as a name you spelled your own way. While this option is off, which it starts as, a folder that still has its kept name is skipped, and Sonarr or Radarr is not asked about it. Turn it on to rename kept folders like any other. A kept name the folder no longer has holds nothing back. A folder that {task:180674e4} shortened with *Shorten the Title Folder* is kept on purpose the same way, so turning this option on gives it its long name back, and its files may then be too long for Windows again. A name that *Replace Special Characters* or *Shorten Long Titles* gave goes back to the name Sonarr or Radarr gives the same way.

### Keep Watch History

This option starts on. Before the first folder moves, it saves the watched state, play count, and position of every account Tabularr can read on each media server that shows a series of the run, and the save stays under *Watch History* on {page:Settings.Backups}. Jellyfin and Emby take a series whose folder was renamed as a new series, so its episodes lose their marks there. Once each media server lists the episodes in the new folder, {task:6f3d725e} puts each mark back on its own episode. Nothing is renamed when a media server that shows a series of the run does not answer, or when an account that can normally be read could not be this time, such as when plex.tv is unreachable, and the result names the account. A movie is not saved, because a media server finds a movie by its IDs after its folder moves.

## What it skips

<!-- task:skips 79c42c09 -->

Music folders cannot be renamed this way, so an album is skipped. So is a copy of a series or movie that Sonarr or Radarr holds in another folder.

## What overrides it

<!-- task:overrides 79c42c09 -->

*Skip Processed Files* starts off, and *Rename in Media Managers* is hidden. *Ask Connections to Rescan* asks only your media servers, because Sonarr or Radarr made the move and already knows about it.

## Pitfalls and quirks

### The move takes time

Sonarr or Radarr moves the folder itself, which can take minutes for a large series on a slow share. The run waits for the move, up to 10 minutes, and no other task changes a file of the title meanwhile.

When the move takes longer than 10 minutes, the title fails and its result says that Sonarr or Radarr did not finish. The run then defers every later title that the same Sonarr or Radarr manages, because it makes one move at a time and would not reach them. Wait for it to finish, and then choose *Retry Deferred*. When the move fails and the folder keeps its name, the result says that too. No media server is asked to scan in either case.

### A run that stops after the move

A run that stops after Sonarr or Radarr moved a title folder, and before Tabularr's library has its new name, leaves the library listing the title and its files in the old folder. {task:c5a94e17} has the library list them in the new folder within a minute, or, when Sonarr or Radarr still moves the files then, soon after they are all moved.

### Subtitles do not play in Plex after the move

When Tabularr did not tell Plex about the new folder, Plex finds the videos at its own next scan, and the subtitle files beside them do not play. That happens with *Ask Connections to Rescan* off, with *Scan Requests* off for Plex, and after a move that took too long. Choose *Refresh Metadata* on the show or movie in Plex, and they play again. [Plex after TVDB](/guides/connections/plex-after-thetvdb#rename-a-folder) says what else to set in Plex before you rename many folders.

### A copy of a title another folder holds

Two folders can hold the same series, such as a copy in a second root folder, and Tabularr shows the series for both. Sonarr holds only one of them. Run on the copy, the task skips it and names the folder Sonarr holds, because the rename would move that other folder. A run over a whole folder of copies skips each one without a warning. Every other action that writes to Sonarr or Radarr refuses the copy the same way.

### Sonarr or Radarr holds the wrong title

A series added by searching its name can end up as another series with a similar name, pointed at your folder. The ID in the folder's name still names the right series, so a rename would give the folder the other series' name. The task skips the folder, says Sonarr holds the wrong title for it, and names both titles. When the folder's name matches the title its ID names, the task says the folder is right: delete the title in Sonarr or Radarr without deleting its files, then add it again by searching for the folder's ID, such as `tvdb:475104`. Otherwise it asks you to check which title the folder really holds, because a mistyped ID in a folder name looks just the same. [Find Renamed Title Folders](/manual/find-tasks/find-renamed-title-folders) lists every such folder as Wrong title held.

## Examples

A Sonarr folder format of `{Series TitleYear}`, run on three series.

| Folder | Sonarr's name | Result |
|---|---|---|
| `/tv/Shows/Ted Lasso/` | `Ted Lasso (2020)` | Asked Sonarr to rename the title folder to Ted Lasso (2020) |
| `/tv/Shows/Severance (2022)/` | `Severance (2022)` | Unchanged: The folder already matches Sonarr |
| `/tv/Shows/Shōgun/` | `Shōgun (2024)` | Asked Sonarr to rename the title folder to Shōgun (2024) |
