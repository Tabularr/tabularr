---
title: Get Recent Changes from Metadata Providers
description: Get Recent Changes from Metadata Providers fetches again the titles TVDB and TMDB changed since the last refresh, from each provider's list of changes.
order: 19
covers:
  - task:dd26fdf5
  - src/Tasks/System/LibraryScanSystemTask.php
  - src/Library/ValueObjects/ScanGates.php
  - src/MetadataProvider/MetadataProviderTitleSync.php
help:
  - task:dd26fdf5
---

## When to use it

It runs by itself every morning, so TVDB's and TMDB's corrections reach the library without a full update. [How the scan tasks work](scan-tasks.md) covers what it shares with the other scans.

## What it does

A provider's data keeps changing after a title is first fetched: a new season, a corrected date, a new certification. This task fetches only the titles each provider says changed, which keeps the daily number of requests small.

## How it works

<!-- task:summary dd26fdf5 -->

1. It reads the list of changed movies and series of each provider whose connection is turned on, one day at a time, starting from the day the last refresh ran. The first refresh starts from the day the provider's data was fetched, because nothing changed in your copy before then. TVDB's list names a series when any of its episodes changed. A day whose list could not be read, because a request timed out, is read again by the next refresh. A day whose list is longer than the provider serves costs only the titles of its own kind, as [A day too long to list](#a-day-too-long-to-list) says.
2. It fetches again every title in your library that the list names, unless the title was fetched after the end of the day the list names it, and every title still owed a fetch: because a source gave it a new ID, a scan could not reach the provider for it or for its episodes, the provider sent an answer about it that Tabularr could not read, or its Plex match turned out to be a different work and took Plex's cast along. Such a title is read with its cast, even when nothing else about it changed. After an error from the provider, a title waits 1, 4, and then 16 hours before the next try, and after the fourth error it waits for {task:df67aee3}. A refetched page that turns out to be about a different title is set aside, and the next scan of that title's folder or of every library searches for that title by name, because this refresh never searches.
3. When the last refresh is more than 60 days old, it reads the last 60 days and fetches every title last fetched before then, rather than reading further back. TVDB keeps its list for 90 days.
4. It fetches every title last fetched 150 days ago or more, with a series' seasons and episodes, because TMDB's terms allow its data to be kept for six months. TVDB's data follows the same rule. A title a provider no longer answers for loses that provider's data once the data is six months old. It also asks again about an ID from an [NFO file](../settings/libraries.md#nfo-files) that the provider said it had nothing for, 150 days ago or more.
5. It also fetches a slice of the titles fetched longest ago, once they are within 60 days of that limit, so a library fetched in one day is fetched again over 60 days rather than all on one day. See [The age refetch is spread over 60 days](#the-age-refetch-is-spread-over-60-days).
6. It fetches every title that was fetched in a different language or certification country than {setting:metadata.provider_language} and {setting:metadata.certification_country} name now.
7. After an upgrade to a version that keeps more of each provider's facts, such as a series' networks or a movie's budget, it fetches a slice of the titles each day for two weeks, a fifteenth of them on each run, until every title has been fetched once. A title fetched for another reason in those days leaves the slice. An upgrade that brings no new facts adds nothing to the run.
8. It asks TMDB which of its episodes each TVDB episode is, for the series Sonarr manages that Tabularr never asked this about. One run asks for up to half an hour, so a large library is done over several days. Tabularr goes by the answers to match the files of a series in TMDB's orders.
9. It applies the metadata priority order again to the titles it updated.

### Undo

It changes no media file, so there is nothing to undo.

## What it needs

<!-- task:needs dd26fdf5 -->

It needs a TVDB or TMDB connection that is turned on, on {page:Settings.Connections}, and titles that {task:92a9f0b3}, {task:2522e26c}, or a scan has already fetched.

## Options
<!-- earlier name: include-all-libraries-and-libraries-to-cover -->
<!-- earlier name: worker-memory-limit -->

<!-- task:options dd26fdf5 -->

*Include All Libraries*, *Libraries to Cover*, and *Worker Memory Limit* work as they do in every scan, which [Options every scan shares](scan-tasks.md#options-every-scan-shares) describes.

The refresh reads each provider's list for every title its connection has fetched, whichever libraries a run names. Its schedule names every library.

## What it skips

<!-- task:skips dd26fdf5 -->

A title no provider's list names is not fetched until its slice comes due. A title the provider never found, because the ID a source gave it leads nowhere there, is not asked about again; {task:df67aee3} asks about it on each run. The schedule is skipped while no metadata provider connection is turned on, and names any connection that only lacks its API key.

## What overrides it

<!-- task:overrides dd26fdf5 -->

Its schedule runs it every day at 06:30, and {page:Settings.SystemSchedules} changes that or turns it off.

## Pitfalls and quirks

### A stopped refresh carries on where it stopped

A refresh that is stopped partway, such as by a restart of Tabularr, leaves the days it was reading unread, so the next refresh reads them again. It fetches only the titles the stopped one did not reach, because a title fetched after the end of the day the list names it already holds that day's change. A series counts as reached only when its episodes were fetched after that day too, so a series whose refresh stopped after its own details and before its episodes is fetched again.

### A busy day costs a few hundred requests

TMDB lists about 6,000 changed movies and 2,000 changed series on a typical day, 100 to a page: from December 14 to December 17, 2026, a day took 55 to 62 pages of movies and 20 to 23 pages of series. Reading one day takes about 80 requests before any title is fetched. A daily run reads two days, the previous day in full and the current day so far, so it takes about 160.

TVDB lists about 15,000 changed episodes, 3,000 series, and 300 movies on a typical day, 500 to a page, so a day takes about 40 requests.

### A day too long to list

Tabularr reads up to 5,000 pages of one day's list from TMDB, which takes a little over four minutes. December 20, 2026, was an unusually long day with 1,704 pages of movie changes, and Tabularr reads it in full. On a day with more than 5,000 pages, Tabularr does not read the list. It then fetches again each of your movies it fetched before that day ended, once, however many such days there were, because fetching a movie costs TMDB one request, as asking about it does. It asks each of your series whether it changed in those days, one request for each 14 days, and fetches again only the series that did and the series whose answer failed, because fetching a series costs more requests than asking. Your series are not asked about a day only TMDB's movie list was too long for. While it asks, the task's line says it is checking each series and how many of them it has asked, such as "Checking 0 of 43 series for Dec 20, 2026", and the task log keeps a warning that says TMDB listed too many changes on those days, with each day's number of pages.

When the day that is too long to list is today, in UTC, a refresh leaves it for the first refresh after midnight UTC, because more can change before the day ends, and the task log says so.

It fetches the movies, and every title the other days' lists name, before it asks about the first series, and it fetches the series that changed among every 300 it asks before it asks about the next 300. A refresh that ends while it asks, because you stopped it, TMDB kept answering 429, or its time limit passed, therefore keeps what it fetched. The next refresh goes on where it stopped: it asks the series it had not reached, and asks the ones it had reached only about days that came after. The days count as read once every series was asked about them.

TVDB cannot be asked about one title, so after days its list is too long, every title of that kind is fetched again once.

### The age refetch is spread over 60 days

A title becomes part of the slice 90 days after it was fetched. Before that, only the provider's list of changes gets it fetched again, so a title the provider changes is fetched when it changes, which moves it out of the slice's reach. Each run fetches the smallest slice of the oldest titles that still gets every title fetched before it is 150 days old, as long as the refresh runs once a day.

After {task:2522e26c} or a first scan fetches the whole library in one day, the slice stays empty for 89 days. For the next 60 days each run fetches 1/60 of the titles the provider's list has not named: at most about 150 titles and 240 requests a day for a library of 9,200.

When the refresh has not run for some days, the next run takes a larger slice, and every title already 150 days old is fetched at once, so no title is kept longer than TMDB allows. A small library fetches at least one title a day once any title is within 60 days of the limit.

### A changed language fetches the whole library

A run after {setting:metadata.provider_language} or {setting:metadata.certification_country} changed fetches every title again. For a library of 9,400 movies and series that is about 11,400 requests to TMDB and up to 15,600 to TVDB, at about 20 a second, so about 10 minutes for TMDB and about 13 for TVDB. A run that stops partway carries on with the rest next time.

### Settings → Status warns when a provider throttles the refresh

TMDB and TVDB answer 429 Too Many Requests when they get more requests than they allow. A refresh that kept getting 429 from one of them, or got 20 or more, shows a warning on {page:Settings.Status} until a refresh finishes with fewer. A refused key shows its own warning.

## Examples

While no metadata provider connection is turned on.

```text title="Closing line"
Nothing was refreshed, because no connection that this task reads is enabled.
```
