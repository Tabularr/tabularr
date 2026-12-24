---
title: Rename Title Folders from Template
description: Rename Title Folders from Template renames the folders of the series and movies that Sonarr or Radarr does not manage, with the folder formats on the File Naming settings page.
order: 9
covers:
  - task:dc7f9e6d
  - src/Tasks/User/Rename/RenameTitleFoldersFromTemplate.php
  - src/Tasks/User/Rename/TitleFolderTemplateRename.php
  - src/Tasks/User/Rename/TitleFolderFileUse.php
help:
  - task:dc7f9e6d
---

## When to use it

Use it when the folders of series or movies that no Sonarr or Radarr manages have names from many sources, and you want them named the way Sonarr and Radarr would name them, with the title, the year, and the ID a media server matches the folder by. For a title that Sonarr or Radarr manages, use {task:79c42c09}, which has them move the folder.

## What it does

A folder named by a download, a rip, or a copy carries whatever name it came with. The task gives each series folder the name the *Series Folder Format* gives and each movie folder the name the *Movie Folder Format* gives, as set in [Naming Formats](/manual/settings/file-naming#naming-formats).

| Before | After |
|---|---|
| `/tv/Shows/severance/` | `/tv/Shows/Severance (2022) {tvdb-371980}/` |
| `/movies/the.matrix.1999/` | `/movies/The Matrix (1999) {imdb-tt0133093}/` |

## How it works

<!-- task:summary dc7f9e6d -->

1. It works one title at a time. [The task monitor](/manual/tasks/task-monitor#seasons-and-titles) shows each title on one row, named after the title folder, with the new folder name when the folder is renamed. The row opens to list the title's files, and each file says that it moves with the title folder. The run's summary counts title folders, as in "2 of 12 title folders renamed".
2. A title whose folder is under a root folder of Sonarr or Radarr is skipped, and the result names {task:79c42c09}, because Sonarr or Radarr would lose a title whose folder moved without them.
3. A folder that still has a name you kept on purpose in [Find Renamed Title Folders](/manual/find-tasks/find-renamed-title-folders), a name that {task:180674e4} shortened, or a name that an option of this task gave, is skipped, unless *Rename Kept Folder Names* is on. The result says which task or option gave the name.
4. It fills in the folder format with what the library knows of the title, as {task:edf12298} fills in a file name, and cleans the name the same way. A year that appears twice, such as `(2019) (2019)`, is written once, and an ID tag with no ID in it, such as `[tmdbid-]`, is left out. [Replace Special Characters](#replace-special-characters) and [Shorten Long Titles](#shorten-long-titles) then change that name when you turn them on. A title the library has no record of is skipped.
5. A folder that already has the name is left alone. A folder whose new name another folder or a file beside it already has fails, and nothing moves. So does a folder whose new name belongs to another title in the library, even when that title's folder is gone from the disk. A folder can take back a name it had before, such as after you renamed it by hand.
6. A new name that drops an ID tag a media server matches the folder by, such as `{tvdb-371980}` for Plex, is refused, because the media server would then match the folder by its name and could match another work. The result says how to add the ID to the folder format. Jellyfin reads more tags since 12.0, so the version of your Jellyfin decides for its libraries. A folder that had no ID tag loses nothing and is renamed.
7. When another task is changing a file in the folder, such as a conversion of the whole library that has reached this title, the run waits for that file, up to {setting:tasks.file_lock_timeout_seconds}, and keeps every other file of the title free of other tasks until the folder has moved. When the file is not done by then, every file of the title is deferred with a reason that names it, and nothing moves.
8. Every file in the folder is checked for use by another program, the files outside the run's selection included, because the whole folder moves. When one is in use, every file of the title is deferred with a reason that names it, and nothing moves. *Retry Deferred* moves the folder once the file is free.
9. With *Keep Watch History* on, the watch history of the run's series was saved before the first folder moved, and {task:6f3d725e} puts it back once the media servers list the new folders.
10. It renames the folder on the disk. Tabularr's records of the title and its files follow the folder, so each file keeps its history, and then Plex is sent a library scan of the new folder. Jellyfin and Emby reach a renamed folder only through a library scan of the whole library, so each library that holds one is sent that library scan once, when the task ends.

### Undo

The task keeps no record to undo, as {task:79c42c09} keeps none. To go back, rename the folder yourself and run a library scan, which finds the title at its folder again. Nothing goes to [the trash](/manual/tasks/trash). Each file's [File History](/manual/tasks/file-history) shows the run, with the folder's new name.

## What it needs

<!-- task:needs dc7f9e6d -->

It needs a library scan to have found the title, so the format has a title and a year to fill in. The ID tag in the format needs the title's ID, which a metadata provider, Sonarr, or Radarr supplies.

## Options

<!-- task:options dc7f9e6d -->

### Rename Season Folders

This option is in the *Advanced* section and starts off. Turned on, each numbered season folder in a series folder, such as `Season 1` or `S2`, is renamed with the *Season Folder Format* too. A `Specials` folder keeps its name, because the format names numbered seasons.

### Replace Special Characters

This option starts off. Turned on, the task replaces the special characters in the name the folder format gives with plain ones, as {task:d40f1014} does in file names, and its three options below it work as they do [there](/manual/rename-tasks/replace-special-characters-in-filenames#options). An ID tag such as `{tvdb-371980}` is never changed.

### Shorten Long Titles

This option starts off. Turned on, the task cuts a title that is longer than *Most Characters in the Title*, which starts at 50 and counts the three dots the cut ends in. The cut comes after a whole word, or after a whole character in a title written without spaces, such as a Japanese one. The year, the ID tag, and any other tag are never cut and do not count.

When a folder name holds no ID, a media server matches the folder by its name, so it could match the shorter name to another series or movie: in a test, Plex matched a folder named `Garden... (2019)` to the series Hatton Garden. [Shorten the Title Folder](/manual/rename-tasks/shorten-long-paths-for-windows#shorten-the-title-folder) lists the tags each media server reads.

### The name an option gave stays

With both options on, the special characters are replaced first, so the length counts the characters the folder ends up with. A name that one of them gave is kept as a name you kept on purpose: later runs and schedules of this task leave it alone, and [Find Renamed Title Folders](/manual/find-tasks/find-renamed-title-folders) lists it only with *Include Kept Folder Names* on. To give the folder its full name back, run this task on it with the two options off and *Rename Kept Folder Names* on. A run with an option on again works the name out anew from the folder format. Two titles of one run that would get the same folder name both keep their names, and the result of each names the other.

### Rename Kept Folder Names

This option is in the *Advanced* section and starts off. Turned on, a folder whose name you kept on purpose in [Find Renamed Title Folders](/manual/find-tasks/find-renamed-title-folders), that {task:180674e4} shortened, or that an option of this task gave its name, is renamed like any other.

### Keep Watch History

This option starts on. Before the first folder moves, it saves the watched state, play count, and position of every account Tabularr can read on each media server that shows a series of the run, and the save stays under *Watch History* on {page:Settings.Backups}. Jellyfin and Emby take a series whose folder was renamed as a new series, so its episodes lose their marks there. Once each media server lists the episodes in the new folder, {task:6f3d725e} puts each mark back on its own episode. Nothing is renamed when a media server that shows a series of the run does not answer, or when an account that can normally be read could not be this time, such as when plex.tv is unreachable, and the result names the account. A movie is not saved, because a media server finds a movie by its IDs after its folder moves.

## What it skips

<!-- task:skips dc7f9e6d -->

## What overrides it

<!-- task:overrides dc7f9e6d -->

*Skip Processed Files* starts off, and *Rename in Media Managers* is hidden, because no Sonarr or Radarr holds the titles. *Ask Connections to Rescan* asks only your media servers.

## Pitfalls and quirks

### The whole folder moves

The task renames the title folder, so every file in it moves, the files outside the run's selection included. A run on one episode renames the folder of its whole series.

### A folder on another drive than its library

A folder is only ever renamed in place, never copied, so a title folder that is a link to another drive fails and keeps its name.

## Examples

The built-in folder formats, run on three series.

| Folder | Result |
|---|---|
| `/tv/Shows/severance/` | Renamed the title folder to Severance (2022) {tvdb-371980} |
| `/tv/Shows/Ted Lasso (2020) {tvdb-383203}/` | The folder already has the name of its folder format |
| `/tv/Sonarr/Shōgun (2024)/` | Lab Sonarr manages this title, so *Rename Title Folders to Match Media Manager* renames its folder |
