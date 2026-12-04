---
title: Optimize Databases
description: Optimize Databases prunes stale cache and history rows and the TMDB and TVDB details no title uses, compacts the search indexes, vacuums the databases, and refreshes the query planner statistics.
order: 29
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
4. It vacuums the main database, then the runtime database.
5. It refreshes the statistics the database uses to plan its lookups.

### Undo

It changes no media file, but what it deletes from the database does not come back.

## What it needs

<!-- task:needs a5f0a296 -->

It needs free disk space about the size of each database while that database is vacuumed. It waits for every task that is running, and every task started while it runs waits for it, because no other task may write a database while it is vacuumed.

## Options

<!-- task:options a5f0a296 -->

Its one option is the time limit, which is checked between steps. A vacuum that has started always runs to the end.

## What it skips

<!-- task:skips a5f0a296 -->

A scan, a purge, or a new library never starts it, because a vacuum locks the whole database. Only its schedule, its button, and the command line start it.

## What overrides it

<!-- task:overrides a5f0a296 -->

{page:Settings.SystemSchedules} sets when it runs. After an upgrade that rebuilt a table, Tabularr brings the next run forward to the schedule's next time slot.

## Pitfalls and quirks

### Tabularr is slow while it runs

A vacuum locks the whole database, so pages that read it have to wait. On a large library that can take minutes.

## Examples

A run ends with this line.

```text title="Closing line"
Database optimization finished: pruned stale rows, vacuumed 2 databases, compacted the search indexes, and refreshed the query planner statistics.
```
