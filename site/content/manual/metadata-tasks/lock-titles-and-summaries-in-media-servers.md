---
title: Lock Titles and Summaries in Media Servers
description: Lock Titles and Summaries in Media Servers keeps the titles and summaries that Plex, Jellyfin, and Emby show now for episodes and movies, so a metadata refresh or a change of episode order does not replace them. It locks them on every server that holds the series or movie, writes no text of its own, and one click undoes a run.
order: 3
covers:
  - task:20c92dd9
  - src/Tasks/User/Metadata/AbstractMetadataLockTask.php
  - src/Tasks/User/Metadata/LockMetadataInPlex.php
  - src/Tasks/User/Metadata/LockUndoLauncher.php
  - src/MediaServer/MetadataLocks
  - src/Connections/Plex/MetadataLocks
  - src/Connections/Jellyfin/MetadataLocks
  - src/Web/Controllers/MetadataLockController.php
  - src/Web/Views/partials/media-detail/metadata-locks.php
  - src/Web/Views/partials/task-monitor-undo-lock.php
  - src/Web/Presenters/LockUndoButton.php
  - src/Web/Presenters/TitleLockText.php
moved_from:
  - /manual/metadata-tasks/lock-titles-and-summaries-in-plex
help:
  - task:20c92dd9
---

## When to use it

Reach for it when an ended series or a movie is right in your media server today and you want it to stay so, above all a series that follows TVDB's order, whose names and summaries the server may replace later. It locks the series or movie in every Plex, Jellyfin, and Emby server that holds it.

## What it does

A media server fetches the title and summary of an episode or a movie again when it refreshes its metadata, and Plex also does when the series' order changes. A locked field is left as it is.

<!-- fold What is a locked field? -->

When you edit a field in Plex, a small padlock beside it turns on. It tells Plex to keep what the field says. Opening the same dialog and turning the padlock off gives the field back to Plex. Jellyfin and Emby keep the same choice as a list of locked fields of each item, which its *Edit Metadata* dialog shows as checkboxes, and *Name* and *Overview*, the title and the summary, are two of them. The task turns on the same padlock or checkbox, without changing the text.

<!-- /fold -->

| Episode | The server shows | After a refresh, not locked | After a refresh, locked |
|---|---|---|---|
| Lanternfish S02E01 | Deep Water | Episode 13 | Deep Water |

It writes no text of its own, and it changes none of your files.

## How it works

<!-- task:summary 20c92dd9 -->

1. It works one series or movie at a time, and each is one row of the run, named after the series or the movie. Only the episodes and movies of the files you chose are locked, whether that is one file, a season, or a whole library. A movie is one item in a media server, so its title and summary are locked as an episode's are.
2. It takes what the last sync of each server read: which item each file is, and whether the server shows the file wrong. An episode that is wrong or has no match is skipped without a request, and so is a movie the server has no match for.
3. For the other items it asks each server what is locked, 100 items per request, one request at a time. Plex says it only on each item's own page, and Jellyfin and Emby in their lists of items.
4. It leaves alone an item that is no longer the one the sync read, as after a change of order. Run the server's Get Latest task, such as {task:e2c0a608}, to read it again.
5. It leaves a field that is locked already and one that is empty, and counts both. Where Plex knows no title, it shows one it makes up, such as Episode 5, which counts as empty.
6. For up to 100 items at a time, it:
   1. Reads the items once more.
   2. Keeps a record of what it locks.
   3. Locks them. Plex takes the 100 items in one request. Jellyfin and Emby take one item a request, which sends the whole item back with *Name* and *Overview* added to its locked fields, because the server replaces every field of the item with what the request holds.
   4. Reads the items again to see what the server took.

   An item that changed since step 3 is left.

The dry run does the first five and shows what of each series or movie would be locked, counted by kind, such as "The titles and summaries of 1 series and 13 episodes would be locked." Where a field would not be locked of every item, because it is locked already or empty, the result counts each field, such as "14 titles and 13 summaries of 1 series and 13 episodes would be locked." *Run for Real* then locks an item only while it is the same item with the same text as the dry run showed. When *Run for Real* stopped the dry run before it reached a series or movie, the real run locks that series or movie as the server shows it then, as a run without a dry run does.

Where several servers hold the series, the result names the server before each detail, such as "Jellyfin: 2 titles are locked in Jellyfin already and stay so." When the run changes the series on none of them and the servers do not all have the same reason, the row counts the servers and the reasons, and a line for each reason names its servers.

### What a lock holds, and what stays open

| The server changes | With the lock |
|---|---|
| Title and summary, by a refresh or a change of order | Stay |
| Images | Change. Plex replaces an image of its own on a change of order even when you lock the image by hand. One you uploaded stays |
| Cast, directors, and writers | Change |
| IDs, such as TVDB's and TMDB's | Change |

A lock of Jellyfin or Emby changes nothing else of the item: what people watched, the episode order of the series, and every other field stay as they were.

A new file that the server gets later is a new item, and it is not locked until the task runs again.

### Undo

*Undo Lock* stands on the run, in the task monitor and on its row of {page:Tasks}, for as long as the task history keeps the run. It unlocks what that run locked and nothing else. A lock that was there before stays, and so does one on a text that someone changed since, because a locked text does not change by itself. A run that was canceled has the same button for what it got to.

After that, [Unlock Titles and Summaries in Media Servers](/manual/metadata-tasks/unlock-titles-and-summaries-in-media-servers) takes the locks away, whichever run set them. The text stays until the server's next refresh.

Each lock belongs to the server it was set on, by the ID the server gives itself, which Plex calls its machine identifier. Where the connection reaches another server by then, *Undo Lock* changes nothing there and says so, and works once the first server answers again. When that server will not come back, *Forget Earlier Server* in the connection's menu on [Connections](../settings/connections.md#forget-earlier-server) forgets its locks.

### Where it shows

The *Sources* tab of a series or a movie says under each server what Tabularr locked and when, with *Unlock*. It is Tabularr's own record, so a lock you take away in the server is forgotten the next time a lock task runs on the series.

## What it needs

<!-- task:needs 20c92dd9 -->

A Plex, Jellyfin, or Emby connection that has been read since the series was added, with *Allow Locking Metadata* turned on under the server's permissions, such as Jellyfin Permissions, in {page:Settings.Connections}. The permission is off until you turn it on, and neither a settings file nor a restored backup turns it on. A dry run needs no permission. When it is turned off while the task runs, the run ends before its next request. A server whose permission is off is left, and the others that hold the series are still locked.

Jellyfin and Emby answer the task only through an administrator of the server, whose user Tabularr reads items as, so the connection's API key needs no more than it has already.

## Options

<!-- task:options 20c92dd9 -->

### Lock Seasons and Series

The lock applies to the seasons and to the series itself as well as their episodes, for the fields *Lock Titles* and *Lock Summaries* choose. It locks only the seasons that hold the chosen episodes. A movie has no seasons, so the option changes nothing of a movie.

### Skip Wrong Episodes
<!-- earlier name: Skip Media Server: Wrong Episodes -->

A lock keeps what the server shows, so a wrong title would stay wrong. [Episode orders](/manual/media-table/episode-orders) says how Tabularr knows that a file shows as another episode. The result lists the episodes it skipped. Jellyfin and Emby count an episode, a series, or a movie as matched when it holds an ID of a provider such as TVDB's.

## What it skips

<!-- task:skips 20c92dd9 -->

## What overrides it

<!-- task:overrides 20c92dd9 -->

It changes none of your files, so it runs while {setting:library_read_only} is on.

## Pitfalls and quirks

### A series in two Plex libraries

Plex keeps what you watched, and the order of a series, for the whole server. A lock is different: each library has items of its own, and locking those of one leaves the others open. The result names the other libraries. Choose the files of both to lock both. A folder that two Plex libraries share is two sets of items for the same files, and both are locked.

### A whole item locked in Jellyfin or Emby

The *Edit Metadata* dialog of Jellyfin and Emby can also lock an item as a whole, which keeps every field. The task counts such an item's title and summary as locked already, and it never turns that lock off.

### An NFO file beside an Emby video

Emby reads the NFO file beside a video, if there is one, when it refreshes the metadata of the item. With Replace All Metadata chosen for the metadata refresh in Emby, an NFO file that names no locked fields takes the lock away, though the text stays for that metadata refresh. The next metadata refresh then replaces it. Run the task again after such a metadata refresh.

### Another task on the same series

A series that {task:79e7bc1a}, {task:3b3ffe32}, or a .plexmatch task is working on is skipped, and so is one whose watch history is being put back, because half of its episodes may still show the titles of before. The result names the task. Run this one again when that has ended.

### Everyone sees it

A lock is set on the server, not on one account, so Home users, friends, and every other user of the server see the same titles and have nothing to set.

### A server stops answering
<!-- earlier name: Plex stops answering -->

A series whose server does not answer fails, the run asks that server nothing more, and its message names the server once, by the name you gave it, with the address and why, as in "Lab Jellyfin did not answer, so the run locked nothing more on it." Each series after that on the same server is left as it was with the reason "Lab Jellyfin was not asked", and the closing line counts it among the series and movies not locked rather than among those that failed, as in "1 of 4 series and movies failed and 3 were not locked." A server the connection monitor already found unavailable is not asked at all, so the message says "the run locked nothing on it" and since when, and its series are counted as not locked in the same way. *Unlock Titles and Summaries in Media Servers* says "unlocked" and "not unlocked" in the same places. After three failed series in a row the run ends. What the server took before that is still recorded as Tabularr's, so *Undo Lock* reaches it. A request that was not answered is recorded too, because a busy server may carry it out later. *Retry Failed* takes the same files of each failed series again.

### The server refreshes the series at the same time
<!-- earlier name: Plex refreshes the series at the same time -->

A metadata refresh may change a text at the moment it is locked. The server then keeps the new one, and the result says how many. *Undo Lock* unlocks them too. Wait for the metadata refresh to end and run the dry run again if the new text is not the one you want.

## Examples

A dry run over a folder of series and a movie, with *Lock Seasons and Series* on for Cloud Chefs.

| Series or movie | Result |
|---|---|
| Cloud Chefs (2004) | The titles and summaries of 1 series, 4 seasons, and 52 episodes would be locked |
| Lanternfish (2019) | The titles and summaries of 34 episodes would be locked. 3 episodes are skipped. Plex shows 2 as another episode and 1 with no match |
| Harbor Lights (2016) | The titles of 40 episodes would be locked. 40 summaries are locked in Jellyfin already and stay so |
| The Glass Orchard (2021) | The title and summary of 1 movie would be locked |
| Tidewater Radio (2012) | It is not in Plex, Jellyfin, or Emby |
