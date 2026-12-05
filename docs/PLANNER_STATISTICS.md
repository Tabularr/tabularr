---
covers:
  - src/Core/Database/PlannerStatisticsRefresher.php
  - src/Tasks/System/DatabaseOptimizeSystemTask.php
  - src/Tasks/System/PruneHistoryAndLogsSystemTask.php
  - src/Library/Scanner/ScanPlannerStatistics.php
  - src/Core/Database/Schema/SchemaDdlOperations.php
---

# Query planner statistics

`sqlite_stat1` tells SQLite's planner how large each table and index is, and SQLite never
updates it by itself. `App\Core\Database\PlannerStatisticsRefresher` refreshes it, as a
step of the [Prune History and Logs](../site/content/manual/system-tasks/prune-history-and-logs.md) task and as the last step of the Optimize Databases task. This
document is the reference for anyone changing the refresh or a query that depends on it.

## Why the refresh exists

Statistics written once describe the database of that day. That is harmless for a table that
grows slowly and ruinous for one that churns. Measured on a 5.9 GB library whose statistics
were 21 days old:

| Table | Recorded | Actual | Ratio |
|---|---|---|---|
| `media_files` | 137,000 | 138,400 | 1.0x, still accurate |
| `jobs` | 9 | 5,171 | 574.6x, wrong |

With `idx_jobs_status` reading `9 9 1`, nine rows all of one status, a full scan looks free.
The planner declined the index, and
`TaskJobLifecycleRepository::reconcileOrphanedActiveJobs()` read all 5,171 wide rows on every
sweep to find no active job: `SCAN jobs` at 5.0 ms, against 0.037 ms with true statistics. The
sweep runs on web requests.

## One statement per table

`ANALYZE` holds the write lock for its whole duration, so a bare `ANALYZE` is one
uninterruptible hold over the whole database. The refresher analyzes one table at a time,
which makes it a series of short holds. Each statement goes through
`SqliteStatementRunner::execute()` with `SqliteRetryPolicy::defaultWrite()`, so each gets the
busy and locked retry and the stale-snapshot recovery every other write gets.

Measured per table on the same library, against `SettingsRegistry::SQLITE_BUSY_TIMEOUT_MS` of
30,000 ms:

| Table | Cold | Warm |
|---|---|---|
| `media_files` | 1,545 ms | 1,470 ms |
| `mediaserver_files` | 310 ms | |
| `mediaserver_entries` | 203 ms | |
| Every other table | Under 175 ms | |
| Total, 79 tables | 3,164 ms | 3,023 ms |

`media_files` is the longest hold, at 5.2 percent of the busy timeout, so the unit stays the
table. Going per index would be the next step if it ever approached that budget, but would
still need a per-table statement for the tables with no index, the fts5 shadow tables among
them, whose `sqlite_stat1` row is the bare row count. Per table writes the same statistics as
the bare form, and every table analyzes without error, virtual tables included.

A bare `ANALYZE` on a 5.5 GB database took about 21 seconds cold and 1.9 seconds warm, with the
lock held throughout.

## The whole database, unbounded

Two cheaper spellings both record the wrong numbers on this schema.

- `PRAGMA analysis_limit` bounds how many rows `ANALYZE` reads and then records what it saw
  rather than what is there. The refresher sets it to 0 explicitly rather than trusting the
  connection's default, because an inherited bound is exactly what nobody expects.
- `PRAGMA optimize` samples about 2,000 rows whatever `analysis_limit` says. On a single-value
  index it recorded `5009 2001` where `ANALYZE` recorded `5009 5009`, a whole-table seek
  written down as a 2,001-row one. It also analyzes only tables the current connection has
  already queried, so on a task worker's fresh connection it skips every stale table.

## Making open connections notice

`ANALYZE` does not move the schema cookie, and SQLite loads `sqlite_stat1` when it loads a
schema. A connection already open keeps the statistics it read at open time for the rest of
its life. Under FrankenPHP worker mode the web workers hold such connections, and
`deploy/linux/tabularr.service` restarts only on failure, so without a nudge they would plan
from old statistics until the next deploy.

The nudge is a real DDL pair, creating a throwaway table and dropping it, inside one write
transaction per schema.

- It is not `PRAGMA schema_version = N`. PHP ships `sqlite3.defensive=1`, which disables that
  pragma while `exec()` still reports success.
- It runs per schema, because the cookie is per schema. Bumping `main` alone leaves an open
  connection reading `runtime`'s old statistics, and `runtime` holds `job_logs`, `job_files`,
  and `events`.
- It is not a schema change. The committed schema is identical before and after, so
  `SchemaMigrator`, `SCHEMA_VERSION`, and `CurrentSchema` are untouched. A rollback bumps
  nothing and leaves nothing behind.

It costs about 12 ms per schema, plus one schema re-parse on each open connection's next
statement. Prepared statements survive it, because SQLite re-prepares them.

## After a migration

A forward walk ends with `SchemaDdlOperations::analyzeTablesWithoutStatistics()`, which analyzes
each main table that has no `sqlite_stat1` row, or has an index with none. A step that rebuilds
or renames a table loses the table's row, and a step that adds an index with a plain
`CREATE INDEX` leaves the new index without one while its table keeps the rest. The planner then
weighs an index it knows nothing of against indexes it has counted until Prune History and Logs
runs that night, and a scan right after the upgrade runs before then.

Measured on a 6.6 GB library migrated from schema 278 to 292, whose steps added 13 such indexes:

| State | One-title metadata merge |
|---|---|
| Right after a walk that analyzes only the tables with no row | 116.8 s |
| After analyzing the 13 tables, 1.8 s in all | 0.3 s |

A partial index that holds no row records a zero count, which is then forgotten, so its table is
analyzed again at the next walk. A walk is the only time this runs, so that costs nothing on a
normal start.

The walk then moves `main`'s cookie, as the refresh does, because the web workers stay open
through an update. A Linux package update migrates in `bin/migrate.php` while the workers that
show the "Updating" page wait for it, and those workers loaded their statistics before the walk
analyzed anything. Measured on a copy of a 6.6 GB library updated from 0.1.0-beta, schema 288,
to schema 293 on Debian 13, 2 cores:

| State | A file's detail panel in the Flat view |
|---|---|
| Right after the update, the workers planning from the statistics they loaded before the walk | 7.4 s to 24.9 s |
| Right after the update, the walk having moved the cookie | 0.06 s to 0.17 s |

`SchemaDdlOperationsTest` holds a connection opened before the walk to the plan of the
statistics the walk wrote.

## Cadence

The refresher owns no cadence. The `maintenance` schedule runs it as a step of System
Maintenance, and `DatabaseOptimizeSystemTask` runs it last, so an optimize leaves the planner
current too. `VACUUM` does not touch `sqlite_stat1`.

## No zero count is kept

`ANALYZE` of an empty table writes a zero count for every partial index on it, and nearly
every `media_files` index is partial. The planner then takes a scan of that index as free,
and keeps doing so after the table fills, until the next `ANALYZE`. A fresh install analyzes
`media_files` while it builds the schema, so its first scan would plan from those zeros. With
no row at all the planner assumes a large index and seeks, which is the safer guess.

So nothing keeps a row whose leading count is zero. `SchemaDdlOperations::forgetEmptyStatistics()`
deletes them after a fresh build and after a forward walk, and moves `main`'s cookie,
and `PlannerStatisticsRefresher` deletes them after either refresh, before it moves the cookie.

### Statistics a connection holds

The connection that ran `ANALYZE` holds the zero counts in memory until it reloads them, and
deleting the rows does not reload them. Moving the cookie reloads other connections, not the
one that moved it. So both deletions end with `ANALYZE <schema>.sqlite_schema`, which reloads
the connection's statistics from `sqlite_stat1` without reading a table.

The process that builds or migrates the database keeps that connection, and a command-line run
on a new data root scans with it. Before the reload, that connection planned each new file's
move lookup, `MediaFileRepository::findLiveFileCandidatesByEdgeHashAndSize()`, on
`idx_media_files_sort_size` rather than `idx_media_files_edge_live`, so the lookup read every
live row of the file's size. On 400,000 files of one size, 2 cores, Debian 13, the lookup took
2.9 ms at 69,000 files and grew linearly, and the walk fell from about 14,000 files a minute to
about 7,000 by 90,000 files. `FreshBuildPlansFromTrueStatisticsTest` holds the build's
connection to the right plan.

## Inside a scan

A first scan starts from a database whose statistics record empty tables, or none at all,
and fills `media_files` and the identity chain with hundreds of thousands of rows. Every
statement after reconcile then plans from numbers that no longer describe the database.
On a 138,000-file first scan, two such statements took about 1 h 25 m together.

`ScanPlannerStatistics` calls `PlannerStatisticsRefresher::refreshOutgrown()` three times per
scan: once when reconcile ends, once after the media-manager and media-server passes, which
fill their own tables, and once after the final merge, which fills the titles' IDs without
adding a row. A dry run skips all three. `refreshOutgrown()` analyzes each `main` table that
has outgrown its statistics, then moves `main`'s cookie when it analyzed one.

A table has outgrown them when it holds at least `SCAN_STATISTICS_MINIMUM_ROWS` rows and
either has no `sqlite_stat1` row or holds `SCAN_STATISTICS_GROWTH_FACTOR` times the rows its
row records. Both are `SettingsRegistry` constants, 1,000 rows and 10 times. A table of at
least that many rows has outgrown them too when one of its indexes records every row under one
value and now holds two. Statistics taken while a column was empty say that, and a write that
fills the column adds no row for the growth rule to see. A first scan takes the `media_titles`
statistics before its merge fills the three MusicBrainz IDs, and the moved pair query, which
joins every title the scan changed on those IDs, then read the whole table once per title. Its
cost grows with the square of the library, and true statistics make it a seek per title.

- `MAX(rowid)` bounds a table's row count from above, so a table that cannot have grown that
  far costs one seek. A table that might have is counted, and the count stops at the
  threshold it tests.
- A virtual table records nothing in `sqlite_stat1`, so it is skipped rather than analyzed
  on every call. Its shadow tables are ordinary tables and are checked like any other.
- `runtime` is not checked. A scan writes `main`, and the maintenance refresh covers both.
- An index whose statistics record a single value is checked by reading its values until a
  second one, through the index. A partial or expression index is passed by.

Measured on the 138,000-file copy of 2026-11-14:

| State | Tables analyzed | Time |
|---|---|---|
| No statistics, as a first scan ends reconcile | 43 | about 1,100 ms |
| Right after a refresh | 0 | 35 ms |

The steady state is what every later scan pays, three times. The first refresh holds the write lock
per table, as the maintenance refresh does, and `media_files` is the longest hold.

## After a media server sync

A media server connected after the first library scan is read outside any scan, by its owed reads,
by Get Recent Changes from Managers and Servers, or by a full sync of the server, and on a new
install the tables those reads fill have no statistics until the night's maintenance. So
`MediaServerSync` hands what each sync outside a scan wrote to `MediaServerSyncStatistics`, which
calls `refreshOutgrown()` with a scan's thresholds once the sync's connections wrote at least
`SCAN_STATISTICS_MINIMUM_ROWS` titles, seasons, episodes, and files together. A sync that wrote
fewer grew no table past the minimum on its own, so it asks nothing, and the maintenance or a
later sync catches a table that small syncs grew. A scan's own media server pass is refreshed by
the scan, as "Inside a scan" says, so it does not ask twice.

The readers of `mediaserver_entries` that a person waits on name the service as `+p.service`, or
join from the episode with `CROSS JOIN`, so their plans hold without statistics too.
`MediaServerSyncStatisticsPlanTest` writes the rows three media servers' syncs give a fresh
database, and shows that the sync analyzes the table and that the read of one episode's media
server row keeps the episode's index on those statistics.
