---
title: Keep as One Title
description: Keep as One Title makes the two titles a move left at two folders into one, the first title at the new folder with the files found there.
order: 45
covers:
  - task:7c4ee5d0
  - src/Tasks/System/KeepAsOneTitleSystemTask.php
  - src/Tasks/System/KeepAsOneTitleLauncher.php
  - src/Library/Identity/MovedTitleFold.php
  - src/Library/Identity/TitleFoldRepository.php
help:
  - task:7c4ee5d0
---

## When to use it

It is the task behind *Keep as One Title* on the *Moved Titles* view of [Metadata Matches](/manual/media-table/metadata-matches#titles-found-at-a-new-folder). It runs in the background, so it can wait for a scan that is running.

## What it does

A show moved between two drives can end up as two titles: the first with your tags and no files, the second with the files at the new folder. This task keeps the first title, moves it to the new folder, gives it the second title's files, and removes the second title.

## How it works

<!-- task:summary 7c4ee5d0 -->

1. It waits while any scan runs, and no scan starts while it runs. A scan remembers each title it found until it ends, so it could put its next file on the title this task removes.
2. It reads the pair again, and refuses it if a file of the first title came back or the pair was closed for another reason.
3. Each file at the new folder joins the first title's episode, track, or film, so its history runs on from the old file to the new one.
4. The first title takes these from the second title:
   - the tags you added to it by hand
   - the app tags you chose *Hide on This Title* for there
   - the tags of a rule that you removed from it by hand, so the rule doesn't give them back
   - its folder name marked with *Keep Names* in the [Find Renamed Title Folders](/manual/find-tasks/find-renamed-title-folders)
   - each of its metadata provider choices that the first title has none of, which are a confirmed match, the decision that a provider does not have the title, and the hiding from *Metadata Matches*

   It takes the episode order you chose for the second title in *Metadata Choices* when the first title has no episode order of its own and its confirmed match is the same record or it has none, because an episode order belongs to one record of the provider. It also takes each of the second title's metadata choices, such as a first source or a language, that you did not make on the first title. A tag hidden for an app stays out of that app. Tags a connected app put there come back from that app.
5. It removes the second title and moves the first one to the new folder in a single step, so nothing is ever half done.
6. It queues {task:df67aee3} of the folder, so Sonarr, Radarr, the media servers, and the metadata providers are read at the new place.

### Undo

There is none. The second title is gone for good, though every file and its [File History](/manual/tasks/file-history) stay with the first title. It changes no media file. If anything fails, both titles stay as they were.

<!-- fold What does "waits while any scan runs" mean? -->
The page answers straight away. When no scan is running, the task starts at once and the pair leaves the list. When a scan is running, the page says which scan it waits for, and the job shows as queued on the task list until that scan ends. The pair stays on *Moved Titles* until the job has run, and choosing it again does not queue a second job.
<!-- /fold -->

## What it needs

<!-- task:needs 7c4ee5d0 -->

Start it with *Keep as One Title* on *Moved Titles*, which fills in the pair. *Run Task* does not offer it.

## Options

<!-- task:options 7c4ee5d0 -->

### Title Pair to Join

The pair to keep as one title, which *Keep as One Title* fills in.

## What it skips

<!-- task:skips 7c4ee5d0 -->

It works on one pair and passes over nothing. If the pair was closed while the job waited, nothing changes, and the job ends with the reason.

## What overrides it

<!-- task:overrides 7c4ee5d0 -->

Nothing overrides it. A dry run changes nothing.

## Pitfalls and quirks

### A long scan holds it back

A scan of every library can take hours, and the job waits for it, even when the scan covers neither folder. The task list shows the job until it runs.

## Examples

A show moved from `ANIME` to `ANIME-DUB` while a scan of `ANIME-DUB` ran.

| Moment | Moved Titles | Task list |
|---|---|---|
| You choose *Keep as One Title* | "Keep as One Title waits for Scan & Update to finish, then runs." | The job is queued |
| The scan ends | The pair is gone after a reload | The job closes with "Kept as one title at /media/Series/ANIME-DUB/Show (2020). Scan & Update reads it again next." |
