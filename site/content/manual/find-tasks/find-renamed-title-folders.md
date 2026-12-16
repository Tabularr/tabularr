---
title: Find Renamed Title Folders
description: Find Renamed Title Folders lists each series and movie folder whose name differs from the name Sonarr or Radarr would give it today, sorted by how much the difference matters, and renames nothing.
order: 9
covers:
  - task:cdcdeb71
  - src/Tasks/User/Rename/TitleFolderReport.php
  - src/MediaManager/TitleFolders/TitleFolderComparer.php
  - src/MediaManager/TitleFolders/TitleFolderDifference.php
  - src/MediaManager/TitleFolders/WrongTitleHeldNotice.php
  - src/Web/Services/MediaTitleFolderChoiceService.php
help:
  - task:cdcdeb71
---

## When to use it

Run it before you rename any folders. Sonarr and Radarr can rename every folder to their folder format at once, but they show you nothing first, and a mass rename undoes names you shortened on purpose and makes Plex scan every moved folder again. The report shows each difference first, so you fix only the folders that need it.

## What it does

The report shows what a fix would change, so you can choose which folders to fix. It has one row for each series or movie whose folder name differs from the name Sonarr or Radarr suggests. A row names every way the two names differ, and the most serious difference decides where the row sorts.

| Difference | Example | What it usually means |
|---|---|---|
| Wrong title held | The folder holds `{tvdb-475104}`, a live series, and Sonarr holds another series, `{tvdb-438923}` | Sonarr or Radarr holds another title than the folder's ID names. No folder rename fixes it |
| ID changed | The folder holds `{tvdb-81189}` and Sonarr holds `{tvdb-412345}` | TVDB or TMDB replaced the ID, and Sonarr or Radarr already moved to the new one. Fix this folder |
| ID missing | The folder has no `{tvdb-…}` and the folder format writes one | Other apps have no ID to match the title by |
| ID gone at the source | Sonarr marks the series deleted at TVDB | The provider removed or replaced the ID. The title often needs to be added to Sonarr or Radarr again |
| Title changed | `Old Name` against `New Name` | The source renamed the title |
| Year changed | `(2019)` against `(2020)` | The source corrected the year |
| Shortened | `The Office` against `The Office (US)` | Usually a name you shortened on purpose |
| Case or punctuation only | `Marvels Agents` against `Marvel's Agents` | Usually noise |
| Not managed | A folder no Sonarr or Radarr holds | Listed, with nothing to compare |

<!-- fold What is an ID in a folder name? -->
Sonarr and Radarr can write the title's number at TVDB or TMDB into its folder name, as `{tvdb-81189}`. Plex, Jellyfin, and Tabularr read that number to know exactly which show or movie the folder holds, even when two have the same name. TVDB and TMDB sometimes merge two entries for the same show, and the old number then points nowhere.
<!-- /fold -->

## How it works

<!-- task:summary cdcdeb71 -->

1. It works one title at a time. In [the task monitor](/manual/tasks/task-monitor#seasons-and-titles) each title is one row, named after its folder, which opens to list the title's files, and each file carries the title's result.
2. It finds the Sonarr or Radarr connection whose root folder holds the title folder, and the title there.
3. It asks Sonarr or Radarr which folder name they would give the title, the same way [Rename Title Folders to Match Media Manager](/manual/rename-tasks/rename-title-folders-to-match-media-manager) does. An ID tag with no ID in it, such as `{tmdb-}`, is left out of that name.
4. When the ID in the folder's name differs from the title Sonarr or Radarr holds, it looks that ID up too. If the folder's own ID names a different live title, the row is Wrong title held. If the lookup finds nothing, the provider deleted the ID, and if it finds the title under another ID, the provider replaced it, so those rows are ID changed.
5. It compares the two names: the IDs first, then the title, the year, and the spelling. A Wrong title held row compares no names and suggests no folder, because the suggested name belongs to the other title.
6. It changes nothing in Sonarr or Radarr and renames no folder.

The report opens sorted by priority, so the folders where Sonarr or Radarr holds the wrong title come first, then those with a changed ID. Filter on the Differences column to see one kind, such as only `ID changed`.

### Undo

The task changes no file and nothing in Sonarr or Radarr, so there is nothing to undo. To undo *Keep Names*, use *Stop Keeping*.

### Acting on the report

Select the rows you want to act on in the report, then use the buttons above the table.

- *Rename Title Folders to Match Media Manager* opens that task for the selected rows, with its options, so nothing moves until you run it. Sonarr or Radarr then moves each folder to the suggested name. It refuses a Wrong title held row, because a rename would name the folder after the other title.
- *Keep Names* marks the selected folders' names as kept on purpose. A later run lists a kept folder only when its ID is wrong or the media manager holds another ID for it, unless *Include Kept Folder Names* is on, so a name you shortened stops coming back.
- *Stop Keeping* removes the mark, and a later run lists those folders for every difference again.

A folder that {task:180674e4} shortened with *Shorten the Title Folder* is marked as kept by that task. Its skip says that the task shortened the folder, and with *Include Kept Folder Names* on, its Kept column reads `Kept, Shortened for Windows`, where a name you kept reads `Kept`. *Stop Keeping* removes that mark too. A folder name that *Replace Special Characters* or *Shorten Long Titles* of {task:79c42c09} or {task:dc7f9e6d} gave is kept the same way, and its Kept column names the option, as in `Kept, Long Title Shortened`.

A mark belongs to the exact folder name you kept, so it stops applying once the folder is renamed. The report's rows show what the run recorded, so run the report again to see the marks take effect.

## What it needs

<!-- task:needs cdcdeb71 -->

It needs a Sonarr connection for series or a Radarr connection for movies, with a root folder that holds the title. A title neither of them holds is listed as Not managed.

## Options

<!-- task:options cdcdeb71 -->

## What it skips

<!-- task:skips cdcdeb71 -->

Sonarr and Radarr name no music folders, so an album is skipped. So is a copy of a series or movie that Sonarr or Radarr holds in another folder.

## What overrides it

<!-- task:overrides cdcdeb71 -->

## Pitfalls and quirks

### A whole library takes a while

The report asks Sonarr or Radarr once for each series or movie, and they in turn ask TVDB or TMDB. A library of thousands of titles takes a few minutes or more. The report only reads, so a run over the whole library is safe.

### How Sonarr and Radarr report a gone ID

Sonarr and Radarr refresh each title every few hours. When the provider has removed a title's ID, they mark the title deleted, and the report lists it as ID gone at the source. When the provider merged the title into another entry, Sonarr switches to the new ID by itself and keeps the folder, so the report lists it as ID changed. Until their next refresh, a title can still show its old ID.

### When Sonarr or Radarr holds the wrong title

A series added to Sonarr by searching its name can end up as another series with the same or a similar name. The folder keeps its correct ID, while Sonarr holds the other series at that folder. The report lists it as Wrong title held and names both titles. Renaming the folder would give it the other series' name, so the row suggests no name.

The IDs alone cannot tell this apart from a folder whose ID was mistyped, because a mistyped ID can name another live series too. So the report says the folder is right only when the folder's name matches the title its ID names, by the same title and year comparison it uses everywhere, and not the title Sonarr or Radarr holds. Any other Wrong title held row asks you to check which title the folder really holds.

When the folder is right, open the series in Sonarr, or the movie in Radarr, and delete it without deleting its files. Then add it again by searching for the folder's ID, as `tvdb:475104` in Sonarr or `tmdb:189349` in Radarr, and choose the existing folder as its path. When Sonarr or Radarr is right, correct the ID in the folder name by hand. Run the report again and the row is gone.

<!-- fold Why does deleting it in Sonarr not delete my files? -->
When you delete a series or movie, Sonarr and Radarr ask whether to delete its files too, and that box starts unchecked. Left unchecked, they forget the title and leave its folder and files where they are, so adding it again picks up the same folder.
<!-- /fold -->

## Examples

A Sonarr folder format of `{Series TitleYear} {tvdb-{TvdbId}}`, run on five series.

| Folder | Sonarr's name | Differences |
|---|---|---|
| `Romance (2002) {tvdb-475104}` | None, Sonarr holds `The Romance (2021) {tvdb-438923}` | Wrong title held |
| `Moone Boy (2012) {tvdb-260871}` | `Moone Boy (2012) {tvdb-473779}` | ID changed |
| `The Office (2005) {tvdb-73244}` | `The Office (US) (2005) {tvdb-73244}` | Shortened |
| `Ted Lasso (2020)` | `Ted Lasso (2020) {tvdb-383203}` | ID missing |
| `Severance (2022) {tvdb-371980}` | `Severance (2022) {tvdb-371980}` | None, so it is not listed |
