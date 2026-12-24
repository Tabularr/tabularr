---
title: Get Latest from TMDB
description: Get Latest from TMDB fetches every movie and series in scope from TMDB again, with no disk walk.
order: 18
covers:
  - task:2522e26c
  - src/Tasks/System/LibraryScanSystemTask.php
  - src/Library/ValueObjects/ScanGates.php
  - src/MetadataProvider
help:
  - task:2522e26c
---

## When to use it

Use it when you want TMDB's data for every title in some folders or libraries fetched again now, rather than as TMDB reports its changes. {task:dd26fdf5} keeps the data current day by day, so a run by hand is rarely needed.

Adding a TMDB connection, or turning one on again on {page:Settings.Connections} or in *Setup*, runs it once, so every title gets TMDB's data from the start, and a title that the earlier scans found with no ID is searched for by its folder name and year. When the run is canceled, the next *Library Scan* searches those titles instead, at most 1,000 of them, the ones that waited longest first, so a scan that finds new files still ends in minutes, and the scans after it search the rest. [How the scan tasks work](scan-tasks.md) covers what it shares with the other scans.

*Search Missing* on TMDB's *Missing* view in [Metadata Matches](../media-table/metadata-matches.md) runs under this task too, and asks TMDB only about the titles it has no data for.

## What it does

TMDB knows a title's original language, countries of origin, certification, and alternate titles. This task reads all of it again for every title the run covers, along with the poster, backdrop, season posters, and episode stills, and the cast and crew of any title whose people no other source lists. A Plex connection that is turned off lists none, so a title whose cast came from that Plex takes TMDB's, and shows the cast of Plex again once that Plex is turned on. A connection whose *Details to Keep* is *Detailed* also keeps each title's keywords, companies, and ratings in every country, which [Keep more details](/guides/connections/thetvdb-and-tmdb#keep-more-details) describes.

## How it works

<!-- task:summary 2522e26c -->

1. It finds each title's TMDB ID, and takes the first of these that it finds:
   1. A match you confirmed.
   2. The TMDB ID that Sonarr, Radarr, or a media server holds.
   3. A TVDB or IMDb ID that TMDB converts.
   4. An ID written in the title's folder name.

   Where the library path [reads its NFO files](../settings/libraries.md#nfo-files), an ID in the title's NFO file comes next, unless Sonarr, Radarr, or a media server names another one. Where the two IDs differ, the folder's is tried first and the file's only if it leads nowhere. A title none of these names is searched by its folder's name and year once its other sources have answered, and one it cannot decide waits in [Metadata Matches](../media-table/metadata-matches.md). An ID TMDB no longer holds is not asked again for 150 days unless it changes, and the title falls back to a media server's TMDB ID or its IMDb ID. A title left with no ID TMDB holds is searched by name in the same run.
2. It checks each title it fetched against the IDs Sonarr or Radarr hold, through the TVDB and IMDb IDs that TMDB's page for the title links, because Sonarr or a media server sometimes holds the TMDB ID of another title. When the links name another title, it looks for the TMDB ID whose links agree, and when none agrees, it keeps Sonarr's ID over a media server's and marks the title with an ID conflict. A record whose links point to another title, and whose name and year are not the manager's, is refused, and the title is searched by name instead.
3. When two titles Sonarr or Radarr tell apart reach one TMDB record, the one found the weaker way gives it up: a media server's ID gives way to the manager's ID or a converted one, and a search match to any of them. When the record's links agree with both titles' IDs, neither keeps it, unless you confirmed it for one. The same title in two Sonarr or Radarr instances keeps the record in both.
4. It fetches each distinct ID once, even when two titles hold it, and writes TMDB's answer beside the other sources' data. The closing line counts a title as changed only when the answer, seasons, or episodes differ from the ones held, so a run that gets the same answers again says none changed. A title TMDB could not answer for is named in the task log with its folder, the ID that was asked, and the reason, and the run adds one warning to {page:Settings.Events} that counts those titles and names the first five. A title TMDB holds nothing under is asked again only by {task:df67aee3}. A title that got no answer, or an answer Tabularr could not read, stays owed, so the next {task:bb3ab062} asks again, and after an answer Tabularr could not read it waits 1, 4, and then 16 hours between tries.
5. For a series it also fetches every season and episode, in the episode order the series follows. See [Episode orders](#episode-orders).
6. It applies the metadata priority order again to the titles it updated, so TMDB fills a field only where {page:Settings.Metadata} ranks it first or no higher source has a value. For a movie Radarr gives no premiere date for, TMDB's release date wins over a media server's.
7. A title Plex lists no people for gets TMDB's actors, directors, writers, and producers. Plex's own list replaces them, unless Plex matched the title to a different show or movie, or the title is only in Plex libraries whose agent holds the [Tabularr Metadata Provider](../reference/tabularr-metadata-provider.md), because Plex lists there the people Tabularr sent it.

TMDB's poster and backdrop, each season's poster, and each episode's still show only where Plex, Sonarr, Radarr, Jellyfin, and Emby have none.

### Undo

It changes no media file, so there is nothing to undo. It only writes Tabularr's own record of TMDB's data, which deleting the TMDB connection removes.

## What it needs

<!-- task:needs 2522e26c -->

It needs a TMDB connection that is turned on, on {page:Settings.Connections}. A released build comes with a TMDB key, so the connection needs no key of its own. Music libraries are never read, because TMDB holds no albums.

## Options
<!-- earlier name: include-all-libraries-and-libraries-to-cover -->
<!-- earlier name: worker-memory-limit -->

<!-- task:options 2522e26c -->

*Include All Libraries*, *Libraries to Cover*, and *Worker Memory Limit* work as they do in every scan, which [Options every scan shares](scan-tasks.md#options-every-scan-shares) describes.

A run that names folders reads the titles in those folders.

## What it skips

<!-- task:skips 2522e26c -->

A title the search by name cannot decide waits in [Metadata Matches](../media-table/metadata-matches.md), and one you marked as not on TMDB is not searched or fetched again until its folder name changes, even when Sonarr, Radarr, or an NFO file names its TMDB ID. The *Missing* view there lists every title without a TMDB match that you have not hidden, with the reason, and every match you confirmed whose record TMDB no longer has. Tabularr keeps such a match and says so on the title, because only you choose the record that replaces it. An album is left alone. A connection Tabularr currently sees as unavailable is skipped without sending a request.

## What overrides it

<!-- task:overrides 2522e26c -->

It has no schedule of its own, because {task:dd26fdf5} keeps TMDB's data up to date every day.

## Pitfalls and quirks

### The first run takes a while

TMDB answers about 20 requests a second: one per movie, and two or more per series, with one for the title and one for each 20 of its seasons. A library of 9,400 movies and series takes about 8 minutes for the titles alone, and the seasons of its 2,200 series add about 2,200 requests. Plots, a movie's collection, and each episode's directors and writers come with those answers at no extra cost, except for one request or more for a series numbered by an episode group. Asking TMDB which of its episodes a TVDB episode is adds one request for each episode file Sonarr manages, at most 200 of a series in one run, asked once and again only when Sonarr moves the file or after 150 days. {task:dd26fdf5} asks this for the series that were never asked about. After it, {task:dd26fdf5} fetches only what TMDB changed and a slice of the oldest titles each day, so the next full fetch is spread over 60 days, starting 90 days from now.

### Episode orders

A series' episodes can be numbered in more than one order, such as the order they aired and the order of a DVD release. TMDB's episodes are matched to your files by name, date, and position rather than by number, so the order only decides what TMDB's season and number columns show, and which numbers count as your files' own.

The order comes from the first of these that names one:

1. The order you chose for the series in [Metadata Choices](../media-table/metadata-choices.md), or with *Set in Tabularr* under *Episode Matching* in {page:ReviewMatches}.
2. The TMDB episode group the series is set to in Plex, such as `The Movie Database (Seasons)`.
3. Sonarr's order for the series, because Sonarr names the files in it.
4. Another order the series sets for itself in Plex, unless it is one of TVDB's named orders, such as `TheTVDB (Streaming)`.
5. The order the series' `tvshow.nfo` marks as active, where the library path [reads its NFO files](../settings/libraries.md#nfo-files). tinyMediaManager writes one.
6. *Episode Order* of the library path, in its [Metadata](../settings/libraries.md#metadata-of-a-path).
7. Aired.

When Sonarr's order decides it and TVDB holds the series' episodes, Tabularr numbers the series by TVDB's order of that kind, because Sonarr numbers the files in TVDB's orders, and TMDB's order still decides TMDB's season and number columns.

An episode group is numbered the way Plex numbers it: its lists become seasons 1 and up, and a list that is mostly specials is season 0. When TMDB no longer offers a group, the next step in the list decides the order.

When TMDB does not offer that order for a series, its aired order is fetched instead, and the media panel says so. An episode the order numbers differently still gives your file its name, date, and image. [How episodes are matched](get-latest-from-tvdb.md#how-episodes-are-matched) covers that. For a file it cannot place, and for each file Sonarr manages, the run also asks TMDB which episode TVDB's ID names, and a file Sonarr manages takes that episode, as [How episodes are matched](get-latest-from-tvdb.md#how-episodes-are-matched) says.

When your files do not all sit at their own numbers in TMDB's aired order, every order TMDB offers for the series is fetched too, so you can see which one has your files at the same episode numbers. [Episode orders](../media-table/episode-orders.md) shows them.

[Plex after TVDB](/guides/connections/plex-after-thetvdb#use-a-tmdb-episode-group-for-one-show) says how to set an episode group in Plex, and why Plex may not list one you see on TMDB.

### Where TMDB's fields show

Once a TMDB connection exists, every field TMDB holds is available as a column, a filter rule, and a style rule under *TMDB* in the column list. Its title fields include the plot as *Summary*, the *Collection* TMDB puts a movie in, which ID it was asked with, and how it was matched. Its season and episode fields hold the season and episode each file is, with TMDB's own numbers, the plots, and an episode's *Directors* and *Writers*. Its episode match fields say how sure the match is. A rule can compare a TMDB field with the same field from another source, such as the TMDB year with the title's year. Three filter templates start from there: one for a year that differs, one for an original language that differs, and one for matches worth a look.

### A refused key ends the run early

When TMDB refuses the key, the run stops and says so, because every later request would be refused too. No title counts as failed, and every title keeps what Tabularr holds of it. {page:Settings.Status} shows the refusal until a run finishes. Enter a key of your own on the connection, and the next run [goes on where this one stopped](#a-run-that-ends-early-goes-on-the-next-time).

### TMDB throttles a run that sends too many requests

TMDB answers 429 Too Many Requests when it gets more requests than it allows, and the run waits before it asks again. A run that keeps getting 429 after every retry stops, and the next run goes on where it stopped. {page:Settings.Status} warns about a run that stopped this way or that got 20 or more of them, until a run finishes with fewer.

### A run that ends early goes on the next time

When TMDB ends a run early, or you cancel it, the next run of this task starts with the titles after the last one TMDB answered for and then goes round to the first ones, so every title gets its turn also when each run ends early. It makes no difference whether you or a schedule starts the next run. A canceled run goes back at most 300 titles. A run of some folders keeps its own place, apart from the runs of the whole library.

## Examples

While no TMDB connection is turned on.

```text title="Closing line"
Nothing was refreshed, because no connection that this task reads is enabled.
```
