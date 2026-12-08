---
title: Clear Connection Data
description: Clear Connection Data deletes what a deleted or cleared connection supplied, a few rows at a time, and leaves your files, titles, and tags.
order: 25
covers:
  - task:c1ea4d0a
  - src/Tasks/System/ConnectionDataClearSystemTask.php
  - src/Tasks/System/ConnectionDataClearLauncher.php
  - src/Tasks/System/ConnectionDataClearDuty.php
  - src/Connections/Registry/ConnectionDataClears.php
help:
  - task:c1ea4d0a
---

## When to use it

You never start it yourself. Deleting a connection, or choosing *Clear Data* in its menu on {page:Settings.Connections}, starts it.

## What it does

A connection leaves many records behind: a large Plex, Jellyfin, or Emby library can supply about 200,000. Deleting them all at once would freeze the page and block every other change to the database, so this task deletes them a few at a time while you go on working.

## How it works

<!-- task:summary c1ea4d0a -->

1. It waits for a running scan or sync to end, and holds back the next ones until it is done.
2. It deletes what the connection told Tabularr about your titles, episodes, and files:
   - its tags, labels, and custom formats
   - the alternate titles it gave
   - the cast and crew that only it supplied
3. It removes from each title the names, dates, ratings, and IDs that only this connection supplied, and what another source supplied takes their place. A title no source names any more takes its name and year from its folder.
4. It forgets how far it had read the connection, so the next scan reads it from the start.

While it runs, the connection's row on {page:Settings.Connections} says *Deleting* or *Clearing* with its progress, and has no menu.

### Undo

A cleared connection fills up again at the next scan, and a deleted one once you add it again. It changes no media file.

## What it needs

<!-- task:needs c1ea4d0a -->

It does not contact the connection, so it can clear one that is turned off or no longer reachable.

## Options

<!-- task:options c1ea4d0a -->

## What it skips

<!-- task:skips c1ea4d0a -->

These stay, whatever supplied them:

- your files and titles, with their seasons and episodes
- your tags and tag sync settings
- the library paths
- the matches you confirmed
- the record of what a restore from [the trash](../tasks/trash.md) should monitor again in Sonarr, Radarr, or Lidarr

The cast another media server wrote stays too, so clearing Jellyfin keeps the cast Plex gave a title, and so does the cast of a title that another connection to the same kind of server also holds.

## What overrides it

<!-- task:overrides c1ea4d0a -->

Nothing overrides it. A run that you cancel or that fails starts again within about 10 minutes and deletes what is left.

## Pitfalls and quirks

### The database file stays the same size

Tabularr reuses the freed space, and gives it back to the disk after *Optimize* on {page:Settings.Database}.

### Clear Data is refused

*Clear Data* is refused while a scan or sync is reading the connection. Cancel it or wait until it ends. Nothing reads a connection that is turned off, so it can be cleared at any time.

## Examples

Deleting a Plex connection that held 9,600 titles and 76,600 files took about a minute and freed about 75 MB for Tabularr to reuse.
