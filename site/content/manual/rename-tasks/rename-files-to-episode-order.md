---
title: Rename Files to Episode Order
description: Rename Files to Episode Order gives a whole series the season and episode numbers of a TMDB order, moves files between its season folders, and carries watch history along, for people who do not use Sonarr.
order: 10
covers:
  - task:3b3ffe32
  - src/Tasks/User/Rename/RenameToEpisodeOrder.php
  - src/Tasks/User/Rename/EpisodeRenameRun.php
  - src/MetadataProvider/EpisodeRename
  - src/Library/Rename/EpisodeNumberRewriter.php
  - src/Library/Rename/SeasonFolderNames.php
  - src/Web/Services/TaskTargetNotices.php
  - src/Web/Views/partials/task-monitor-series.php
help:
  - task:3b3ffe32
  - subject:rename-keeps-watch-history#keep-watch-history
---

## When to use it

Use it when a series on disk is numbered one way and Plex, Jellyfin, or Emby numbers it another, such as three seasons on disk that TMDB lists as one. It does not need Sonarr, and it leaves alone any series Sonarr holds.

*Episode Matching* on {page:ReviewMatches} offers it among the ways out of a series under *Ready to Switch* or *Needs You*, as [Episode orders](/manual/media-table/episode-orders#ways-out-in-the-order-to-try-them) describes. *Rename Files to Episode Order…* there starts it on that series once you confirm, with the options set for the task on {page:Tasks}. It renames the files to the TMDB order Tabularr uses for the series, so the way asks you to use an order first when Tabularr uses none. The way says it can't help while Sonarr or another media manager manages the series, and that it isn't needed when a TMDB order fits.

## What it does

A media server finds an episode by the season and episode number in its file name. When the files are numbered the TVDB way and the server goes by TMDB, some files show the wrong episode, or none.

The task looks up which TMDB episode each file holds and where the chosen order puts that episode, and writes that number into the name. Nothing else in the name changes. `Lanternfish - S02E01 - Deep Water.mkv` becomes `Lanternfish - S01E13 - Deep Water.mkv`, and the file moves from `Season 02` to `Season 01`.

A series is renamed completely or not at all, because a series half in one order and half in the other is worse than either.

## How it works

<!-- task:summary 3b3ffe32 -->

1. Before anything changes, the run plans every series and saves the watch history of those it will rename.
2. For each file it takes the TMDB episode Tabularr matched it to. The *Order* tab of the media panel shows the matches under *Compare*, and you can correct one there.
3. It gives the file the number that episode has in the order. A file holding two episodes is renamed only when both sit next to each other in the order.
4. It checks the whole series first:
   - Every file has a place.
   - No two files get the same number.
   - Every new name is free.
   - The run includes every file that changes.

   If one check fails, the series stays as it is.
5. When a run covers several series, it reads each series' watch history again right before that series' turn, so a mark set since the run started goes to the right episode. If the watch history cannot be read then, the series stays as it is, and the result says so.
6. It renames the files one at a time, in an order where each new name is free by the time its turn comes. Subtitles and other sidecars go along, and so do the video's own folders and Tabularr's *.plexmatch*. A sidecar is never a file of its own in a run of this task, because it goes along with its video, so the task monitor lists it under its video and never as a file the run could not find.
7. A file whose season changes moves to that season's folder, named like the series' other season folders. A folder the moves left empty is removed. The library shows each file at its new number straight away.
8. Plex, Jellyfin, and Emby are asked to scan each series, and Plex refreshes its metadata.
9. {task:6f3d725e} then waits until the media server lists the files under their new names, and puts each account's watch history back, file by file.

Each rename is written down for *Undo Rename* before it is made. When Tabularr cannot write it down, such as when the disk that holds its data folder is full, the file keeps its name and the result says so. When the rename itself fails, the move is taken out of the list again, so *Undo Rename* never lists a rename that was not made.

At any moment, every file has either its old name or its new one. When you cancel a run, or a crash or a lost network share ends it, the files it had not reached keep their old names. Run it again to rename the rest, or undo it.

A file waits for each file that holds its new name or its new number, and keeps its own name when that file was not renamed, for whatever reason, so two files never end up at one number.

A run that is stopped after a video moved and before its sidecars followed, because Tabularr or the computer stopped, leaves them at the old name only until the next run of any task that changes files, which gives them the video's new name before it starts on its own files, because Tabularr writes them down before the video moves. A subtitle or another sidecar that could not move with its video, such as when a network share went away between the two, stays at the old name, and the video that would take that name keeps its own name, so the subtitle never becomes another video's. The next run moves such a sidecar to its video, when Tabularr's record of the earlier renames shows which video left that name and that video is now a file of the series at its new number. The next video then takes the name. A subtitle written at the old name after the earlier run, such as one that a video deleted since left behind, is not that video's, so it stays where it is, and the next video keeps its own name.

### Undo

*Undo Rename* on the run's row of the {page:Tasks}, or in the run's *Run Info* panel, gives every file its previous name back, in the season folder it came from, along with its folders and its lines in Tabularr's *.plexmatch*. It saves the watch history again first and puts it back file by file afterwards. It works as long as the run's file list is kept, and also on a run that was canceled or failed. A subtitle that a later run moved to a video of this run, because it had stayed at the video's old name, goes back to that name with the video.

A file stays where it is when another file has taken its old name since, or another file of the series now has its old number.

A rename moves no file to [the trash](/manual/tasks/trash). The file's [File History](/manual/tasks/file-history) shows it as *Renamed*.

## What it needs

<!-- task:needs 3b3ffe32 -->

The series needs a TMDB match, which brings TMDB's *Aired* and *Absolute* orders with it. A *DVD* order, or an order chosen for that series alone, has to be fetched first:

1. Open the series' *Order* tab, which lists its orders.
2. Choose *Fetch Other TMDB Orders* when it offers that.

Tabularr puts watch history back only when *Allow Writing Watch History* is on in the connection's dialog on {page:Settings.Connections}, and it starts off. While it is off, watch history is saved but not put back, and the panel says so above the options.

## Options

<!-- task:options 3b3ffe32 -->

### Episode Order

*Each Series' Choice* uses the order Tabularr numbers the series by: the one chosen on its *Order* tab, else the order Plex plays it in, else the library path's. *Aired*, *DVD*, and *Absolute* use that TMDB order for every series, and skip a series TMDB has no such order for. An absolute order is a single season, so episode 25 becomes `S01E25`.

### Allow Partial Renames

When the option is on, a series with files the order has no place for is still renamed, apart from those files. A file with no place keeps its name, and so does any file that would take its number, so no two files end up with the same number.

### Keep Watch History

It saves the watched state, play count, and position of every account Tabularr can read, and the save stays under *Watch History* on {page:Settings.Backups}. Nothing is renamed when a media server that holds the series does not answer, or does not show any of its episodes yet. Nothing is renamed either when an account that can normally be read could not be this time, such as when plex.tv is unreachable, because that account's marks would be lost. The result names the account and says what to do. A server that does not hold the series, such as one with no library over its folder, is left out. Nothing is renamed while a media server that holds the series is paused because it answers as another server, as [Connections](../settings/connections.md#a-media-server-that-answers-as-another-server) says. An account nobody can read is named in the log, and the other accounts are saved.

## What it skips

<!-- task:skips 3b3ffe32 -->

## What overrides it

<!-- task:overrides 3b3ffe32 -->

*Skip Processed Files* starts off, so a later run looks at every series again.

With *Ask Connections to Rescan* off, the media servers are not asked to scan right away, and watch history is put back once a server finds the files on its own. After two and a half minutes, a server is asked for one scan if its *Scan Requests* choice allows it.

## Pitfalls and quirks

### Folders beside a video

A folder with the video's name and `.trickplay` after it, where Jellyfin can keep its seek previews, goes along. So does a folder with the video's name inside `Subs`, such as `Subs/Lanternfish - S02E01 - Deep Water`. A folder that two videos with the same name share, such as an `.mkv` and an `.mp4`, stays. A folder is renamed completely or not at all, so one that a program has a file open in stays, and the result names it. No other video gets the name of a folder that stayed, because a media server would show that folder's contents for it.

### A series with a .plexmatch

A [.plexmatch](/manual/metadata-tasks/write-plexmatch-files) Tabularr wrote goes along, and its lines name the new files and numbers before Plex is told. One that you or another program wrote or changed stays as it is, and Plex goes by what it says. The series' line and the closing line name each series that has one.

### Another task on the same series

{task:79e7bc1a}, {task:1708a5da}, {task:7338df0c}, and this task never work on the same series at once. Whichever comes second leaves the series alone and names the other. Run it again once that one has ended. The same applies while {task:6f3d725e} is waiting to run or running.

### What Plex loses

Plex keeps a poster you chose by hand, and a field you locked, under the episode number. An episode that gets another season or number loses them. The panel warns about this above the options, and the run's *Run Info* says how many episodes are affected. Watched marks come back, but posters and locks do not.

### A series Sonarr holds

Sonarr numbers a series' episodes in TVDB's order and names the files by those numbers. A file this task gives another number would be renamed back the next time Sonarr renames the series' files, so a series Sonarr manages is skipped, and the line reads "Sonarr manages this series and would rename its files back". Remove the series from Sonarr first, or leave the numbering to Sonarr.

The task carries the *Experimental* label for this reason. Sonarr cannot yet be told to number a series in another order, so the task works only on the series Sonarr does not manage.

### Files that trade names

Two files whose names hold no episode title can each need the other's name, such as `Show S01E01.mkv` and `Show S01E02.mkv`. The task renames one file at a time and never over another, so it skips the series. Add the titles first with {task:edf12298}, then run this again.

### Names it cannot change

The number has to be written as `S01E02` or `S01E02-E03`, or, on a library path set to read them, `1x02`, `E02`, or ` - 02 `. A name such as `S01E02E03` holds an episode the library does not count, so its series is skipped.

### NFO files

An NFO file moves with its video but is not rewritten. One that Sonarr or Kodi wrote still says the old number, and a server that reads NFO files goes by it. The panel counts the episodes with an NFO file beside them above the options, and the closing line counts the NFO files that moved.

### Two names for a short time

Between the rename and the end of {task:6f3d725e}, the media server shows the old numbers' watched marks on the new numbers. That task waits for the server to scan and refresh the series, compares the marks again two minutes later, and gives up after the third try. The save is then still there for you to restore by hand, and the run's closing line says what it found.

### A run stopped between a video and its subtitles

The task renames the video first and its subtitles, NFO file, pictures, and folders after it. When Tabularr or the computer stops in between, the video already has its new name and the files beside it still have the old one. Tabularr writes those files down before it renames the video, so the next run of any task that changes files gives each of them the video's new name before it starts on its own files. A file whose new name another file already has keeps its name, because nothing is overwritten. A file that another program holds open, or a file on a network share that is away at that moment, keeps its old name until a later run can move it, and the log of the first run that cannot move it names the file and says why. When Tabularr still cannot move it after 30 days, it stops trying, and the log of that run names each file it leaves at the old name. Tabularr also changes the names in its library, so the next library scan has nothing to correct. With *Ask Connections to Rescan* on, that run asks the media servers to read the folder, as a finished rename does. A run that starts while another run moves those files leaves them out of its own files and says so in its log, and a dry run names each move the real run would make first, in its log, and changes nothing. *Undo Rename* of the stopped run puts these files back with the video too, also when you press it before another run moved them.

## Examples

```text title="What a run says of a series"
36 of 36 files stand in TMDB Aired. 24 changed their numbers, and 24 moved from Season 02 and Season 03 to Season 01.
Skipped. The order does not hold 2 of 104 files.
Skipped. Two files would both be S01E07.
Skipped. Sonarr manages this series and would rename its files back.
```
