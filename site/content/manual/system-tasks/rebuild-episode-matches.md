---
title: Rebuild Episode Matches
description: Rebuild Episode Matches matches the files of every series to the episodes of TMDB and TVDB again after an update that changed how Tabularr matches them, from what Tabularr already stores, so each series' Episode Matching card shows what the new version answers.
order: 65
covers:
  - task:2546dd68
  - src/Tasks/System/RebuildEpisodeMatchesSystemTask.php
  - src/Tasks/System/RebuildEpisodeMatchesDuty.php
help:
  - task:2546dd68
---

## When to use it

You do not start it. Tabularr starts it by itself in the background after an update that changed how it matches your files to the episodes of TMDB and TVDB, and the run shows in {page:Tasks} as any system task's does. An update that changed nothing about matching does not start it, and neither does a new install.

<!-- fold What is a match? -->
For each file of a series, Tabularr works out which episode of TMDB and which episode of TVDB the file holds, from its episode number, the episode title in its file name, what Sonarr says, and what your media servers show. That answer is the file's match. The cards under *Episode Matching* on {page:ReviewMatches}, the counts of each episode order, the cells of each media server, and the warnings on a card are all counted from the matches.
<!-- /fold -->

## What it does

It matches the files of each series again with the version of Tabularr you run now, so a series' card, its counts, its media server cells, its warnings, and the episodes the *Bulk Delete Guard* holds show what this version answers, and not what the version before it answered. No file on your disks changes, no order is set anywhere, and no provider or media server is asked anything.

### When Tabularr matches a series again

Tabularr matches a series again by itself whenever something a match is made from changes: a scan that finds a new or renamed file, the episodes of a provider fetched again, a media server read again, an order you set, or an episode you choose. Until something like that happens, a series keeps the matches it has. A new version of Tabularr can match some files differently, so after an update that changed how Tabularr matches, every series would keep the matches of the old version until one of those things happened to it. This task matches every series again once, right after the update, so no series waits for that.

## How it works

<!-- task:summary 2546dd68 -->

1. When Tabularr starts, it looks for series whose matches an earlier version made. Each series' matches carry the version of Tabularr that made them, so it finds them without matching anything.
2. When it finds any, it starts the task five minutes after Tabularr started, so the pages you open first are not slowed by it, and {page:Tasks} shows when it starts. It starts nothing while a library scan runs or waits, because the scan matches the series it reads by itself.
3. The task takes 10 series at a time. It matches each series again from the episodes, file names, and media server data Tabularr already holds, and then works out the series' details again, as a scan does after it matches a series, so its episode titles, its next episode, and its cards follow.
4. Before each 10 series, it ends when a library scan runs or waits, when you choose *Stop*, or at its time limit. On a server with little memory, such as 1 GB, it also ends when another task starts, and starts once that task has ended. Tabularr starts it again about 10 minutes after it ended, or after the scan or the other task, and the next run goes on with the series that are left.
5. A series whose matches this version made already, because a scan or another task matched it again meanwhile, is not matched a second time.
6. When it ends, its closing line says how many series it matched again, and how many matches of how many series changed.

Once every series is matched by this version, Tabularr looks again only once an hour, so it notices an older backup copy that you restore, and it starts nothing until the next update that changes how Tabularr matches.

### Undo

There is nothing to undo, because the task changes no file and sets no order. The matches it makes are the ones any scan of this version would make.

## What it needs

<!-- task:needs 2546dd68 -->

It needs nothing. It works from what Tabularr already stores, so a series whose episodes a scan has not fetched yet waits for that scan, which matches it.

## Options

<!-- task:options 2546dd68 -->

Its one option is the time limit. A run that stops at its time limit keeps every series it matched, and the next run matches the rest. It ends as *Canceled*, and its line says how many series it matched again.

## What it skips

<!-- task:skips 2546dd68 -->

It skips every series whose matches this version of Tabularr made, and every series with no episodes from TMDB or TVDB yet.

## What overrides it

<!-- task:overrides 2546dd68 -->

An episode you chose for a file in [Choose Episodes](/manual/media-table/episode-orders#choose-the-episodes) stays as you chose it, as it does in a scan.

## Pitfalls and quirks

### A card can change after an update

When an update changes how Tabularr matches, a series' card can change in the minutes after the update, such as a series that moves from *Wrong Order* to *Episode: Matched*, because the new version matches some files to other episodes. The task's closing line in {page:Tasks} says how many series changed.

### How long it takes

A library of about 10,900 series took about three minutes in all, less than a fifth of a second for each 10 series. It takes no place from the tasks you start, so a task you start meanwhile does not wait for it.

## Examples

| Moment | The closing line |
|---|---|
| The run after an update that changed how Tabularr matches | "The changes reach 2,980 matches. 82 of 10,888 series changed." |
| A run a library scan ended | "Paused for a library scan. The next run goes on after the scan. The changes reach 310 matches. 12 of 2,000 series changed." |
| A run with nothing left to do | "Every series was matched by this version of Tabularr already, so none was matched again." |
