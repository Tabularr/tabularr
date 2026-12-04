---
title: Unlock Titles and Summaries in Plex
description: Unlock Titles and Summaries in Plex takes away the locks Lock Titles and Summaries in Plex set on episodes and movies, or every lock on their titles and summaries, so Plex's next refresh fetches them again.
order: 4
covers:
  - task:f716a4f8
  - src/Tasks/User/Metadata/UnlockMetadataInPlex.php
  - src/MediaServer/MetadataLocks/UnlockPlanner.php
help:
  - task:f716a4f8
---

## When to use it

Reach for it when Plex should look after the titles and summaries of a series or a movie again, as after [Lock Titles and Summaries in Plex](/manual/metadata-tasks/lock-titles-and-summaries-in-plex) locked one that has new episodes.

## What it does

It turns off the padlock beside a title or a summary in Plex. The text stays as it is, and Plex's next refresh of the series fetches it again.

| Episode | Before | After | After Plex's next refresh |
|---|---|---|---|
| Lanternfish S02E01 | Deep Water, locked | Deep Water | What Plex's provider says |

## How it works

<!-- task:summary f716a4f8 -->

1. It works one series or movie at a time, and each is one row of the run. Only the episodes and movies of the files you chose are unlocked, and the seasons and the series with them as *Unlock Seasons and Series* says.
2. It reads each item's own page from Plex, 100 pages per request.
3. With *Keep Other Locks* on, it unlocks what Tabularr locked and still shows the text it was locked with.
4. It reads the pages again to see what Plex took, and forgets those locks.

With *Unlock Seasons and Series* on, the locks Tabularr set on the seasons and the series go once no episode of the series keeps one. With it off, they stay.

### Undo

Run [Lock Titles and Summaries in Plex](/manual/metadata-tasks/lock-titles-and-summaries-in-plex) again, before Plex refreshes the series. It locks the text Plex shows then, so a text Plex has already replaced does not come back. If the unlock took away a lock you set by hand or another app set, the new lock counts as Tabularr's.

## What it needs

<!-- task:needs f716a4f8 -->

A Plex connection with *Allow Locking Metadata* turned on under Plex Permissions, in {page:Settings.Connections}. A dry run needs no permission.

## Options

<!-- task:options f716a4f8 -->

### Unlock Seasons and Series

The unlock applies to the seasons and to the series itself as well as their episodes, for the fields *Unlock Titles* and *Unlock Summaries* choose. A season and the series stay locked while an episode of the series keeps its lock, so they go with the last of their episodes. The option is on unless you turn it off. A movie has no seasons, so the option changes nothing of a movie.

*Undo Lock* takes everything its run locked, whatever this option says.

### Keep Other Locks

When the option is on, a lock that a person or another app set stays, and so does one of Tabularr's whose text someone changed since. The result counts them. When it is off, every lock on the titles and summaries of the chosen episodes and movies goes, and, with *Unlock Seasons and Series* on, those of the seasons and the series with them when the chosen files are every episode Plex has of the series.

## What it skips

<!-- task:skips f716a4f8 -->

## What overrides it

<!-- task:overrides f716a4f8 -->

It changes none of your files, so it runs while {setting:library_read_only} is on.

## Pitfalls and quirks

### A title you typed yourself

With *Keep Other Locks* off, a title you typed in Plex is unlocked as well, and the next refresh replaces it. Nothing keeps the text you typed, so run a dry run first.

### Locks on another Plex server

Tabularr remembers which server it locked items on, by the server's machine identifier. After a connection is pointed at another server, or Plex is installed anew at the same address, the new server's items have the same numbers as the old one's, and none of them is the same item. So the run leaves them alone, skips the series with *Its locks are on another Plex server*, and keeps the record. *Undo Lock* and this task reach those locks again once the first server answers at the connection. A lock the new server gets from a run of its own is kept apart from the old one's. When the first server will not come back, *Forget Earlier Server* in the connection's menu on [Connections](../settings/connections.md#forget-earlier-server) forgets its locks. While the connection is paused, as *Connections* describes, this task changes nothing on the new server and says why.

## Examples

| Series or movie | Result |
|---|---|
| Lanternfish (2019) | The titles and summaries of 34 episodes are unlocked |
| Harbor Lights (2016) | The titles of 40 episodes are unlocked. 40 locks were set in Plex or by another app and stay |
| The Glass Orchard (2021) | The title and summary of 1 movie are unlocked |
| Tidewater Radio (2012) | The series or movie has nothing to unlock |
