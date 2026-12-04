---
title: Rename Files
description: Rename Files carries out the renames you build in the rename dialog, renames each video's subtitles and other sidecars with it, and can undo the whole run.
order: 10
covers:
  - task:ee3206ea
  - src/Tasks/User/Manage/RenameFiles.php
  - src/Tasks/Plans/RenamePlan.php
  - src/Library/Rename/SidecarFiles.php
  - src/Tasks/User/Rename/RenameUndoLauncher.php
help:
  - task:ee3206ea
  - dialog:rename
  - dialog:bulk-rename
---

## When to use it

You never pick this task yourself. The *Bulk Rename* dialog starts it when you press *Rename*, and *Undo Rename* starts it again to put the names back. This page explains what the run does with the names the dialog previewed.

## What it does

Renaming one file is a click, but renaming a whole season by hand is a chore. The *Bulk Rename* dialog builds every new name at once, for at most 5,000 selected files, in one of four modes, and shows them beside the old ones before anything changes:

| Mode | Builds each name from |
|---|---|
| *Rules* | The current name, through find and replace, prefixes, numbering, case, and cleanup rules |
| *List* | A list of names you paste, one per line, in the order of the files |
| *Template* | A Sonarr-style template filled from the library, as {task:edf12298} does |
| *Edit* | Edits you make by hand in the preview, replayed on each name |

Open it from the right-click menu: *Rename…* on one file, *Rename Selected Files…* on a selection, or *Rename Files Inside…* on a folder. *Rename* hands the names to this task, which renames each file in its folder.

## How it works

<!-- task:summary ee3206ea -->

1. The run takes the dialog's plan: the files, the mode, and the rules, template, list, or edits. For *Rules*, *Template*, and *Edit*, it works out each name again from the file's current name, so it writes what the preview showed even if the preview was a moment old.
2. It skips a file that is no longer where the plan found it.
3. It checks the new name: it must not be empty, must have no slash, and must not start with a dot when the old name did not, because that would hide the file on Linux.
4. A new name equal to the current one leaves the file as it is. A name that differs only in letter case counts as a rename.
5. With *Rename Sidecars* on, it finds the files beside each video whose names start with the video's name, such as `Movie.en.srt` or `Movie-poster.jpg`, and swaps the old part of their name for the new one. A file the plan renames on its own gets the name the plan gives it.
6. It shortens a name that is too long for the folder if *Long Name Handling* says so, leaving room for the longest sidecar.
7. When another file already has the name, the file is skipped. A file of the same rename that gives the name up is renamed first, so names that move along, such as episode 1 to 2 and 2 to 3, all land. Files that trade names in a circle, such as 1 to 2 and 2 to 1, are marked in the dialog, and *Rename* stays off until one of them gets a name no file has. In *List* mode with *Auto Resolve Conflicting Names* on, it takes the first free numbered name instead. A numbered name that is too long is shortened in its title, in front of the number, so it keeps the number. When the title cannot be cut short enough, the file is skipped with "The new name is too long".
8. It writes the file's move down for *Undo Rename*, renames the file, and then renames its sidecars. When it cannot write the move down, such as when the disk that holds Tabularr's data folder is full, the file keeps its name and the result says so. When the rename itself fails, the move is taken out of the list again, so *Undo Rename* never lists a rename that was not made. *Details* in the task monitor lists each sidecar under its video by its new name, with its old name when you point at it, and a long name wraps onto more lines there.
9. If you checked *Ask Connections to Rescan* in the dialog, it asks the connections that cover the renamed titles to rescan them when the run ends.

### Undo

*Undo Rename* on the run's row of the {page:Tasks}, or in the run's *Run Info* panel, starts one more run of this task that gives each file its previous name back, newest rename first, with each sidecar going back along with its video. After {task:3b3ffe32}, a file also goes back to the season folder it came from, with its own folders and its lines in Tabularr's *.plexmatch*, and with the subtitles that a later run of that task carried on to it, and {task:6f3d725e} puts its watch history back. A file renamed or moved since is skipped with "The file is no longer at the name the rename gave it", and so is a file whose old name another file now has. When Tabularr's database does not answer about one of the files, *Undo Rename* starts nothing and says that the database reported an error, because putting back the other names alone would leave the run half undone. Press it again once the database answers. *Undo Rename* works as long as the run's file list is kept, until {setting:tasks.prune.age_days} clears it.

A rename moves no file to [the trash](/manual/tasks/trash). Each file's [File History](/manual/tasks/file-history) shows it as *Renamed*.

## What it needs

<!-- task:needs ee3206ea -->

The files have to be in the library, because the dialog builds its plan from library records. *Template* mode fills in the values the library holds for each file, so the more the scan and your connections know about a file, the fuller its name.

## Options

<!-- task:options ee3206ea -->

The run's choices come from the dialog, not from *Run Task*. *Rename Sidecars*, *Preserve Subtitle Tags*, *Keep Original Extensions*, and *Auto Resolve Conflicting Names* sit under the preview, beside *Ask Connections to Rescan*. The dialog remembers *Rename Sidecars* for next time.

### Long Name Handling

*File Naming Setting* follows {setting:library.long_names}. *Refuse* skips a file whose new name is too long, and the other two choices shorten the title part of the name until it fits. An undo always restores the exact old name and never shortens it.

## What it skips

<!-- task:skips ee3206ea -->

A skipped file keeps its name, and the run goes on with the rest.

## What overrides it

<!-- task:overrides ee3206ea -->

The dialog's *Skip Files in Use* box is the only run option the task takes, and it starts from {setting:tasks.default_check_file_use}. With it on, a file another program is writing is left alone. {setting:library_read_only} refuses every rename while the library is read only.

## Pitfalls and quirks

### Sidecars follow only by name

A sidecar is renamed with its video when its name starts with the video's whole name followed by a dot, a dash, an underscore, or a space. A subtitle named after an older release of the video, or a different spelling of it, keeps its own name.

### A taken sidecar name stops the video

When a sidecar's new name is taken, the video is skipped too, with "The sidecar name … is taken", so the two never end up with different names. Move or rename the file that has the name, and run the rename again.

### Undo goes away with the run's file list

*Undo Rename* reads the list of moves the run kept. Once {setting:tasks.prune.age_days} clears the run's history, the button is still there but says the list is gone.

### A file can wait for its Detailed MediaInfo

A rename by a template with a MediaInfo audio codec, audio channels, or dynamic range token names the file from that field. A library scan that finds more than 100 new files reads them with a fast MediaInfo read, which can leave the commercial name of a DTS, TrueHD, or Dolby Digital track empty, so this task checks each file before it acts on it. A file whose stored values a detailed read could change is left out, with a line that says why, until {task:344efb6d} has read it. A run that a trigger started reads the file in detail itself and then acts on it. A run you started that left files out this way offers *Read Detailed MediaInfo and Run Again* on the {page:Tasks} and in [the task monitor](/manual/tasks/task-monitor), which reads those files in detail and runs the task on them again. A file with only AAC, Opus, or FLAC audio never waits for an audio codec token, and a rename that uses no such token never waits at all. The page of {task:344efb6d} has the whole rule.

### Folders beside a video

A folder with the video's name and `.trickplay` after it, where Jellyfin keeps its seek previews, is renamed with the video while *Rename Sidecars* is on, and so is a folder with the video's name inside `Subs`, such as `Subs/Lanternfish - S02E01 - Deep Water`, as {task:3b3ffe32} renames them. A folder that two videos with the same name share, such as an `.mkv` and an `.mp4`, stays. A folder is renamed completely or not at all, so one that a program has a file open in keeps its name until a later run can rename it. On Windows, a folder inside `Subs` keeps its name when the video's new name ends in a dot or a space, because Windows keeps no folder name that ends in one.

### A run stopped between a video and its subtitles

The task renames the video first and its subtitles, NFO file, and pictures after it. When Tabularr or the computer stops in between, the video already has its new name and the files beside it still have the old one. Tabularr writes those files down before it renames the video, so the next run of any task that changes files gives each of them the video's new name before it starts on its own files. A file whose new name another file already has keeps its name, because nothing is overwritten. A file that another program holds open, or a file on a network share that is away at that moment, keeps its old name until a later run can move it, and the log of the first run that cannot move it names the file and says why. When Tabularr still cannot move it after 30 days, it stops trying, and the log of that run names each file it leaves at the old name. Tabularr also changes the names in its library, so the next library scan has nothing to correct. With *Ask Connections to Rescan* on, that run asks the media servers to read the folder, as a finished rename does. A run that starts while another run moves those files leaves them out of its own files and says so in its log, and a dry run names each move the real run would make first, in its log, and changes nothing. *Undo Rename* of the stopped run puts these files back with the video too, also when you press it before another run moved them.

## Examples

*Rules* mode replacing each `.` with a space, run on the video alone with *Rename Sidecars* on. The rules change the name before its extension, and the subtitles follow the video with their language tags kept.

| Before | After |
|---|---|
| `The.Bear.S02E06.Fishes.mkv` | `The Bear S02E06 Fishes.mkv` |
| `The.Bear.S02E06.Fishes.en.srt` | `The Bear S02E06 Fishes.en.srt` |
| `The.Bear.S02E06.Fishes.en.forced.srt` | `The Bear S02E06 Fishes.en.forced.srt` |

*Undo Rename* on that run.

| Before | After |
|---|---|
| `The Bear S02E06 Fishes.mkv` | `The.Bear.S02E06.Fishes.mkv` |
| `The Bear S02E06 Fishes.en.srt` | `The.Bear.S02E06.Fishes.en.srt` |
| `The Bear S02E06 Fishes.en.forced.srt` | `The.Bear.S02E06.Fishes.en.forced.srt` |
