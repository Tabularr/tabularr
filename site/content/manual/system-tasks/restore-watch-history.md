---
title: Restore Watch History
description: Restore Watch History puts a saved watch history back on Plex, Jellyfin, or Emby, finds each file by the episode it holds, and shows every change before it makes one.
order: 33
covers:
  - task:56b77da5
  - src/Tasks/System/WatchHistoryRestoreSystemTask.php
  - src/MediaServer/WatchHistory
  - src/Connections/Plex/WatchHistory
  - src/Connections/Jellyfin/WatchHistory
  - src/Web/Views/partials/settings/backups/watch-history-restore-dialog.php
  - src/Web/Views/partials/settings/backups/watch-history-preview.php
  - src/Web/Views/partials/settings/backups/watch-history-lines.php
  - web/assets/js/app/settings-watch-history.js
help:
  - task:56b77da5
  - dialog:watch-history-restore
  - subject:watch-mark-dated-today#plex-dates-it-today
---

## When to use it

Use it after a media server lost what people watched, or after an episode order change moved watched marks onto the wrong episodes. *Restore…* on a row of the *Watch History* section of {page:Settings.Backups} opens its dialog. [Save Watch History](save-watch-history.md) makes the saves.

## What it does

It makes each account's watched marks on the server match the save again. By default it only adds marks. It finds a file even if it was renamed, moved, or replaced since, and writes nothing where the server already has it right.

## How it works

<!-- task:summary 56b77da5 -->

1. When the dialog opens, it starts a dry run, which reads the server and changes nothing. The account boxes are grayed out until its answer arrives.
2. The dialog shows, for each account, how many marks are already right, would change, and would be left alone, with the first lines of each. What a run would take away has its own list, *Will Lose Marks*, shown first.
3. *Restore* needs a dry run of the options as they are now, so after you change an option, or when the results of a dry run did not load, press the *Dry Run* button again. *Edit Options…* in a dry run's task monitor opens this dialog on any page with that dry run's accounts, titles, and *Clear Marks Not in the Save*, and starts a dry run of them.
4. The restore writes one item at a time and reads each back. A server can take a mark a few seconds after it answers, so once every account is written, the restore reads the marks that still differ again, for up to a minute, and names only what the server still did not keep. A task that puts the marks of each series back on its own, such as {task:1708a5da}, waits that minute once in a run for a server that kept none of them, and reads the marks of the series after it once more without the wait.

The task monitor counts the marks that were changed, were already right, were left alone, or failed, and the accounts that could not be read. Under the counts, *Marks Not Restored* lists each mark the server did not keep, with its episode, its account, and why, so you can see which episodes to look at. When the server did not keep a mark, the step reads *done with errors* under a warning sign, and its count says how many of the marks the server kept.

### How it finds the file

A mark goes to the first of these that the server still has:

1. The file that now holds the same episode or movie, by the IDs Tabularr matched it to.
2. The file it was saved from, wherever that file is now.
3. The file at the saved path, unless Tabularr knows it holds a different episode.

A save remembers each file and title by the number Tabularr's database gave it, and it remembers which database that was. After you restore an older backup of the database or start a new database, a number can belong to another file or title, so the restore then finds each file by its path and the episode it holds and follows no number. The dialog says so under *Titles*, offers no choice of titles, and *Chosen Titles* is turned off, because the titles of the save would be other titles now. A restore of every title still works. A save made before Tabularr remembered its database is treated the same way. On the same database, when the server still shows the same item at the saved path, the mark goes to that file, and the number is not followed either.

A mark that could land on the wrong episode is left out and listed under *Not Found*. A file with several episodes gets its marks part by part, and none if the server now splits it differently. When the server shows such a file as a single item, only a mark that all its episodes share is put back. When two marks land on the same item, both are put back.

### What it leaves alone

| What | Why |
|---|---|
| An episode played since the save | The server's own clock decides, so a wrong clock on either machine does not matter. A play Tabularr wrote itself does not count, so a restore that was cut off finishes on its next run. |
| A rating given since the save | It is newer than what was saved. Jellyfin does not say when a rating was given, so there the saved rating replaces it when *Clear Marks Not in the Save* is on. |
| What the save does not cover | A file or item whose mark was left out of the save keeps what it has, and so does an item with no file. With *Chosen Titles*, so does a file the save holds under another title. |
| More than the save has | With *Clear Marks Not in the Save* off, a higher play count, a later position, or a rating stays. |
| A library the save does not include | Nothing is cleared or lowered there, even where the server shares one mark between two libraries, as Plex and Emby do for a title in two libraries. |

### Undo

There is none, so save first. It changes no media file.

## What it needs

<!-- task:needs 56b77da5 -->

It needs the connection turned on, and *Allow Writing Watch History* turned on in its dialog on {page:Settings.Connections}, which starts off. A dry run needs neither. A restore keeps checking both as it goes, and ends soon after either is turned off.

On Plex, a restore also waits while the agent of any library has Tabularr as its primary provider. Plex matches every item of such a library again when it moves back to *Plex Series*, and a mark restored before that counts twice. The task then writes nothing, names the library, and says to move it back first, and {page:Settings.Events} gets the same row. It also writes nothing when it cannot read the agents of the server's libraries, because it then cannot tell whether one of them is in that state, and it says to run the restore again once Plex answers. A dry run still reads. [How agents work](../../guides/connections/tabularr-metadata-provider.md#how-agents-work) explains it, and a restore of the same save with *Clear Marks Not in the Save* turned on repairs play counts that doubled.

## Options

<!-- task:options 56b77da5 -->

| Option | What it does |
|---|---|
| *Accounts* | Uncheck an account to leave it out. The box at the head of the list checks or clears every account. An account the server no longer has, or no longer lets Tabularr read, is named and left out. |
| *Titles* | *Chosen Titles* restores only the titles you pick from the save that the library still has. It is off when the library database is not the one the save was made from, as [How it finds the file](#how-it-finds-the-file) explains. |
| *Clear Marks Not in the Save* | Also marks an episode unwatched, or lowers its play count, position, or rating, where the save says so. It is refused when a different server now answers at the connection than the one that was saved. While the connection is paused because it answers as another server, as [Connections](../settings/connections.md#a-media-server-that-answers-as-another-server) says, no restore writes at all, and a dry run still reads. |

## What it skips

<!-- task:skips 56b77da5 -->

An account that cannot be read or written is named in the closing line, and the other accounts are restored. The closing line, the progress, and the marks under *Will Change*, *Left Alone*, and *Not Found* name each account as the save does, as its row under *Accounts* does, even when the server calls it something else by now. The same goes for the account a Plex connection signs in as, when that is a different person than in the save.

Tabularr asks plex.tv who the Plex connection's token signs in as. While plex.tv does not answer, Tabularr cannot check that the token still belongs to the person whose marks the save holds, so that account takes none of them, because the token may belong to someone else by now. The dry run shows the account as *Cannot be read* and says why, and the restore of that account works again once plex.tv answers. A save made while plex.tv did not answer names nobody, so its marks could be anyone's. The save records that, and a restore puts none of those marks on the account the connection signs in as, which the dry run shows as *Cannot be read* with the reason. To restore that account, choose a save made at another time, when plex.tv answered.

## What overrides it

<!-- task:overrides 56b77da5 -->

Nothing overrides it. It has no schedule and no setting of its own, so the choices in its dialog decide each run. Turning off *Allow Writing Watch History* on the connection, or the connection itself, ends a restore that is running.

## Pitfalls and quirks

### Plex dates it today

Plex cannot be given a date, so whatever is put back shows as watched today, in the order it was watched before. Jellyfin and Emby keep the saved date.

### Marked by hand on Jellyfin and Emby

On these servers, an episode started before the save and marked watched by hand after it keeps its old date, so nothing shows that the mark is newer. *Clear Marks Not in the Save* takes that mark away, and the dry run lists it under *Will Lose Marks*.

### Continue Watching

On Plex, a series that is not watched to the end comes back to the top of Continue Watching, dated today; a series watched to the end does not. A restored position puts its movie or episode there too.

### Other tools

A restore sends nothing on Plex's live notifications, which many tools listen to. A plugin that passes watched marks on, such as a Trakt plugin for Jellyfin or Emby, or a tool that listens to Plex's webhooks, may be told about each restored mark. Turn such a plugin off for the restore if a second play in its history would bother you.

### Plex counts one play a request

A movie watched 40 times takes 40 requests, so restoring a large library can take hours. You can cancel it, and the next run carries on where it stopped. A run you cancel while it waits for the marks it wrote to show says how many it wrote and how many it did not see on the server yet, as in "Canceled after 4 marks were written. 4 were not seen on the server yet." The server may still take those, and the next run tells which it did.

## Examples

```text title="Closing line"
2 accounts got their watch history back. 8,226 are already so. 4 were played since the save and left alone. Morgan was left out. The server no longer has this account. 12 of 8,242 marks restored.
```
