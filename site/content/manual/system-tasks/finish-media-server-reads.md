---
title: Finish Media Server Reads
description: Finish Media Server Reads reads a changed title from a media server again once the server has had time to find the new file.
order: 12
covers:
  - task:aaae34bd
  - src/Tasks/System/FinishMediaServerReadsSystemTask.php
  - src/Tasks/System/FinishMediaServerReadsDuty.php
help:
  - task:aaae34bd
---

## When to use it

Tabularr starts it by itself. A scan that runs seconds after a file arrives usually asks the media server before the server has noticed the file, so this task asks again later. It also reads a series again after [Set Episode Order in Media Servers](/manual/system-tasks/set-episode-order-in-media-servers) changed its order, because the server can take a while to show the files in the new order.

## What it does

A new or renamed file matches nothing on a server that has not rescanned yet, and since nothing else changes, no later scan would think to ask again. Each read ends the wait for the files the server now lists.

## How it works

<!-- task:summary aaae34bd -->

1. The background service starts it when a title's next read is due, up to three reads, 1, 5, and 15 minutes after the scan that found the file. Reads that fall due within 2 minutes of each other run as one task, so the scans the folder monitor starts as the episodes of a season arrive share their reads. The task's row says which read it is, such as "Read 1 of 3". A run that reads files and falls due in the first five minutes after Tabularr starts waits until five minutes after Tabularr started, so the pages you open first are not slowed by it, and {page:Tasks} shows when it starts.
2. It reads those titles from each connection they are due on, without going through the folders on disk.
3. When that read goes through a whole Jellyfin or Emby library, as it does for a music title, it first counts the library's items. When the count no longer matches the count Tabularr stored, because the server removed items or saved old ones again, it reads the whole library once. When that read saw every item the server counts, it removes what Tabularr kept about the items the server no longer lists in that library and stores the new count, as {task:bb3ab062} does.
4. A server that holds a title and lists none of its waiting files is asked once to scan the title folder. A server that does not hold the title at all is asked once from the second read on, when the connection's *Scan Requests* would have let a scan ask about that change, because a scan that was stopped before it ended never asked the server about the folders it found. When more than 25 titles wait on one server that way, none of them is asked about, as a scan leaves that many to the server's own scanner.
5. A series whose order {task:79e7bc1a} set, and whose files the server did not show in the new order yet, is read 5, 15, 30, and 60 seconds after the change by {task:79e7bc1a} itself, and then 5 and 15 minutes after the change by this task, which also makes the read 1 minute after the change where that task stopped first. Until a read finds the server done, the series' card on {page:ReviewMatches} says that the server is still applying the new order and when Tabularr reads it again, with no count of wrong, not matched, missing, or not known files, because the server is still moving them, and the counts appear on the card by themselves once a read finds it done. From the read 1 minute after the change on, a read that finds the server still showing the same files otherwise, as the read before it did, ends that too, because a server that did not move them since may never move them, as when a file was renamed on disk and the server has not scanned it yet. The card then counts those files and the series' entry under *Episode: Set in Media Servers* names them in a warning, while the later reads still look for them. Each read updates what the series' entry under *Episode: Set in Media Servers* says, and ends the wait once the server shows every file as its list of the order gives it. A file the server still shows otherwise after the third read is reported there as a warning, which names the series by its title, and so is a file of a server that did not answer by the third read, because the wait ends at the third read whether or not the server answers. One run of the task reads all of these series: after each read it waits in the queue until the next read of a series falls due, or the next titles' reads when they come first, and its row says when it looks again, so the task history holds one row for the whole wait rather than a row for each read. A series whose order is set while a run waits is still read 1 minute after the change, because the waiting run starts again when that read falls due.
6. A file the third read did not list waits on the server's next scans of its library. {task:8f33f57a}, which runs every 15 minutes, reads the file once the server lists it, and so does {task:bb3ab062}.

### Undo

It changes no file, so there is nothing to undo.

## What it needs

<!-- task:needs aaae34bd -->

*Run Task* does not offer it, and you never need to start it. It reads every media server connection that is turned on.

## Options

<!-- task:options aaae34bd -->

Its one option is the time limit.

## What it skips

<!-- task:skips aaae34bd -->

A media server whose last full read matched no file at all records no wait, because it most likely sees your libraries at other paths than Tabularr does, and {page:Settings.Status} warns about it until a path mapping or the library paths fix it. A title that is not in any library path naming the server ends its wait without a read. A server that neither watches its folders nor gets *Scan Requests* is never read on a timer, because it finds a new file only at its own library scan, and {task:bb3ab062} reads the title after that scan.

## What overrides it

<!-- task:overrides aaae34bd -->

Nothing overrides it. A media server connection turned off on {page:Settings.Connections} records no wait, and its waiting reads are not read while it stays off.

## Pitfalls and quirks

### Plex music reads the artists in scope

For a changed album it reads that album's artists rather than the whole Plex library, unless too many artists are involved.

## Examples

When no read is waiting, the task ends with this line.

```text title="Closing line"
No media server has a title left to read.
```

When a server did not answer, the closing line names it first, with why, and its titles wait for the next run. A server the connection monitor already found unavailable is not asked.

```text title="Closing line"
Jellyfin did not answer, so its titles are read on the next run. Nothing is accepting connections at 127.0.0.1:8096. No other media server had a title left to read.
```
