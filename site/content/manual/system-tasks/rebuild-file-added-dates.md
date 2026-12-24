---
title: Rebuild File Added Dates
description: Rebuild File Added Dates gives the files of a media server that was turned on or off, or deleted, their File Added date again from the media servers still in use.
order: 66
covers:
  - task:a37d48ec
  - src/Tasks/System/RebuildFileAddedDatesSystemTask.php
  - src/Tasks/System/RebuildFileAddedDatesLauncher.php
  - src/Library/Statistics/FileAddedDatesOwed.php
  - src/Tasks/System/ConnectionUseOwedDuty.php
help:
  - task:a37d48ec
---

## When to use it

You do not need to start it. Tabularr starts it by itself when a Plex, Jellyfin, or Emby connection is turned on or off, deleted, marked missing, or brought back, on {page:Settings.Connections}, in {page:Setup}, by an imported settings file, or by a restored backup. It also starts it after an update that finds such a server already off, and a few minutes after a run that stopped early. A run that Tabularr starts by itself in the first five minutes after Tabularr starts waits until those minutes have passed, and its row on the {page:Tasks} says when it starts, but a change of a connection made meanwhile starts it at once. You can start it yourself from *Run Task* to finish a stopped run at once, and a run with no file waiting ends at once and says so.

<!-- fold What is the File Added date? -->
Each media server records when it first saw a file. A file's *File Added* date in Tabularr is the earliest of those dates among the media servers that are turned on, so a server you turn off no longer counts. When no media server dated a file, Tabularr uses the file's modification time, and for a file that was rewritten, renamed, or moved, or that Sonarr or Radarr upgraded, the modification time of its earliest version, so a converted file keeps the date it first came into the library. The *File Added* column and sort on {page:MediaTable} show it.
<!-- /fold -->

## What it does

It works out the *File Added* date again for every file the changed server holds, from the dates of the media servers still turned on. A file that only that server dated has no *File Added* date afterwards. No file on your disks changes, and no media server is asked anything.

## How it works

<!-- task:summary a37d48ec -->

1. It reads which media servers were turned on or off, or deleted, since their files were last dated.
2. It works through the files of each such server 5,000 file IDs at a time, each batch in a short write of its own, so a scan or a sync never waits long for the database.
3. After each batch it keeps its place, so a run that *Stop*, a restart, or its time limit ends leaves its place, and the next run goes on from there.
4. A server that is changed again while the run passes its files starts over from its first file, so every file ends up with the date of the last change.
5. Its closing line says how many files' dates changed.

The same change starts {task:ea85805a} for the server's titles, which waits until this task has dated the files, and a title's own date is right from the moment of the change.

### Undo

It changes no file, so there is nothing to undo. Turning the server on again starts the task again, and the files take back the dates that server gives.

## What it needs

<!-- task:needs a37d48ec -->

It needs only the library. It contacts no connection.

## Options

<!-- task:options a37d48ec -->

Its one option is the time limit. A run that stops at its time limit keeps every date it changed, and the next run dates the rest. It ends as *Canceled*, and its line says how many dates changed.

## What it skips

<!-- task:skips a37d48ec -->

It takes no folders, because it works on the files of each media server that was turned on or off, and it leaves every other file as it is.

## What overrides it

<!-- task:overrides a37d48ec -->

It has no schedule of its own. A sync of a media server dates the files it reads by itself, so this task only follows a change of whether a server is in use.

## Pitfalls and quirks

### A file shows its old File Added date until the run reaches it

After a media server is turned off, a title already leaves that server's date out, but each of its files shows the date that server gave until this task reaches the file. On a library of more than 500,000 files, a server that held half of them took 9 to 16 seconds.

## Examples

| Moment | The closing line |
|---|---|
| A run after a Plex server was turned off | "27,600 File Added dates changed." |
| A run after turning off a server whose date was never the earliest | "Every file of the media servers turned on or off kept its File Added date." |
| A run that *Cancel* stopped, on its row on the {page:Tasks} | "The File Added date of 9,000 files changed so far." |
| A run with nothing left to do | "No file was waiting for its File Added date, so none changed." |
