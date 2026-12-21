---
title: Rename from Template
description: Rename from Template rebuilds each file's name from what the library knows about it, through the Naming Formats on the File Naming settings page or a Sonarr-style template you choose, so a whole library can share one naming scheme.
order: 2
covers:
  - task:edf12298
  - src/Tasks/User/Rename/RenameFromTemplate.php
  - src/Tasks/User/Manage/RenameFiles.php
  - src/Library/Rename/FilenameTemplateEngine.php
  - src/Library/Rename/TemplateContextLoader.php
  - src/Library/Rename/NamingFormats.php
help:
  - task:edf12298
---

## When to use it

Use it when the names in a folder or a library came from many sources and you want them all in one scheme, on a schedule or from the command line rather than in the *Bulk Rename* dialog. It writes the same names the dialog's *Template* mode previews.

## What it does

A library fills up from downloads, rips, and copies, and each names its files its own way. Sonarr and Radarr rename the files they imported to their own format, and this task renames any file of the library to a format you write.

The task builds each file's name from a template written the way Sonarr and Radarr write theirs, such as `{Series Title} - S{season:00}E{episode:00} - {Episode Title}`. The values come from the library: the titles and numbers the scan and your connections stored, the release facts read from the old name, and the media information. A release name such as `Severance.S01E04.The.You.You.Are.2160p.ATVP.WEB-DL.DDP5.1.Atmos.DV.HDR.H.265-GROUP.mkv` becomes `Severance (2022) - S01E04 - The You You Are [WEBDL-2160p]-GROUP.mkv`.

## How it works

<!-- task:summary edf12298 -->

1. Before it reads any file, the run takes its template. With neither *Template Preset* nor *Filename Template* set, which is how the task starts, an episode is named with the episode format of its series and a movie with the *Standard Movie Format* of [Naming Formats](/manual/settings/file-naming#naming-formats), and a file that is neither, such as a music file, keeps its name. [The format of an episode](#the-format-of-an-episode) says which format a series takes. A preset or a typed template names every file with itself instead, and the two cannot be set together. A preset saved in another mode than *Template* is refused.
2. A file with no library record is skipped with "The file is not in the library".
3. It loads every file's values once for the whole run: the title, the season and episode numbers, the episode title, the release facts, and the media information. Right before it renames a file it reads that file's values again, so a file that a read of Sonarr put on another episode meanwhile gets the name of that episode.
4. For each file it fills in the template. A token with no value takes the text wrapped around it along, such as the brackets of `{[Quality Full]}`. A file is skipped when the template names a season or an episode number the file has none for, or when every token comes out empty.
5. It cleans each value as Sonarr cleans a name. A colon becomes a dash, a question mark an exclamation mark, an asterisk a dash, and a slash a plus sign, and `<`, `>`, `|`, and `"` are removed. An episode's title first loses the question marks, dots, and spaces at its end. Empty brackets and doubled separators are dropped, and the file keeps its extension.
6. It shortens the name to fit the folder if *Long Name Handling* says so, then renames the file. When another file already has the new name, the file is skipped. A file of the same run that gives the name up is renamed first, so names that move along, such as episode 1 to 2, 2 to 3, and 3 to 4 after a renumbering, all land. Files that get each other's names, such as 1 to 2 and 2 to 1, are renamed in one step, as [Files that trade names](/manual/manage-tasks/rename-files#files-that-trade-names) says.
7. Each rename is recorded for *Undo Rename*, and the file keeps its history and its library record under the new name.

A video's subtitles and other sidecars, such as its `.nfo` and its pictures, are renamed with it, as in the *Bulk Rename* dialog's *Template* mode with *Rename Sidecars* on. A sidecar is never a file of its own in a run of this task, because it goes along with its video, so the task monitor lists it under its video and never as a file the run could not find.

### The format of an episode

A run with no template of its own names each episode with the format Sonarr would use, which the *Series Type* of the series in Sonarr decides:

| Series Type in Sonarr | Format |
|---|---|
| Standard | *Standard Episode Format* |
| Daily | *Daily Episode Format*, and *Standard Episode Format* for a special |
| Anime | *Anime Episode Format*, and *Standard Episode Format* for a file with an episode Sonarr has no absolute number for, such as a special |

A series that no Sonarr manages takes the *Standard Episode Format*. When two Sonarr connections manage the same series, the one whose root folder holds the file decides. Tabularr reads the types by itself. When it has not read the type of a series yet, the run asks Sonarr for it first, and if Sonarr does not answer, the files of that series are skipped and keep their names.

### Undo

*Undo Rename* on the run's row of the {page:Tasks}, or in the run's *Run Info* panel, gives every renamed file its previous name back in one run of {task:ee3206ea}. It works as long as the run's file list is kept. A file renamed or moved since is skipped, and so is a file whose old name another file now has.

A rename moves no file to [the trash](/manual/tasks/trash). The file's [File History](/manual/tasks/file-history) shows it *Renamed*, with the old name on the version before.

## What it needs

<!-- task:needs edf12298 -->

The values come from the library, so a file needs a library record, and the more the library knows about it, the fuller its name. The values come from these places:

- Titles and episode titles come from Sonarr, Radarr, or a media server sync.
- Episode numbers come from Sonarr for a file Sonarr has, whatever the file's name says, and from the name for every other file.
- Media information tokens, such as `{MediaInfo VideoCodec}`, come from a scan that read the file.

Release facts such as `{Quality Full}` and `{Release Group}` are read from the name when the file is first scanned, so they are still there after a rename drops them from the name.

## Options

<!-- task:options edf12298 -->

### Template Preset and Filename Template

Leave both empty to name each file with the [Naming Formats](/manual/settings/file-naming#naming-formats), which follow Sonarr and Radarr when they are *Automatic*. A preset is a template saved from the *Bulk Rename* dialog in *Template* mode. Four come with Tabularr, based on the TRaSH guides: TRaSH Standard, TRaSH Daily, TRaSH Anime, and TRaSH Movie. A preset also carries the dialog's rules, such as character cleanup, which the run applies after the template. *Filename Template* takes a template you type into the run instead, with no rules.

### Long Name Handling

*File Naming Setting* follows {setting:library.long_names}. *Refuse* skips a file whose new name is too long, and the other two choices shorten the title part of the name until it fits, never a tag or the episode number. The titles of a file that holds two or more episodes are shortened as Sonarr shortens them, where the first title ends, also when a title holds the word that joins them, such as the "and" of `Pride and Prejudice`, because the task knows the titles it wrote.

### Rename Title Folders

This option is in the *Advanced* section and starts off. Turned on, the run takes a title at a time, renames its files, and then renames the title folder with the *Series Folder Format* or the *Movie Folder Format*, by the rules of {task:dc7f9e6d}: a title that Sonarr or Radarr manages keeps its folder, a folder name kept on purpose stays, a folder or file already at the new name keeps the folder as it is, and the whole folder moves with every file in it. Every file of the title is checked for use first, and when one is in use, the whole title waits for a retry and none of its files is renamed. When another task is changing a file in the folder after the files are renamed, the folder waits for that file, up to {setting:tasks.file_lock_timeout_seconds}, and then keeps its name. Each file's result says what happened to its folder. *Undo Rename* gives the files their names back in the renamed folder, which keeps its new name.

## What it skips

<!-- task:skips edf12298 -->

The task does its renaming through {task:ee3206ea}, so it skips files for the same reasons, listed on [that task's page](/manual/manage-tasks/rename-files#what-it-skips). These are the ones a template leads to:

| Reason | When |
|---|---|
| The file is not in the library | No library scan has found the file yet, so the template has no title, season, or episode to fill in |
| No library record for this file | The file was in the library when the run started, but its record was gone by the time the task read the values for the template, so every token would render empty |
| A disc's own files keep their names | A file of a disc tree, such as a Blu-ray's `.m2ts` |
| An extra keeps its own name | A trailer, a featurette, or another extra |
| Each part of a multi-part film keeps its name | One part of a film split over files such as `cd1` and `cd2` |
| Each part of an episode in parts keeps its name | One part of an episode split over files such as `pt1` and `pt2`, because no token holds the part number, so both parts would take one name |
| The template cannot name a range of episodes | The file holds two or more episodes and no `E` or `x` stands right before `{episode}`. What the template needs follows the reason |
| The file's episodes are not numbered in a row | The file holds episodes with a gap between them, such as 1 and 3 |
| Air date is missing | The template has `{Air-Date}` and no episode number, as the *Daily Episode Format* has, and the library holds no air date for the file, such as for a file named by a date on which two episodes aired, until you choose its episode, as [a file named by its air date](#a-file-named-by-its-air-date) says |
| The file holds more than one episode, and this template would name it by the first air date alone | The template has `{Air-Date}` and prints no episode number, as the *Daily Episode Format* does. The name would hold only the first episode's date, as [a file named by its air date](#a-file-named-by-its-air-date) says |
| Season is missing, or Episode is missing | The template names the season or episode number and the library has none for the file, as for a film or a file in a work folder |
| No metadata resolved for this file | Every token renders empty |
| The template renders an empty name | The template renders only spaces and punctuation |
| This template includes a file path, a JSON document, or a calculated field | The template uses a field that cannot be part of a name |
| No Naming Format names this kind of file | The run uses the *Naming Formats*, and the file is neither an episode nor a movie, such as a music file or a file in a library of other videos |
| Sonarr did not say whether the series is Standard, Daily, or Anime | The run uses the *Naming Formats*, Tabularr has not read the type of the series yet, and Sonarr did not answer or did not find the series at its folder. The details say which. Run the task again once Sonarr answers, or after a *Scan & Update* of the folder |
| It would trade file names with …, which cannot be renamed | Files of the run would get each other's names, and one of them cannot be renamed, as while another program has it open. Every one of them keeps its name then. Why that file cannot be renamed follows the reason |

## What overrides it

<!-- task:overrides edf12298 -->

*Skip Processed Files* starts off, so every run names every file again. That way a file gets a fuller name once the library learns more about it.

*Ask Connections to Rescan* asks Sonarr, Radarr, Plex, Jellyfin, and Emby to rescan each renamed title, so they find the file under its new name.

## Pitfalls and quirks

### A double episode needs a letter before its number

A file that holds two or more episodes in a row is named as a range, the way Sonarr's Prefixed Range style writes it: `S{season:00}E{episode:00}` gives `S01E01-E02`, `{season}x{episode:00}` gives `1x01-x02`, and `{absolute:000}` gives `001-002`. The episode titles are joined with " + " in `{Episode Title}` and with "and" in `{Episode CleanTitle}`. The letter right before `{episode}` is repeated before the second number, so with a template such as `Episode {episode}` the file is skipped, with a note to put `E` or `x` there. A file whose episodes have a gap, such as 1 and 3, is skipped too, because no range can name them. A range always runs from the lowest episode to the highest.

### Absolute numbers out of a row skip the file

A template with `{absolute}` gives a double episode a range of absolute numbers too. When those numbers have a gap, or one of its episodes has none, the file is skipped with "The file's absolute numbers are not in a row." rather than named after its first episode alone. A template without `{absolute}` still renames it.

### A file named by its air date

The *Daily Episode Format* of Sonarr names an episode by the day it aired, such as `The Late Show (2015) - 2024-03-15 - Jane Doe.mkv`, with no episode number. A file that Sonarr has is on the episode Sonarr has it on, so this task names it like any other, and so is a file this task gave the name. In a series that Sonarr doesn't manage, Tabularr puts such a file on the episode that TVDB or TMDB lists on that date, in the episode order Tabularr numbers the series by, once that provider's episodes are fetched, so this task names it like any other too.

When two or more episodes aired on that date and the episode title after the date doesn't name one of them, Tabularr is not sure which episode the file holds, so its match is marked *Review*, and you choose its episode in [Choose Episodes](../media-table/episode-orders.md#choose-the-episodes). Until then this task skips the file with "Air date is missing" and it keeps its name. It does the same for a file whose date no episode of the series has.

A file that holds two or more episodes is skipped when the template names it by its air date alone, because the name would hold only the date of the first episode. Sonarr would then read the file as that one episode and count the others as missing. A template that also has the episode numbers, such as `S{season:00}E{episode:00} - {Air-Date}`, still renames such a file.

### A work folder has no episode numbers

A run on a folder outside the libraries, with `--outside-library`, gives each file a record but no season or episode number. A template that uses them skips such a file with "Season is missing" rather than naming it `Show - SE.mkv`. A template of titles alone still renames it.

### Unknown tokens stay in the name

A token Tabularr does not know, such as a misspelled `{Series Titel}`, is written as it is, braces and all. Try a template on one file with *Dry Run* first, or in the *Bulk Rename* dialog's preview.

### A file can wait for its Detailed MediaInfo

A template with a MediaInfo audio codec, audio channels, or dynamic range token, or with a `{group.field}` token for one of the fields a fast read can get wrong, names the file from that field. A library scan that finds more than 100 new files reads them with a fast MediaInfo read, which can leave the commercial name of a DTS, TrueHD, or Dolby Digital track empty, so this task checks each file before it acts on it. A file whose stored values a detailed read could change is left out, with a line that says why, until {task:344efb6d} has read it. A run that a trigger started reads the file in detail itself and then acts on it. A run you started that left files out this way offers *Read Detailed MediaInfo and Run Again* on the {page:Tasks} and in [the task monitor](/manual/tasks/task-monitor), which reads those files in detail and runs the task on them again. A file with only AAC, Opus, or FLAC audio never waits for an audio codec token, and a template with none of these tokens never waits at all. The page of {task:344efb6d} has the whole rule.

### Folders beside a video

A folder with the video's name and `.trickplay` after it, where Jellyfin keeps its seek previews, is renamed with the video, and so is a folder with the video's name inside `Subs`, such as `Subs/Lanternfish - S02E01 - Deep Water`, as {task:3b3ffe32} renames them. A folder that two videos with the same name share, such as an `.mkv` and an `.mp4`, stays. A folder is renamed completely or not at all, so one that a program has a file open in keeps its name until a later run can rename it. On Windows, a folder inside `Subs` keeps its name when the video's new name ends in a dot or a space, because Windows keeps no folder name that ends in one.

### What Sonarr and Radarr keep for a renamed file

Each file stays on the episode Sonarr has it on, and keeps its quality, languages, and release group there, except what the new file name says. [What Sonarr and Radarr keep for a renamed file](../manage-tasks/rename-files.md#what-sonarr-and-radarr-keep-for-a-renamed-file) on the page of {task:ee3206ea} says more.

### A run stopped between a video and its subtitles

The task renames the video first and its subtitles, NFO file, and pictures after it. When Tabularr or the computer stops in between, the video already has its new name and the files beside it still have the old one. Tabularr writes those files down before it renames the video, so {task:c5a94e17} gives each of them the video's new name by itself within a minute. You start nothing. A file whose new name another file already has keeps its name, because nothing is overwritten. A file that another program holds open, or a file on a network share that is away, keeps its old name until it can be renamed. Tabularr tries again by itself, and {page:Settings.Status} names the file and says why it waits until then.

Tabularr also changes the names in its library, so the next library scan has nothing to correct. When the stopped run had *Ask Connections to Rescan* on, Sonarr, Radarr, and the media servers are asked for a library scan of the title, as after a finished rename. A run that starts at the same moment leaves those files out of its own files and says so in its log, and a dry run names each rename it would finish first, in its log, and changes nothing. *Undo Rename* of the stopped run puts these files back with the video too, also when you press it before they have their new names.

A run with *Rename Title Folders* on that stops after a title folder has its new name, and before Tabularr's library has it, leaves the library listing the title and its files in the old folder. {task:c5a94e17} has the library list them in the renamed folder within a minute, each file by its new name.

## Examples

Each example fills in the template with the values the library holds for the file, and shows the name the task gives it.

```text title="Before"
Template:      {Series Title} ({Series Year}) - S{season:00}E{episode:00} - {Episode Title} {[Quality Full]}{-Release Group}
File:          Severance.S01E04.The.You.You.Are.2160p.ATVP.WEB-DL.DDP5.1.Atmos.DV.HDR.H.265-GROUP.mkv
Series Title:  Severance
Series Year:   2022
Season:        1
Episode:       4
Episode Title: The You You Are
Quality Full:  WEBDL-2160p
Release Group: GROUP
```

```text title="After"
Severance (2022) - S01E04 - The You You Are [WEBDL-2160p]-GROUP.mkv
```

A colon in a title becomes a dash, and a token with no value drops its brackets.

```text title="Before"
Template:      {Series Title} - S{season:00}E{episode:00} - {Episode Title} {[Quality Full]}{-Release Group}
File:          Star Trek Strange New Worlds 2x01.mkv
Series Title:  Star Trek: Strange New Worlds
Season:        2
Episode:       1
Episode Title: The Broken Circle
```

```text title="After"
Star Trek - Strange New Worlds - S02E01 - The Broken Circle.mkv
```

A double episode is named as a range, and its titles are joined with " + ", as Sonarr joins them.

```text title="Before"
Template:      {Series Title} - S{season:00}E{episode:00} - {Episode Title}
File:          Bluey.S01E01E02.1080p.WEB.h264.mkv
Series Title:  Bluey
Season:        1
Episode:       1
Last Episode:  2
Episodes:      2
Episode Title: Magic Xylophone + Hospital
```

```text title="After"
Bluey - S01E01-E02 - Magic Xylophone + Hospital.mkv
```
