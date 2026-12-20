---
title: Rename Files in Media Manager
description: Rename Files in Media Manager gives each file the name Sonarr or Radarr suggests for it, after a rescan, so a file changed by a task carries the name its new contents call for.
order: 4
covers:
  - task:cff71ed8
  - src/Tasks/User/Rename/RenameFilesInMediaManager.php
  - src/Tasks/User/Rename/AbstractMediaManagerRename.php
  - src/Tasks/User/Rename/MediaManagerRenameLauncher.php
help:
  - task:cff71ed8
---

## When to use it

Use it when Sonarr or Radarr would now name a file differently, such as after a task converted it or after you changed the naming format there. The names come from Sonarr or Radarr, so they match what those apps would write on their next import.

## What it does

Sonarr and Radarr name a file when they import it, from their naming format and what they know about the file. A file changed after that keeps its old name: an episode converted from x264 to x265 still says `[x264]`, and a film whose dub was removed still lists the dub's language. Their own rename screen fixes one title at a time, and only for the files they have read again.

The task asks Sonarr or Radarr to rescan each title, waits for the rescan, reads the names they suggest, and renames each file whose name differs. Sonarr or Radarr does the renaming itself, so their records are right straight away.

## How it works

<!-- task:summary cff71ed8 -->

1. It works one title at a time. For each title it finds the Sonarr or Radarr connection whose root folder holds the title folder, and the title there.
2. With *Rescan Titles First* on, it asks Sonarr or Radarr to rescan the title and waits up to 10 minutes for the rescan to finish. A dry run rescans too, so the names it shows are current.
3. It reads the title's rename preview: the files Sonarr or Radarr would rename, and the name each would get.
4. With *Rescan Titles First* on, it checks each file against what Sonarr or Radarr has on record. The size must match the file on disk, and the audio and subtitle languages must match the file's media information. Sonarr and Radarr read a file again only when its size changes, so after an edit that kept the size they still list the old languages, and the name they suggest is out of date. Such a file is skipped, with the languages they still list.
5. A file with no suggestion already has the name Sonarr or Radarr would give it. A suggestion that leads outside the title folder, such as one that climbs out with `..` or names a drive, is skipped, and the file keeps its name. A file that still has the shorter name {task:180674e4} gave it is skipped too, unless *Rename Shortened Files* is on, so Sonarr or Radarr is not asked to give it its long name back.
6. It fits the suggested name under *Long Name Handling*, and applies *Replace Special Characters in Filenames* and *Remove Repeated Year*.
7. It renames each file. When the suggested name is used as it is, Sonarr or Radarr renames the file with its own rename command, and the task waits until the new name appears on disk. When the task changed the name, it renames the file itself and asks Sonarr or Radarr to rescan the title once the batch ends.
8. A file of one part of an episode split in two, whose file name ends in a part ending such as ` - part1`, ` pt2`, or `.cd1`, keeps its ending, because Sonarr leaves it out of the name it suggests. The task writes Sonarr's name with the file's own ending itself, and the other part, which Sonarr does not manage and so suggests no name for, gets the first part's new name with its own ending, so Plex still shows the two as one episode. A rename you start in Sonarr itself leaves the ending out.
9. Files beside the video that Sonarr or Radarr does not track, such as a subtitle you added, are renamed to match the video. Such a file is never a file of its own in a run of this task, because it goes along with its video, and the task monitor lists the ones Tabularr renamed under the video, in a row called *Sidecars*. A dry run lists every sidecar under the video's old name in that row, those Sonarr or Radarr renames itself too, because each one ends under the new name either way. Sonarr and Radarr give a subtitle they track a file name of their own format, such as `.2.en.srt` for a second English subtitle named `.en.2.srt`, and Tabularr's library lists it under that file name when the run ends.
10. A file whose new name has another episode number moves to [that episode](/manual/media-table/episode-orders#why-a-series-can-have-the-wrong-episodes) in Tabularr as it is renamed, so the next scan has nothing to change.

### Undo

*Undo Rename* in the task monitor gives every file the run renamed its old name back, its subtitles and other sidecars included. Tabularr renames the files on the disk and asks Sonarr or Radarr to rescan each title, so they learn the old names there. Sonarr then has each file on the episode that its old name gives, so a run that [Reorder Files](/manual/media-table/episode-orders#reorder-files) started is undone in Sonarr too. Each file's [File History](/manual/tasks/file-history) shows it as *Renamed*, with the old name on the version before. Nothing goes to [the trash](/manual/tasks/trash).

### Files that trade names

Two files can each get the name that the other one has, as when you swap two episodes in [Reorder Files](/manual/media-table/episode-orders#reorder-files), and three or more can pass their names on in a ring. Sonarr and Radarr rename no file to a name that another file has. The task therefore puts one of the files in a hidden folder beside it for a moment, has Sonarr or Radarr rename the others, and then that one. Each file is renamed once, so its history in Sonarr and in Tabularr shows one rename.

The hidden folder has a name that ends in `.trading-names`, and a file in it has a dot in front of its name, so no app takes it for an episode. It is gone when the files have their names. While Sonarr moves files to other episodes, their subtitles and other sidecars wait in such a folder as well, because Sonarr deletes the ones it knows of when it moves an episode file. They also wait while Sonarr renames files to the numbers of other episodes, because with each rename Sonarr also renames every subtitle it knows of after the file of the episode that the subtitle's name gives, and that would be another file then.

When a file that gets no new name in the run has the name, both files keep their names, and the task lists the file with "Another file is named …, so both files keep their names". The same holds for every file of a ring when one of them cannot be renamed. Rename or remove the other file, and run the task again.

When Sonarr or Radarr does not answer in the middle of a trade, the task lists the files with "The rename did not finish" and the cause, and each file keeps its old name, unless one of them has its new name already. Then Tabularr gives the others their new names itself, and asks Sonarr or Radarr for a library scan of the title.

## What it needs

<!-- task:needs cff71ed8 -->

It needs a Sonarr connection for series or a Radarr connection for movies, with a root folder that holds the title, and the title added there. Tabularr renames files only through Sonarr and Radarr, so an album in Lidarr is skipped, although Lidarr suggests file names too.

## Options

<!-- task:options cff71ed8 -->

### Rescan Titles First

Leave it on unless you know Sonarr or Radarr have read every file since it last changed. When it is off, the names come from what they knew before and the size and language check is skipped, so a file whose languages changed can get a name that lists the old ones.

### Replace Special Characters in Filenames and Remove Repeated Year

With either one on, Tabularr renames the file instead of Sonarr or Radarr, because their rename command cannot be given a name. They learn the new name from the rescan after the batch.

### Long Name Handling

*File Naming Setting* follows {setting:library.long_names}. When a name has to be shortened, Tabularr renames the file itself, as with the two options above.

### Rename Shortened Files

{task:180674e4} gives a file a shorter name so that a Windows computer can open it, and Sonarr or Radarr would usually suggest the long name again. While this option is off, which it starts as, such a file is skipped with a reason that says so, and its row names the name it had before. A file that anything else has renamed since is no longer a shortened file, and is renamed as usual. Turn it on when you want the names Sonarr or Radarr suggests back, such as after you moved the library to a computer that takes long paths.

### Chosen Episodes

[Reorder Files](/manual/media-table/episode-orders#reorder-files) on an Episode Matching card fills this option in, and it never shows in the task's options. It names the episode chosen for each file of a series Sonarr manages. Before reading the names, the task has Sonarr move every one of those files to its chosen episode in one step, the way Sonarr's Manage Episodes does, which keeps each file where it is. Files chosen as the parts of one episode get the endings ` - part1` and ` - part2`, and Sonarr manages part 1. When the run ends, Tabularr puts each moved file on its new episode and reads the series from Sonarr again. When Sonarr does not move the files, the task renames none of the series' files. While Rename Episodes is unchecked in Sonarr's Media Management settings, Sonarr moves the files and keeps their names.

## What it skips

<!-- task:skips cff71ed8 -->

A title whose rescan or rename preview fails skips every one of its files, and the next title goes on.

## What overrides it

<!-- task:overrides cff71ed8 -->

*Skip Processed Files* starts off, so every run asks for fresh names. *Rename in Media Managers* is hidden, because this task is that rename.

Other tasks start this one when their *Rename in Media Managers* box is on, and {setting:tasks.default_rename_in_media_manager} sets that box for every run. When such a run finishes a title, it queues a run of this task for the title's changed files, with *Rescan Titles First* on.

## Pitfalls and quirks

### A relabeled language leaves the file skipped

A track edit that only changes a language keeps the file's size, so Sonarr and Radarr never read the file again, and it is skipped with "The suggested name is out of date" on every run. Change the language in Sonarr or Radarr's own file editor, or run {task:1d5e6e3f}, then run this task.

### The rename can finish after the run gives up

A busy Sonarr can take longer than the task waits. The file is then skipped with "The rename did not finish", and Sonarr may still rename it a moment later. Scan the folder to see the name it ended up with. The subtitles and other files beside it that Sonarr does not track keep the old name until then, or wait in a hidden folder when the file gets another episode's number, and {task:c5a94e17} gives them the video's new name once Sonarr renamed it. The same holds when Sonarr reports the rename done but this computer does not show the new name yet, as a network share on another computer can show the old name for a while: the file is listed with "The media manager reported the rename complete, but the file is missing", and {task:c5a94e17} brings the files beside it along once the new name shows.

### Folders beside a video

Sonarr and Radarr leave a folder with the video's name and `.trickplay` after it, where Jellyfin keeps its seek previews, and a folder with the video's name inside `Subs`, such as `Subs/Lanternfish - S02E01 - Deep Water`, where they are, so Tabularr renames each of them after the video, as {task:3b3ffe32} does. A folder that two videos with the same name share, such as an `.mkv` and an `.mp4`, stays. Tabularr's library follows the subtitles and other files that Sonarr or Radarr renamed itself to their new names, so the next library scan counts none of them as missing.

### A run stopped while files trade names

When Tabularr or the computer stops while a file waits in the hidden folder, {task:c5a94e17} gives every file a name of its own by itself within a minute: the new name where the trade had begun, and the old one where it had not. Subtitles and other sidecars go with their videos. While Sonarr or Radarr still has the rename in its queue, Tabularr waits for it. Until then the file does not show in Sonarr, Radarr, or a media server. Sonarr or Radarr is then asked for a library scan of the title, so it lists each file once.

### A run stopped between a video and its subtitles

Tabularr renames the files beside the video that Sonarr or Radarr does not track after the video. When Tabularr or the computer stops in between, {task:c5a94e17} gives those files the video's new name by itself within a minute. [A run stopped between a video and its subtitles](/manual/rename-tasks/rename-from-template#a-run-stopped-between-a-video-and-its-subtitles) on the page of {task:edf12298} says what happens to a file that another program holds open or whose new name is taken.

## Examples

A title in Sonarr whose naming format writes the codec, after one episode was converted to HEVC.

| Before | Suggested by Sonarr | After |
|---|---|---|
| `Andor (2022) - S01E01 - Kassa [WEBDL-1080p][EAC3 5.1][x264]-GRP.mkv` | `Andor (2022) - S01E01 - Kassa [WEBDL-1080p][EAC3 5.1][x265]-GRP.mkv` | `Andor (2022) - S01E01 - Kassa [WEBDL-1080p][EAC3 5.1][x265]-GRP.mkv` |
| `Andor (2022) - S01E02 - That Would Be Me [WEBDL-1080p][EAC3 5.1][x264]-GRP.mkv` | none | Unchanged: Sonarr's file naming format already matches this file |

The same title with *Remove Repeated Year* on, where Sonarr's format writes the year twice. Tabularr writes the name, and Sonarr rescans the title after.

| Suggested by Sonarr | After |
|---|---|
| `Andor (2022) (2022) - S01E03 - Reckoning [WEBDL-1080p].mkv` | `Andor (2022) - S01E03 - Reckoning [WEBDL-1080p].mkv` |
