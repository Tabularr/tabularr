---
title: How the Get Latest from All Libraries tasks work
description: Get Latest from All Plex Libraries, Get Latest from All Jellyfin Libraries, and Get Latest from All Emby Libraries read one server type whole, on their own schedule, with no disk walk.
order: 13
covers:
  - src/Tasks/System/MediaServerSyncSystemTask.php
  - src/Connections/Registry/MediaServerSyncOption.php
---

{task:e2c0a608}, {task:506e6fc9}, and {task:17fdcb5c} work the same way. They are separate tasks so each kind of server can have its own schedule and time limit.

## How they differ from Get Latest

{task:035ebe58}, {task:73a56416}, and {task:b299c95a} read the same servers, but each one covers a different amount of the library.

| Behavior | Get Latest from All Libraries | Get Latest |
|---|---|---|
| Covers | Every connection of that kind that is turned on | The folders or libraries the run names |
| Starts from | A schedule you add, or the command line | *Run Task*, a path's menu, or a schedule |
| Stops by itself | After two hours, unless you change the limit | At no limit |

## What each run does

1. It reads every library it covers on each connection that is turned on, whatever the server says about when things last changed.
2. It records the titles and files it read, and removes the records of items the server no longer lists.
3. It applies the metadata priority order again to those titles. An open *Media Table* then updates each row whose values changed, and leaves the other rows alone.
4. It reads the tags of the titles it updated, and queues {task:15411cb5} for a connection whose tag sync runs along with it, which a connection of Plex, Jellyfin, or Emby can have.

None of them changes a media file or goes through the folders on disk.

## How a run ends

If a server did not answer, the run ends with errors, and the closing line names it first, with the address it was asked at and why. A server the connection monitor already found unavailable is not asked, and the closing line says since when and why. If a server answered but could not be read in full, the closing line says how many servers were affected. A connection that answers as another server than the one its data came from is not read at all, and the closing line says why. A file on the server that matches no file here is counted in that line too. With no connection turned on, the run ends at once as completed.
