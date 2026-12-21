---
title: Title History
description: Title History shows what happened to a show, film, or album and when, such as a folder that moved, two titles merged into one, or a match you confirmed. Split Apart undoes a merge.
order: 7
where:
  - Title History
covers:
  - src/Web/Views/partials/history-title.php
  - src/Web/Presenters/TitleHistoryPresenter.php
  - src/Web/Controllers/TitleHistoryController.php
  - src/Library/TitleHistory
  - src/Library/Identity/TitleMerges.php
  - src/Library/Identity/TitleMerge.php
  - src/Library/Identity/TitleMergeRepository.php
---

## Open it

Right-click a title's folder in the *Media Table* and choose *Title History*, or right-click one of its files, choose *View*, and then *Title History*. The dialog lists what happened to the title, newest first, each line with what changed, who changed it, and when. The line at the top says when Tabularr first found the title and in which folder.

A title that nothing has happened to since Tabularr found it says so.

Tabularr keeps a title's history since the update that added it. A title Tabularr found before then has no line for its first folder, because nothing recorded it, and while nothing has happened to it since, it says "Tabularr keeps a title's history since" that day, "and nothing has changed since then."

## What it lists

| A line about | Says |
|---|---|
| The folder | That the folder was renamed or moved, with its old and new name. A folder that a task renamed or moved names the task, such as "By Rename Title Folders to Match Media Manager", with *View Log* for its run, the moves it asked Sonarr, Radarr, or Lidarr for included. A folder that you, Sonarr, Radarr, or Lidarr moved on its own says "Found by Library Scan", with *View Log* for the scan that found it at its new place, and says that Sonarr, Radarr, or Lidarr lists the title at the new folder when it does. An album whose artist folder was renamed is found as a new title instead, and its history says it was merged with the title at the old folder. A title that was merged into another says when that title took back its folder name, as [below](#merges-and-split-apart) says |
| A merge | That another title's files moved into this title's folder, so Tabularr made the two one title, as [below](#merges-and-split-apart) says. A merge that a scan made says "Found by Library Scan", with *View Log* for that scan. A title without files that was at the folder a library moved to with {task:f728f9a2} says that the media location of its library moved there and that the title held no files |
| A split | That a merge was undone, and which title it gave back. A split that a scan made, because files came back, says "By Library Scan", with *View Log* for that scan |
| A tag | Which tag was turned on or off, by you or by Tabularr for you, as a merge does. Tags that Sonarr, Radarr, or a media server sets are not listed, because Tabularr reads them again on every sync |
| A match | A match you confirmed or cleared, a provider you marked the title as not on, an episode order you set, or a title you hid from {page:Metadata Matches} |
| A metadata choice | A first source, a provider language, or a certification country you chose in the title's metadata choices |
| The folder name | That you kept the folder's name in {task:cdcdeb71}, or stopped keeping it, or that {task:180674e4} shortened it and keeps the shorter name, or that *Replace Special Characters* or *Shorten Long Titles* of a task that renames title folders gave the name |
| An app tag link | That you hid an app tag on this title, or showed it again |
| An episode | An episode you matched to a file by hand, or a match you cleared |

A line whose run you deleted on the *Tasks* page keeps its words, says Tabularr where it named the run, and has no *View Log*.

Changes to the title's files are not repeated here. *Show File Changes for This Title* lists them below, from the same *Events* list as the folder's [Folder History](file-history.md#events), with the files the title took over in a merge included.

<!-- fold Why are some changes not listed? -->
A title's name, year, and IDs come from Sonarr, Radarr, and the metadata providers, which Tabularr reads again whenever it scans, so a change to them says nothing about your title that the sources do not. *Title History* keeps what would otherwise be lost: where the folder was before, what merged, and what you chose.
<!-- /fold -->

## Merges and Split Apart

When you or Sonarr move a show to another drive, the files are copied to the new folder first and the old ones deleted after. A scan that runs during the copy sees both folders and adds a second title for the new one. Once the old files are gone, the scan makes the two one title by itself: the title at the new folder keeps the files and takes your tags, matches, choices, and the history of each file from the old title.

Tabularr merges only when every video and audio file that left the old folder in the move has a copy in the new folder that arrived at most 7 days before the old file was deleted, or when Sonarr, Radarr, or Lidarr lists the show at the new folder. An episode you deleted more than 7 days before the move does not stop the merge, because no copy could hold it. When at least as many of the show's files were gone before those 7 days as show the move, the two folders must also share an ID or a folder name, because two shows can hold one same file. A copy you keep on purpose is never merged, because it has been there too long when you delete the other one. Nothing is merged while the drive or share that held the old folder is away.

The merge's line lists what came along. *Split Apart* undoes it, and asks first:

- the old title comes back as it was before the merge, with its own tags, matches, and choices
- every file stays with the title whose folder holds it, so the new folder's files stay here
- a file you moved keeps its whole history with it, so the old title no longer lists that file at its old place
- a file that was gone before the move, or that a scan found in both folders during the copy, goes back to the old title's list of missing files
- what the merge gave this title, and you did not change since, is taken back
- a change you made after the merge stays with this title
- Tabularr does not merge the two again

{task:df67aee3} then reads the title again in the background. A split you made shows *Merge Again*, which makes the two one title again while the old title still has no files. When files come back to the old folder, Tabularr splits the merge by itself.

When the folder gets its old name back, as when {task:dc7f9e6d} renames a folder you had renamed by hand, the title that holds the files takes the old folder again. The title that was merged into it then has the folder the files just left, because two titles cannot share one. *Split Apart* still gives both titles back.
