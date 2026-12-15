---
title: Save Posters
description: Save Posters saves the poster of each title a library scan or Get Latest fetched before you open a page that shows it, the newest title first, so the Recently Added strip finds its posters saved.
order: 66
covers:
  - task:a858a242
  - src/Tasks/System/SavePostersSystemTask.php
  - src/Tasks/System/SavePostersDuty.php
  - src/Library/Artwork/TitlePosterSaver.php
  - src/Library/Artwork/PosterSavesOwed.php
help:
  - task:a858a242
---

## When to use it

You do not start it. Tabularr starts it by itself in the background after a library scan or a *Get Latest* run that fetched titles whose posters are not saved yet, and the run shows in {page:Tasks} as any system task's does. A scan that found nothing new does not start it.

<!-- fold What does it mean that a poster is saved? -->
A poster comes from Sonarr, Radarr, Lidarr, your media server, TMDB, TheTVDB, or the album's own folder. Tabularr keeps a copy of each one it showed, so the next page shows it at once. A poster with no copy yet has to be fetched first, which takes a moment, and Tabularr fetches one at a time so that a page full of new posters does not hold up the rest of the app. This task makes the copies before you open the page.
<!-- /fold -->

## What it does

It saves one poster for each title: the one its card shows. When Sonarr, Radarr, Lidarr, or a media server has a poster for the title, that one is saved. The poster of TMDB or TheTVDB, or the cover in an album's folder, is saved only when none of them has one. Posters are saved in Tabularr's own data folder, and nothing is written into your library.

## How it works

<!-- task:summary a858a242 -->

1. When a library scan or a *Get Latest* run ends, Tabularr notes the titles it fetched. The scan does not wait for any poster.
2. Within about 15 seconds, Tabularr looks for titles among them whose poster is not saved. When it finds one, it starts this task. In the first five minutes after Tabularr started, the run waits until those minutes are over, so the pages you open first are not slowed by it, and {page:Tasks} shows when it starts.
3. The task saves one poster at a time, the newest title first, and its row says how many it saved of how many.
4. It ends when a library scan runs or waits, and starts again after the scan with the posters that are still not saved.

### When there is no more room

Tabularr keeps up to 2 GB of posters and other artwork, about 27,000 posters, and drops the pictures that were looked at longest ago when it passes that. Save Posters stops before that point, at about 1.8 GB, so it never pushes out a picture. When Tabularr has to drop pictures later, a poster this task saved that nobody has looked at yet goes before any picture you looked at.

A library whose posters all fit has every poster saved. In a larger one, the newest titles have theirs saved, and the poster of any other title loads when a page first shows it.

### Undo

There is nothing to undo, because the task changes no file of your library. *Stop* ends it, and Tabularr does not start it again for the same titles. The next scan or *Get Latest* run that fetches titles starts it for those.

## What it needs

<!-- task:needs a858a242 -->

It needs nothing. It asks the connections your titles come from.

## Options

<!-- task:options a858a242 -->

Its one option is the time limit. A run that stops at its time limit is followed by another one, which saves the rest.

## What it skips

<!-- task:skips a858a242 -->

It skips every title whose poster is saved already, and every title that no source has a poster for.

## What overrides it

<!-- task:overrides a858a242 -->

Nothing overrides it.

## Pitfalls and quirks

### A connection that does not answer

When a connection does not answer five times in a row, the task asks it for nothing more, and its closing line names it. Sonarr, Radarr, Lidarr, and the media servers are not asked at all while Tabularr already knows that they are unavailable. The posters it gives load when a page first shows them.

### How long it takes

A poster from TMDB took about a fifth of a second and 75 KB, so 1,000 posters take about four minutes. The first run over a library of tens of thousands of titles takes more than an hour. It takes no place from the tasks you start, so a task you start meanwhile does not wait for it.

## Examples

| Moment | The closing line |
|---|---|
| The run after a first scan | "Saved 60 of 60 posters." |
| A run in a library whose posters do not all fit | "Saved 24,900 of 69,600 posters. Save Posters stopped because the space Tabularr keeps for artwork is full. The 44,700 posters left load when a page first shows them." |
| A run a library scan ended | "Saved 250 of 1,200 posters. Paused for a library scan. The next run goes on after the scan." |
