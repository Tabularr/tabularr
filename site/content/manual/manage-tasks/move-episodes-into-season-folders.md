---
title: Move Episodes into Season Folders
description: Move Episodes into Season Folders moves each episode that sits loose in its series folder into the folder of its season, named the way Sonarr names it for a series Sonarr manages.
order: 20
covers:
  - task:1cd7fc9a
  - src/Tasks/User/Manage/MoveEpisodesIntoSeasonFolders.php
  - src/Connections/Servarr/Services/SonarrSeasonFolders.php
help:
  - task:1cd7fc9a
---

## When to use it

Use it when some of a series' episodes sit in the series folder itself rather than in a folder for their season, as after you copied a season in by hand or Sonarr kept the series without season folders. Plex, Jellyfin, and Emby read episodes in either place, but a series sorted into season folders is easier to browse and to back up one season at a time.

## What it does

It moves each loose episode, a video or a disc image such as an ISO file, into the folder of its season, with its subtitles, its NFO file, its thumbnail, and every other file named after it. The file keeps its name. The season comes from the file name, such as `S02E05`, the way a library scan reads it.

The folder is the one the series already has for that season, whatever its spelling, so a series with `Season 1` keeps using `Season 1` and no season is split across two folders. A season without a folder gets one:

| The series | The new folder |
|---|---|
| Sonarr manages it | The *Season Folder Format* on {page:Settings.FileNaming}, which follows Sonarr's own while it is on *Automatic*, such as `Season 02` |
| No Sonarr manages it and it has other season folders | Their spelling, such as `Season 2` or `S02` |
| No Sonarr manages it and it has no season folder | The *Season Folder Format* |

Season 0 goes to `Specials`, as Sonarr and Plex name it.

## How it works

<!-- task:summary 1cd7fc9a -->

1. It keeps the videos and disc images of your series libraries that sit right in their series folder, and leaves out every other file before the run counts them.
2. It reads the season and the episodes from the file name. A file whose name gives no season stays.
3. For a series Sonarr manages, it asks Sonarr once whether *Use Season Folders* is on for the series. When it is off, the series stays as it is, because Sonarr keeps it in one folder on purpose.
4. It checks that a library scan reads the file as the same episode in its new folder, and that no file of the same name is there.
5. It makes the season folder when it is missing, and moves the video and its sidecars into it.
6. With *Ask Connections to Rescan* on, Sonarr rescans the series once its files are done, and each media server gets a library scan of the series folder. The folders the move adds and leaves get a new modified time, so Plex reads the subtitles in them again.

### Undo

The run's row on the {page:Tasks} and its *Run Info* panel in [the task monitor](../tasks/task-monitor.md) offer *Undo Move*, which moves every episode and its sidecars back to the series folder. It removes a season folder it leaves empty only when this run made that folder, and with *Ask Connections to Rescan* on it asks the same library scan of the series folder as the run did. Nothing goes to [the trash](../tasks/trash.md), because a move keeps every file, and the file's [File History](../tasks/file-history.md) shows each move.

## What it needs

<!-- task:needs 1cd7fc9a -->

A series library, and a scan that has read its files. A Sonarr connection is not needed, and is asked only about the series it manages.

## Options

<!-- task:options 1cd7fc9a -->

It has no options of its own.

## What it skips

<!-- task:skips 1cd7fc9a -->

## What overrides it

<!-- task:overrides 1cd7fc9a -->

{setting:library.sonarr_season_folder_format} names a new season folder, and {setting:library_read_only} refuses the run while the library is read only. A [safety policy](../settings/title-tags.md#safety-policies) keeps the files of the titles it protects.

## Pitfalls and quirks

### A series Sonarr keeps in one folder stays

The reason is "Sonarr keeps this series without season folders". Sonarr would put the next episode in the series folder again. Turn on *Use Season Folders* for the series in Sonarr, then run the task again.

### A file named by absolute number or air date stays

The reason is "The file name gives no season". A file such as `Show - 105.mkv` or `Show - 2024-05-01.mkv` reads by its number or its date, and a season folder would make a library scan read it as an episode of that season. Rename the file to its season and episode first, such as with {task:cff71ed8}.

### Sonarr renames the folder later

Sonarr names season folders by its own format when it renames or imports. When the series already had a folder for the season in another spelling, the task used that folder, and Sonarr's next rename may move the files into a folder of its own spelling.

## Examples

A run on the series folder `/tv/Firefly (2002)`, which Sonarr manages with *Use Season Folders* on and the *Season Folder Format* `Season {season:00}`.

Before:

```text
Firefly (2002)/
  Firefly (2002) - S01E01 - Serenity.mkv
  Firefly (2002) - S01E01 - Serenity.en.srt
  Firefly (2002) - S01E02 - The Train Job.mkv
  Firefly (2002) - S00E01 - Here's How It Was.mkv
```

After:

```text
Firefly (2002)/
  Season 01/
    Firefly (2002) - S01E01 - Serenity.mkv
    Firefly (2002) - S01E01 - Serenity.en.srt
    Firefly (2002) - S01E02 - The Train Job.mkv
  Specials/
    Firefly (2002) - S00E01 - Here's How It Was.mkv
```
