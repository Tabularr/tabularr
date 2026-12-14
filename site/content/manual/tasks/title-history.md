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
  - route:/partials/history/title/{id}
  - route:/ui/title/{id}/split-apart
  - route:/ui/title/{id}/merge-again
help:
  - dialog:history
---

## Open it

Right-click a title's folder in the *Media Table* and choose *Title History*, or right-click one of its files, choose *View*, and then *Title History*. The dialog lists what happened to the title, newest first, each line with what changed, who changed it, and when. The line at the top says when Tabularr first found the title and in which folder.

A title that nothing has happened to since Tabularr found it says so.

## What it lists

| Line | Means |
|---|---|
| *Folder renamed* or *Folder moved* | The title's folder has a new name or a new place, because you, Sonarr, Radarr, or a task moved it |
| *Merged with the title that was at* | Another title's files moved into this title's folder, so Tabularr made the two one title, as [below](#merges-and-split-apart) |
| *Split apart from the title at* | A merge was undone |
| *Tag turned on* or *Tag turned off* | You changed a tag, or Tabularr did for you, as a merge does. Tags an app such as Sonarr sets are not listed, because the app sets them again on every read |
| *Match confirmed*, *Marked as not on*, *Episode order set*, or *Hidden from Metadata Matches* | A choice you made in *Metadata Matches* or the title's details |
| *First source set*, *Provider language set*, or *Certification country set* | A choice you made in *Metadata Choices* |
| *Folder name kept on purpose* | You kept the folder's name in {task:cdcdeb71} |
| *App tag link hidden on this title* | You chose *Hide on This Title* for an app tag |
| *matched by hand* | You matched an episode yourself |

Changes to the title's files are not repeated here. *Show File Changes for This Title* lists them below, from the same *Events* list as the folder's [Folder History](file-history.md#events), with the files the title took over in a merge included.

<!-- fold Why are some changes not listed? -->
A title's name, year, and IDs come from Sonarr, Radarr, and the metadata providers, which Tabularr reads again whenever it scans, so a change to them says nothing about your title that the sources do not. Title History keeps what would otherwise be lost: where the folder was before, what merged, and what you chose.
<!-- /fold -->

## Merges and Split Apart

When you or Sonarr move a show to another drive, the files are copied to the new folder first and the old ones deleted after. A scan that runs during the copy sees both folders and adds a second title for the new one. Once the old files are gone, the scan makes the two one title by itself: the title at the new folder keeps the files and takes your tags, matches, choices, and the history of each file from the old title.

Tabularr merges only when every video and audio file of the old title has a copy in the new folder that arrived at most 7 days before the old one was deleted, or when Sonarr, Radarr, or Lidarr lists the show at the new folder. A copy you keep on purpose is never merged, because it has been there too long when you delete the other one. Nothing is merged while the drive or share that held the old folder is away.

The merge's line lists what came along. *Split Apart* undoes it, and asks first:

- the old title comes back as it was before the merge, with its own tags, matches, and choices
- every file stays with the title whose folder holds it, so the new folder's files stay here
- what the merge gave this title, and you did not change since, is taken back
- a change you made after the merge stays with this title
- Tabularr does not merge the two again

{task:df67aee3} then reads the title again in the background. A split you made shows *Merge Again*, which makes the two one title again while the old title still has no files. When files come back to the old folder, Tabularr splits the merge by itself.
