---
title: Save Watch History
description: Save Watch History reads what each person has watched on Plex, Jellyfin, and Emby into a file only Tabularr can read, and changes nothing on the server.
order: 32
covers:
  - task:eaed39c0
  - src/Tasks/System/WatchHistorySaveSystemTask.php
  - src/MediaServer/WatchHistory/WatchHistorySaver.php
  - src/MediaServer/WatchHistory/WatchHistoryStore.php
  - src/MediaServer/WatchHistory/WatchHistoryWriter.php
  - src/Web/Views/partials/settings/backups/watch-history-save-dialog.php
  - src/Web/Views/partials/settings/backups/watch-history-accounts.php
help:
  - task:eaed39c0
  - dialog:watch-history-save
---

## When to use it

Run it before anything that could cost you a media server's watch history: a reinstall, a new library, a change to a show's episode order, or a disk you do not trust. [Restore Watch History](restore-watch-history.md) puts a save back. The *Watch History* section of {page:Settings.Backups} starts it and lists the saves.

## What it does

A media server keeps who watched what in its own database, under its own number for each item. When the item goes, so does the history. This task saves the history together with what it takes to find the item again: its file, and the episode or movie the file holds.

## How it works

<!-- task:summary eaed39c0 -->

1. It asks the server which accounts it has and which of them can be read.
2. For each account in turn, it reads every episode and movie the account has a mark for, library by library.
3. It writes the marks to one save per server, with a note of which library database it was made from, so a restore on another database does not follow the numbers of this one. If an account cannot be read to the end, the save names it and keeps nothing of it, so a restore never mistakes what was not read for what was not watched.
4. It deletes the server's oldest saves beyond *Saves to Keep*. The newest save that includes an account always stays, however old it is. The save with the most marks of an account also stays while a newer save holds less than half of them, so a server that lost its watch history does not push out the last full save with saves of almost nothing. When a connection used to reach a different server, that server's saves are counted separately, so they stay for it.

The task monitor lists each media server with how many accounts and marks were read and how many accounts could not be, followed by how many saves were written and how many older ones were deleted. It names no account. A run that finds no media server to ask, such as a scheduled run while every server is turned off, saves nothing and says which connection to add or turn on, on {page:Settings.Connections}, as the *Watch History* section does.

| What a save holds | Plex | Jellyfin | Emby |
|---|---|---|---|
| Watched, and how often | Yes | Yes | Yes |
| When it was last played | Yes | Yes | Yes |
| Where playback stopped | Yes | Yes | Yes |
| The star rating | Yes | Yes | No, because Emby keeps none |

Episodes and movies are saved. Music is not, and neither is a star rating for a whole series or season.

### Whose history it reads

| Server | Accounts |
|---|---|
| Plex | The server owner, with the connection's own access. Every Home user, including ones with a PIN and managed ones, and every friend you share the server with, with the access plex.tv gives the server owner. A friend who has not accepted the invitation is left out and named. |
| Jellyfin, Emby | Every user who is not disabled, with the connection's API key. |

The access to other people's Plex accounts is requested from plex.tv for the run and kept in memory only until it ends. It is never written to a file, a database, or a log.

<!-- fold What is a Home user, and what is a friend? -->
Plex lets whoever owns a server put family members into a Plex Home. A Home user switches profiles on the same TV, with or without a PIN. A friend has a Plex account of their own and sees the libraries you share. Plex gives the server's owner access to what both of them watched on that server.
<!-- /fold -->

### Where the saves are

In the `watch-history` folder in the data folder, one folder per save. Only the account Tabularr runs under can read it, and no settings page moves it. The saves are not part of a database backup, a settings file, or a support export, so copy the folder yourself before you move to another machine.

### Undo

It changes no media file and nothing on a server. An older save it deletes under *Saves to Keep* is gone for good.

## What it needs

<!-- task:needs eaed39c0 -->

It needs a Plex, Jellyfin, or Emby connection that is turned on. For the Home users and friends of a Plex server, the connection's key has to belong to the account that owns the server, and plex.tv has to be reachable. When plex.tv does not answer, the save still reads the connection's own account, but it records that Tabularr could not check which person that account signs in as, and a restore puts none of that account's marks back. Path mappings matter for a restore, because a save finds a file by the path this machine opens it under.

## Options

<!-- task:options eaed39c0 -->

| Option | What it does |
|---|---|
| *Media Servers to Save* | Only these are saved. Empty saves every server. |
| *Accounts to Save* | The dialog's *Chosen Accounts*, where the box at the head of the list checks or clears every account. Empty saves every account, including ones that join later. |
| *Saves to Keep* | How many full saves to keep for each server. 0 keeps them all. A save of chosen titles does not count. The save with the most marks of an account stays beyond the number while a newer save holds less than half of them. |

## What it skips

<!-- task:skips eaed39c0 -->

A server that does not answer is named once at the start of the message, with why, and the other servers are saved. A server the connection monitor holds unavailable is left out and asked nothing, and the message says since when. Either way the run ends *Completed with errors*. When no server could be saved for another reason, the run fails.

## What overrides it

<!-- task:overrides eaed39c0 -->

It has no schedule of its own. You can add one on {page:Settings.Schedules}, with the same options.

## Pitfalls and quirks

### A save that names an account it could not read

The badge in the *Accounts* column says how many, and hovering over it says who and why. A friend who has not accepted your invitation is named in every save. An account that failed in this run also ends the run with a warning, and the server's step in the task monitor reads *done with errors*. An account deleted on the server while the run read it is named with "The server no longer has this account."

An account cannot be read to the end when its list of marks changes while Tabularr reads it, such as when someone starts or finishes an episode at that moment. The list is read page by page, and a change can shift an item past the page being read. The next save reads it again.

### Several saves of one server

Full saves are counted separately from saves of chosen accounts, so saving one person every day does not push out the weekly save of everyone.

## Examples

```text title="Closing line"
Saved the watch history of Plex: 6 accounts and 8,242 marks. Deleted 1 older save.
```
