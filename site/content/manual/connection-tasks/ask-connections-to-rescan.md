---
title: Ask Connections to Rescan
description: Ask Connections to Rescan asks each connection that covers a title to look at its folder again, and then reads what the media managers found back into Tabularr.
order: 5
covers:
  - task:eb7dd9e5
  - src/Tasks/User/Manage/AskConnectionsToRescan.php
  - src/Tasks/System/MediaManagerRescanLauncher.php
  - src/MediaServer/Notify/RescanConnections.php
  - src/MediaManager/MediaManagerTitles.php
  - src/Connections/Servarr/Services/LidarrFolderRescan.php
help:
  - task:eb7dd9e5
---

## When to use it

Use it after you changed files behind your other apps' backs, so Sonarr, Radarr, Lidarr, Plex, Jellyfin, and Emby see the change before their own next scan.

## What it does

A media manager rescans a title's folder on its own schedule, often hours apart. A media server notices a changed file when it scans a library, or when the system reports the change, and a network share often reports nothing. Until then, a file renamed, replaced, or added by hand is missing or out of date there, and so are the Tabularr columns that come from those apps.

The task asks every connection that covers a title's folder, and only those, to look at it now. It waits for the media manager, and once the run ends it reads the title's updated records into Tabularr.

It does not scan anything itself. [Scan and update](../../guides/your-library/scan-and-update.md) covers Tabularr's own scans.

## How it works

<!-- task:summary eb7dd9e5 -->

1. It works one title at a time, and every selected file of the title gets the same result.
2. It finds the connections that cover the title folder: the media manager by its root folders and the media servers by their libraries, each through the connection's path mappings.
3. It sends each media server one request for the folder, spaced out so a large run does not flood a server, and does not wait for them.
4. It sends the media manager one rescan command for the title and waits for it to finish, checking at growing intervals from 1 second up to 10, for up to 10 minutes.
5. When the run ends, one run of {task:0a44d5f0} over the rescanned titles reads what each media manager now knows.

Lidarr cannot rescan a single title, so it rescans the title's folder instead, the same folder {task:0a44d5f0} then reads. When the folder holds files of an artist Lidarr doesn't have, Lidarr adds the artist. A run that Tabularr starts by itself, as after a scan found a file Lidarr does not list, asks Lidarr to add none, so Tabularr does not bring back an artist you deleted in Lidarr.

A dry run sends nothing and names the connections it would ask.

### A whole library path

A run over a whole library path, or over every library, sends each connection one request for all of it instead of one per title, and waits for none of them. A media manager that is in the middle of moving titles is not asked, because the rescan would record files the move is still copying, and the result names it.

### Where to start it

| Place | Asks about |
|---|---|
| The arrow beside *Scan Libraries* on {page:Settings.Libraries} | Every library |
| The scan menu above the *Media Table* | The folder the table shows |
| *Scan* in a folder's or a title's right-click menu | That folder |
| *Run Task* | The folders and files you pick |

The menus offer it only where a connection covers the folder, and the message that follows names the connections it asks.

### Undo

A rescan changes no file, so there is nothing to undo.

## What it needs

<!-- task:needs eb7dd9e5 -->

It needs a connection that covers the title. A media manager covers it when one of its root folders holds the title and the title is added there. A media server covers it when one of its libraries holds the folder and Tabularr's library path names that server. When a service sees the media under another path, as in a container, the connection's path mappings have to map the folder. The connection's *Scan Requests* choice does not apply, because you asked for the rescan yourself.

## Options

<!-- task:options eb7dd9e5 -->

### Ask Media Managers and Ask Media Servers

Both start on. Turn one off under *Advanced* to ask only the other. A run with both off does not start.

## What it skips

<!-- task:skips eb7dd9e5 -->

A file directly in a library's root folder has no title folder, so it is skipped.

## What overrides it

<!-- task:overrides eb7dd9e5 -->

*Skip Processed Files* starts off, so every run asks again. The check for a file in use starts off too, because a rescan changes no file.

A run that a library scan queues has the check for a file in use on, as {setting:tasks.default_check_file_use} says, and so does a run a trigger queues for a file Sonarr or Radarr reported missing. Such a run asks only the media manager. A title with a file in use is then not rescanned yet, and the same run waits until the file settles or 12 hours have passed, as [A file still being copied waits](#a-file-still-being-copied-waits) says. The run looks again by itself, so its row on the {page:Tasks} offers no *Retry deferred files* button.

## Pitfalls and quirks

### A busy media manager finishes after the run

Sonarr, Radarr, or Lidarr can queue a rescan behind its own work. When the rescan has not finished within 10 minutes, the title is skipped with "The rescan did not finish", although it may still finish there. Run the task again later, or run {task:0a44d5f0} on its own.

### A media server finishes after the run

The task reports a media server's request as sent, not as done. A busy server, or a share that is slow to list, can take minutes. Check the media server itself to see the change.

### A missing path mapping reaches no connection

When a service sees a different path than Tabularr and no mapping links the two, the connection is not asked. A title that no connection covers is skipped with "No connection could be asked". Add the mapping to the connection on {page:Settings.Connections}.

### A file still being copied waits

Sonarr and Radarr move a title to another drive by copying it one file at a time. A library scan that finds the copy in progress asks for a rescan when the connection's *Scan Requests* is *All Changes*. A rescan during the copy would make Radarr record the part copied so far as the file's size, and make Sonarr forget the episodes not copied yet. So the rescan waits until the copy has finished, judged the way *Skip Files in Use* judges a file.

The run says what the title waits for, by title and by the file or folder that holds it, with the reason and the program when Tabularr knows it, such as "The Voice (2011) waits for S26E07, which is still being copied into its folder, and for 23 files Tdarr has staged to replace. Tabularr asks Sonarr to rescan it once they are done." Only those files hold the title, and only they are counted as in use, each with its own reason. The title's other files are skipped with "The title waits for a file in use".

The run waits as one run. Its row on the {page:Tasks} goes back to *Queued*, says what the title waits for and at what time the run looks again, and stays one row until the files settle, when it shows the run's result. Each later scan that asks for the same title while it waits joins that run, so no new row is added. A run that also asked about other titles has sent their rescans, so it cannot wait, and it queues one new run for the titles still held.

The wait ends 12 hours after the title was first held back, because some folders are always being written to, such as one a download client saves into. The rescan is then sent regardless, and the task log names the title and the file or folder that held it back. When Sonarr or Radarr does not answer that rescan, the same run keeps waiting and tries again every 30 minutes, and its row first names the program that did not answer. A file being played counts the same way. The 12 hours start again after that rescan, or once the title has settled.

## Examples

A series in Sonarr and Plex, an album in Lidarr alone, and a title no connection covers.

| Title | Result |
|---|---|
| `/tv/Shows/Severance (2022)` | Asked connections to rescan, with Sonarr and Plex in its details |
| `/music/Portishead/Dummy (1994)` | Asked connections to rescan, with Lidarr in its details |
| `/tv/Home Videos/Summer 2019` | Skipped: No connection could be asked |
