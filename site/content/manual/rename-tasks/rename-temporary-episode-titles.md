---
title: Rename Temporary Episode Titles
description: Rename Temporary Episode Titles finds the episode files whose file names still hold TBA or TBD as the episode title and gives them the file name Sonarr now suggests, once the real episode titles are known.
order: 5
covers:
  - task:b5c1ca5e
  - src/Tasks/User/Rename/RenameTemporaryEpisodeNames.php
  - src/Tasks/User/Rename/AbstractMediaManagerRename.php
moved_from:
  - /manual/rename-tasks/rename-temporary-episode-names
help:
  - task:b5c1ca5e
---

## When to use it

Put it on a schedule for a library of shows that air weekly. An episode downloaded the night it airs often has no title yet, so Sonarr names it `TBA`. This task renames those episodes once Sonarr knows their titles, and leaves every other file alone.

## What it does

Sonarr names an episode file with the episode title it knows when the episode is imported. For a new episode that is often `TBA`, and the file keeps that file name after the real episode title arrives:

| Before | After |
|---|---|
| `The Rookie (2018) - S07E05 - TBA [WEBDL-1080p].mkv` | `The Rookie (2018) - S07E05 - The Hammer [WEBDL-1080p].mkv` |

It works like {task:cff71ed8}, but only on the files with a placeholder in their file name. The steps, the skips, and the limits are that task's, and [its page](/manual/rename-tasks/rename-files-in-media-manager) explains them.

## How it works

<!-- task:summary b5c1ca5e -->

1. It picks the files whose file names carry one of the *Placeholder Episode Titles* as a word of its own: after a space, and before a space, a dot, a bracket, or a parenthesis, such as ` TBA ` or ` TBA.mkv`. Every other file is left alone with "The file name has no temporary episode title".
2. For each title it reads Sonarr's rename preview. It does not ask for a rescan first, because the placeholder comes from Sonarr's episode list, not from the file.
3. It renames each picked file that Sonarr would name differently, with Sonarr's own rename command, and waits until the new file name appears on disk. When *Long Name Handling* has to shorten a file name, Tabularr renames the file itself and Sonarr rescans the title afterwards.
4. A file of one part of an episode split in two keeps its part ending, such as ` - part1`, which Sonarr leaves out of the name it gives, so Tabularr writes that file name itself, and the other part gets the first part's new name with its own ending.
5. Files beside the video that Sonarr does not track are renamed to match the video. Such a file is never a file of its own in a run of this task, because it goes along with its video, and the task monitor lists the ones Tabularr renamed under the video, in a row called *Sidecars*. A dry run lists every sidecar under the video's old file name in that row, those Sonarr renames itself too, because each one ends under the new file name either way.
6. Files that get each other's names are renamed once each, and a file whose new name another file has keeps its name, as [Files that trade names](/manual/rename-tasks/rename-files-in-media-manager#files-that-trade-names) explains.

### Undo

The task keeps no list of its renames, so it has no *Undo Rename*. Each file's [File History](/manual/tasks/file-history) shows it as *Renamed*, with the old file name on the version before. Nothing goes to [the trash](/manual/tasks/trash).

## What it needs

<!-- task:needs b5c1ca5e -->

It needs a Sonarr connection with a root folder that holds the show, and the show added there. Sonarr has to know the real title, so refresh the series in Sonarr first when its episode list is out of date.

## Options

<!-- task:options b5c1ca5e -->

### Placeholder Episode Titles

Each entry has to match in letter case, and only as a word of its own, so `TBAR` never matches `TBA`. Add the placeholder your indexers or your Sonarr language use, such as `TBC`.

### Long Name Handling

*File Naming Setting* follows {setting:library.long_names}.

## What it skips

<!-- task:skips b5c1ca5e -->

A file with no placeholder is listed as unchanged, not skipped, because the task read its file name and found nothing to do.

## What overrides it

<!-- task:overrides b5c1ca5e -->

*Skip Processed Files* starts off, so each scheduled run looks at every file again. It has to, because Sonarr can learn a title days after the episode airs.

## Pitfalls and quirks

### A placeholder needs a space before it

A placeholder right after another character, as in `Show-TBA.mkv`, is not a word of its own, so the task passes the file by with "The file name has no temporary episode title". Rename such files with {task:cff71ed8}, which renames every file whose file name Sonarr would change.

### Sonarr still says TBA

When Sonarr has no episode title yet either, the file name it suggests is the file name the file already has, and the file is left with "Sonarr's file naming format already matches this file". Run the task again once Sonarr's episode list has the episode title.

### Folders beside a video

Sonarr and Radarr leave a folder with the video's file name and `.trickplay` after it, where Jellyfin keeps its seek previews, and a folder with the video's file name inside `Subs`, such as `Subs/Lanternfish - S02E01 - Deep Water`, where they are, so Tabularr renames each of them after the video, as {task:3b3ffe32} does. A folder that two videos with the same file name share, such as an `.mkv` and an `.mp4`, stays. Tabularr's library follows the subtitles and other files that Sonarr or Radarr renamed itself to their new file names, so the next library scan counts none of them as missing.

### A run stopped between a video and its subtitles

Tabularr renames the files beside the video that Sonarr does not track after the video. When Tabularr or the computer stops in between, the next run of any task that changes files gives those files the video's new file name before it starts on its own files. [A run stopped between a video and its subtitles](/manual/rename-tasks/rename-from-template#a-run-stopped-between-a-video-and-its-subtitles) on the page of {task:edf12298} says what happens to a file that another program holds open or whose new file name is taken.

## Examples

Sonarr has learned the titles of four episodes. The first three names hold a placeholder, and the fourth has its title already.

| Before | After |
|---|---|
| `Abbott Elementary (2021) - S04E08 - TBA [WEBDL-1080p][EAC3 5.1][h264]-GROUP.mkv` | `Abbott Elementary (2021) - S04E08 - Volunteers [WEBDL-1080p][EAC3 5.1][h264]-GROUP.mkv` |
| `Abbott Elementary (2021) - S04E09 - TBD [WEBDL-1080p][EAC3 5.1][h264]-GROUP.mkv` | `Abbott Elementary (2021) - S04E09 - Strike [WEBDL-1080p][EAC3 5.1][h264]-GROUP.mkv` |
| `Abbott Elementary (2021) - S04E11 - [WEBDL-1080p][EAC3 5.1][h264]-GROUP - TBA.mkv` | `Abbott Elementary (2021) - S04E11 - Ava vs. Superintendent [WEBDL-1080p][EAC3 5.1][h264]-GROUP.mkv` |
| `Abbott Elementary (2021) - S04E10 - Breakthrough [WEBDL-1080p][EAC3 5.1][h264]-GROUP.mkv` | Unchanged: The file name has no temporary episode title |
