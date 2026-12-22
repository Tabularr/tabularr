---
title: Fetch Other Orders
description: Fetch Other Orders fetches the episode orders TMDB and TVDB offer, such as DVD and Absolute, for every series whose orders Tabularr does not hold yet, so each series' Episode Matching card counts your files in each of them.
order: 63
covers:
  - task:6e993606
  - src/Tasks/System/FetchOtherOrdersSystemTask.php
  - src/MetadataProvider/EpisodeOrders/EpisodeOrderFetch.php
  - src/MetadataProvider/EpisodeOrders/EpisodeOrderLists.php
  - src/Tasks/System/FetchOtherOrdersOwed.php
  - src/Tasks/System/FetchOtherOrdersCatchUpDuty.php
help:
  - task:6e993606
---

## When to use it

You rarely need to start it yourself. A version of Tabularr before this one, 0.1.0-beta included, fetched the other orders only for a series whose files were not all at the same episode number in the *Aired* order, so a library it scanned holds, for most series, only *Aired*, and a series' card under *Episode Matching* on {page:ReviewMatches} has no row for *DVD*, *Absolute*, or an alternate order, even when Plex, Jellyfin, or Emby shows the series in one of them. After you update from such a version, Tabularr runs the task once by itself in the background, and the run shows in {page:Tasks} as any system task's does. A library Tabularr scans from the start needs no run, because a scan fetches every order of each series it finds, so a new install never runs it by itself.

Start it from *Run Task* when you want the orders of every series fetched now, such as after you turn on a TMDB or TVDB connection that was off.

<!-- fold What is an episode order? -->
A metadata provider such as TMDB or TVDB can number the episodes of a series in more than one way. *Aired* is the order the episodes were first broadcast in, *DVD* is the order of the discs, and *Absolute* numbers every episode from 1 without seasons, as many anime are numbered. Your files are named in one of these orders, and your media server shows the series in one of them, so Tabularr counts your files in each to show which order has them at the same episode numbers.
<!-- /fold -->

## What it does

For every series whose orders Tabularr does not hold yet, it asks TMDB and TVDB for each order they offer that Tabularr does not hold, keeps each one that answers, and counts your files at the same episode number in it. It does the same as the *Fetch Other Orders* button on one series' card, for the whole library at once. No file on your disks changes, and no order is set anywhere.

## How it works

<!-- task:summary 6e993606 -->

1. It goes through the series of TMDB and then of TVDB, each provider only when one of its connections is turned on, 50 series at a time.
2. For each 50 it asks the provider for the series' records in one go and then for the orders Tabularr does not hold in another, so the requests run side by side as a scan's do.
3. It leaves out the *Aired* order of a series whose files are all at the same episode number in it, because the episodes of *Aired* are the provider's episodes Tabularr holds already.
4. When it ends, its *Results* on the {page:Tasks} say how many series it fetched the orders of, and its closing line says from which providers and in how many requests.

After it, a series' orders are fetched again only on a day the provider's own list of changes names the series, so an airing show's orders follow its new episodes and an ended show's orders are fetched once.

### The run after an update

The first start after an update from a version whose scans did not fetch every order marks the run as owed. While it is owed, Tabularr starts the task by itself five minutes after it started, so the pages you open first are not slowed by it, with the task's own priority and time limit, and only when no run of it is unfinished. It asks only the providers whose connections are turned on, and it waits while neither TMDB nor TVDB is on. A run that stops at its time limit leaves the run owed, so Tabularr starts the next one about 10 minutes after it ended, and that one fetches the rest.

A series that TMDB or TVDB did not answer for, because the provider was down, did not answer in time, or was held by the connection monitor, keeps the run owed too. Its closing line says how many series wait for which provider, and Tabularr asks them again by itself about an hour later, then again after each wait an order that failed sets, until every series has had an answer. A provider that says it holds no such series or order has answered. Once a run reaches its end with an answer for every series, whether Tabularr or you started it, nothing starts it by itself again.

### Undo

There is nothing to undo, because the task changes no file and sets no order.

## What it needs

<!-- task:needs 6e993606 -->

It needs a TMDB or TVDB connection turned on in {page:Settings.Connections}, and the series' records fetched by a scan first, so a series a scan has not matched to the provider yet waits for the next scan.

## Options

<!-- task:options 6e993606 -->

Its one option is the time limit. A run that stops at its time limit keeps every order it fetched, and the next run fetches the rest. It ends as *Canceled*, and its line says how many series it fetched the orders of. The run Tabularr starts after an update takes the same time limit.

## What it skips

<!-- task:skips 6e993606 -->

It skips a series whose orders Tabularr holds already, which costs no request, and a series the provider did not answer for, which the next run asks again. An order that failed waits before it is asked again, as it does in a scan.

## What overrides it

<!-- task:overrides 6e993606 -->

Nothing overrides it. Tabularr deletes an order it fetched more than six months ago, as it does all of a provider's data, and the next scan that fetches the series again fetches the order again.

## Pitfalls and quirks

### A large library takes a while

A library of about 10,900 series sends TMDB and TVDB about 49,000 requests the first time, about two or three for each series on each provider, which took about 45 minutes in all and added about 22 MB to the database. The requests run side by side, but each provider limits how fast it answers, so let the run Tabularr starts after an update go on in the background, and keep using Tabularr meanwhile. A second run asks only for the series whose orders Tabularr still does not hold, so it sends almost nothing.

### A provider can end the run

When a provider stops answering or asks Tabularr to slow down, the run ends early and says so in its closing line. Run it again later, and it fetches only what is still missing.

A provider that did not answer is named at the start of the closing line, with why, such as "TMDB and TVDB did not answer, so the next run asks them again.", or in the run after an update "TMDB did not answer, so Tabularr asks for the orders it offers again by itself after a wait.", and the run ends *Completed with errors*. A provider that the connection monitor holds unavailable is not asked at all, and the line says since when.

## Examples

| Moment | Results | The closing line |
|---|---|---|
| The run Tabularr starts after an update from an older version | 10,888 series fetched | "Tabularr asked TMDB and TVDB for the episode orders in 48,740 requests." |
| The run after an update, when TMDB did not answer in time for one series | 84 series fetched | "Tabularr asked TMDB and TVDB for the episode orders in 402 requests. TMDB still owes 1 more, so Tabularr asks for its episode orders again by itself after a wait." |
| The run after an update, while TMDB was down | 85 series fetched | "TMDB did not answer, so Tabularr asks for the orders it offers again by itself after a wait. Nothing is accepting connections at api.themoviedb.org. Tabularr asked TVDB for the episode orders in 268 requests. TMDB still owes 85 more." |
| A second run | No changes needed | "Every series holds the episode orders its metadata providers offer, so nothing was fetched." |
