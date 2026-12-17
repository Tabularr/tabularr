---
title: Rebuild Music Credits
description: Rebuild Music Credits rebuilds album and track credits from the tags already stored, for albums whose artist IDs conflict.
order: 22
covers:
  - task:e6bac94b
  - src/Tasks/System/RebuildMusicCreditsSystemTask.php
help:
  - task:e6bac94b
---

## When to use it

Use it when an album's artists look merged or wrong, such as one person credited under someone else's ID.

## What it does

An artist ID read from a bad tag can tie unrelated people together. This task clears the IDs the stored tags do not back up, and builds the credits again.

## How it works

<!-- task:summary e6bac94b -->

1. It finds the people whose MusicBrainz ID the stored tags contradict.
2. It picks the titles linked to them, and the albums with conflicting IDs. With *Rebuild All Music Titles* on, it picks every title with music tags.
3. It clears those IDs.
4. It rebuilds the credits of the chosen titles, in batches, from the stored tags. It does not read any file.

### Undo

It changes no file, so there is nothing to undo.

## What it needs

<!-- task:needs e6bac94b -->

A scan has to have read the music files already, because the tags come from the library. No connection is involved.

## Options

<!-- task:options e6bac94b -->

### Rebuild All Music Titles

When the option is off, only the suspect titles are rebuilt. When it is on, every title with music tags is rebuilt, which is what you want after a repair that was canceled partway.

## What it skips

<!-- task:skips e6bac94b -->

With *Rebuild All Music Titles* off, a title with matching IDs is passed over.

## What overrides it

<!-- task:overrides e6bac94b -->

It has no schedule.

## Pitfalls and quirks

### Canceling leaves it half done

The IDs are cleared before the rebuild starts. A run that is canceled or runs out of time says so, and after that only *Rebuild All Music Titles* finds every title that still needs its credits.

## Examples

Both runs are over one album whose tags are correct.

| Run | Closing line |
|---|---|
| The default | Cleared 0 artist IDs and read 0 files. Music credits: 0 before, 0 after. No changes needed. |
| *Rebuild All Music Titles* | Cleared 0 artist IDs and read 1 file. Music credits: 2 before, 2 after. 1 title rebuilt. |
