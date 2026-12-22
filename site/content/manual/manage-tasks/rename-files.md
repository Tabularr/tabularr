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

You never pick this task yourself. The *Bulk Rename* dialog starts it when you press *Rename*, and *Undo Rename* or *Undo Move* on a run of this task or of another task that renames or moves files starts it again to put the names and the folders back, except *Undo Move* on a run of {task:61183c70} or {task:70f261a3}, which starts a {task:61183c70} run. This page explains what the run does with the names the dialog previewed.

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
3. It checks the new name: it must not be empty, must have no slash, and must not start with a dot when the old name did not, because that would hide the file on Linux. On Windows it must have no backslash either, while on Linux and macOS a backslash is part of the name.
4. A new name equal to the current one leaves the file as it is. A name that differs only in letter case counts as a rename.
5. With *Rename Sidecars* on, it finds the files beside each video whose names start with the video's name, such as `Movie.en.srt` or `Movie-poster.jpg`, and swaps the old part of their name for the new one. On a drive that ignores letter case, as Windows and macOS drives usually do, a name in other letters, such as `MOVIE.en.srt`, counts too, while on a drive that tells letter case apart it is another file and stays. A file the plan renames on its own gets the name the plan gives it.
6. It shortens a name that is too long for the folder if *Long Name Handling* says so, leaving room for the longest sidecar.
7. When another file already has the name, the file is skipped. A file of the same rename that gives the name up is renamed first, so names that move along, such as episode 1 to 2 and 2 to 3, all land. Files that get each other's names, such as 1 to 2 and 2 to 1, are renamed in one step, as [Files that trade names](#files-that-trade-names) says. In *List* mode with *Auto Resolve Conflicting Names* on, a file whose new name another file keeps takes the first free numbered name instead. A numbered name that is too long is shortened in its title, in front of the number, so it keeps the number. When the title cannot be cut short enough, the file is skipped with "The new name is too long".
8. It writes the file's move down for *Undo Rename*, renames the file, and then renames its sidecars. It writes the moves of its next 64 files down together before it renames the first of them, each file's sidecars first, with one write to the disk, so a run that stops in the middle leaves *Undo Rename* every file it renamed. When it cannot write the move down, such as when the disk that holds Tabularr's data folder is full, the file keeps its name and the result says so. When the rename itself fails, the move is taken out of the list again, so *Undo Rename* never lists a rename that was not made. *Details* in the task monitor lists each sidecar under its video by its new name, with its old name when you point at it, and a long name wraps onto more lines there.
9. A video whose new name has another episode number moves to [that episode](/manual/media-table/episode-orders#why-a-series-can-have-the-wrong-episodes) in Tabularr.
10. If you checked *Ask Connections to Rescan* in the dialog, it asks the connections that cover the renamed titles to rescan them when the run ends.

### Undo

*Undo Rename* on the run's row of the {page:Tasks}, or in the run's *Run Info* panel, starts one more run of this task that gives each file its previous name back, newest rename first, with each sidecar going back along with its video. After {task:3b3ffe32}, a file also goes back to the season folder it came from, with its own folders and its lines in Tabularr's *.plexmatch*, and with the subtitles that a later run of that task carried on to it, and {task:6f3d725e} puts its watch history back. After {task:edf12298} renamed a title folder with *Rename Title Folders* on, each file gets its name back in the renamed folder, which keeps its new name. After {task:1cd7fc9a}, *Undo Move* moves each episode back to its series folder, and removes a season folder it leaves empty only when that run made the folder. After {task:180674e4}, a file whose earlier name is longer than a file name can be in its folder keeps its shorter name, and its row says which name and how long it is. A file renamed or moved since is skipped with "The file is no longer at the name the rename gave it", and so is a file whose old name another file now has. When Tabularr's database does not answer about one of the files, *Undo Rename* starts nothing and says that the database reported an error, because putting back the other names alone would leave the run half undone. Press it again once the database answers. *Undo Rename* works as long as the run's file list is kept, until {setting:tasks.prune.age_days} clears it.

A rename moves no file to [the trash](../tasks/trash.md). Each file's [File History](../tasks/file-history.md) shows it as *Renamed*.

## What it needs

<!-- task:needs ee3206ea -->

The files have to be in the library, because the dialog builds its plan from library records. *Template* mode fills in the values the library holds for each file, so the more the scan and your connections know about a file, the fuller its name.

## Options

<!-- task:options ee3206ea -->

The run's choices come from the dialog, not from *Run Task*. *Rename Sidecars*, *Preserve Subtitle Tags*, *Keep Original Extensions*, and *Auto Resolve Conflicting Names* sit under the preview, beside *Ask Connections to Rescan*. The dialog remembers *Rename Sidecars* for next time.

*Keep Original Extensions* gives each name of a *List* the extension the file has now. An extension you type is replaced, and any other text after a dot stays, so `Mr. Robot` for an MKV file becomes `Mr. Robot.mkv`.

### Long Name Handling

*File Naming Setting* follows {setting:library.long_names}. *Refuse* skips a file whose new name is too long, and the other two choices shorten the title part of the name until it fits. An undo always restores the exact old name and never shortens it.

## What it skips

<!-- task:skips ee3206ea -->

A skipped file keeps its name, and the run goes on with the rest.

In *Template* mode, a file of a title whose only match is one TMDB or TVDB found by searching its folder name keeps its name, because a template would fill in that guess. The dialog shows why on the file's row in place of a new name. Confirm the match in *Metadata Matches*, in the *Edit* menu of the title's right-click menu, and the file is renamed like any other.

## What overrides it

<!-- task:overrides ee3206ea -->

The dialog's *Skip Files in Use* box is the only run option the task takes, and it starts from {setting:tasks.default_check_file_use}. With it on, a file another program is writing is left alone. {setting:library_read_only} refuses every rename while the library is read only.

## Pitfalls and quirks

### Sidecars follow only by name

A sidecar is renamed with its video when its name starts with the video's whole name followed by a dot, a dash, an underscore, or a space. A subtitle named after an older release of the video, or a different spelling of it, keeps its own name. A disc image, an ISO or IMG file, has sidecars of its own as a video does, and is never renamed as the sidecar of a video of the same name.

### A taken sidecar name stops the video

When a sidecar's new name is taken, the video is skipped too, with "The sidecar name … is taken", so the two never end up with different names. Move or rename the file that has the name, and run the rename again.

### Undo goes away with the run's file list

*Undo Rename* reads the list of moves the run kept. Once {setting:tasks.prune.age_days} clears the run's history, the button is still there but says the list is gone.

### A file can wait for its Detailed MediaInfo

A rename by a template with a MediaInfo audio codec, audio channels, or dynamic range token names the file from that field. A library scan that finds more than 100 new files reads them with a fast MediaInfo read, which can leave the commercial name of a DTS, TrueHD, or Dolby Digital track empty, so this task checks each file before it acts on it. A file whose stored values a detailed read could change is left out, with a line that says why, until {task:344efb6d} has read it. A run that a trigger started reads the file in detail itself and then acts on it. A run you started that left files out this way offers *Read Detailed MediaInfo and Run Again* on the {page:Tasks} and in [the task monitor](../tasks/task-monitor.md), which reads those files in detail and runs the task on them again. A file with only AAC, Opus, or FLAC audio never waits for an audio codec token, and a rename that uses no such token never waits at all. The page of {task:344efb6d} has the whole rule.

### Folders beside a video

While *Rename Sidecars* is on, a folder with the video's name and `.trickplay` after it, where Jellyfin keeps its seek previews, and a folder with the video's name inside `Subs` are renamed with the video, as {task:3b3ffe32} renames them. [Folders beside a video](../rename-tasks/rename-from-template.md#folders-beside-a-video) on the page of {task:edf12298} says when such a folder keeps its name.

### Files that trade names

Two files can each get the name that the other one has, and three or more can pass their names on in a ring. The task puts one of the videos, and the subtitles and other files beside it, in a hidden folder beside it for a moment, renames the others, and then gives that one its new name. The hidden folder has a name that ends in `.trading-names`, and it is gone when the files have their names. Each file is renamed once in its [File History](/manual/tasks/file-history), and *Undo Rename* gives every file its old name back the same way. With *Rename Sidecars* off, the videos alone get their new names, so each subtitle then stands beside the other video.

When one of the files cannot be renamed, such as one that another program holds open, a protected file, or one whose new name is too long, every file of the ring keeps its name. The task lists each of them with "It would trade file names with …, which cannot be renamed" and the reason.

{task:c5a94e17} finishes the trade when the run stops in the middle of it.

Jellyfin then finds another file at each path, so about a minute after the trade it deletes the seek previews of those videos, which it keeps in their `.trickplay` folders. It makes them again the next time its scheduled task Generate Trickplay Images runs, which is every night at 03:00 unless you changed it.

### What Sonarr and Radarr keep for a renamed file

Sonarr and Radarr keep a file's quality, languages, and release group under its file name, and would read them from the new file name after a rename. This task gives them back, so a file you rename from `Show - S01E01 [Bluray-1080p]-GROUP.mkv` to `Show - S01E01.mkv` is still a Bluray-1080p file of that group in Sonarr. What the new file name says counts in place of what Sonarr had. In Sonarr, a file whose new name has another episode number goes to that episode, and one whose new name has no episode number stays on its episode. It needs no permission in the connection, and with *Ask Connections to Rescan* off the details stay with the file too. *Undo Rename* gives each file the details it had in Sonarr, Radarr, or Lidarr before the rename, together with its old file name, unless you or Sonarr changed them after the rename, which then stay.

When Sonarr or Radarr does not answer, the files are renamed all the same, and {task:c5a94e17} gives the details back once it does.

### A run stopped between a video and its subtitles

The task renames the video first and its subtitles, NFO file, and pictures after it. When Tabularr or the computer stops in between, {task:c5a94e17} gives those files the video's new name by itself within a minute, and *Undo Rename* of the stopped run puts them back with the video. [A run stopped between a video and its subtitles](../rename-tasks/rename-from-template.md#a-run-stopped-between-a-video-and-its-subtitles) on the page of {task:edf12298} says what happens to a file that another program holds open or whose new name is taken.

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
