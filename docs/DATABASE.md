---
covers:
  - src/Core/Database
  - bin/migrate.php
  - src/Core/Database/DatabaseCompaction.php
  - src/Scheduling/DatabaseOptimizeExpediter.php
  - setting:library_cache_size_mb
---

# Database

SQLite is the app's only datastore. Two files hold everything: `tabularr.db` for what the
user would lose, and `runtime.db` for what the app can rebuild or forget. Every process
opens one connection to the main file and attaches the runtime file to it, and every
statement goes through the same small stack in `App\Core\Database`.

CODING_STANDARDS "SQL & Database Handling", "Schema changes", and "Schema naming" hold the
rules a change must follow. This document describes the parts those rules govern.

## Two files

| File | Holds | Backed up | Losing it costs |
|---|---|---|---|
| `tabularr.db` | User data and configuration: libraries, the identity chain, files, presets, schedules, jobs, the trash ledgers, rejected staged outputs and track edit records, the MediaInfo snapshots of replaced versions, the subtitles a person checked for sync, what a subtitle manager recorded of each subtitle it downloaded, the checksums Record File Checksums read from each file, the folders waiting scans owe and the work a scan or a background task owes, notices, the cache tables | Yes | The user's library |
| `runtime.db` | What the running app produced about itself: task logs and file results, events, write probes, health and connection state, the outages of the last 30 days, the connections each run could not read, metadata provider login tokens, the requests the Tabularr Metadata Provider answered in the last seven days, the saved rounds of a scan's metadata provider lane that ended its process to wait, the files a Jellyfin or Emby walk found the server had not scanned yet, the scans in a row whose media server pass read nothing of a library that server had not filled yet, how each subtitle on the New Subtitles page compares in timing with a subtitle track inside its video, the kinds of alert each row of that page shows, the requests that page sends a subtitle manager such as Bazarr, the rows of that page whose read of the subtitle manager's history a person waits for, the time a pass of that read last got no answer, what the Set Episode Order in Media Servers dialog read of each series and each of Plex's episode listings, the series whose new episode order a media server had not shown yet when Set Episode Order set it, what a sync found of each new GUID Plex gave a series that it held back, the series a Write .plexmatch Files run found no line for, with why, the tracks that an Edit Tracks run of a schedule or a trigger left with presets that never settle, the subtitles and other sidecars that follow a video a task is about to move, the relinks of a scan that the hand-over of an emptied title's matches has not settled yet, the speech of each video a subtitle sync asked for and the videos still waiting for it, what Tesseract read of each image-based subtitle track, statistics | No | History, rebuilt or regrown in use |

The rule decides every new table. Data the app produces at runtime and can lose without
losing user data goes in `runtime.db`, and user data or configuration goes in the main
database. A table that must commit together with a main table stays in main, because a
transaction across two attached WAL files is atomic per file and not across them.

`RuntimeDatabase` attaches `runtime.db` as schema `runtime`, so a query names
`runtime.job_logs`. An ATTACH waits out the busy timeout like any statement, and one that finds
`runtime.db` still locked is tried again under `SqliteRetryPolicy::defaultRead()`, as a busy read
is, and stops as every busy retry does, which the busy timeout paragraph below explains. When every try is refused, the connection records why, so a later read of a `runtime.`
table fails with "no such table" followed by "runtime.db could not be attached: database is
locked", which `ReaderMessage` turns into the busy text a person reads. SQLite cannot enforce a foreign key across files, so those columns are
logical references. A write pair that spans both files is crash-tolerant by design, either
idempotent on a re-run or healed by a reconcile sweep. The job create and its job files are
healed by `TaskJobLifecycleRepository::reconcileOrphanedActiveJobs()`, and a new pair needs
its own reconcile path.

Both files live in the database directory, `<data root>/databases` unless `db_dir` names
another. DATA_DIRECTORY.md covers the layout and the network filesystems the app refuses.

## The connection stack

| Class | Does |
|---|---|
| `SqliteConnectionFactory` | Opens every connection and applies the busy timeout and PRAGMAs |
| `SqliteConnection`, `SqliteStatement`, `SqliteResultSet` | The subset of the `SQLite3` API the app calls, on `Pdo\Sqlite` |
| `MainDatabase` | Owns the shared main connection and reopens it in place |
| `MainDatabasePermit` | Says whether this process may open the main database, and whether it may create the file, as [DATABASE_RESTORE.md](DATABASE_RESTORE.md#who-may-create-the-database) describes |
| `SqliteStatementRunner` | Prepares, binds, runs, and fetches, and returns a `Result` whose debug line ends with how long the statement took, such as `loaded in 0.4 ms.` A statement that took `SettingsRegistry::SQLITE_SLOW_STATEMENT_MS` or longer also gets a debug line of the runner's own, which starts with `Slow statement:`, because a caller may leave the `Result` unlogged. It keeps up to `SettingsRegistry::SQLITE_STATEMENT_CACHE_MAX` prepared statements by their text, but not one that binds more than `SQLITE_STATEMENT_CACHE_MAX_BINDINGS` values, such as a write of a few hundred rows, because a kept statement holds its last values until it runs again and such statements come in a text for each length of list |
| `SqliteBusyRetry`, `SqliteRetryPolicy` | Retry a busy or locked statement with backoff, and tell an answer that reports damage, which no retry mends, from one that reports a busy database. Error 15, the locking protocol error a reader in WAL mode gets when it cannot take a read lock, counts as locked, so it is tried again and words as busy if it still fails |
| `SqliteTransactionRunner` | Runs a multi-statement write in one transaction |
| `StaleReadSnapshot` | Tells a connection pinned to an old read snapshot from a contended database |
| `QueryPlanAuditor` | Logs a notice when a statement's plan scans a hot table |

`SqliteConnectionFactory` sets `busy_timeout` to `SettingsRegistry::SQLITE_BUSY_TIMEOUT_MS`,
WAL journal mode, `synchronous = NORMAL`, and a WAL size limit, and `MainDatabase` adds
foreign-key enforcement and a page cache sized by `library_cache_size_mb`, which the background
runner lowers to `SettingsRegistry::BACKGROUND_RUNNER_CACHE_MB` for itself. One factory means one busy timeout, because two processes
with different timeouts starve each other.

`SqliteBusyRetry` and `SqliteTransactionRunner` try a busy statement, a busy BEGIN, and a busy
COMMIT again only while the try that failed waited less than the busy timeout, because SQLite has
already waited the whole timeout inside such a try, and a lock that outlasted it would make each
further try wait it again, so five tries of a write waited two and a half minutes.
`SqliteBusyRetry::waitedOutTheBusyTimeout()` reads the connection's own `busy_timeout`. A try that
SQLite refuses at once, as it does when waiting cannot help, is still tried again with backoff, and
so is every try on a connection whose busy timeout is shorter than the waits between the tries,
because there the waits give the lock its time.

`SqliteTransactionRunner::runSavepointUnlessBusy()` is the write that does not wait. It begins
its transaction with a busy timeout of zero, and when another connection holds the write lock, at
the BEGIN or at the COMMIT, it rolls back and returns a no-op, so the caller keeps its work and
does something else meanwhile. A scan's MediaInfo writes use it, as
[MEDIAINFO_READS.md](MEDIAINFO_READS.md) describes, so the reads go on while a media server step
writes. Inside a caller's open transaction it is a savepoint, as `runSavepoint()` is.

`SqliteTransactionRunner::runImmediateOnUnlessBusy()` is the write that waits a little. It asks
for the write lock of one database alone, `main` or `runtime`, waits at most the milliseconds it
is given, and when another connection holds the lock longer it writes nothing and answers false,
so a caller that can go without the write goes on. The bookkeeping writes of the Media Table's
caches in `runtime.db` wait at most `RUNTIME_CACHE_WRITE_WAIT_MS`, 250 ms, because a page that
waited out the busy timeout for each of them held a Folder view for about two minutes while
another process held runtime.db, and a task's progress between its milestones waits at most
`TASK_PROGRESS_WRITE_WAIT_MS`, 100 ms, because the next progress write carries the same row.
The counts `SharedCounts` stores for other pages and a worker's record of each data folder's
write check at its start wait the same 250 ms, because a count is still answered from its own
query and a check left out is stored at the next start. A count's settle locks `main` alone when
every change it reads is in `main`, so a held `runtime.db` never holds it up. The flushes of the
Events page's buffer between requests wait `EVENTS_FLUSH_WAIT_MS`, see LOGGING.md.

At `synchronous = NORMAL` a power cut can lose the last commits, while a file the app moved and
synced stays moved. A record that must be on disk before a file changes, as the owed trash
record before a move and the rows of a trade of file names and of the files beside a video, is
written inside `SqliteConnection::withSyncedCommits()`, which commits at `FULL` and puts the level
back. Inside a caller's open transaction the level cannot change, and that transaction's commit
decides.

### `Pdo\Sqlite` behind a `SQLite3` surface

The app's own connection classes keep the method names, return types, and failure values of
the `SQLite3` extension, and `SqliteConnectionContractTest` pins them against the extension.
Behind them is `Pdo\Sqlite`, because `SQLite3::query()` and `SQLite3Stmt::execute()` run every
statement twice before its first row. A query that sorts before returning anything therefore
cost twice its work.

| Measured on a large library, 2026-09-25 | `SQLite3` | `Pdo\Sqlite` |
|---|---|---|
| Statement runs before the first row | 2 | 1 |
| A 200-row page sorted by release date, Debian 13 | 437 ms | 221 ms |
| The same, Windows 11 | 1,183 ms | 398 ms |

`SqliteConnection` absorbs the differences between the two engines.

- It sets PDO to return false rather than throw, and copies a failed statement's error to
  the connection, where the app reads it.
- It registers `PATH_LAST_PART()` on every connection, a test's included, which answers the part of
  a path after its last slash, because SQLite has no function that finds the last slash. The Folder
  Name field reads it, and `FilePathParts` says why a trick with `rtrim()` was not fast enough.
- It binds a float as a real number, as the extension did, although PDO has no float parameter
  type. PDO binds the shortest text that reads back as the same double, and the statement is
  prepared again with that parameter wrapped in `CAST(... AS REAL)` wherever it stands, so an
  expression with no column affinity, such as `abs(min(delay)) >= :far`, compares two numbers
  rather than a number with text, which compares above every number. A value of another type
  bound to the parameter later takes the cast off again, and each such change prepares the
  statement once more.
- It keeps the last error across a cleanup statement through `keepingLastError()`, so a
  `ROLLBACK` does not erase why the write failed.
- It reopens by replacing its inner handle, so every repository holding the object heals.
- A result set says through `failedPartway()` whether its last fetch stopped on an error rather
  than after the last row. The extension leaves that to the connection's last error, which a
  statement run between two fetches overwrites. A runner read that loops over rows asks it, so
  a read that fails partway fails rather than answering with the rows before the error.

One difference remains. A result set that was never fetched and is still referenced holds
its first row and the read with it, so a later write on that connection fails as busy. The
runner finalizes every result before it returns, and `StaleReadSnapshot` recognizes the
condition and reopens the connection. It asks only the database the failed write names, so a
write to a held `runtime.db` is not taken for a stale snapshot of `tabularr.db`, which would
reopen the main connection in the middle of a request.

The Windows build of SQLite that PHP ships is compiled with `/Qspectre`, which made every
operation about 1.45 times slower. The Windows installer builds the same SQLite version with
the same release flags minus that one.

### Query plans

The factory gives every connection a `QueryPlanAuditor`. Each distinct statement text runs
through `EXPLAIN QUERY PLAN` once per connection. A scan of a table in
`SettingsRegistry::QUERY_PLAN_SCAN_WATCHLIST`, or a seek that uses only a prefix of a hot key
set the statement fully constrains, is logged as a notice. A statement that constrains two key
sets and seeks the whole of one of them is not such a seek, because it reads only the rows that
key names, which is how a delete of a `job_files` row with `media_file_id = 0` seeks the path
index that a partial index leaves it. A refused index is visible at
prepare time on an empty database, so the notice names a regression before production data
makes it slow. PLANNER_STATISTICS.md covers the statistics the planner reads.

Every index is named by a plan test that holds it in the plan of the statement it serves, which
`EveryIndexIsNamedByAPlanTestTest` checks, as CODING_STANDARDS.md "Speed checks" states. No index
is removed without a decision that names it. Step 301 makes again the three indexes that steps since
2026-11-01 dropped and that SQLite picks on a large library's statistics, and
`RestoredIndexPlansTest` holds each in its plan.

## Schema and migrations

`Migration\SchemaMigrator` is the single entry point for schema work. It routes on
`PRAGMA user_version`.

| Database | What happens |
|---|---|
| At `SCHEMA_VERSION` | Attach `runtime.db` and ensure the cache tables, nothing else |
| Empty | `CurrentSchema::create()` and the stamp, in one transaction, then each ID sequence raised above the IDs `runtime.db` holds |
| From `MIN_SUPPORTED_VERSION` to `SCHEMA_VERSION` | Each pending step in order, stamped after each, then a `CurrentSchema::ensure()` sweep |
| Below `MIN_SUPPORTED_VERSION` | Recorded as too old, and left unchanged |
| Above `SCHEMA_VERSION` | Recorded as too new, and left unchanged |

The record is the migration state file, which the gate reads at every request. A run that finds
the database at `SCHEMA_VERSION` retires a record that still holds requests, and a run answers only
for the database it reads, so a refusal an earlier run in the process recorded goes. A started web
worker never runs the migrator again, so `Bootstrap` also looks at the database's header whenever
the record says too new, and clears a record the header contradicts, because a record written
through a connection to a file a restore had already replaced held the app at 503 until someone
deleted it. A worker whose own start stopped at that record starts again on reopened connections.

`Schema\CurrentSchema` owns the current shape as idempotent DDL, and a fresh database runs no
historical step. The shape adds most later columns to a table that is there already, because an existing
database needs them so, and SQLite reads the whole schema again for each one. A new database
therefore gets each table whole: `Schema\SchemaDraft` adds the columns to each table in a database in
memory that holds nothing else, and `CurrentSchema::create()` makes the table from what SQLite says of
it there. A new column needs nothing more than its line in `CurrentSchema`.

Each `Migration\Steps\V{n}` class moves an existing database one version
forward, and is idempotent, so a crash between a step and its stamp re-runs the step
harmlessly. `MigrationStepRerunTest` runs every step a second time on the database its first run
left, and fails a step that fails there or changes the schema again. A step copies the constants it needs rather than importing a live catalog, so its
behavior never changes after it ships. `SchemaDdlOperations` holds the shared DDL helpers. Each
keeps a statement SQLite refuses, and the runner fails a step that leaves one, whatever the step
returned, so no version is stamped over a column, index, or name that is not there.
A step holds its memory to a batch of rows, because an update runs under the package's PHP
memory limit of 128 MB on a library of any size, and a step that runs out of memory ends in a
fatal error that leaves the app unable to open. The step that gave each file its own line of
versions once read every item with more than one file in one `fetchAll()`, which took 466 MB on a
library of four million files and stopped every update of it. A step reads a batch at a time,
keyed on the last ID it read or over a batch of IDs, or streams its rows with `fetchUntil()` or a
`fetchArray()` loop, and keeps in PHP only what the batch needs. `SchemaStepReadMustBeBoundedRule`
refuses a read of a whole result in `App\Core\Database\Migration` unless a `LIMIT` or a batch of
IDs bounds it or the class has an entry with its reason, and `SchemaStepMemoryTest` runs each
step in a child process under that limit on two generated databases, one four times the size of
the other, and fails a step whose peak heap grows with the library. The runner logs each step's
time and peak heap beside the limit, and a step that passes half the limit writes a warning that
becomes a row on the Events page, while the update goes on. A step's peak heap is the most memory
the update's values held while it ran, not the memory PHP holds for them, because PHP keeps the
pages of a step's freed rows while a few values made beside them live on, so that figure stays
at the size of the largest step and would name every later step too.

A step's `describe()` is its name, which says what Tabularr is doing while the step runs. The
Updating the Database page shows it after "Step N of M:" while the step runs and after "Failed
while" when it failed, and the error lines of `SchemaMigrator` and `RuntimeSchemaMigrator` quote
it, so a name starts with the -ing form of a verb and has no closing period, as in "Recording
which new subtitles a person ignored, and the language of each new subtitle". A name written as
an instruction, such as "Back up the database before the update", reads on that page as a request
to the person. `SchemaMigrator::BACKUP_STEP_LABEL`, the name of the backup before the first step,
reads the same way, and the page counts that backup as step 1 of an update that makes it, so the
first schema step of nine reads "Step 2 of 10". Every try of one update counts from the schema
version the update started at, because `MigrationState` keeps that version and whether the update
made its backup while the tries go on, so a step keeps the number its first try gave it while it is
tried again, when the update stops, and after Try Again. A run handed a restored backup starts an
update of its own and counts only its schema steps, and `MigrationStepNamesTest` holds every name of both databases to the form.
A step that copies rows into a rebuilt table turns foreign keys off for the copy and back on
after it. A row a delete outside the app left behind can name a parent that is gone, and the
copy keeps it rather than failing the step at every start.

The fresh build is the one place that knows an install is new. It writes the
`media_table.starter_presets_pending` marker for the starter presets, which
PRESET_TEMPLATES.md "Starter presets" covers, and an upgrade never writes it.

`runtime.db` has its own `RuntimeSchemaMigrator`, `RuntimeSchema`, and R steps, with its own
version and floor. The floors are the oldest schema an installed copy can be at. An install
below them restores a supported backup or starts a new database.

Every branch but the first runs under `MigrationLock`, the fresh build included, because a
database with no tables and one with tables and no stamp are the same database a moment
apart. Before the first step of an upgrade changes the database, `SchemaMigrator` asks its
`UpdateBackup` port, which `App\Backup\PreUpdateBackup` implements, for a backup in the backup
folder named `pre_update_`, which `App\Backup\Recovery\PreUpdateBackupName` spells and reads
back, because an older version offers the newest one when it finds this database newer than it
reads. Beside it, under the same name with `.config.json` in place of `.db`, it keeps
`config.json` as it was, because a released version's installer stops at a `config.json` a newer
version wrote, so a person who goes back puts that copy in place first, as the manual's "Go back
to an older version" says, and retention deletes the copy with its backup. The backup stays uncompressed while the update runs, and the Compress Update Backups task
compresses it once the update has finished, as HEALTH.md "The migration gate" says. A backup that cannot be made runs no step and records
`not_backed_up`, and a retry of a failed step or an upgrade that follows a restore makes no
second one. An update that stopped before its first step and whose backup is gone since makes
the backup again. A data root of throwaway data, whose `config.json` turns on both
`skip_update_backup` and `development_mode`, makes no backup. The port's `skippedBecause()`
gives the reason, which the migrator writes to the log, and the migrator records
`backupSkipped` in the state the Updating the Database page reads. RUNNING_LOCALLY.md "Skipping
the backup before an update" lists the roots that set it. HEALTH.md "The migration gate" covers who runs a pending migration and what the user
sees meanwhile.

`SchemaConvergenceTest` compares a fresh database with a migrated one, and
`SchemaMigrationChainTest` fails a gap in the step chain. The upgrade fixtures in
`tests/Fixtures/Schema` hold the oldest supported shapes.

### Shared strings

`shared_strings` stores a long string that many rows repeat once, and each row holds its ID.
A video or audio track's encoder settings and every overview of a media server, media manager,
metadata provider, and NFO file live there, and the merged summaries name the same rows.
`App\Core\Database\SharedStrings` owns the table, its kinds, and the columns that reference each
kind. A new column joins by naming its kind in `SharedStrings::REFERENCES`.

| Rule | Why |
|---|---|
| The index holds a 32-bit hash of the value, and a lookup compares the value too | The index stays small, and a collision finds no wrong string |
| A writer interns inside the transaction that writes the reference | A sweep never deletes a string between its insert and its first reference |
| The metadata merge writes an ID it read through a lookup of the string's row | The merge reads outside its transaction, and a string swept in between is written as none rather than as a missing one |
| Each row keeps its own reference | Two sources with the same text share a string, and the detail panel still picks a source per row |
| Prune History and Logs deletes a string no reference of its kind holds | A string a row stopped naming does not stay for ever |

`MediaFieldColumns::valueSql()` reads a reference as its string, so a filter, a sort, and a
column read the text. A shared string is never empty, so *Is empty* and *Is not empty* ask about
the reference through `SharedStrings::referenceOf()` and read no string. `tools/data-consistency.php` reports a reference to a missing string or
to a string of another kind.

### Cache tables

`Schema\CacheSchema` creates `cache_versions`, `cache_folder_counts`, and `cache_library_totals`
in the main database on every boot, with `CREATE TABLE IF NOT EXISTS` and no version bump, because a cache table
has no data to migrate. CACHING.md "Cache tables" says why they live in main.

`cache_episode_order_groups` is the exception, because its triggers mark a series as owed in the
same transaction as each write that can move it, and its first fill groups every series once. A
schema step creates it with `CurrentSchema::episodeOrderGroupStatements()`, which a fresh database
runs too, and fills it. METADATA_PROVIDERS.md "Stored groups" says how it stays current.

`cache_shared_counts` in `runtime.db` holds the counts that every page reads, stored once for every
process with the change counts they were counted at, which FILTERS.md "Kept match sets" describes.
`RuntimeSchema` creates it, and R92 adds it to an existing `runtime.db`. Prune
History and Logs deletes a row that no count was stored under for
`SettingsRegistry::SHARED_COUNT_KEEP_DAYS`, 30 days, such as one of a connection no library names any
more, and a key a page still asks for is counted and stored again.

`cache_folder_views`, `cache_folder_view_dirs`, and `cache_folder_view_members` in `runtime.db` hold the Folder
views kept across a scan's writes, which CACHING.md "Kept Folder views" describes. `RuntimeSchema`
creates them, and R94 adds them to an existing `runtime.db`. `cache_folder_view_reads` holds the
views a page read, with the queries a task run builds each one from as it starts, and R97 adds it.
They are safe to empty, because a view that is not kept is counted the usual way.

`cache_flat_orders` and `cache_flat_order_files` in `runtime.db` hold the order of each Flat view
kept across a scan's writes, its file IDs by position, which CACHING.md "Kept Flat view orders"
describes. `RuntimeSchema` creates them, and R98 adds them to an existing `runtime.db`. They are
safe to empty, because a view with no kept order builds one at its next block.

`cache_title_sets` and `cache_title_set_positions` in `runtime.db` hold the titles of the Posters
view, in their order, stored once for every process by `SharedTitleSets`, with the change counts and
the stamp each set was built at. `RuntimeSchema` creates them, and R95 adds them to an existing
`runtime.db`. A build stores a new set and drops the sets of its view older than the two newest,
and every set past the newest sixteen, so the tables hold at most sixteen views' titles.
VIRTUAL_SCROLL.md "Its blocks" says when a stored set is read.

`cache_query_sets`, `cache_query_set_keys`, `cache_query_set_groups`, and `cache_query_set_folders`
in `runtime.db` hold the filter sets, the rollups of calculated fields, the folders, the
Additional Files matches, and the Posters view's matches and sort values that the Media table builds
for a request, stored once for both web workers by `SharedQuerySets`, with the change counts each was
built at. A rollup is a table of its own, `calc_rollup_shared_<key>_<id>`, keyed on its join columns
without a rowid, and a column's sort values are one too, `title_values_shared_<id>`, because each
has its own columns. CACHING.md "Shared Media table sets" describes them. `RuntimeSchema` creates them, and R102 adds them to an existing
`runtime.db`. They are safe to empty, because a request that finds no set builds it.

`cache_new_subtitle_alerts` in `runtime.db` holds the kinds of alert of each row of New Subtitles that
Read New Subtitles or the page has read, as a bit mask, with the row's subtitle hash and listing time
and the rules key of the facts, so the page's Alerts filter and its counts read them in the query.
`RuntimeSchema` creates it, and R104 adds it to an existing `runtime.db`. It is safe to empty, because
a row with no kinds kept counts as Not Read and Read New Subtitles reads it again. R113 empties it
once, so every row is read again under the rule that a row the audio or a check of its text has
not checked shows no green check, and R117 empties it once, because a row is compared only with a track
inside its video. A row read only in part keeps the kinds it shows with `owed:` before its rules key,
so the filter finds it and it is still owed a read. SUBTITLE_MANAGER.md "Reading the rows in the background"
describes it.

`cache_speech_profiles` in `runtime.db` holds the speech profile of each video a subtitle sync asked
for, one row for each media file, with the file's size and modification time when it was read, the
audio track it was read from, and the profile itself compressed with `gzcompress`. A profile is one
byte for each hundredth of a second, the power of the speech band in half-decibel steps under the
loudest level in `top_db`. `SpeechProfileStore` gives a row back only while the file's size and time
still match, and Prune History and Logs drops the rows no sync used for `speech_profiles.keep_days`
and then, with `AudioReadingSpace`, the profiles and the waveforms used longest ago, counted
together, until both fit in `speech_profiles.max_mb`.
The videos a sync asked for that Read Audio for Subtitle Checks has not read yet are the
`speech-profile` rows of the owed work ledger `scan_owed_work_items` in the main database, with the
reason it refused one, such as a video whose audio is only dubbed. `RuntimeSchema` creates the
profiles, and R107 added them to an existing `runtime.db`. The profiles are safe to empty, because a
sync that finds no profile asks for it again.

`cache_waveforms` in `runtime.db` holds the waveform of each video whose Edit step in Edit Subtitles
showed one, one row for each media file, with the file's size and modification time when it was
read, the audio track it was read from, how long the read took in `read_ms`, and the levels
compressed with `gzcompress`, one byte for each hundredth of a second on a scale of decibels.
`WaveformStore` gives a row back only while the file's size and time still match and notes its use
in `used_at`, and Prune History and Logs drops the rows not shown for `speech_profiles.keep_days`
and the rows of deleted files, and then, with `AudioReadingSpace`, the waveforms and the speech
profiles used longest ago, counted together, until both fit in `speech_profiles.max_mb`.
`RuntimeSchema` creates it, and R123 adds it to an existing `runtime.db`. It is
safe to empty, because the strip reads a waveform again when it finds none.

`cache_ocr_readings` in `runtime.db` holds what Tesseract read of each image-based subtitle track a task turned
into text: for each cue its times, the text as read and as repaired, and each word's confidence and place in the
image, as compressed JSON that `OcrReading` writes. `track_key` names the track by the times and the sizes of
its pictures and by its language, never by a file, so a track read again takes the place of its earlier
reading, and a rename changes nothing. `cache_ocr_reading_starts` holds up to twelve cue starts of each, the
ones whose hash is smallest, by which `OcrReadingStore::find()` finds the readings that may be a subtitle's
before it compares their cues. Prune History and Logs deletes a reading nobody opened for 180 days, and past
200 MB in all, a save deletes the ones opened longest ago. `RuntimeSchema` creates both tables, and R130 adds
them to an existing `runtime.db`. Both are safe to empty, because a subtitle without its reading only has no
confidence for its words.

`cache_speech_checks` in `runtime.db` holds what a check of one subtitle against the audio of its
video found, one row for each subtitle as it is now. Its key names the subtitle with its video's size
and modification time, and a subtitle file with its own too, so a subtitle or a video that changed is
checked again under a new key. A row waits while `checked_at` is empty, and `result_json` then holds
the answer that `SpeechCheck` reads. `new_subtitle_id` names the row of New Subtitles that asked,
which is drawn again when the check ends. `RuntimeSchema` creates it, and R108 adds it to an existing
`runtime.db`. R111 sets every kept check that moves the lines in several parts and was made before the
rule that refuses parts that cross to wait again, because it holds no times of the lines to apply the
rule to. R114 sets every kept check to wait again, because the rules that read and judge the lines
changed after many were settled, and takes away the checks of videos that are gone. R119 takes away
the settled checks, and the speech profiles, of every video whose MediaInfo track delays say its clock
starts half a second or more from 0, because they were read on that clock before the player counted
from 0, and has the New Subtitles rows of those checks read again. R120 does the same for every
video whose MediaInfo gives no track delay, whose start the player and the speech reader take from
ffprobe, which a step does not run. It is safe to
empty, because a lost check is asked for again. SUBTITLE_MANAGER.md
"Sync to Audio" describes it.

`cache_embedded_subtitle_analyses` in `runtime.db` holds the analysis of each embedded subtitle track
that the Track Editor's subtitle content checks read, one row for each media file and track, with the
cache key of the video's size and modification time it was read at and the analysis itself in
`payload_json`, which `EmbeddedSubtitleAnalysis` reads. An analysis names a track with no visible text
`blank`, and R122 gives each analysis an earlier version saved that name in place of its
`placeholder`, so an update keeps them. It is safe to empty, because Check Subtitle Content reads a
lost track again.

`cache_subtitle_timing_comparisons` in `runtime.db` keeps, beside each timing comparison of New
Subtitles, what the comparison counted of the subtitle's lines: `spoken_lines` and `track_lines`,
each -1 when not counted, and `line_gaps`, a JSON list of the stretches without lines, each
`[from_ms, to_ms, lines]`. R109 adds the three columns to an existing `runtime.db`, `track_lines` under
its earlier name `sibling_lines`, and a kept row reads as not counted until it is compared again, which
happens because its rules key differs from the current one.
SUBTITLE_MANAGER.md "What a row says about its subtitle" says what New Subtitles reads from them.
R117 empties the table and the kept alerts of New Subtitles, drops `reference_stamp`, and renames
`sibling_lines` to `track_lines`, because a row kept before it could rest on another subtitle file
beside the video, and a subtitle is compared only with a track inside its video. Read New Subtitles
fills both again.

### Change counts

`Schema\TableChangeCounts` lists the tables whose changes a kept value can follow, in the main
database and in `runtime.db`, and each database keeps the counts in its own `app_table_changes`
table. A trigger raises a table's count on each update and delete, and on each insert of a table
listed with `inserts`, while the AUTOINCREMENT sequence counts the inserts of the others.
`ConnectionChangeProbe` adds the two, and leaves the sequence out for a table with an insert
trigger, because an upsert that becomes an update, an `INSERT OR IGNORE`, and an
`ON CONFLICT DO NOTHING` all raise the sequence without inserting a row. A table listed with
`columns` counts only an update of those columns, so a scan that rewrites a time stamp keeps a
value that never read it, and a table listed with `changed` counts an update only when one of
those columns really changes, which the trigger's `WHEN` compares. A table listed with `only` counts
the writes to the rows that hold one of its values, and a value that reads another row of it is never
kept. A generated column is counted
while every column `TableChangeCounts::GENERATED` says it is computed from is, so the `directory`
of `media_files` is counted through its path and file name. A table that lists a generated column
in its `columns` counts it by its own value, so `fetched` and `episodes_fetched` of
`metadataprovider_titles`, which say whether `fetched_at` and `episodes_fetched_at` are set, move
the count when a title is fetched for the first time or its fetch is forgotten, and not when a
fetch writes a new time. A read that asks only whether a row was fetched reads them, and a read of
a fetch time itself is never kept, because the fetch times are not counted, so a media table view
filtered or sorted on a provider's Last Fetched reads its set again after every commit.

A restore moves every change count of the restored database past any count the replaced database
could have reached, with `TableChangeCounts::JUMP_AFTER_RESTORE`, because the backup holds the
counts of the day it was made and a value kept under one of those counts would otherwise be read
as current once the writes after the restore climbed back to it.

V279 and R85 count the tables the warnings on every page and the provider filters read, and V280
and R86 add the tables the media table's filters, sorts, and page totals read, the MediaInfo
track tables and `media_volumes` among them, and the Lidarr titles, their absences, and the owed
reads the Unplaced Albums count reads. FILTERS.md "Kept match sets" says how a kept set uses
them. V284 counts `metadataprovider_titles`, `metadataprovider_volumes`, and
`metadataprovider_episode_orders` only by a new value, and leaves out the fetch times and
`updated_at` that a fetch writes on every row it reads, so Get Latest from TMDB and Get Latest
from TVDB no longer drop the kept counts of Metadata Matches. V286 adds `file_size`,
`file_mtime`, and `edge_hash` to the counted columns of `media_files`, so a view that shows a
total size, a Duplicate Group Size filter, and the rollups of titles and volumes are kept across
commits to other tables. A scan that finds a file changed writes its size and time in the same
update as the rest of the file, so it moves the count once, as before. V320 adds `episode_order`
to the counted columns of `mediaserver_libraries`, so the halves of Media Server: No Match, which
read the order a Plex library shows its series in, are kept until a library's order changes.

V293 adds `idx_metadataprovider_titles_fetched`, a partial index of the fetched rows of
`metadataprovider_titles` with their connection, title, provider ID, and TheTVDB and TMDB IDs,
which the counts of Title Matching and Compare Providers read in place of a row of the table for
each title. It leads with the connection, so a statement that names a title and a connection keeps
the table's unique index, and a database whose statistics cover the table has it analyzed again
in the step, because without a statistics row of the new index SQLite reads Compare Providers'
second record of each title from the table. A step that drops the generated `fetched` column
drops this index first.

V296 adds `episode_order` to `mediaserver_libraries`, the default episode order of a Plex library
of series as Plex names it, such as `tmdbAiring` or `aired`, which the Episode Matching card names
for a series that sets no order of its own. A read of the libraries that gets no answer for it
keeps the value an earlier read stored, and the column stays empty until the first read. For a
Jellyfin or Emby library of series the column holds the provider that library reads its episodes
from, `tmdb` or `tvdb`.

V297 adds the triggers that write to the change journal each file whose video, audio, or text
track is added, changed, or removed, so a kept Folder view that reads a track stays kept while a
scan reads MediaInfo, as "Change journal" below says. It changes no row.

V300 adds `metadata_sources_json` to `media_title_details`, how many of a title's details each
source gave, keyed by the source's connection type, such as `{"radarr":14,"themoviedb":6}`, as
METADATA_SOURCES.md says. The step owes every title a merge, so the next merge fills the column for
the whole library from what the sources already sent.

V302 adds `reason` to `media_title_folder_choices`, which is `shortened` for a folder name Shorten
Long Paths for Windows gave a title folder, and the table `media_file_shortened_names`, the path of
each file that task gave a shorter name with the name it had before. It names after the task's new
label the system schedule, the presets, and the triggers Tabularr named after Shorten Long
Filenames, and removes the task's two options that counted words from every preset, schedule, run,
and recorded default, so each takes the default of the options that count characters. R100 gives
the task's events the handle of the new label.

V303 names after the new label Rename Files to Episode Order the presets and triggers Tabularr named
after Rename to Episode Order, and keeps every name a person gave. R101 gives the task's events the
handle of the new label, so the Events page shows the events from before the rename under the source
the new ones carry.

R124 gives the events of Convert Embedded Picture Subtitles to SRT Files the handle of its new
label, Convert Embedded Image-Based Subtitles to SRT Files. The task keeps its key, so its presets,
schedules, and runs need no step.

R129 gives the events of the five subtitle tasks renamed when the tasks that make SRT became Add
and Convert pairs the handles of their new labels: Add SRT Files from Image-Based Subtitles, Add
SRT Tracks from Image-Based Subtitles, Add SRT Tracks from ASS or VTT Subtitles, Convert ASS
Subtitles to SRT Tracks, and Convert VTT Subtitles to SRT Tracks. Each task keeps its key, so its
presets, schedules, and runs need no step.

V304 gives Fewest Characters Kept in the Title of Shorten Long Paths for Windows its new default
of 12 in every preset, schedule, and waiting run that held the old default of 20, and in the preset
a waiting run kept. A number a person chose stays, and a run that started or finished keeps the 20
it ran with.

V305 takes `und` out of Subtitle Languages to Keep of Remove Subtitles in Other Languages in every
preset, schedule, and waiting run that held the old default of `en`, `und`, and `mul`, and in the
preset a waiting run kept, because Remove Undetermined Subtitles decides a track tagged `und` before
the list is read. A list a person chose stays, and a run that started or finished keeps the list it
ran with.

V306 does the same for Audio Languages to Keep of Remove Audio in Other Languages, whose default was
`en`, `und`, and `mul` too, because Remove Undetermined Audio decides a track tagged `und`, or with no
tag, before the list is read.

V324 adds `enm`, the code of Middle English, beside `en` to every stored list that is exactly an
English default, because some release writers tag English tracks `enm` and Tabularr never reads it
as `en`. Audio and Subtitle Languages to Keep of the two tasks that remove other languages go from
`en` and `mul` to `en`, `enm`, and `mul`, Subtitle Languages to Clean goes from `en` and `und` to
`en`, `enm`, and `und`, and the track languages of the two conversions to SRT, Extract Subtitles,
and Trim Subtitles to Video Duration go from `en` to `en` and `enm`. It changes presets, schedules,
waiting runs, and the presets waiting runs kept, as V305 does. A list a person chose stays, and so
does a list that already holds `enm`.

V308 indexes the IDs that `metadataprovider_titles` names, so Metadata Matches finds a title by a
TMDB, TVDB, or IMDb ID through an index rather than by reading every provider record.

V309 adds `episode_order_read_at` to `mediaserver_titles`, when Tabularr last read the order a show
is in from its media server. A sync and Set in Plex write it apart from the row's values, so a read
that finds the same order journals no change.

V326 keeps the extra work of every saved run of the seven tasks whose options that do more than
the task's name suggests turned off by default, as CODING_STANDARDS "Task names" asks. A run reads an
option it does not hold from the task's default, so a preset of such a task, every stored run, and
the preset each run kept take each such option on when they leave it out, and a value they hold
stays. A waiting run runs with them, a run the queue claimed before its worker started is queued
again after the restart, and Retry and Run for Real launch a new run from the options of one that
finished, which ran with the old default. A trigger holds no options and saving a schedule clears
its own, so a schedule or trigger of such a task with no preset gets one preset of its task, named
after the options it holds on, as V200 gave one. A settings file or preset JSON written before the
step is read the same way on import, through `V326TaskDefaultsMatchTheirNames::options()`.

`V327TitleAddedDatesFromFiles` dates each title that no media manager and no media server in use
dates by the oldest modified time of its files, which `CurrentSchema::titleAddedDateSql()` reads,
and dates again every title whose stored date came from a connection that is off. It replaces the
triggers that keep `media_titles.added_at` with ones that also watch `media_files` and
`connections`, so a title is dated again when a file arrives, leaves, or moves to another title,
and when a connection that holds a row of it is turned off, turned on, or deleted. A file a newer
version replaced, such as a task's original or a file renamed in its folder, still counts with
the modified time it had, so a rewrite never moves a title's date. `CurrentSchema::addedDateStatements()`
still returns the statements `V150AddedDates` made, which that released step calls, and
`CurrentSchema::currentAddedDateStatements()` is the current set, so the file triggers arrive only
with this step. They name `media_items`, which earlier steps rebuild, and SQLite refuses to rename
a table into place while a trigger names it. A step that rebuilds `media_items`, `media_files`, or
`connections` after this one drops the triggers `CurrentSchema::TITLE_ADDED_DATE_TRIGGERS` names
first and creates them again from `CurrentSchema::currentAddedDateStatements()`.

`V330FileAddedDatesFromServersInUse` makes a file's date in `media_file_server_added_dates` count
only the media servers in use, as a title's date does. It replaces the triggers on
`mediaserver_files` that `CurrentSchema::FILE_ADDED_DATE_TRIGGERS` names, so a sync of a server
that is off writes no file date, and adds `connections_file_added_in_use`, which records a media
server that is turned off, turned on, or deleted in `connection_owed_file_dates` with
`after_file_id` 0. The trigger dates no file itself, because a server can hold half a million file
rows, which took 3 to 5 seconds to date again, too long for the write lock of a settings save.
`Library\Statistics\FileAddedDatesOwed` dates the files of each recorded connection again, 5,000
file IDs at a time, each range in its own transaction that moves `after_file_id` on, and deletes the
row after the last range. A connection changed again during the run is set back to 0. The system
task Rebuild File Added Dates runs it, the save that changed the connection queues that run ahead of
the merge of the connection's titles, and `ConnectionUseOwedDuty` starts it when no save did, as
after this step, which records every media server connection that is already off or deleted and
holds a file row. Until the run reaches a file, the file keeps the date it had.

`V365FileFirstModifiedTimes` keeps the oldest modified time of the versions of each file's line in
`media_file_first_mtimes`, which File Added reads when no media server dates a file, so the read is
one primary key lookup rather than a walk through the file's earlier versions. A row exists only for
a file whose oldest version is older than itself, or whose own time is a placeholder before 1990, and
three triggers on `media_files` that `CurrentSchema::FILE_FIRST_MODIFIED_TRIGGERS` names keep it. A
row added, removed, moved to another line, given another modified time, or that ends or comes back
works out again its own row and the rows after it on its line up to the next row that starts a file
again, because only those can follow it. A line that holds no other row pays only the WHEN test, so
a first scan pays nothing more. The step fills the table for every file the database holds with the
date the walk gave, and `app_table_changes` counts its writes, because File Added is a field a
filter reads.

The step also makes `connection_owed_title_merges`, one row for each connection that a save turned
on or off, deleted, marked missing, or brought back, with an AUTOINCREMENT `id`. Such a save used
to owe the merge of every title the connection holds a row of inside its own transaction, which
took about 5.5 seconds for a media server on a library of more than 500,000 files, almost all of it the read
of the connection's episodes. `ConnectionUseOwedMerges` now writes only this row, and
`MediaTitleOwedMergeRepository::oweRecordedConnections()`, which every repayment of owed merges and
every scan calls first, reads the connection's titles outside any write transaction, owes them a
merge 400 at a time in short writes of their own, and deletes the row by its `id`. A connection
recorded again while its titles are owed gets a new `id`, so its row stays for the next repayment,
which owes the titles again under the latest change. The step records no connection there, because
a change before the update already owed its titles in `media_title_owed_merges`.

`V337SavedRunsWriteTheirLogFile` turns Write to Log File on wherever a preset, a schedule, or a
stored run of one of 15 Find and Check tasks holds it off. Off was the default of those tasks while
every run wrote its log file whatever the option said, so a preset saved with the dialog's values
holds it without a person having chosen it. The tasks start with the option on since the step, and
on every other task a stored off is a person's choice and stays.

`V338ReleasedTitles` makes `mediamanager_released_titles`, which keeps what Add Titles Back needs of
a title its media manager no longer holds. MEDIA_MANAGERS.md has its rules. The step fills nothing,
because the facts of a title released before it are gone.

`V339VobSubLanguagesOwed` adds `media_new_subtitles.owes_languages` and sets it on the rows of VobSub
files, whose other languages are in the files. The step opens no file, because a disk may be away
while the database updates, and Read New Subtitles reads them afterward. SUBTITLE_MANAGER.md has the
rules of the column beside it.

`V340CopiesMatchedAgain` clears the episode map key of each series a media item
of which holds two or more live video or audio files, so Rebuild Episode Matches builds the maps of
those series alone again after the update and a copy of an episode's file named for another episode
is judged then. It changes no match, and every other series keeps its key. METADATA_PROVIDERS.md
"Copies of an episode's file" has the rules of a copy.

Steps 341, 342, 344, and 346 worked out the stored lengths, starts, frame counts, and bitrate figures
of every file again, each with its own copy of a rule of a MediaInfo read. They are retired, and
`RetiredDerivationStep` keeps their numbers and changes nothing, because `V351MediaInfoDerivationVersions`
lets the background runner work the values out by the rules a read uses, as MEDIAINFO_READS.md
"Values Tabularr works out" says.

`V343FinishedOutputValues` turns the Auto-accept Output switch into Finished Output, which takes three
values. The setting `tasks.default_auto_accept` becomes `tasks.default_finished_output`, and each
preset, schedule, and run that holds `auto_accept` holds `finished_output` in its place, `install` for
on and `always-wait` for off, so every stored value keeps what it did. Finished runs are included,
because Retry and Run for Real start a new run with their options. A settings file or a preset file
written before the step is read the same way. TASK_ENGINE.md "Staged output" has the option's rules.

`V349TemplateCopiesFollowTheirTemplate` gives each saved column, filter, and style preset that is
still at a form one of its templates had the template's key and the fingerprint of that form, so the
copy follows its template from then on, as a copy saved afterwards does. It changes nothing a person
sees, and a preset at no known form stays the person's own. PRESET_TEMPLATES.md "Copies follow
their template" covers it and the earlier steps that rewrote copies of templates by their names.

`V351MediaInfoDerivationVersions` gives `mediainfo_general_tracks` the stamp `derivation_version` and
the mark `waits_for_read`, and each MediaInfo table `given_json`, which holds MediaInfo's own value of
each field a rule changed. A database that came through step 346 holds the values of version 1 and is
stamped 1. One of Tabularr 0.2.0-beta or earlier holds the values MediaInfo gave and is stamped 0, and
`MediaInfoDerivationDuty` works its files out in the background. The step also adds the two bitrate
columns step 346 added, marks each Matroska file whose bitrate waits for the program that wrote its
statistics tags, and watches the stamp and the mark in the journal of changed files, because a Folder
view's count leaves out a file that waits. On a large library it took about a quarter of the time
steps 341, 342, 344, and 346 took.

`V352TrackAndStarterCopiesFollowTheirTemplate` adds `template_json` to `task_presets` and
`tag_definitions` and gives each Edit Tracks preset and Auto Tagging rule that is still at a form one
of the track templates or starter rules had the same record the copies of step 349 hold, so the copy
follows its template from then on. A copy a person changed in any way, its name, Skip Processed Files,
or a time limit included, stays the person's own. The step drops the two settings through which
earlier versions upgraded their copies, and PRESET_TEMPLATES.md "Copies of track templates and starter
rules" covers the rest.

`V356TitleExtras` adds `media_title_extras`, one row for each extra of a film, unique on its title
and key, and `media_items.media_title_extra_id`, which names the extra each line of a trailer or a
featurette belongs to, and splits the lines of two copies of one extra apart with
`FileLineageSplit`. It makes `idx_media_items_extra_key` again on the same columns and condition
without its uniqueness. `CurrentSchema::MEDIA_ITEMS_EXTRA_KEY_INDEX` is still the unique form, which
the released `V154FilmExtraItems` calls, and `CurrentSchema::CURRENT_MEDIA_ITEMS_EXTRA_KEY_INDEX` is
the index a database holds now. MEDIA_IDENTITY.md "Film extras" covers the rest.

`V357JobMessageIsFailureCount` adds `jobs.message_is_failure_count`, which says whether a run's
message is the failure count sentence and nothing else, so the Task Dashboard shows the run's leading
failure reason in its place without reading the words of the message. A run sets it as it ends, from
`TaskRunSummary::messageIsFailureCount()`, and a sentence added to the message afterwards clears it.
The step marks each run that ended in an error and is stored already by the three wordings the
dashboard matched before, which the step keeps, so a stored run shows the same reason after the update
as before it. It reads the runs 500 at a time in the order of their IDs.

`V358SideFileLines` gives each side file a line of versions of its own. It rebuilds `media_items`,
because SQLite cannot change a CHECK in place, with every ID, every row, and the AUTOINCREMENT
high-water mark kept, the kinds `title`, `entry`, and `dedicated` becoming `media`, and the new column
`video_item_id`, which names the line of a side file's video. The triggers that name the table are set
aside for the rebuild and made again, the table's indexes are made again with the same names, columns,
and conditions, and `idx_media_items_video` is new. `FileLineageSplit` then runs again over every item
with the side files apart, a line that holds side files alone becomes a `companion` line, and the
triggers of `CurrentSchema::sideFileLineTriggers()` keep each side file's line in step with its video's
line from then on. `CurrentSchema::newSubtitlesFollowFileTrigger()` is still the form the released
steps before it call, and `currentNewSubtitlesFollowFileTrigger()` is the one a database holds now.
MEDIA_IDENTITY.md "A side file has a line of its own" covers the rest.

`V359SongIdentities` gives each video or audio file a task added beside its source a line of
versions of its own. It sets aside the trigger `media_new_subtitles_follow_file` and runs
`FileLineageSplit` over every item with the side files apart, the first file of an item keeping the
item's ID, so the task's source keeps its line and each copy takes a new line with the same links,
and makes the trigger again. It then names the video of each side file's line that names no video,
whatever it links, by the scan's rule, comparing the file names without case on a folder that ignores
case, and links
each whole-album file that a cue sheet describes to every track the sheet lists, inserting the missing
volume, tracks, and links and deleting none. One transaction covers it. MEDIA_IDENTITY.md "A line per
file", "A side file has a line of its own", and "A whole album in one file" cover the rest.

`V360MusicEditions` adds `media_volumes.edition`, empty for every disc and season the version
before held, and makes `idx_media_volumes_title_number` again with the same name and condition on
the title, the edition, and the number, removing no index. It then reads each album that has a
track two songs share and gives each song of another release a track at the same disc and number on its release's edition, as `AlbumEditions` decides for
a scan, moving its links with no row in `media_entry_item_spans`, because the track it leaves was a
wrong merge, and moving its media server rows, while
the Lidarr rows stay on the album's own edition. One transaction covers it. MEDIA_IDENTITY.md "Two
releases in one album folder" covers the rest.

`V361MusicTagsKeepWhatMediaInfoGave` adds `mediainfo_music_tags.given_json`, which keeps the music tags MediaInfo gave
for a song, so the music values Tabularr works out of them are part of `MediaInfoDerivation` and a
new rule reaches every stored song through
`MediaInfoDerivationDuty` without a read. A song stored before holds no tags MediaInfo gave, so the
duty works its values out from the values its row holds. The step adds the column and writes
nothing else.

`V362LyricsFilesOnTheirSongsLines` gives each lyrics file of an album the line of the song its file
name begins with, as a library scan does: the live song in the same folder, or in the folder above
a `Subs` folder, whose file name without its extension ends where the lyrics file's name reaches a
dot, a hyphen, an underscore, or a space, the longest such name winning. Two songs whose names are
as long leave the lyrics file on a line of its own. The step compares the names in their own letter
case, because it cannot ask the folder whether it ignores case, so a lyrics file whose name differs
from its song's in letter case alone waits for the next scan of its album. The trigger on
`media_items.video_item_id` gives the line the song's links, and one transaction covers the step.

`V363OwedTablesIntoTheLedger` moves the owed work of five tables into `scan_owed_work_items`, each
as a reason of its own that `OwedWorkLedger` names: `media_title_owed_merges` becomes `title-merge`,
`connection_owed_title_merges` becomes `connection-title-merges`, `connection_owed_file_dates`
becomes `file-added-dates`, `mediamanager_owed_paths` becomes `media-manager-path`, and
`media_owed_trash_records` becomes `trash-record`, all under one new number of the ledger's
sequence. It then drops the five tables with their own indexes and the triggers that wrote or
settled them, and creates in their place `idx_scan_owed_work_items_path` on the reason and the path,
which the trash records read by their trash path, `idx_scan_owed_work_items_remote` on the source
and the item's ID at the media manager for `media-manager-path` rows, the trigger
`connections_file_added_in_use` that records a media server turned on, off, or deleted as a
`file-added-dates` row, and the three triggers that settle a `trash-record` row once the trash
ledger records its copy. One transaction covers it, and a second run finds no table to move.

`V364MovedSongsKeepNoMergedLinks` deletes from `media_entry_item_spans` each link that a song of
another release, or a side file of it, left on a track of another release of the same album when
V360 or a scan gave it its release's track, which an install built between V360 and V364 holds. A
row is such a link when the line now holds a track of a release other than the album's own, the row
names a track of another release of the same album, and the row ended when the release's disc was
made or later, so a link the song left before its release had a disc stays. One statement covers
it.

`V366OwedWorkFromRuntimeIndexes` gives `scan_owed_work_items` the indexes of the owed work it takes
from runtime.db, and `R125OwedWorkFromRuntimeIntoTheLedger` moves that work in after it, because the
main database is brought current before runtime.db. `idx_scan_owed_work_items_speech` holds the
`speech-profile` asks by their attempts, which tell a waiting ask from a refused one, and the time of
the ask, `idx_scan_owed_work_items_due` holds each row by its reason and the time its next try may
run, which the media manager and media server reads read, and
`idx_scan_owed_work_items_server_library` holds the `media-server-read` rows that wait on a server
library's next scan by the connection and the library. `app_table_changes` counts the ledger's writes,
because the count of the albums whose media manager has not answered reads the `media-manager-read`
rows. One transaction covers the step, and a second run changes nothing.

R125 moves five runtime tables into the ledger, each as a reason `OwedWorkLedger` names, all under
one new number of the ledger's sequence: `scan_owed_handovers` becomes `title-handover`,
`mediamanager_owed_reads` becomes `media-manager-read`, `mediaserver_owed_reads` becomes
`media-server-read`, `media_file_owed_sidecar_moves` becomes `sidecar-move`, and
`media_file_owed_speech_profiles` becomes `speech-profile`. A table's reads become the row's attempts,
its next read the due time, and its other columns the detail. A sidecar row keeps its ID as its
subject, and the ledger's sequence moves past the highest ID, because a new sidecar row takes the
number of its write as its ID. The step then drops the five tables with their indexes, and the count
runtime.db kept of the media manager reads. A second run finds no table to move.

`V377StoredFigures` stores two values the pages worked out at every read, `mediainfo_track_figures`, which
"Stored figures of a file's tracks" below describes, and `media_title_provider_years`, the year the
metadata providers give each title, which METADATA_PROVIDERS.md "The year, date, and IDs a person sees"
describes with the triggers that keep it. It deletes the rows of New Subtitles that wait only because
Tabularr's own work listed them, as SUBTITLE_MANAGER.md "Rows an earlier version listed" says, and
R130 deletes their kept alerts. It counts only the `media-manager-read` rows of the owed work ledger in
`app_table_changes`, because the count of Unplaced Albums reads no other row and every library scan writes
some, so a scan leaves the stored count as it is. It adds `media_subtitle_checks.track_number`, the
number a checked track has in the video of its check, and fills it where the check's row on the page or
the video its key names still says it. One transaction covers the step. On a library of
more than 500,000 files it took 7.7 seconds and 29 MB of memory, nearly all of it to store the files' figures.

### Stored figures of a file's tracks

`mediainfo_track_figures` holds one row for each file with MediaInfo: the size of all its tracks, which
Container Overhead takes from the size of the file, the number of languages of its audio and subtitle
tracks, and its counts of commentary, forced, and SDH tracks. Each was worked out from every track of
the file, so a sort of the media table by one read every track of the library.

| First read of a sort, more than 500,000 files | Worked out | Stored |
|---|---|---|
| Container Overhead | 1,951 ms | 427 ms |
| Languages (Audio + Text) | 2,167 ms | 246 ms |
| Commentary Tracks | 1,726 ms | 259 ms |
| Forced Audio Tracks | 1,492 ms | 251 ms |
| Forced Subtitle Tracks | 1,230 ms | 257 ms |
| SDH Subtitle Tracks | 1,452 ms | 259 ms |

`App\Core\Database\MediaInfoTrackFigures` owns the table and the one statement that writes it, which reads the
track rows as they are and writes a row only where a figure is another. `MediaInfoRepository`, the only
class that writes the track rows, runs it in the transaction of each write that can change a figure: a
read of a file, and a language `MediaInfoDerivationDuty` works out again. A file's row follows its
MediaInfo to a new `media_files` row and goes with it. `MediaInfoRepositoryTest` holds the stored figures
to the track rows after each kind of write.

The change journal below names a file whenever its MediaInfo rows change, so it names the file beside
every change of a figure as well, and `MediaChangeJournal::FOLLOWS_A_FILES_MEDIAINFO` lets a kept Folder
view or Flat view order that reads a figure stay kept across a scan's writes with no trigger of its own.

### Change journal

`Schema\MediaChangeJournal` keeps `media_changes` in the main database, where triggers write
the ID of each file, media item, and title whose row changes in a column a Folder view's filter can
read, numbered by an AUTOINCREMENT sequence. A trigger writes a row only when an update gives one
of those columns a new value, and a delete writes the ID it removes. A new file writes no row,
because a reader takes every `media_files` ID above the highest it saw, and so a scan's inserts take
no statement journal for a trigger. A file's general MediaInfo row and its video, audio, and text
tracks are the exception, because a scan writes them after the file's own row, so a new one writes
the file's ID as well. V292 creates the table and its triggers, V295 adds the triggers of
`mediainfo_general_tracks`, V297 those of the three track tables, and a fresh
database gets them all from `CurrentSchema`. The journal stays in the main database because a trigger cannot
write to another one.

`KeptFolderViews` reads the journal and prunes it, as CACHING.md "Kept Folder views" says, and
`media_change_marks` holds the highest number pruned, so a kept view that is behind it
knows rows it needed are gone, and a random token. A restore brings back other files with no
journal row for any of them, so `RestoreSettlement` gives the restored file a new token, a backup
from before V292 gets its own when the update creates the journal, and a kept view whose token
differs is built again. SQLite refuses to drop a column a trigger names, so a schema step
that drops a journaled column drops that table's journal triggers first and creates them again
without the column. Renaming a column rewrites the triggers by itself.

`V367RunInputs` moves each stored run's list of files, its plan, and a waiting scan's watched files
from its row of `jobs` to `job_inputs`, which TASK_ENGINE.md "Execution flow" describes, and writes
`target_count` and `has_plan` on the run. The oldest run moves first, in groups of at most 200 runs
or 16 MB, each in a transaction of its own that writes the new rows and empties the old columns,
so one plan of 30 MB and thousands of runs both move with little memory. A step that is stopped partway
leaves every run whole in one of the two places, and the next start moves the rest. A list or a plan
that is not valid JSON moves as it is, so its run says that it is damaged.

`V368FileKeepsItsLine` puts the earlier versions of each file that was renamed or moved on the line the
file is on now, as MEDIA_IDENTITY.md "A line per file" describes. It is one transaction, and its work
tables hold numbers alone and only for the files that were renamed or moved. On a copy of a library with
more than 500,000 files it took 2.2 seconds and 12 MB of memory. It also writes the `title-handover` rows that
named the item a file left with the title of that item, because the item goes along with the file now.

`V369RunHeldFolders` adds `job_held_folders`, the title folders a running run moves files in, with the
key `PathHolds::waitKey()` gives the folder first in the primary key, so a scan finds a folder by one
seek.

`V370CastSourceChangesCounted` counts the changes of Metadata Priority and of the source a person put
first for a title in `app_table_changes`, because both decide whose cast a title shows and the stored
People counts read them. Of `app_settings` it counts the one row of Metadata Priority, so a save of any
other setting drops no stored count, and `TableChangeCounts::readsOnlyCountedRows()` refuses to keep a
value that read another row of the table.

`V371TitleDatesFromArrivingFiles` makes the two triggers again that date a title when a file arrives
at it, by an insert or by an update that moves the file to the title or makes it count again. A file
that arrives earlier than the title's date gives the title its own time, unless a source dates the
title, because the oldest time of the title's files and one more file is the earlier of the two, and
only the title a file leaves, when the file was at or before its date, is dated again from its files.
The old triggers read every file of the title for each file that arrived, so a library scan that
merged 2,000 folders into one title took longer for each merge than for the one before. Every stored
date stays as it is.

`V372LiveFileCountsPerLine` keeps in `media_item_live_files` the number of live video and audio files
of each line, one row for each line that holds at least one, and fills it for every line the database
holds. Three triggers on `media_files` that `CurrentSchema::LIVE_FILE_COUNT_TRIGGERS` names keep it in
the statement that writes the file's row, so every writer keeps the count in its own transaction: a
scan's new or missing file, a purge, a rename, a move, a trade of two names, a merge, Split Apart, a
restore, and an Undo. A file counts while its row is live, on a line, and of a video or audio
extension of `FileTypeService` or of none. The step keeps the extensions it shipped with in
`V372LiveFileCountsPerLine::EXTENSIONS`, so a change to them makes the triggers again by a step of its own. While a library scan runs, `MediaIdentityRepository::lineOf()`
reads the count rather than asking the disk about each live file of a place, see
docs/MEDIA_IDENTITY.md "A line per file".

`V373EpisodeMapTitles` moves what the episode map works out for each provider row, how its files fit
the order its episodes were fetched in and the key of what the map was last built from, from eight
columns of `metadataprovider_titles` into `metadataprovider_episode_map_titles`, one row per counted
provider row, so the provider row keeps only what the provider answered and how it was asked. Every
value moves as it is, and the columns are dropped. The change count of `metadataprovider_titles` and
the trigger that marks a series owed a new Episode Matching group named one of the columns, so the step
makes both again and gives the new table its own, and it drops no index. The year a title without one
of its own shows follows the Year field's own order in Metadata Priority, so the change count of
`app_settings` counts the writes to `metadata.field_precedence` beside `metadata.source_precedence`. On a copy of a large library
the step took 1.7 seconds. METADATA_PROVIDERS.md "The
episode map" has the rules of the table.

`V374PlanEntriesAsRows` adds `job_plan_entries` and moves the entries of every stored plan out of
`job_inputs.plan_json` into it, one row each, as TASK_ENGINE.md "Targets" describes. The runs
move one at a time, each in a transaction of its own, and a plan's entries are read one row at a time,
so a plan of 200,000 entries never passes whole through PHP. A step that is stopped partway leaves each
run whole in one of the two places. A plan whose entries are no list keeps them, so its run says that it
is damaged, and an empty list stays in the plan. A path that is not UTF-8 keeps its bytes, because the
step reads each entry with `Json::decodeStored`, as the readers of the rows do. On a copy of a database
whose 107 plans held 563 entries, the step took 0.07 seconds and every plan read back the same entries in
the same order.

`V375SourceJudgmentTables` moves two of Tabularr's judgments of what its sources gave off the sources'
own tables. A media server row's `echoes_nfo`, that the row repeats an NFO file Tabularr wrote, moves
from `mediaserver_titles`, `mediaserver_volumes`, and `mediaserver_entries` into
`mediaserver_title_nfo_echoes`, `mediaserver_volume_nfo_echoes`, and `mediaserver_entry_nfo_echoes`,
which hold the ID of each marked row and hang off it with `ON DELETE CASCADE`, see MEDIA_SERVERS.md "An
item that repeats an NFO file". The `id_conflict` of `metadataprovider_titles` and of `nfo_titles`, the
same comparison of a source's IDs with the others', moves into one table, `media_title_id_conflicts`,
a row for each source of a title that conflicts, keyed by the title and the provider row's connection,
which is 0 for the NFO file. A title's deletion takes its rows, and the trigger
`media_title_id_conflicts_provider_deleted` takes the row of a deleted provider row. Every value of 1
moves as it is, and a value of 0 gets no row, which reads as 0. The change count of
`metadataprovider_titles` named `id_conflict`, so the step makes it again and counts the four new
tables beside it, and it drops no index. The media table's ID Conflict fields read the new table through
`IdConflictFields`, so a saved preset, filter, sort, or group that names one keeps working.
On a copy of a large library, with a few provider rows in conflict and no server row marked, the
step took 7.5 seconds.

`V376SeriesRuntimesOfEpisodes` sets the `duration` of each series of `metadataprovider_titles` to the
usual length of its stored regular episodes, as every write of them does since, because TMDB's answer
gave many series the length of their last episode. A series with no episode of a known length keeps
what it has. METADATA_PROVIDERS.md says how the usual length is chosen. On a copy of a large library
the two statements took 0.6 seconds.

## A replaced file

`MainDatabase` reopens in place when a restore replaced the file. `DatabaseEpoch` writes a
token under the runtime directory, and each long-lived process compares it at its
unit-of-work boundary through `ReplaceableDatabase::reopenIfReplaced()`. The reopen
re-attaches `runtime.db`, because an ATTACH does not survive a close. A restore that Windows
parks for the next start lands in `Bootstrap`, before the startup check opens the file, and
one attempt per start makes it. DATABASE_RESTORE.md covers the swap.

## Maintenance

| Work | When | Why then |
|---|---|---|
| Row pruning | Daily, [Prune History and Logs](../site/content/manual/system-tasks/prune-history-and-logs.md) | Bounded deletes by age, with the history rules in TASK_ENGINE.md |
| `ANALYZE`, one table at a time | Daily, after an optimize, after an upgrade for a table with no statistics or an index without them, and during a scan for a table it outgrew or whose statistics describe a filled column as empty | The planner's statistics never refresh by themselves |
| `VACUUM` | Every Monday at 00:30 for a database whose file is a tenth free or more, and for both from Settings → Database | It lets nothing else write to the file, so it never follows a scan, a purge, or a library change |

A migration that rebuilds a table leaves the old pages on the freelist, and only a `VACUUM`
returns them to the disk. `DatabaseOptimizeExpediter` moves the weekly schedule forward to
the first night after such an upgrade at its time of day, 00:30 as seeded, rather than its
next Monday. It never runs the task itself, never enables a disabled schedule and never moves
one later. The run it brings forward follows the schedule's rule for a tenth too, and its result
says which database stayed as it is.

The schedule's run counts each database by itself, with `SqliteFreeSpace`, once the search indexes
gave their pages back, and `OPTIMIZE_COMPACT_MIN_FREE_SHARE` is the tenth. A run a person starts,
from the button, Run Now, or the command line, compacts both databases, because that is what its
name says. Everything else the task does runs every time.

### While a database is compacted

SQLite lets nothing else write while a `VACUUM` or the rebuild of a search index runs, and a writer
gives up after `SQLITE_BUSY_TIMEOUT_MS`, 30 seconds. Compacting a main database of 6 GB took 100
seconds. So Optimize Databases holds an advisory lock on `runtime/database-compaction.lock` from the
first index to the last database (`DatabaseCompaction`), and whoever would write asks it first. The
operating system frees the lock when its holder ends, so a compaction that was killed leaves nobody
waiting. Reads go on, because the databases are in WAL mode.

A `VACUUM` writes every page to the write-ahead log before it commits, and on a disk without room for
that it fails and leaves the log at the size it reached, which keeps the disk full for every write after
it. `WriteAheadLog::vacuum()` therefore empties the log before each vacuum and again when one fails, so a
compaction that ran out of room gives back all it took.

| Who | What it does meanwhile |
|---|---|
| The background runner, and with it every duty, the schedules, and the folder watcher | Runs no duty and renews no lease until the lock is free, and then renews the lease and does what fell due |
| The check that starts a background runner | Starts none, although the lease reads as stale |
| The queue | Claims no run. The Tasks page names Optimize Databases as what each run waits for |
| A task worker, a notification sender, and every script of `bin/` | Waits in `SqliteBusyRetry` for as long as the compaction lasts, and its tries are not used up |
| A change a person saves or a launch they make on a page | Goes on while its database takes writes, as the paragraph below the table says. Otherwise it waits during the first `WEB_COMPACTION_WAIT_SECONDS` of the compaction, 10, and is answered 503 after them with the sentence that nothing was saved or started and to try again in a few minutes, because a small machine has two web workers and each request that waited longer would hold one. The kernel asks `SaveDuringCompactionGate` before it routes the request, so nothing of it was done, and the page keeps what was typed |
| Cancel Task, on a page or through `/api/v1` | Stops Optimize Databases itself at once, because `TaskLifecycleService::cancel()` ends its process before it stores the cancel, and SQLite takes a compaction back when its process ends. For the run of another task the cancel cannot be stored, so the answer says that the task goes on and to press the button again |
| A webhook under `/hooks/triggers/` | Is kept in `runtime/held-calls`, answered 200, and taken up by `HeldCallsDuty` afterwards, see [API.md](API.md#calls-that-arrive-while-tabularr-can-take-none) |
| A change through `/api/v1` | Goes on while its database takes writes, and otherwise waits during the same 10 seconds and is answered 503 with `Retry-After` after them |
| A read through `/api/v1` | Goes on, and leaves no mark of when its token was last used |
| A request of a page that is not a read and saves nothing, such as the preview in a dialog, the test of a connection, or Restart | Goes on. `SaveDuringCompactionGate::SAVES_NOTHING` names its route, and any route it does not name counts as a save |
| A read of a page that also writes, such as one that remembers the page size | Waits the busy timeout, as for any other writer, and then fails |

The lock stands for all steps, so no run begins between two of them. What SQLite lets nobody write is less: the main
database while its search indexes are rebuilt and while it is vacuumed, `runtime.db` while that is vacuumed, and neither
between two steps or where a scheduled run leaves a database as it is. `DatabaseCompaction::locking()` says which in
`runtime/database-compaction.json`, beside the lock because Windows lets nobody read a locked file. While the main database
is held every save is refused. While `runtime.db` is held only the saves are that write it too or that lock both databases,
which a transaction begun with `BEGIN IMMEDIATE` does, and `SaveDuringCompactionGate::WRITES_RUNTIME_TOO` names their
routes. Of the 396 routes of a page that are not reads, a walk through the call graph of each handler found 116 that write no
table, 90 that write the main database alone, 75 that launch or retry a task, whose row is in the main database, and the rest
that the list names or that only put a count into a cache. A new route that writes `runtime.db` belongs in that list, because
its save would otherwise wait for the busy timeout there.

## Invariants

| Invariant | Failure it prevents |
|---|---|
| Every connection comes from `SqliteConnectionFactory` | Two busy timeouts, and one process starving another. |
| A runtime table holds nothing a user would miss | Deleting `runtime.db` as a recovery step loses user data. |
| A pair spanning both files has a reconcile path | A crash leaves a job with no file rows, or the reverse, for ever. |
| A runtime column that holds a main ID is listed in `IdSequenceFloor` | A restored or new database gives a new job or file the ID of rows `runtime.db` keeps, and shows another run's files and log. |
| A schema change lands in `CurrentSchema` and a step | A fresh install and an upgraded one disagree, or an upgrade strands at the floor. |
| A step never imports a live catalog | An old step does something different on the next upgrade than on the last one. |
| A step that rebuilds a table copies its rows with foreign keys off | One row that names a deleted parent stops the upgrade at the migration page on every start. |
| The runner finalizes every result before it returns | An unfetched result pins a read and fails the next write as busy. |
| An upsert a repeat pass runs over every row writes only a row whose value changed and whose caller's condition holds, through `UpsertChangeGuard` | A plain scan rewrites hundreds of thousands of identical rows, which grows the WAL and the next backup. |
| No code inserts an explicit ID at or below a table's sequence, or `REPLACE`s a row, in a table `TableChangeCounts` watches with its sequence rather than an insert trigger | The write moves no change count, so `SharedCounts` keeps a count of Metadata Matches that no longer holds. |
| A step that rebuilds a table `TableChangeCounts` watches creates its counting triggers again | Dropping a table drops its triggers, and `ConnectionChangeProbe` then stops counting the table, so every kept value that reads it follows every commit, which is correct but slow. |
| A step that drops a column a counting trigger names drops that table's counting triggers first and creates them again after | SQLite refuses to drop a column that a trigger's `WHEN` compares, so the step would fail at every start. |
