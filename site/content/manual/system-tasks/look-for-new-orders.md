---
title: Look for New Orders
description: Look for New Orders fetches the episode orders of series from TMDB and TVDB again and asks the media server, Plex, Jellyfin, or Emby, for a metadata refresh of each one, which is when Plex adds an order that TMDB offers.
order: 60
covers:
  - task:bc2eaf70
  - src/Tasks/System/LookForNewOrdersSystemTask.php
  - src/MetadataProvider/EpisodeOrders/EpisodeOrderFetch.php
  - src/MediaServer/EpisodeOrders/ShowRefresh.php
help:
  - task:bc2eaf70
---

## When to use it

It is the task behind the *Look for New Orders* button of the [Set Episode Order in Media Servers](set-episode-order-in-media-servers.md) dialog. Use the button when the order you want for a series isn't in the dialog's list yet, such as an episode group someone made on TMDB after the server last read the series. The dialog starts the task, so you can keep using Tabularr while it works.

## What it does

For each series, Tabularr fetches the episode orders TMDB and TVDB offer again, as *Fetch Other Orders* on a series' card under *Episode Matching* does, and asks the media server of the dialog, Plex, Jellyfin, or Emby, for a metadata refresh of the series. Plex adds an order that TMDB offers when it refreshes the metadata of a series. Jellyfin and Emby always offer the same orders, and the dialog counts their files against the orders Tabularr fetched. It also forgets what the dialog read of the series, so the dialog reads it from the server again when the task ends. No file on your disks changes, and the order a series follows in the server stays as it is.

## How it works

<!-- task:summary bc2eaf70 -->

1. It goes through the series one after another, and the line under the dialog's list says which one it is at, such as "Looking for new orders of 3 of 20 series…".
2. For each series it asks TMDB and TVDB for the series' orders, each provider only when one of its connections is turned on and it holds the series, and keeps every order each one answers with the count of your files at the same episode number there.
3. It then asks the server for a metadata refresh of the series, when the connection allows it, or only forgets what the dialog read of it, when it doesn't.
4. When it ends, the dialog's line says how many series it fetched and refreshed, with each problem once after the name of its series, and the dialog reads those series from the server again.

A provider or the server that did not answer is named once at the start of the line, with why, and is not asked again for the series after it. One that the connection monitor holds unavailable is not asked at all, and the line says since when. The run then ends *Completed with errors*, because what the others answered was still done.

<!-- fold Why doesn't the new order show at once? -->
The server answers the request for a metadata refresh at once, but it takes a few seconds for each series to fetch the series' data, and Plex then adds the order. An order Plex adds after the dialog read the series again shows when you press *Read Again from* Plex or open the dialog again.
<!-- /fold -->

### Undo

There is nothing to undo, because the task changes no order and no file. A metadata refresh is what the server does when you refresh a show's metadata there yourself.

## What it needs

<!-- task:needs bc2eaf70 -->

Start it with *Look for New Orders* in the *Set Episode Order in Media Servers* dialog, on a series' page or with *Choose Several* on and series checked. *Run Task* does not offer it. Asking the server for the metadata refresh needs *Allow Setting Episode Orders* turned on under the server's permissions, such as Plex Permissions or Jellyfin Permissions, on its connection in {page:Settings.Connections}.

## Options

<!-- task:options bc2eaf70 -->

### Media Server Connection

The Plex, Jellyfin, or Emby connection that is asked for a metadata refresh of the series, which the dialog fills in.

### Series

The series to look at, which the dialog fills in from the series you checked.

## What it skips

<!-- task:skips bc2eaf70 -->

It skips the fetch from TMDB or TVDB when none of that provider's connections is turned on or the provider holds no ID of the series, and the metadata refresh when the connection doesn't allow it. A series the server no longer holds is named in the closing line, and the task goes on with the rest.

## What overrides it

<!-- task:overrides bc2eaf70 -->

Nothing overrides it.

## Pitfalls and quirks

### It waits for Set Episode Order in Media Servers

It never runs while {task:79e7bc1a} runs, because both read and change what the server holds of the same series, so a press while a run sets orders starts once that run ends.

## Examples

| Moment | The dialog's line |
|---|---|
| You check 20 series and press *Look for New Orders* | "Looking for new orders of 20 series…" |
| It runs | "Looking for new orders of 3 of 20 series…" |
| It ends | "The orders came from TMDB and TVDB. Tabularr asked Plex for a metadata refresh of 20 shows. Plex takes a few seconds for each one, so an order it adds after that shows when you press Read Again from Plex or open the dialog again." |
| The connection doesn't allow the metadata refresh | "The orders came from TMDB and TVDB. Tabularr did not ask Plex for a metadata refresh of the show, because Allow Setting Episode Orders is off in its connection." |
