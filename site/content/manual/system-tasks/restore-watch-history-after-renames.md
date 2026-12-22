---
title: Restore Watch History After Renames
description: Restore Watch History After Renames runs after a rename to an episode order or its undo, and after a Set Episode Order in Media Servers that was cut off, and gives each file the watched marks it had before.
order: 35
covers:
  - task:6f3d725e
  - src/Tasks/System/WatchPutBackSystemTask.php
  - src/Tasks/System/WatchPutBackDuty.php
  - src/MediaServer/WatchHistory/PutBack
help:
  - task:6f3d725e
---

## When to use it

You never start it yourself. It appears on the {page:Tasks} after {task:3b3ffe32}, or after undoing one, and after {task:dc7f9e6d} or {task:79c42c09} with *Keep Watch History* on, whether that run finished, was canceled, or was cut off. After {task:79e7bc1a} it appears only when that run was cut off, or when the server became unreachable before the marks were back.

## What it does

Plex, Jellyfin, and Emby remember what people watched per episode number. When a file gets a different number, it shows the watched marks of the episode that used to have that number. This task gives every file its own marks back, for every account that was saved.

## How it works

<!-- task:summary 6f3d725e -->

1. It asks the media server about the series every five seconds, until the server lists each file under its new name, no library of the server lists a file under the name it had before, and the server gives the same answer several times in a row. If the files are still missing after two and a half minutes, or a library still lists an old file name, it sends the server a library scan of the series' folder. A server that Tabularr cannot ask for that library scan is not waited for, as [A server that Tabularr cannot ask for a library scan](#a-server-that-tabularr-cannot-ask-for-a-library-scan) says.
2. It compares each account's marks with the ones saved before the change, file by file.
3. It writes what differs. A mark on a file that did not have one before is removed, but only in the run's own series.
4. It reads each change back and names anything the server did not keep.
5. Two minutes later it compares the server's marks once more, because Jellyfin reads a renamed series a second time and can drop marks then, and puts back anything that went.

An episode played since the save is left alone, as with [Restore Watch History](restore-watch-history.md).

A save belongs to the server it was read from. Where the connection answers as another server, the task asks it nothing and waits for the first one as it waits for a server that is away. When it does not come back, the save stays, and [Restore Watch History](restore-watch-history.md) with *Clear Marks Not in the Save* puts it back once it does. While the connection is paused, as [Connections](../settings/connections.md#a-media-server-that-answers-as-another-server) says, the task writes nothing there and tries again later.

### Undo

There is none, but the save it used stays under *Watch History* on {page:Settings.Backups}. It changes no media file.

## What it needs

<!-- task:needs 6f3d725e -->

It needs *Allow Writing Watch History* turned on in the connection's dialog on {page:Settings.Connections}. Without it, the history is saved but this task does not run.

## Options

<!-- task:options 6f3d725e -->

A run that stops at its time limit ends as *Canceled*, says what it did, and leaves the rest to the next run, which goes on from there.

## What it skips

<!-- task:skips 6f3d725e -->

An account that cannot be read or written is named in the closing line, and the other accounts are put back. That account is tried again when the task is.

## What overrides it

<!-- task:overrides 6f3d725e -->

Canceling it ends it for good, and nothing is tried again. The save is still there for you to restore by hand.

A run that stops because Tabularr stopped, as for an update or a restart, is not a cancel, so the task runs again once Tabularr is back.

## Pitfalls and quirks

### A server that does not list the files

It waits 30 minutes for a server that does not answer, or that Tabularr asked for a library scan and that does not list the files. Then the task ends and is tried again, three times in all. The usual cause is a server that was switched off. Restore the save from {page:Settings.Backups} once the server lists the files.

### A server that Tabularr cannot ask for a library scan

Sometimes Tabularr does not ask a server to scan the renamed files. That is so when:

- *Scan Requests* is set to *Off* in the server's connection, or the connection is turned off.
- The library path in Tabularr that holds the files does not use that server.
- A Plex library has one of its folders inside the series folder and another above it. Tabularr does not ask that library for a library scan of the series folder.
- No library on the server holds the folder, or the server refused the library scan.

The task does not wait for such a server. If the server lists the renamed files already, its marks are put back as on any other server. If it does not, the task puts back the marks on the other servers, and the closing line names the server it left out, says why, and says that the watch history is saved.

Scan the library in that server. Tabularr looks every 15 minutes whether the server lists the files, and then starts this task again by itself to put the marks back.

### A file the server no longer lists

A server that goes by an NFO file with the old number may show two files as the same episode and list only one of them. The task waits ten minutes for such a file, puts the other files' marks back, and counts the rest in the closing line.

### A series in two libraries

Emby, and Jellyfin before version 10.11, keep a single mark for a series that is in two libraries. When the other library was not part of the rename, a mark that would have to be removed or lowered is left as it is, and the closing line counts it.

### Two libraries that show a series in two episode orders

Two libraries can hold the same folder and number a series in two different episode orders, such as one library in the aired order and another in the DVD order. After a rename, each library then shows a renamed file as a different episode, and no library scan changes that, because each library keeps its own order. When the task sees this, it sends the server one library scan of the series' folder, and when both libraries still show the files as different episodes, it puts back each mark on the episode it belongs to, in every library that shows that episode. A library that no longer shows an episode gets nothing of it. The closing line names the libraries and says how many marks each one got back.

The task also puts the marks back by episode where the libraries showed the series in two orders at the time the history was saved and show it in one order now, because before the rename one file held the marks of one episode in one library and of another episode in the other. A save that Tabularr 0.2.0 made does not say which library each mark came from, so for such a save the task first asks the server which library each saved episode is in.

This happens on Plex, which keeps one mark for an episode in every library. To have both libraries show the files as the same episodes, give the series the same episode order in both libraries, for example with {task:79e7bc1a}.

### Undo while it runs

*Undo Rename* renames nothing while this task runs, and says so. Undo again once it has ended. Undoing before it has started is fine: the undo takes over the saved history and puts it back on the old names.

## Examples

The line names each server once, however many runs left marks for it, and the task monitor shows the whole line.

```text title="Closing line"
Plex: Restored 34 marks for 2 accounts. 12 marks are already so. Jellyfin: Restored 8 marks for 1 account.
```

When Tabularr could not ask a server to scan the files, the line says what to do.

```text title="Closing line with a server left out"
Plex: Restored 5 marks for 1 account. Jellyfin does not list the renamed files of Bluey, because Scan Requests is set to Off in its connection. The watch history is saved. Scan the library in Jellyfin, and Tabularr puts the watch history back once the files are listed.
```

When two libraries show a series in two episode orders, the line says so after the counts.

```text title="Closing line with two episode orders"
Plex: Restored 1 mark for 1 account. Plex shows Firefly in one episode order in the library TV Aired and in another in the library TV DVD, so each mark was put back on its own episode wherever a library shows that episode: 1 mark in TV DVD and none in TV Aired.
```
