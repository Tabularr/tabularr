---
title: Write .plexmatch Files
description: Write .plexmatch Files puts one small text file into a series folder that tells Plex which TMDB episode each video is, so a series whose files are numbered another way shows the right episodes and keeps its file names.
order: 1
covers:
  - task:1708a5da
  - src/Tasks/User/Metadata
  - src/MediaServer/Plexmatch
  - src/Connections/Plex/Plexmatch
  - src/MediaManager/PlexmatchWarnings.php
  - src/Connections/Servarr/Services/SonarrPlexmatchConsumer.php
  - src/Web/Controllers/PlexmatchController.php
  - src/Web/Services/TaskLiveNotices.php
  - src/Web/Views/partials/media-detail/plexmatch.php
help:
  - task:1708a5da
  - subject:write-plexmatch-keeps-watch-history#keep-watch-history
---

## When to use it

Reach for it when Plex shows a series with the wrong episodes, or with none, because its files are numbered as Sonarr numbers them and TMDB counts the same series another way. Your files keep their names.

*Episode Matching* on {page:ReviewMatches} offers it in the *.plexmatch Files* panel of an order whose name you click on a series' card, where this task would write a file for the series, and *Write .plexmatch Files* there runs it for that series, as [Episode orders](/manual/media-table/episode-orders#what-an-order-would-do) describes.

## What it does

Plex finds an episode by the season and number in its file name. Sonarr names files in TVDB's order. Where TMDB has one season of 36 episodes and TVDB three of 12, a file named `S02E01` is an episode TMDB calls `S01E13`, so Plex shows nothing for it, or another episode.

<!-- fold What is a .plexmatch? -->

A `.plexmatch` is a text file that Plex reads from a series folder. Each line names a video and the episode it is. Its name begins with a dot, so most file managers hide it until you ask for hidden files. You can open it with any text editor.

<!-- /fold -->

The task writes that file from the episodes Tabularr matched:

| File | Plex shows before | Plex shows after |
|---|---|---|
| `Season 02/Lanternfish - S02E01 - Deep Water.mkv` | Episode 1, with no summary | S01E13, Deep Water |
| `Season 02/Lanternfish - S02E02 - The Net.mkv` | Episode 2, with no summary | S01E14, The Net |

```text title=".plexmatch"
# Written by Tabularr. Changes made here are kept, and Tabularr then leaves the file alone.
ep: S01E13: Season 02/Lanternfish - S02E01 - Deep Water.mkv
ep: S01E14: Season 02/Lanternfish - S02E02 - The Net.mkv
ep: S00E04: Specials/Lanternfish - S00E01 - Launch Day.mkv
```

The file holds episode lines alone and never a title or an ID, so what Plex matched the series to stays. A file that is right by its name gets no line. Nothing writes a `.plexmatch` but this task, and a library scan never does.

## How it works

<!-- task:summary 1708a5da -->

1. It works one series at a time, and each series is one row of the run, named after the series.
2. It leaves alone a `.plexmatch` it did not write. It knows its own files by a fingerprint of the whole text, so a single line that you or another program adds makes the file yours, and the task stops touching it.
3. It asks Plex which order it shows the series in. For a series that Plex does not list yet, such as one Sonarr just imported, that is the order of the Plex library whose folder holds the series folder, which Plex gives a series it adds. A series whose files are all at the same episode numbers in that order, and that Plex shows right, gets no file, and the result names the order. A series that Plex could show in another order with every file at its own number still gets the file for the order Plex shows it in, because the task never changes the order. To use that other order instead, set it with [Set Episode Order in Media Servers](/manual/system-tasks/set-episode-order-in-media-servers), which writes nothing beside your videos.
4. It plans a line for each file whose episode Tabularr is sure of and whose name says another number, in the numbers of the TMDB order Plex uses now. [Episode orders](/manual/media-table/episode-orders) explains how Tabularr knows, and where you say which episode a file holds. Which episode Plex shows for each file comes from Tabularr's last read of Plex, so the task asks Plex for it only when Plex shows the series in another order than it did then, or when Plex plays a file as a second version of another episode, as it does with two episodes named by the one day they both aired.
5. With *Keep Watch History* on, it saves what people watched of the series. One run writes one save for each Plex server, listed under {page:Settings.Backups}, and those of the ten newest runs are kept. Each series after the first is read again right before its turn, and gets a save of its own where a mark was set since. A series whose watch history cannot be read then is left as it is.
6. It writes the file.
7. With *Scan Series in Plex* on, it:
   1. Asks Plex for a library scan of the series folder, which reads the file. It asks for no metadata refresh.
   2. Waits until Plex shows each file where its line says.
   3. Reads the series from Plex again.
8. It puts the watch history back, file by file, and clears what one file took over from another.

### Undo

[Remove .plexmatch Files](/manual/metadata-tasks/remove-plexmatch-files) takes the file away and has Plex show the files by their own numbers again. Deleting the file by hand does not, because Plex keeps what a deleted file said. No video changes, so nothing goes to [the trash](/manual/tasks/trash), and [File History](/manual/tasks/file-history) notes the written file on each video of the series.

### Read the file a run wrote

In [the task monitor](/manual/tasks/task-monitor) of a finished run, the view button on the row of any video of the series, inside the series' row, or *Written* followed by the file's name in that video's *Files* menu, opens the file as it is now, read only, and says so when it changed after the run wrote it.

### After an import

A new episode has no line until the task runs again. To have that happen by itself, add a trigger under {page:Settings.Triggers} that runs this task when Sonarr imports a file. A new series gets its file in that run too, before Plex lists it, so Plex places every episode by its line when it adds the series. Sonarr imports the files of a series one at a time and starts a run for each, so for a series that Plex does not list yet, the run first adds every video already in the series folder, and the file holds a line for each of them before Plex adds the series. For a series that Tabularr has not read yet either, the run first reads what a library scan reads for it: its row in Sonarr, its match in TMDB and TVDB, and the episode orders TMDB offers for it. The task matches the new file before it plans the lines, by the episode Sonarr has it on once Sonarr lists the file, and until then by the episode's title in the file name and by what TMDB and Sonarr said of it before. Where that is not enough, the line comes with the next run after a library scan. Plex may show the new episode wrong for a moment, until the scan of the series folder that the task asks for.

### After a rename

A rename Tabularr makes keeps its lines, because it rewrites them before Plex is told. {task:3b3ffe32} gives each line the file's new number too, and its undo brings the lines back. A rename by anything else, Sonarr included, leaves the file without its line. The *Order* tab of the series then says how many files have none, and *Write Again* runs this task for the series.

### After a move

When Tabularr moves or renames the whole series folder, its file goes along: the new folder gets it before the first video, and the old one is deleted after the last. Where you move only some of the episodes, the file stays with the others. Sonarr moves the whole folder, so the file goes along there too, and Tabularr knows it again. A whole library folder that you move by hand needs [Change Media Location](/manual/system-tasks/change-media-location) before the next run, or its files count as someone else's and stay as they are.

### After an order change

Plex keeps the episode a file's line gave it after the series' order changes in Plex, so a file Tabularr wrote for one order would show the files at the wrong episodes in another order. When [Set Episode Order in Media Servers](/manual/system-tasks/set-episode-order-in-media-servers) sets another order, it empties the file Tabularr wrote and has Plex scan the series' folder, and the next run of {task:7338df0c} deletes the empty file. Its *Undo* writes the lines back while the empty file is still there, when it returns the series to the order the lines are for. A file you changed is left as it is. When another Plex server you connected reads the same folder, the dialog of {task:79e7bc1a} names that server before you set the order, because that server then shows those files as the wrong episode.

## What it needs

<!-- task:needs 1708a5da -->

A Plex connection that has been read since the series was added, and TMDB's episodes of the series. A series that Plex does not list yet needs a Plex server set for its library in Tabularr, with a library whose folder holds the series folder. *Keep Watch History* needs *Allow Writing Watch History* turned on under Plex Permissions on the connection, in {page:Settings.Connections}.

## Options

<!-- task:options 1708a5da -->

### Keep Watch History

Plex keeps what you watched by the episode, and a file that moves to another number can end up with the marks of the file that stood there before. The save and the restore keep each file's own. Plex takes no date, so a mark that is put back says it was watched today.

### Scan Series in Plex

The option is on by default and sits in the *Advanced* section. It sends a library scan of the series folder, never a metadata refresh, and that library scan puts the episodes at the numbers the file gives. For a series that Plex does not list yet, the same library scan adds the series with every episode at its line, and the next run with the option on sees Plex read the file. With it off, Plex reads the file at its next scan.

A Plex library whose own folder is the series folder is not sent that library scan, even with the option on, and reads the file at its next scan, as with the option off. Every other Plex library that holds the series, or whose folder holds the series folder of a series Plex does not list yet, is sent it.

## What it skips

<!-- task:skips 1708a5da -->

A file that holds two episodes gets no line, because a line can name only one, and Plex shows it as before. Neither does a file whose episode Tabularr is not sure of, nor one whose number another file already has, because Plex takes two files at one number for two versions of one episode. A file whose episode Plex's own list of the order has at no number, or at more than one, gets none either. A release's sample, such as `Show.S02E01.sample.mkv` beside the episode's file, gets no line and is not counted when Sonarr lists the episode's file and not the sample, so the episode's own file keeps its line. Where Sonarr lists neither, the same holds for a sample that runs 5 minutes or less beside a longer file of its episode, by the lengths MediaInfo read, and a sample whose length is not read yet is counted as a video of its episode. {task:c68ca265} removes such a sample. The result says how many got none, with a line for each reason. When no file of a series gets a line, the task writes no file for it, and the row of the series says why in one sentence, such as "No .plexmatch file was written, because each line would give a file an episode number that another file already has". The *Write .plexmatch Files* button on the series' card under *Episode Matching* then stays off with that sentence as its tooltip, until a sync of the Plex server changes what Plex shows of the series or you say which episode a file holds.

## What overrides it

<!-- task:overrides 1708a5da -->

Nothing is written into a library path that is read only, or while {setting:library_read_only} is on.

## Pitfalls and quirks

### A paused Plex connection

No file is written for a series while a Plex connection that holds it is paused because it answers as another server, as [Connections](../settings/connections.md#a-media-server-that-answers-as-another-server) says, and the result says why.

### Posters and locks set by hand on moved episodes are lost

An episode that moves to another season or number is a new episode to Plex. A poster you chose for it, and a field you locked on it, go with the old one. The options say so, and the result counts the files.

### Sonarr can replace the file

Sonarr can write `.plexmatch` files of its own. When "Series Plex Match File" is on there, on Sonarr's "Settings" page under "Metadata", Sonarr replaces Tabularr's file at its next refresh of the series. The options say so when it is on. Sonarr's own lines take the second episode of a double file away in Plex.

### A library that reads NFO files gets none

Plex does not read the NFO file of a video a line names, so a series in a library on Plex's NFO agent is skipped.

### Another task on the same series

A series that {task:79e7bc1a} or {task:3b3ffe32} is working on is skipped, and so is one whose watch history is being put back. The result names the task. Run this one again when that has ended.

### One order for every library

A series in two Plex libraries has one file, so both have to show it in the same order.

### Home users and friends

The save holds the server's own account, every Home user, and every friend who accepted your invitation. When one of them could not be read, as when plex.tv is away, nothing is written, and the result names that account and says what to do. A friend who has not accepted your invitation, whose watch history Plex gives Tabularr no access to, is left out, and the run names that friend. [Save Watch History](/manual/system-tasks/save-watch-history) says more.

## Examples

A dry run over a folder of anime.

| Series | Result |
|---|---|
| Lanternfish (2019) | Would write 24 lines for 37 files |
| Paper Harbor (2011) | Would write 96 lines for 104 files. 8 files get no line for holding several episodes |
| Cloud Chefs (2004) | Its .plexmatch was written by someone else |
| Detective Marlow (1996) | Would write 13 lines for 26 files |
| Harbor Lights (2016) | Its Plex library reads NFO files, which a .plexmatch turns off |
