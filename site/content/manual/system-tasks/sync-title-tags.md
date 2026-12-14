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

A tag set here and the same tag in Sonarr, Radarr, Lidarr, Plex, Jellyfin, or Emby drift apart over time. This task brings them back in line, and a value it cannot be sure of never removes a tag.

## How it works

<!-- task:summary 15411cb5 -->

1. It applies the queued [Auto Tagging](../settings/title-tags.md#auto-tagging) rules. A rule whose conditions cannot be read is left out, and the run names it and ends with errors. After you fix the rule on {page:Settings.Tags}, the next run covers the titles that waited.
2. It sends the tag changes already queued.
3. It reads each connection's tags, whatever its tag sync is set to, and imports the new ones where its tag sync is on.
4. It copies what changed in the connected app onto the titles here.
5. It compares what is left and sends the differences.

The order matters: because changes are copied in before comparing, a tag added in the other app is brought here instead of being deleted there.

### Undo

It changes no media file, but it does change tags here and in the connected apps, and nothing undoes that automatically. *Preview Changes Only* shows those changes first.

## What it needs

<!-- task:needs 15411cb5 -->

It needs a Sonarr, Radarr, Lidarr, Plex, Jellyfin, or Emby connection that is turned on to sync tags. Without one, the run applies the queued *Auto Tagging* rules, skips every step that asks an app, and ends on a line about the rules, so its daily schedule keeps applying the rules you save. Plex needs an API key in Tabularr even if its server accepts requests without one. Jellyfin and Emby need an API key and a server administrator, because Tabularr reads and writes a title's tags as that administrator.

## Options

<!-- task:options 15411cb5 -->

### Preview Changes Only

It reads the connections and reports what each sync would import and send, without changing any tag. Changes coming from the other apps cannot be counted in advance, so the preview says those are reported when the sync really runs.

### Fetch Tags from Connections

The option is on by default. When it is on, the run reads the tags of each connected application again and imports the tags that are new there. When it is off, the run compares against the copy of the tags that Tabularr already holds and imports no new tag, which makes a scheduled run lighter. The tag changes that wait to be sent still go out either way.

### Connections to Sync

The connections to sync. The queued rules and changes are all processed whatever this lists, because they share one queue.

## What it skips

<!-- task:skips 15411cb5 -->

A connection that is turned off or deleted is left out. A connection whose tag sync is off is still read, with one request to that app for all its tags, so its sync settings show its tags, and the run imports none of them. A connection that does not answer is named first in the closing line, with the address it was asked at and why, and the run ends with errors. A connection the connection monitor already found unavailable is not asked, and its tag changes wait until it answers again. A change a connection refuses stays queued and is named in the closing line, and the run ends with errors. The changes of a link that stopped sending, because the linked app renamed or lost its tag, wait for you instead: the closing line says why the link stopped and how many changes wait, and the run ends without errors, because nothing failed. Open the tag in the tag editor to keep the link under the new name, link another app tag, or unlink it.

## What overrides it

<!-- task:overrides 15411cb5 -->

Its built-in schedule runs it every day at 04:00, and a connection's own schedule can run it for that connection alone. The tag sync after a full sync of an app is started by {task:df67aee3} and the Get Latest from All Libraries tasks.

## Pitfalls and quirks

### Media servers tag only movies and series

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
| The default | Completed: no connection syncs tags, because no Sonarr, Radarr, Lidarr, Plex, Jellyfin, or Emby connection is turned on. |
