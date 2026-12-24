---
title: Optimize Databases
description: Optimize Databases deletes old cached data, compacts Tabularr's databases and their search indexes, and refreshes the statistics that keep lists fast.
order: 47
covers:
  - task:a5f0a296
  - src/Tasks/System/DatabaseOptimizeSystemTask.php
help:
  - task:a5f0a296
---

## When to use it

It runs by itself every Monday at 00:30, while people are asleep and before the backup at 01:00, which waits for it when it is still running. After an update that left free space inside the database, it runs on the first night after the update at 00:30, and then on Mondays again. Press *Optimize* on {page:Settings.Database} after a large purge, when you want the disk space back now.

## What it does

The database keeps the space of deleted records for reuse until a vacuum gives it back to the disk, and leftover search index data has to be compacted before a vacuum can reclaim it. This task does both, and tidies up on the way.

## How it works

<!-- task:summary a5f0a296 -->

It first checks `tabularr.db` and then `runtime.db` for damage, each file by itself, and names the damaged one, also when the damage is so bad that the check of that file cannot read to its end. A damaged file stops the task before anything changes, because rewriting a damaged file can spread the damage, and {page:Settings.Status} and the *Events* page report it until a later check passes or the file is replaced. A check of both files that passes clears that report. When one file cannot be checked, for example because another program holds it locked, the other file is still checked, and the report keeps naming the file that could not be checked.

What repairs the file depends on which one it is. A damaged `tabularr.db` is replaced by restoring a recent backup on {page:Settings.Backups}. A backup doesn't hold `runtime.db`, which keeps only what Tabularr can build again or do without, such as the *Events* page, the logs of task runs, and caches, so restoring doesn't repair it. Restart Tabularr instead: the start checks `runtime.db` again, sets a damaged one aside beside it, and starts a new one, which begins with an empty *Events* page and no task logs.

After the check, each step runs even when an earlier one fails, and the task then ends as failed and names the step.

1. It deletes the cached track readings and the task history of files that no longer exist.
2. It deletes the keywords, companies, ratings, and official lists from TMDB and TVDB that no title has any more, because a title fetched again can name other ones and the old ones stay behind. They come from a connection whose *Details to Keep* is *Detailed*, which [Keep more details](../../guides/connections/thetvdb-and-tmdb.md#keep-more-details) describes.
3. It compacts the search indexes.
4. It vacuums the main database, then the runtime database. The weekly run vacuums a database only when a tenth of its file or more is free space, because a vacuum writes the whole file again. A run you start always vacuums both.
5. It refreshes the statistics the database uses to plan its lookups.

### Undo

It changes no media file, but what it deletes from the database does not come back.

## What it needs

<!-- task:needs a5f0a296 -->

It needs free disk space about the size of each database while that database is vacuumed. On a disk with less, the vacuum fails and gives back the space it took, and the database stays as it was. It waits for every task that is running, and every task started while it checks the databases waits for it, because no other task may write a database while it is vacuumed. Schedules that fall due and webhooks from Sonarr, Radarr, Lidarr, and Bazarr wait too, and Tabularr takes them up when the vacuum ends.

## Options

<!-- task:options a5f0a296 -->

Its one option is the time limit, which is checked between steps. A vacuum that has started always runs to the end.

## What it skips

<!-- task:skips a5f0a296 -->

The weekly run leaves a database with little free space as it is, and its result says how much a vacuum would have given back.

A scan, a purge, or a new library never starts it, because a vacuum locks the whole database. Only its schedule, its button, and the command line start it.

## What overrides it

<!-- task:overrides a5f0a296 -->

{page:Settings.SystemSchedules} sets when it runs. After an upgrade that rebuilt a table, Tabularr brings the next run forward to the schedule's next time slot.

## Pitfalls and quirks

### A change you save or a task you start while it runs may have to wait
<!-- earlier name: tabularr-is-slow-while-it-runs -->
<!-- earlier name: a-change-you-save-or-a-task-you-start-while-it-runs-can-fail -->

A vacuum lets nothing else write to the database. On a large library that can take minutes. When you save a change or start a task while the main database is compacted, Tabularr says that it is compacting its database and that nothing was saved or started. What you typed stays on the page, so save it or start the task again when the run has ended. Pages still open meanwhile, and a vacuum that ends within its first 10 seconds makes your change wait without a word.

While only the runtime database is compacted, you can save changes as at any other time, and a task you start waits in the queue and starts by itself when the run has ended.

### Canceling a task while it runs

*Cancel Task* on this task's own run stops the vacuum, and the database stays as it was. *Cancel Task* on another run cannot be recorded while a database is compacted, so that run goes on, and Tabularr asks you to press the button again in a few minutes.

## Examples

A run ends with this line.

```text title="Closing line"
The main database gave 1.4 GB back to the disk. The runtime database stays as it is, because it would give back only 12 MB, less than a tenth of its size. Optimize Databases also deleted old cached rows, made the search indexes smaller, and refreshed the statistics that keep lists fast. 1 of 2 databases compacted.
```
