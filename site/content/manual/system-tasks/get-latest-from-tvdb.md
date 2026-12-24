---
title: Get Latest from TVDB
description: Get Latest from TVDB fetches every movie and series in scope from TVDB again, with its seasons and episodes, and no disk walk.
order: 17
covers:
  - task:92a9f0b3
  - src/Tasks/System/LibraryScanSystemTask.php
  - src/Library/ValueObjects/ScanGates.php
  - src/MetadataProvider
  - src/Connections/Tvdb
help:
  - task:92a9f0b3
---

## When to use it

Use it when you want TVDB's data for every title in some folders or libraries fetched again now, rather than as TVDB reports its changes. {task:dd26fdf5} keeps the data current day by day, so a run by hand is rarely needed.

Adding a TVDB connection, or turning one on again on {page:Settings.Connections} or in *Setup*, runs it once, so every title gets TVDB's data from the start, and a title that the earlier scans found with no ID is searched for by its folder name and year. When the run is canceled, the next *Library Scan* searches those titles instead, at most 1,000 of them, the ones that waited longest first, so a scan that finds new files still ends in minutes, and the scans after it search the rest. [How the scan tasks work](scan-tasks.md) covers what it shares with the other scans.

*Search Missing* on TVDB's *Missing* view in [Metadata Matches](../media-table/metadata-matches.md) runs under this task too, and asks TVDB only about the titles it has no data for.

## What it does

TVDB is where Sonarr gets its episode numbers, so its episode titles, air dates, and runtimes line up with your files far more often than any other provider's. It also knows a title's original language, country of origin, certification, genres, and network. This task reads all of it again for every title the run covers. A connection whose *Details to Keep* is *Detailed* also keeps each title's tags as keywords, its companies, its ratings in every country, and the official lists it is on, which [Keep more details](/guides/connections/thetvdb-and-tmdb#keep-more-details) describes.

## How it works

<!-- task:summary 92a9f0b3 -->

1. It finds each title's TVDB ID, and takes the first of these that it finds:
   1. A match you confirmed.
   2. The TVDB ID that Sonarr, Radarr, or a media server holds.
   3. An IMDb or TMDB ID that TVDB converts.
   4. An ID written in the title's folder name.

   Where the library path [reads its NFO files](../settings/libraries.md#nfo-files), an ID in the title's NFO file comes next, unless Sonarr, Radarr, or a media server names another one. Where the two IDs differ, the folder's is tried first and the file's only if it leads nowhere. A title none of these names is searched by its folder's name and year once its other sources have answered, and one it cannot decide waits in [Metadata Matches](../media-table/metadata-matches.md). A movie Radarr identifies is decided by the links on each candidate's TVDB page instead: a candidate that links Radarr's TMDB or IMDb ID is matched. With none, a candidate whose page links no other ID where Radarr holds one is matched when its name and year are Radarr's. Any other movie is not found, because a name alone often picks another film, and a candidate whose page links another film's ID is never matched. A movie an earlier search matched without these rules is searched again, and loses its TVDB data when no candidate passes them.
2. It checks each movie it fetched against Radarr's IDs, through the TMDB and IMDb IDs that TVDB's page for the film links, because a media server sometimes holds the TVDB ID of another film. When the links name another film, it looks for the TVDB ID whose links agree, and when none agrees, it keeps Radarr's ID over a media server's and marks the title with an ID conflict. A record whose links point to another film, and whose name and year are not Radarr's, is refused, and the movie is searched by name instead.
3. When two movies Radarr tells apart reach one TVDB record, the one found the weaker way gives it up: a media server's ID gives way to Radarr's ID or a converted one, and a search match to any of them. When the record's links agree with both movies' IDs, neither keeps it, unless you confirmed it for one. The same film in two Radarr instances keeps the record in both. A title whose IDs TVDB no longer holds is searched by name in the same run.
4. It signs in to TVDB once and keeps the sign-in for about a month, so later runs start straight away.
5. It fetches each distinct ID once, even when two titles hold it, and writes TVDB's answer beside the other sources' data. The closing line counts a title as changed only when the answer, seasons, or episodes differ from the ones held, so a run that gets the same answers again says none changed. A title TVDB could not answer for is named in the task log with its folder, the ID that was asked, and the reason, and the run adds one warning to {page:Settings.Events} that counts those titles and names the first five. A title TVDB holds nothing under is asked again only by {task:df67aee3}. A title that got no answer, or an answer Tabularr could not read, stays owed, so the next {task:bb3ab062} asks again, and after an answer Tabularr could not read it waits 1, 4, and then 16 hours between tries.
6. For a series it also fetches every season and episode, in the episode order the series follows. See [Episode orders](#episode-orders).
7. It applies the metadata priority order again to the titles it updated, so TVDB fills a field only where {page:Settings.Metadata} ranks it first or no higher source has a value.

Every title TVDB answered for credits TVDB in [the media panel](../media-table/the-detail-panel.md), with a link to its site, as its terms ask.

It also reads TVDB's poster, backdrop, and banner, each season's poster, and each episode's still. The panel shows them only where Plex, Sonarr, Radarr, Jellyfin, and Emby have none. For a title whose cast no other source lists, it reads the actors, directors, writers, and producers, with their photos. A Plex connection that is turned off lists none, so a title whose cast came from that Plex takes TVDB's, and shows the cast of Plex again once that Plex is turned on. The images are downloaded when a page first shows them and kept with the rest of TVDB's data, which Tabularr fetches again before it is six months old, as {task:dd26fdf5} describes.

### Undo

It changes no media file, so there is nothing to undo. It only writes Tabularr's own record of TVDB's data, which deleting the TVDB connection removes.

## What it needs

<!-- task:needs 92a9f0b3 -->

It needs a TVDB connection that is turned on, on {page:Settings.Connections}. A released build comes with a TVDB key, so the connection needs no key of its own. Music libraries are never read, because TVDB holds no albums.

## Options
<!-- earlier name: include-all-libraries-and-libraries-to-cover -->
<!-- earlier name: worker-memory-limit -->

<!-- task:options 92a9f0b3 -->

*Include All Libraries*, *Libraries to Cover*, and *Worker Memory Limit* work as they do in every scan, which [Options every scan shares](scan-tasks.md#options-every-scan-shares) describes.

A run that names folders reads the titles in those folders.

## What it skips

<!-- task:skips 92a9f0b3 -->

A title the search by name cannot decide waits in [Metadata Matches](../media-table/metadata-matches.md), and one you marked as not on TVDB is not searched or fetched again until its folder name changes, even when Sonarr, Radarr, or an NFO file names its TVDB ID. The *Missing* view there lists every title without a TVDB match that you have not hidden, with the reason, and every match you confirmed whose record TVDB no longer has. Tabularr keeps such a match and says so on the title, because only you choose the record that replaces it. An album is left alone. An ID that TVDB said it has nothing for is not asked about again for 150 days, unless the ID changes. A connection Tabularr currently sees as unavailable is skipped without sending a request.

## What overrides it

<!-- task:overrides 92a9f0b3 -->

It has no schedule of its own, because {task:dd26fdf5} keeps TVDB's data up to date every day.

## Pitfalls and quirks

### The first run takes a while

Tabularr asks TVDB about 20 times a second: once per movie, and twice or more per series, with:

- one request for the title
- one request for each 500 of its episodes
- one request for each season that has a plot in your language

A library of 9,400 movies and series takes about 10 minutes, including the episodes of its 2,200 series, not counting season plots, which add at most about 4,600 requests, or about 4 minutes. After it, {task:dd26fdf5} fetches only what TVDB changed and a slice of the oldest titles each day, so the next full fetch is spread over 60 days, starting 90 days from now.

### Episode orders

A series' episodes can be numbered in more than one order, such as:

- the order they aired
- the order of a DVD release
- one unbroken count
- a streaming service's seasons

TVDB's episodes are matched to your files by name, date, and position rather than by number, so the order only decides what TVDB's season and number columns show, and which numbers count as your files' own.

The order comes from the first of these that names one:

1. The order you chose for the series in [Metadata Choices](../media-table/metadata-choices.md), or with *Set in Tabularr* under *Episode Matching* in {page:ReviewMatches}.
2. Sonarr's order for the series, because Sonarr names the files in it.
3. The order the series sets for itself in Plex, unless it is one of TMDB's episode groups.
4. The order the series' `tvshow.nfo` marks as active, where the library path [reads its NFO files](../settings/libraries.md#nfo-files). tinyMediaManager writes one.
5. *Episode Order* of the library path, in its [Metadata](../settings/libraries.md#metadata-of-a-path).
6. Aired.

TVDB's Aired, DVD, and Absolute orders are its own. An alternate order, such as Netflix's, has the name Sonarr shows for it. When TVDB does not offer the order for a series, its aired order is fetched instead, and the media panel says so. An episode the order numbers differently still gives your file its name, date, and image. [How episodes are matched](#how-episodes-are-matched) covers that.

TVDB marks a few series whose order it does not trust as randomized, such as a series a streaming service shows in another order to each viewer, and *Episode Order Randomized* in the TVDB Title columns shows the mark. On such a series, a match on TVDB's aired order that only the file's episode number supports is *Review* rather than *Sure*, even at the file's own number, so that file does not count as being at the same episode number in that order, and [Episode orders](../media-table/episode-orders.md) does not count TVDB's aired order as matching every file of the series while one waits. A match that the file's episode title or air date supports stays *Sure*, because the mark doubts TVDB's numbers and not its episodes, and so does the match of a file Sonarr manages, because Sonarr has it on that episode. The order itself stays the one the list above chose, and a file whose number agrees still gets TVDB's name, date, and summary.

What Plex does with TVDB does not affect this task, which asks TVDB directly. [Plex after TVDB](/guides/connections/plex-after-thetvdb) covers the orders in Plex.

### TVDB gives no episode crew

TVDB keeps an episode's directors and writers on the episode's own page, which would take a request for every episode: 78,600 for a library of 9,400 titles. Tabularr leaves them to TMDB, whose season pages include them.

### How episodes are matched

A file is matched to the provider's episode it really is, whatever number the provider gives that episode. A match needs two of these to agree: the same name, a name with nearly the same words, the same air date, the runtime, or its position between two matched episodes. A name of three words or more that no other episode has is enough on its own, unless the dates differ or a media server shows another episode. A name such as Episode 12 counts for nothing. Two names of one form with other numbers, such as Diary 01 and Diary 02, say the file is another episode, so the episode at the file's number gives it nothing unless the dates agree. A special is treated in a similar way, because Sonarr and TMDB often number the specials of a series differently: when a special's name is clearly not the name the provider has at its number and no air date can be compared, the special gets nothing from that episode and is marked *Review* with *Conflict* in *Proofs*. This applies only to a series in which at least three files were matched by their names, which shows that both sides name its episodes in the same language. Only where there are no names and no dates at all does the number decide.

A file Sonarr manages is the episode Sonarr has it on, because you check which episode a file holds when Sonarr imports it, so on TVDB's aired order, the one Sonarr numbers by, its match is *Sure* and *Proofs* adds *Sonarr*, and a file name that names another episode is out of date and changes nothing. In every TMDB order, such a file is the episode TMDB itself links to that TVDB episode, *Sure*, with *Converted ID* and *Sonarr* in *Proofs*, even where TMDB gives that episode another title or date. It waits under *Needs Review* only where TMDB links the TVDB episode to no episode, or to more than one, and its title or date disagree. Sonarr's episode also decides for a file Sonarr does not manage where nothing else names one. When the name of such a file holds the title of another episode than the one Sonarr has at its number, and no media server shows a third episode, the file is matched to the episode its file name holds, and *Proofs* adds *Sonarr Differs*. Where that title is not the name Sonarr gives the episode, the match is never *Sure*. It waits under *Needs Review* until you choose the file's episode in *Choose Episodes*, because nothing but the file's name speaks for either episode. A media server that shows Sonarr's episode does not change that, because it read the file's number just as Sonarr did. The title can name an episode in another season, a special, or an episode of a season numbered by year, and two files in a row can hold the two halves of one episode. A media server alone never overrules Sonarr. A name that holds another episode's title only by chance keeps Sonarr's episode: `Show - S01E03 - Pilot Program.mkv` stays on the episode Sonarr calls The Pilot Programs, because its words are close to that name, and it stays there too when another file is already the episode named *Pilot*. A file whose title is the name Sonarr gives the episode at its number also stays there when the provider only names that episode in other words, and a title such as "AP vs. Disastro II" is the second episode of that name, not the one called "AP vs Disastro".

A file named by its air date in place of an episode number, such as `Show - 2024-03-06 - Title.mkv` of a daily series, is the episode that aired on that date. In a series Sonarr doesn't manage, Tabularr puts such a file on the episode the provider lists on that date, in the order Tabularr numbers the series by, and its match is *Sure* with *Date* in *Proofs*. When two or more episodes aired on that date, the episode title after the date decides where it names one of them. Otherwise the file is marked *Review* until you choose its episode in [Choose Episodes](../media-table/episode-orders.md#choose-the-episodes), because nothing else in its name tells the episodes of that day apart.

An episode can have a second copy, such as a 720p file beside a 1080p one. The episode is matched by its file, the one Sonarr has on it where Sonarr manages the series. When a copy's file name gives another episode's title or numbers another episode, the copy may hold that other episode, so the episode is marked *Review* with *Conflict* in *Proofs* in every order, even where Sonarr has its file on the episode. [Compare Episodes](../media-table/episode-orders.md#compare-the-episodes) lists each copy, and says what you can do about such a copy.

The columns of the TVDB and TMDB episode match groups show the result. *State* is *Sure* for a match, *Review* where one sign or none was found, and *No Match* where the provider lists no such episode. *Proofs* shows what agreed. An episode in *Review* still gets the provider's text as long as the number agrees and nothing points the other way.

### A refused key ends the run early

When TVDB refuses the key, the run stops and says so, because every later request would be refused too. No title counts as failed, and every title keeps what Tabularr holds of it. {page:Settings.Status} shows the refusal until a run finishes. Enter a key of your own on the connection, and the next run [goes on where this one stopped](#a-run-that-ends-early-goes-on-the-next-time).

### TVDB throttles a run that sends too many requests

TVDB answers 429 Too Many Requests when it gets more requests than it allows, and the run waits before it asks again. A run that keeps getting 429 after every retry stops, and the next run goes on where it stopped. {page:Settings.Status} warns about a run that stopped this way or that got 20 or more of them, until a run finishes with fewer.

### A run that ends early goes on the next time

When TVDB ends a run early, or you cancel it, the next run of this task starts with the titles after the last one TVDB answered for and then goes round to the first ones, so every title gets its turn also when each run ends early. It makes no difference whether you or a schedule starts the next run. A canceled run goes back at most 300 titles. A run of some folders keeps its own place, apart from the runs of the whole library.

## Examples

While no TVDB connection is turned on.

```text title="Closing line"
Nothing was refreshed, because no connection that this task reads is enabled.
```
