---
title: Rebuild Title Metadata
description: Rebuild Title Metadata reapplies the metadata priority order to every title, from what the library already holds, with no call to any connection.
order: 21
covers:
  - task:ea85805a
  - src/Tasks/System/RebuildTitleMetadataSystemTask.php
  - src/Web/Services/RebuildTitleMetadataTaskLauncher.php
  - src/Tasks/System/ConnectionUseOwedDuty.php
help:
  - task:ea85805a
---

## When to use it

Tabularr starts it when you reorder the metadata priority list and when a library path stops reading its NFO files. When a connection is turned on or off, on {page:Settings.Connections}, in {page:Setup}, by an imported settings file, or by a restored backup, Tabularr starts it with *Merge Only Waiting Titles*, so it works out again only the titles that connection holds. The *File Added* date of a media server's files is the work of {task:a37d48ec}, which the same change starts first, and this task waits until it ends. A change of {setting:episode_guard.specials} on {page:Settings.Metadata} starts it the same way for each series with a special that a media server shows, so the specials are checked again. A change made while one is running queues another behind it. Run it yourself only when a title's name or year disagrees with the source you ranked first.

## What it does

Each source's values are stored separately, and a title shows the value of the first source in the priority order that has one. A new order changes nothing on screen until this task has worked out every title again.

## How it works

<!-- task:summary ea85805a -->

1. It reads the current priority order.
2. It deletes what it stored from NFO files that no library path reads any more.
3. It works out first the titles that wait to be worked out again, such as the titles of a connection that was turned on or off. With *Merge Only Waiting Titles*, it stops here.
4. It works out every title, season, and episode value again from each source's stored values.
5. It finishes the work of any scan that crashed before working out its own titles.
6. If anything changed, an open *Media Table* reloads its rows.

It gives no file a new *File Added* date.

### Undo

It changes no file, so there is nothing to undo.

## What it needs

<!-- task:needs ea85805a -->

It needs only the library. It contacts no connection, so no resync is needed afterwards.

## Options

<!-- task:options ea85805a -->

*Merge Only Waiting Titles* works out again only the titles that wait for it, such as the titles of a connection that was turned on or off, and leaves every other title as it is. It is off when you run the task yourself. The other option is the time limit.

## What it skips

<!-- task:skips ea85805a -->

It takes no folders, because doing only part of the library would leave titles ranked by two different orders.

## What overrides it

<!-- task:overrides ea85805a -->

It has no schedule of its own. Each scan already does this for the titles it touched.

## Pitfalls and quirks

### A stopped run goes on by itself

If the run stops before it has worked out the titles of a connection you turned on or off, or an update finds a media server already off, Tabularr starts the task again by itself within a few minutes, but never in the first five minutes after it started, and it goes on from where it stopped. Turning a connection on or off yourself starts that run at once.

### A value no source holds stays blank

It only ranks what is already stored. A value no source has needs {task:df67aee3} to fetch it.

## Examples

With Tabularr's default order of sources, a run that changes no title ends with this line.

```text title="Closing line"
Every title took its details again in the order of Metadata Priority, and 0 titles changed.
```
