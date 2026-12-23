---
title: Sync Title Tags
description: Sync Title Tags gives titles the tags your Auto Tagging rules owe them, and sends tag changes to Sonarr, Radarr, Lidarr, Plex, Jellyfin, and Emby and takes theirs in.
order: 24
covers:
  - task:15411cb5
  - src/Tasks/System/SyncTitleTagsSystemTask.php
  - src/Scheduling/TitleTagSyncSchedules.php
help:
  - task:15411cb5
---

## When to use it

It runs by itself every day and after a full sync of a connected app. Run it yourself after linking a tag, or to preview what a link would change. The links are on {page:Settings.Tags}.

## What it does

A tag set here and the same tag in Sonarr, Radarr, Lidarr, Plex, Jellyfin, or Emby drift apart over time. This task brings them back in line. A tag is on or off for a title, and each change made in a connection since the last sync is brought here and sent to every other connection the tag is linked to. A connection that cannot be read, or answers with no tags at all, changes nothing here.

## How it works

<!-- task:summary 15411cb5 -->

1. It applies the queued [Auto Tagging](../settings/title-tags.md#auto-tagging) rules. A rule whose conditions cannot be read is left out, and the run names it and ends with errors. After you fix the rule on {page:Settings.Tags}, the next run covers the titles that waited.
2. It sends the tag changes that wait to be sent.
3. It reads each connection's tags, whatever its tag sync is set to, and imports the new ones where its tag sync is on.
4. It brings here each change made in a connection since that connection's last read, for the links that pull. When a tag was added on one side and removed on the other between two syncs, the addition wins.
5. It sends each connection the changes made here that the connection does not hold yet, and reads the answer to confirm each one.

The order matters: because changes are brought in before anything is sent, a tag added in the other app is kept here instead of being deleted there.

The first run after you update Tabularr to this version also reads every tag linked to Plex, Jellyfin, or Emby on every title there before step 4, one library section at a time, which takes a minute or two on a library of 50,000 titles. A run you stop, or that reaches its *Time Limit Per Run*, keeps the sections it read, and the next run reads the rest.

### Undo

It changes no media file, but it does change tags here and in the connected apps, and nothing undoes that automatically. *Preview Changes Only* shows those changes first.

## What it needs

<!-- task:needs 15411cb5 -->

It needs a Sonarr, Radarr, Lidarr, Plex, Jellyfin, or Emby connection that is turned on to sync tags. Without one, the run applies the queued *Auto Tagging* rules, skips every step that asks an app, and ends on a line about the rules, so its daily schedule keeps applying the rules you save. Plex needs an API key in Tabularr even if its server accepts requests without one. Jellyfin and Emby need an API key and a server administrator, because Tabularr reads and writes a title's tags as that administrator.

## Options

<!-- task:options 15411cb5 -->

### Preview Changes Only

It reads the connections and reports what each sync would import, without changing any tag. The changes made in the other apps are brought here and compared only when the sync really runs, so the preview says so.

### Fetch Tags from Connections

The option is on by default. When it is on, the run reads the tags of each connected application again and imports the tags that are new there. When it is off, the run compares against the copy of the tags that Tabularr already holds and imports no new tag, which makes a scheduled run lighter. The tag changes that wait to be sent still go out either way.

### Connections to Sync

The connections to sync. The queued rules and the changes that wait to be sent are all processed whatever this lists.

## What it skips

<!-- task:skips 15411cb5 -->

A connection that is turned off or deleted is left out. A connection whose tag sync is off is still read, with one request to that app for all its tags, so its sync settings show its tags, and the run imports none of them. A connection that does not answer is named first in the closing line, with the address it was asked at and why, and the run ends with errors. A connection the connection monitor already found unavailable is not asked, and its tag changes wait until it answers again. A change a connection refuses waits for the next try and is named in the closing line, and the run ends with errors. A change the connection undoes at once, such as with its own auto tagging rule, is tried a few more times and then not sent again until the tag changes here. The changes of a link that stopped sending, because the linked app renamed or lost its tag, wait for you instead: the closing line says why the link stopped and how many changes wait, and the run ends without errors, because nothing failed. Open the tag in the tag editor to keep the link under the new name, link another app tag, or unlink it.

## What overrides it

<!-- task:overrides 15411cb5 -->

Its built-in schedule runs it every day at 04:00, and a connection's own schedule can run it for that connection alone. The tag sync after a full sync of an app is started by {task:df67aee3} and the Get Latest from All Libraries tasks.

## Pitfalls and quirks

### Media servers tag only movies and series
<!-- earlier name: Plex music has no labels -->

Plex labels only movies and series, and Tabularr sends Jellyfin and Emby tags only to movies and series too, so no link reaches an album.

### Jellyfin and Emby save the whole title

Jellyfin and Emby take a title's tags only as part of the whole title, so Tabularr reads the title, changes only its tags, sends all of it back, and reads it again to check the tags. A change you make to that title in the server at the same moment can be lost. A title whose tags read back otherwise counts as a change the server refused, as [What it skips](#what-it-skips) says.

### Jellyfin's tags include TMDB keywords

Jellyfin fills a title's tags with the keywords TMDB gives it, such as “new york city” or “sitcom”, so a Jellyfin connection holds many more tags than you made yourself. Set its sync's *Tags* to *Only Matching* before you turn its *Mode* to *Automatic*, or each keyword becomes a tag here.

## Examples

With no connection, each run ends with the line beside it.

| Run | Closing line |
|---|---|
| *Preview Changes Only* | Title tag sync preview completed. |
| The default | No connection syncs tags, because no Sonarr, Radarr, Lidarr, Plex, Jellyfin, or Emby connection is turned on. |
