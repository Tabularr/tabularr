---
covers:
  - src/Backup/BackupService.php
  - src/Backup/Recovery/NewerDataRestore.php
  - src/Backup/Recovery/PreUpdateBackupName.php
  - src/Web/Services/RestoreOfferGate.php
  - src/Backup/LandingBackup.php
  - src/Backup/RestoreLock.php
  - src/Backup/WaitingRestore.php
  - src/Backup/WaitingRestoreHealthCheck.php
  - src/Backup/ConfigRestoreSection.php
  - src/Backup/RestoredSettings.php
  - src/Backup/PendingRestoreReport.php
  - src/Backup/RestoreOutcome.php
  - src/Backup/RestoreSettlement.php
  - src/Core/Database/IdSequenceFloor.php
  - src/Backup/RestoreReportService.php
  - src/Core/Database/SqliteFileSwap.php
  - src/Core/Database/OutgoingBackup.php
  - src/Core/Process/DataRootAccount.php
  - src/Core/Database/DatabaseEpoch.php
  - src/Core/Database/MainDatabase.php
  - src/Core/Database/ReplaceableDatabase.php
  - src/Scheduling/ScheduleRealigner.php
  - src/Core/Database/DatabaseStartupCheck.php
  - src/Core/Database/DatabaseOpenedRecord.php
  - src/Core/Database/DatabaseFileInspector.php
  - src/Core/Database/MainDatabasePermit.php
  - src/Core/Database/DatabaseDamageWatch.php
  - src/Core/Database/SqliteIntegrityCheck.php
  - src/Backup/Recovery/DatabaseRecovery.php
  - src/Web/Services/DatabaseRecoveryGate.php
  - src/Web/Services/DatabaseRecoveryCodes.php
  - src/Auth/RecoveryAccount.php
  - src/Auth/RecoveryAccountInstaller.php
  - bin/restore-backup.php
  - setting:backups.auto_backup_before_restore
  - page:Settings.Backups
---

# Database restore

A restore returns the installation to the state it was in when the backup was taken, with no
restart. This document is how a backup becomes the live installation, and why each step is
the way it is.

The database file is never overwritten in place. The incoming database is built beside the
live one, the outgoing files are moved aside, the incoming file is renamed over the live
name, and every process is told to reopen. `App\Core\Database\SqliteFileSwap` is the
authority.

A restore restores more than the database. The libraries and the connections live in the
database, so the swap brings them back, and the backup's copy of config.json carries the portable
preferences, which `App\Backup\ConfigRestoreSection` puts back. A backup from a version that also
kept the libraries and the connections in config.json brings them from that copy too. Once the
restored settings are applied, `RestoredSettings` writes `libraries-and-connections.json` from the
restored database, so the copy that a new database reads describes the restored libraries and
connections.

## What a restore restores

| State | Lives in | Restored |
|---|---|---|
| Media rows, identity chain, presets, tags | `tabularr.db` | Yes, by the swap |
| `app_settings`: preferences, retention, and the rest | `tabularr.db` | Yes, by the swap |
| Users and credentials | `tabularr.db`, `users` | Yes, so they revert to backup time |
| Libraries, connections, and their API keys | `tabularr.db` | Yes, by the swap, and from the snapshot of a backup at config schema 4 or below by `ConfigRestoreSection` |
| A connection's permissions, `allowed_changes` | `tabularr.db`, `connections.settings_json` | No, it stays as it was before the restore |
| Client mount map and portable preferences | config.json | Yes |
| Directories, `tools.*`, `server.*`, `mercure_*`, `security_*` | config.json | Never |
| `script_tasks_enabled`, `development_mode`, `skip_update_backup`, `updates.feed_url`, `tools.trusted_folders`, `plex_provider.enabled` | config.json | Never, not even into a missing config.json |
| The folders waiting scans owe and the work a scan owes, `scan_owed_folders` and `scan_owed_work_items` | `tabularr.db` | Yes, with the rows they name, and the waiting scans that owe the folders end with the restore, as the next section says |
| Task logs, events, and other runtime state | `runtime.db` | No |

### Machine wiring never travels

`db_dir`, `log_dir`, `db_backup_dir`, `trash_dir`, `temp_dir`, `transcode_dir`,
`main_log_filename`, `tools.*`, `server.*`, `mercure_*`, and `security_*` describe the host. On
the machine that took the backup they are already correct. On any other machine they are
harmful, because a Windows `db_dir` carried onto a Linux server points the app at a directory
that does not exist.

The allowlist is `ConfigBundleSection::PORTABLE_GLOBAL_KEYS`, referenced rather than copied,
because a second list drifts.

### A backup contains secrets

A backup carries every connection's API key, the Mercure keys inside the config snapshot, and
the password hashes in `users`. Protect a backup file as you protect the database. Sonarr,
Radarr, and Plex back up their keys and tokens the same way.

| Artifact | For | Secrets |
|---|---|---|
| A backup | Restoring this installation or a move of it, privately | All of them |
| A settings bundle, `ConfigBundleSection` | A file people send each other | No `api_key` at all, machine keys refused, and unknown connections imported disabled |

Nothing in the restore path changes the bundle's rules, and one of them applies here, a
connection's permissions. Both keep the switch of a connection whose service needs no API key, which
`Connection::typeRequiresApiKey()` decides, and switch off any other connection with no key.

### A permission is today's say

`ConnectionChange::keptBy()` decides what a row of a settings file or of a backup may change, for both. A
connection that has the same type and address here keeps what it permits now, given since or taken away
since. One the restore brings back, or gives another address, permits nothing. The connections of before
are read from the outgoing tables before the swap and travel with the settings, see "The settings wait in
the restored database" below, so the restore compares against them whichever way the swap lands. A backup
with no settings, damaged settings, or settings from a newer version takes the same permissions.

The restore's notes name each connection whose boxes the backup had on and the restore leaves off, and
`RestoredSettings` adds them to the report that waits beside the database, so a restore that waited for a
restart says them too.

### Libraries are replaced, not merged

A library added since the backup is gone after a restore, and a connection deleted since is
back. That is what the state it was in means, and it is coherent with the restored database,
because its `media_files` rows were written against that library set. Paths that do not resolve
on this machine are reported rather than refused, because a restore often lands on a host whose
media is not mounted yet.

The snapshot of a backup at config schema 4 or below holds the libraries and the connections too.
`ConfigRestoreSection` imports them into the restored tables through
`LibrariesAndConnectionsImport::merge()`, which adds and updates and removes nothing, because the
restored tables already hold the backup's own libraries and connections, synced from that same
config.json when the backup was taken. The import is not measured by the bulk deletion guard, because
it removes nothing. An import that fails is a note in Restore Complete, and the restored tables stand.

### The settings wait in the restored database

The settings of the backup are applied only once its database is the live one and its schema is
current, which may be a restart later. `RestoredSettings::leaveWaiting()` writes them into the
staged database before the swap, as the `restore.waiting_settings` row of its `app_settings`: the
snapshot, the connections of before, and what each served. They travel inside the file through every
way the swap lands, in place, parked for the next start, or after the power went. The start that
opens it, or the restore in place, calls `RestoredSettings::applyIfWaiting()`, which applies them in
its turn under `LandedRestoreTurn`, the lock "The settings land only when the database does"
describes, and deletes the row. So one worker of a start applies them and every other one waits
until they are applied, because each goes on to read the settings and to close the report. A staged database that does not take the row refuses the restore before the swap.

A restore whose settings turn a connection on or off closes through `ConnectionServingSave::afterSave()`,
as a save on the Connections page does, so it records that connection, whose titles the run owes a
merge, and starts Rebuild File Added Dates for the files of a media server so changed and then Rebuild
Title Metadata with Merge Only Waiting Titles. A restore without settings calls
`ConnectionServingSave::queueConnectionUseRuns()`, so the file dates and the merges the restored
database already owes run too.

### `runtime.db` is not in a backup

`VACUUM INTO` snapshots the main database only. Runtime data is operational history, and
restoring it would roughly double a backup for data nobody asks a restore to bring back.
After a restore the `jobs` rows, which are backup-time state, and `runtime.job_logs`, which is
current state, can therefore disagree. The IDs cannot, as the next section says.

## Waiting tasks end with the restore

The `jobs` table comes back with the backup, so a run that was queued or working when the
backup was made would be queued again, and the runner starts a queued run within seconds. A
Move to Trash or a Delete Title of last month would run on today's files. So every way a backup
lands ends each run it holds that has not finished as canceled, with `The backup was restored.`
as its message, before anything can claim it. The path locks of those runs go too. The report
says how many waited in the queue, and a person who still wants one starts it again. A run that
was working when the backup was made, such as the backup's own run, went on outside the backup,
so it ends with the same message and no note.
`App\Backup\RestoreSettlement` does it on the staged file, so the backup file is never changed
and a refusal leaves the live database as it was. Any status that is not a finished one ends,
an older schema's own names included.

The same settling raises each ID sequence of the staged file, as
`App\Core\Database\IdSequenceFloor` says. `sqlite_sequence` comes back with the backup, and
runtime.db keeps the job, file, item, title, library, connection, trigger, and notification target
IDs the replaced database gave out after it. A new job would take the number of a run whose
file list and log runtime.db still holds, and the lock that keeps two tasks off one file would
see the old run's finished files. Each sequence rises to the highest of three: its own value,
the replaced database's, and the highest ID runtime.db holds for that table. Raising was chosen
over deleting the runtime rows of IDs the backup lacks. The runs the backup holds keep their file
lists and logs, because one install never issues an ID twice, nothing is deleted on the way, and
a new ID is new to the caches and to a webhook address a service holds as well.
`IdSequenceFloorTest` holds every runtime column named like an ID to its list.

The settling also gives the staged file's change journal a new token. runtime.db keeps the folder
counts of Folder views and the file orders of Flat views, and brings them up to date from the
journal's rows, but the files a backup brings back differ from the replaced database's with no row
for any of them, so a kept view or order whose token differs is built again rather than read, as
CACHING.md "Kept Folder views" and "Kept Flat view orders" say. The Media table's shared sets,
the filter sets, rollups, folder structures, and folder orders both web workers read, carry the
token they were built under as well, so a restore has each of them built again, as CACHING.md
"Shared Media table sets" says. A backup
from before the journal has no token to renew, and gets a new one when the update creates the
journal, as a new database does.

It moves every library generation of the staged file up by at least a million million as well,
after it gives each library and the files outside every library a generation of its own. A stored
set of the Posters view, a Folder view's set, and a prepared sort hold for five minutes while the
stamp of the files stands, the sum of those generations and the newest file ID, and a backup can
reach a stamp under which the replaced database stored a set of other files. A library a view
names after the restore is one of the staged file or a new one, because the ID sequences were
raised, so every stamp a view reads is new. `TitleSetsAcrossWorkersTest` restores such a backup.

| Landing | Where it settles |
|---|---|
| Settings → Backups and the API | `BackupService`, after the backup before the restore, from the live connection and the runtime.db attached to it |
| A restore parked for the next start | The same at park time, and again at the start that lands it, once the outgoing database is backed up, against the outgoing file and runtime.db, so IDs given out while it waited count too |
| The recovery page and `bin/restore-backup.php` | `DatabaseRecovery`, from runtime.db alone when the replaced file cannot be read |
| Start New Database, or a database file gone | `SchemaMigrator` raises the new database's sequences above runtime.db's IDs when it builds it |

A restore refuses while a task runs, as the app's own update does, because a worker keeps
writing to the database the restore replaces until its run ends. On Linux and macOS that file
stays open under its old inode, so every row the run writes after the swap is lost, the trash
records of what it moved included. On Windows the restore would wait for the next start, and the
restart ends the worker. The refusal names the tasks, and not knowing whether one runs refuses
too. Queued runs of the live database do not refuse a restore, because they belong to the
database the restore replaces, and the backup before the restore keeps them.

What else waits in the main database after a restore:

| Waiting | After a restore |
|---|---|
| Schedules | Realigned to their next occurrence, as the next section says |
| Owed tag pushes | Pushed, because they bring a service's tags to the restored state |
| Owed folders for Sonarr and Radarr | Sent only while the service still holds the item at the old folder |
| Owed merges, data clears of a connection | Done on the restored rows, which is work inside the app |
| Staged outputs | Wait for a person, and an install checks the source's size and time |
| Triggers | Nothing waits. A trigger acts when a service calls it |

## Why a copy destroys a restore

```php
$this->mainDatabase->close();
copy($sourcePath, $dbPath);
```

These two lines lose a restore and break the worker, for two separate reasons.

A stale WAL eats the restore. The database runs in WAL mode, so `tabularr.db` is only part of
the database and `-wal` holds committed pages not yet in the main file. Every WAL commit frame
records the database size after that commit, so checkpointing a stale WAL truncates the main
file back to the old database's size. A `copy()` writes the backup into the inode every open
connection holds and leaves the old sidecars beside it, and the next connection to touch the
database checkpoints them over the restore.

A `close()` does not prevent this. Closing checkpoints and removes the WAL only on the last
connection, and the web workers, the background runner, and any task worker each hold one.

The close also breaks the worker. Repositories capture `MainDatabase::getDb()` in their
constructors and are container singletons, so a closed connection leaves every one of them
holding a dead handle for the life of the process.

`tests/Unit/Core/Database/SqliteFileSwapTest.php` reproduces both and asserts the failure as
well as the fix, because a stale-WAL fixture that stopped being dangerous would let the fix
test pass for the wrong reason.

## How a restore runs

1. Materialize beside the database. The backup is copied, or a `.gz` inflated, to
   `<db>.restore-<rand>.tmp`. It goes beside the database rather than in the backup
   directory, because step 3 is a `rename()`, which works only within one filesystem, and
   `db_backup_dir` often points at another mount. An archive that inflates to more than thirty
   times its size, and more than 256 MB, is refused there with its reason, because a backup
   inflates to about five times and the disk is the database's. Every restore holds
   `<db>.staging.lock` shared from the moment it names its copy until the copy is gone or in
   place. The next start of any process that finds no swap journal, or settles the one it finds,
   deletes every copy and its sidecars when it can hold that lock exclusively, which is when no
   restore is running, so the copy a killed restore left goes at the next start. The next restore
   or backup removes such a copy the same way, by the lock and never by its age, so a copy whose
   restore still runs stays however long that restore takes.
2. Gate and snapshot. A restore refuses while a task runs, and names the tasks, before
   anything is staged and again after the backup before the restore. A backup from a newer
   schema is refused, and an uncompressed one is refused before it is staged, so a refusal
   costs no copy. The staged file is then checked, as
   [A backup nobody here wrote](#a-backup-nobody-here-wrote) says, and settled, as
   [Waiting tasks end with the restore](#waiting-tasks-end-with-the-restore) says. The config
   snapshot is read from the staged file and never from the live path.
3. Swap. `<db>-wal` and `<db>-shm` move to `<db>.swap-<rand>-wal` and `-shm`, and `<db>` gets
   a second name, `<db>.swap-<rand>`, through a hard link. The staged file is renamed over
   `<db>`, sidecars a connection recreated meanwhile are deleted, and only then are the
   recovery names deleted. A rename swaps the directory entry and leaves the old inode to
   whoever still has it open, so existing connections read a harmless ghost. The link keeps
   `<db>` occupied throughout, so a process opening it meanwhile never creates an empty
   database there. A filesystem without hard links moves `<db>` aside instead. A refusal at
   any step puts the outgoing files back and leaves the incoming file staged. A rollback that
   is itself refused deletes nothing and names every file it left. The swap writes
   `<db>.swap-journal` before its first rename and holds `<db>.swap.lock` shared, so a start
   leaves it alone while the app runs and settles it after a power cut. The journal also holds
   what steps 6 and 9 apply, and goes once they are done. The incoming file is synced before the
   journal is written, so a journal a start finds describes a whole file. Before the last rename
   the next start takes the swap back, unless nothing needs putting back: no outgoing database
   in the journal, no recovery file, no sidecar at either name, and the incoming file the one
   the journal describes. `bin/restore-backup.php` leaves that shape, because it sets the damaged
   database aside first, and the start then makes the last rename itself. After it, that start
   leaves the report under its landed name, and the settings wait inside the database, as "The
   settings land only when the database does" describes.
4. Reopen this process alone. `MainDatabase` closes and reopens unconditionally, which
   rebinds the same connection object every repository captured. The epoch is not bumped
   until step 7, so this process is on the restored file while every other holder still reads
   the ghost.
5. Realign the schedules. `schedules.next_due_at` came in with the database, so every row now
   holds a due time from backup time. `ScheduleRealigner` moves each overdue row to its next
   real occurrence, as
   [The schedule ledger comes back with the database](#the-schedule-ledger-comes-back-with-the-database)
   says. It runs before the epoch bump, because the bump makes the scheduler reopen, and a
   tick between the bump and the realign would fire every overdue row.

   A backup from an older version is handed to the migration here. Such a
   backup is at an older `user_version`, and steps 6 and 8 write tables in today's shape, so a
   save of its connections fails on the first column the older version did not have. After the
   realign, `BackupService::handOffToTheMigration()` bumps the epoch, lets go of the swap with
   `SqliteFileSwap::leaveToNextStart()`, which keeps the journal, and calls
   `PendingSchemaMigration::handOff()`. `MigrationCoordinator` announces the migration, which
   closes the migration gate, and starts the detached runner. The runner is the next start, so it
   lands the report beside the database as a start after a power cut does, and `RestoredSettings`
   and `PendingRestoreReport` apply the settings that wait inside the database and the report once
   the migrator has run. The rest of this list is the restore of a backup at the current schema.

   The background runner reopens onto the restored file when it sees the epoch, and its lease
   claim and its duties are written for today's tables. So after a reopen
   `BackgroundRunner::waitsForMigration()` asks `PendingSchemaMigration::isPending()`, and the
   runner runs no duty and claims nothing until the answer is no. A pass that ran no duty is
   followed by a pause of a second, which also paces a runner whose lease claim the database
   refuses, as a full disk makes it.
6. Apply the settings. `RestoredSettings::applyIfWaiting()` hands the settings that wait in the
   restored database to `ConfigRestoreSection`, which writes the portable preferences, gives each
   connection the permissions it had before the restore, and, for a backup at config schema 4 or
   below, imports the libraries and the connections of its snapshot into the restored tables. It
   runs after the reopen, because before it those writes would land in the replaced file. It is
   never fatal: the database is restored, so a setting that could not be applied is a note in the
   response. The settings land inside the `ConnectionServingSave` calls a Settings save makes, so a
   connection the restore turns on or checks for a library starts that library unfilled, and one
   that starts serving its first library queues its Update. `BackupService` reads what each
   connection serves from the outgoing tables before the swap and leaves that reading in the
   restored database with the settings. The reading names connections and libraries by their keys,
   because a database built anew can give one row ID to another of them, and a fill record whose IDs
   now name another pair is forgotten. A backup with no settings, damaged settings, or settings from
   a newer version is compared the same way, because the restored tables are the connections now,
   whatever the snapshot holds.
7. Bump the epoch. `App\Core\Database\DatabaseEpoch` writes a token to
   `<data root>/runtime/database-epoch`. It lives outside the database, because a process
   reading it from its own orphaned copy would be told that copy is current. Every other
   long-lived process calls `ReplaceableDatabase::reopenIfReplaced()` at the boundary where it
   already resets per-unit-of-work state: the web kernel per request, the background runner
   per tick, and the task worker per job.
8. Write the report. `RestoreReportService` writes what happened to
   `<data root>/runtime/restore-report.json`, because the response carrying it is discarded by
   `HX-Refresh` a moment later.

## The schedule ledger comes back with the database

`schedules` lives in `tabularr.db`, so a restore replaces the due-time ledger with the one
current at backup time, and every row in it is in the past. `SchedulingDuty` is built to
catch up, so an overdue schedule fires once. That is right for a machine switched off over a
weekend and wrong here, because nothing was missed and the clock did not move. Left alone, the
first thing a restored app does is a database backup, a library scan, and maintenance, all in
the same tick.

A restore therefore realigns rather than catching up, inline after the swap and at boot on
the deferred path. The settings-bundle importer recomputes `next_due_at` for the same reason.
A row still due in the future is left alone, so a backup taken an hour ago does not shift the
user's cadence. Disabled rows are realigned too, because one carrying an old due time fires
the moment it is switched on.

## The report

A restore reloads into a screen that looks like the one before it, which is also what a
restore that landed an almost empty database looks like. The restore therefore ends by writing
a report, and Settings → Backups shows it on the next render.

It has two halves, captured at two times on purpose.

- What the restore did, `App\Backup\RestoreOutcome`, is written by the restore: which backup,
  when it was taken, the safety snapshot it made first, the schedules it realigned, and
  anything it could not put back.
- What the database now holds, counted when the report is rendered: media files, titles,
  items, libraries, connections, settings, presets, schedules, task history, and tags. On the
  deferred path the outcome is written before the swap, so a count taken then would describe
  the database being discarded.

Reading the report does not consume it. The dialog's Done button does, through a CSRF-guarded
POST, so a reload that raced the dialog does not lose it.

With `backups.auto_backup_before_restore` on, the default, a restore first VACUUMs and gzips
the outgoing database. That is most of the time a restore takes, and the report names it as
the rollback point.

Every backup is made in `App\Backup\BackupWorkingFolder`, a `.backup-working` folder beside the
database, because SQLite writes a copy only where it can lock the file, and `VACUUM INTO` a folder
on a CIFS share mounted with the defaults answers "database is locked". `App\Backup\BackupRoom`
refuses a backup before its row and its copy when the database's disk has less free space than the
database's used pages, and names the disk, the room needed, and the room free. `BackupService`
makes each copy in a run folder of its own, checks and compresses it there, and moves it into the
backup folder through `FileTransfer`, which reads a copy to another disk back whole whatever
`transfer.verify_full_hash` says. The backup takes its name in the backup folder only as it lands,
so it asks for a free name then, and a backup of the same name that landed first keeps it. A name
another row names is taken too, so no two rows name one file and retention never deletes another
backup's file with a row. A run folder a stop left is removed by `App\Backup\StoppedBackups` once
no backup holds `App\Backup\BackupRunLock`, and never while one runs, because a run folder untouched
for an hour can be the source of a backup still copying to a slow share. `StoppedBackups` needs the
database at its current schema, so the two backups a start makes before that, `PreUpdateBackup` and
`LandingBackup`, remove those run folders themselves through `WaitingCopy::removeStoppedRuns()`,
under the same lock, before `BackupRoom` measures the disk, because a try that was killed while it
copied would otherwise hold the room its retry needs. The backup at a start,
which `LandingBackup` takes before a parked restore lands, runs before any `FileTransfer` exists. It
leaves its whole copy at the top of the working folder, and the next listing of backups moves it
in. `bin/restore-backup.php` lists it there meanwhile. The working folder itself is removed with the
last run folder or copy in it, so it is there only while a backup runs or while something a stopped
one left waits in it. `BackupWorkingFolder::createRun()` tries again when the folder vanishes between
its two `mkdir` calls, because a second backup that ends at that moment removes the empty folder.

## The reopen

### The container must supply the epoch

`MainDatabase` takes `DatabaseEpoch` and `SqliteRunnerFactory` as optional constructor
parameters, and PHP-DI's autowiring skips optional parameters. Without an explicit binding the
class gets `null` for the epoch in every process, `reopenIfReplaced()` returns false for ever,
and a restore renames the right file into place while every process goes on serving the old
one. The binding lives in `LibraryDefinitions`, and
`ContainerDefinitionsResolveTest::testARestoreIsVisibleToTheContainersOwnDatabaseConnection`
bumps the container's own epoch and requires the container's own connection to notice. A
collaborator only a container supplies needs a test only a container can pass.

### The same connection object reopens

`reopenIfReplaced()` reopens the same `SqliteConnection`, which replaces its inner handle and
so heals every captured reference at once. A new connection object would fix `MainDatabase`
and leave every repository on the dead one. Prepared statements do not survive the reopen, so
`SqliteRunnerFactory` keeps `WeakReference`s to every statement runner it hands out and sweeps
their caches while the connection is down. Nothing holds a statement across the call.

### An ATTACH has to be put back

`runtime.db` is attached to the main connection as schema `runtime`, and an ATTACH belongs to
the connection, not to either file. After a reopen, a query against it fails with
`no such table: runtime.events` for the life of the process. `MainDatabase::close()` therefore
reads the attachments off the live connection, the last moment it can, and `reopen()`
re-attaches them and re-applies their PRAGMAs, through
`SqliteConnectionFactory::attachedSchemas()` and `reattachSchemas()`.

A capture that could not be taken returns null rather than an empty list, and the previous
capture is kept, because the Windows path releases the handle before swapping the file and the
next boundary asks a connection that is already closed.

### A version counter cannot express "different file"

`VersionedCache` entries are guarded by their namespace's `cache_versions` counter, which came
out of the replaced database. The restored file carries counters of its own that can sit at
the same numbers, so a stale entry would compare equal and be served as fresh. The cache
therefore tracks the epoch itself and drops every entry when it changes, inside
`beginRequest()`, which every boundary already calls. CACHING.md describes the cache.

The change counts in `app_table_changes` came out of the backup too, so `RestoreSettlement` moves
every count of the restored file past any the replaced database could have reached, with
`TableChangeCounts::JUMP_AFTER_RESTORE`, as it gives the change journal a new token, and a value
kept under a count of the replaced database is never read as current.

## A backup nobody here wrote

Every file in the backup directory that holds this app's tables gets a row, whatever its name,
through `adoptUnindexedBackupFiles()`, which makes a hand-copied `tabularr.db` restorable, and a
backup that Download on Settings → Backups saved from another install, whose current password
that download asked for while sign-in was on (docs/SECURITY.md).
`BackupFileProbe` decides from the tables inside, `BackupStaging::OWN_TABLES`, because a row puts
its file under retention and another program's file may lie in the directory. An archive is
inflated only as far as its schema rows, which `VACUUM INTO` writes first. A file that cannot be
read keeps its row and is never pruned. The restore therefore cannot assume
`VACUUM INTO` produced its input, and checks the staged copy before it may become the
database.

- It has to be this app's. A foreign SQLite file reports `user_version` 0, which passes the
  schema gate, so `media_files` and `app_settings` must both be present.
- It has to have a schema version. A database from before the schema was versioned holds both
  tables and reads `user_version` 0, and `SchemaMigrator` leaves it at the migration gate as too
  old, so the restore refuses it while the current database still stands.
- It has to be intact, which `PRAGMA quick_check` decides. A copy taken from a running app can
  be internally inconsistent, and that damage surfaces later as wrong answers. The check
  reads the whole file, tens of seconds on a 5.9 GB library, which is worth it for a rare and
  deliberate operation.
- It has to hold no path with a NUL byte, which no file name can hold, because Tabularr refuses
  such a path wherever it takes one in, and a restore cannot leave one row out. Every column of
  tabularr.db that holds a path or a file name, which `BackupStaging::nulByteColumns()` lists, is
  read as bytes, and every JSON column that holds paths, the settings snapshot whose libraries the
  restore writes into config.json, and `app_settings` for `\u0000`, as
  [PATHS.md](./PATHS.md#names-with-a-nul-byte) says. `RestoreNulByteColumnsTest` fails on a column
  of the current schema whose name says it holds a path and that the read leaves out. The refusal
  names each column and how many it holds. The read of `media_files.file_path` and
  `nfo_files.file_path`, the two largest, took about 10.5 seconds on a copy of more than 500,000 files.
- Its `-wal` comes too. A hand copy taken while the app was up has its recent hours in the
  sidecar. A `<backup>.db-wal` is copied to `<staging>-wal` and checkpointed in, and both
  sidecars are then removed. This is the mirror image of the stale-WAL fault, and the
  difference is ownership, because this WAL belongs to these bytes.

A refusal costs the staging copy and nothing else, because the live database is not touched
until the swap.

### Retention deletes only backups

A `system_backups` row can come from a restored database, so its path alone never decides a
deletion. A file the app found in the folder must hold this app's tables to have a row at all, as
the check of a file above says. Retention deletes a `.db` or `.db.gz` directly in the backup folder that is neither live
database. A row that names any other file takes no place among the backups kept, and both the row
and the file stay. Backups in an earlier backup folder are such files.

An update on a data root of throwaway data, whose `config.json` turns on both
`skip_update_backup` and `development_mode`, makes no `pre_update_` backup, so there is none to
offer or to keep from it, and the Updating the Database page says so. Neither key travels with a
restore, and RUNNING_LOCALLY.md "Skipping the backup before an update" says which roots set them.

The newest backup whose name says an update made it, `pre_update_`, takes no place among the
backups kept and is never deleted, until the next update makes another, because it is the backup an
older version offers to restore. It is the newest by the date in its name, as the offer reads it,
not by its row's date, because a backup made with a name given by hand has a row dated when it
was made. The Backups page marks its row Kept and says why. An older one counts like any other
backup.

### The backup list describes the files

A backup's row is written before `VACUUM INTO`, with `status = 'creating'` and size 0, so a
crash leaves a record rather than an unexplained file. The snapshot VACUUM produces therefore
contains its own row mid-birth, naming the pre-compression `<name>.db` that compression then
renamed away. Restoring that backup makes the frozen row the live one, showing 0 B and
"creating" for a complete file.

`healIndexedBackupRows()` corrects a row from what is on disk. An existing file settles the
size, and a `<path>.gz` beside a missing `<path>` repoints the row. A row whose file is gone is
hidden rather than deleted, because the file may be on a share that is unmounted, and the row
holds that backup's only config snapshot. A row still at `creating` is listed whether or not its
file is there, because once the settle below has run it belongs to a backup that runs, whose file
reaches the backup folder only when its copy is done, and Backup History shows it as Creating with
no size rather than leave the previous backup on top. The page fetches the list again when a
backup runs or ends that it did not start, so the row turns to Created without a reload.

### A backup's progress

Back Up Database passes `BackupService::createBackup()` a progress callback, and with it the copy
runs in a child, `bin/backup-copy.php`, through `App\Backup\BackupCopy`, because `VACUUM INTO` is one
statement that reports nothing until it returns, three to five minutes on a library of more than
500,000 files. The parent reads the size of the copy in the working folder against the database's size
twice a second, then reports the integrity check, and then the bytes the compression has read. The
task turns those into 20 to 70 percent, 72, and 75 to 95, each with a line, which Backup History
shows on the Creating row as "Creating, 45%" with the line as its tooltip. A child that cannot
start, and every backup no task runs, such as Create Backup's and the one before a restore, copy in
their own process as before.

### A stopped backup's row

A backup holds `App\Backup\BackupRunLock`, a shared `flock()` on `backup-run.lock` in the runtime
directory, from its row's insert to its last update, and the start of a backup at a waiting
restore holds it too. The system releases it when the holder dies, by Stop in the task monitor, a
service stop, an upgrade of the package, or a kill. `App\Backup\StoppedBackups` takes it
exclusively without waiting, so it runs only when no backup holds it, and every `creating` row it
then finds belongs to a run that is gone. It runs at the start of every process, after the
migrator, without the integrity check, because `quick_check` reads every page: on a lab guest the
check of a 3 GB backup held the web's start for three minutes. The background runner runs it with
the check at its own start, and so does every list and every restore. A row whose whole `.db` waits
for the check stays `creating`, and Restore refuses it meanwhile.

| What the row's run left | The row becomes |
|---|---|
| A `.db.gz` at the row's path, which takes its name only once whole | `created` |
| A `.db` whose header's page count times page size is its size, and which passes `quick_check` | `created` |
| A `.db` that fails either check | `stopped` |
| A `.db` whose check cannot run, or at a start | `creating`, settled at a later run |
| No file, and a `<path>.gz` beside it | `creating`, repointed by `healIndexedBackupRows()` |
| No file | `stopped`, listed for a day with its reason |

A `stopped` row keeps why in its `metadata_json`, as `App\Backup\BackupEnd` names the keys:
"Stopped by a person" when the job that ran it, which Back Up Database records in the row as
`job_id`, has a cancel request, because Stop sets the request before it ends the run, and
"Stopped when Tabularr stopped" otherwise. A run whose copy, check, or move into the backup folder
fails keeps its row as `failed`, with the reason in a sentence a newcomer reads, such as "The disk
was full.", where an earlier version deleted the row. Both kinds have no file, because the run
removes its partial copy, so Backup History lists them with no size and no Download or Restore, and
the settle removes such a row once `SettingsRegistry::ENDED_BACKUP_ROW_SECONDS`, a day, has passed
since it ended. A `stopped` row that still names the half file an earlier version left under the
backup's name stays for retention, which deletes the file with it.

Restore takes only a `created` row, whatever the page showed, and says why it refuses the others.
Restore Latest and the latest backup on Settings → Status take the newest `created` row whose file
is there. Retention never removes a `creating` row, and a `stopped` or `failed` row with no file takes no
place among the backups kept and is left to the settle. A `stopped` row with a half file takes no
place either, so it goes with its file once that many newer ones exist.

While a backup runs, the settle waits for a later call, and `healIndexedBackupRows()` promotes a
`creating` row only when its file is an hour old and its header is whole, because the row may be
that run's. That covers the row frozen inside a backup restored while another backup runs.

## Windows defers the swap to the next boot

POSIX renames over open files and Windows refuses. With any SQLite connection open on the
target, `rename()` over it, `rename()` of it aside and `unlink()` of it all fail, and the
background runner and the task workers are separate processes whose handles the web tier
cannot close.

On Windows the restore:

1. tries the swap, then retries after releasing its own connection, which is enough for a
   single-process deployment. A refusal that put every file back logs at verbose, because it is
   the normal case there;
2. failing that, parks the incoming database at `<db>.pending-restore` and asks the supervisor
   to restart through `PowerIntentFile`, which PROCESS_LIFECYCLE.md describes;
3. `SqliteFileSwap::applyPending()` runs in `Bootstrap`, before any connection opens, which is the
   only moment a process can promise it holds nothing, backs the outgoing database up, and swaps
   the file in.

Everything that lands with the database is parked first and the database last, so no restore
lands with another's settings or without its own. An older parked restore moves to `.older` names
first, companions before the database, and goes once the new one is parked. When the new one cannot
be parked, the older one comes back whole, and after a power cut the next start does the same. A
restore that lands in place removes one still parked, which would land over it at the next start.
`App\Backup\RestoreLock` lets one restore, or the Cancel of one, run at a time.

The FrankenPHP worker threads of one start boot at the same moment, and each one opens the
database twice: `DatabaseStartupCheck` opens it read-only, then `MainDatabase` opens it. A swap
that runs while another thread opens the file moves the outgoing `-wal` aside, is refused at the
main file, and cannot put the `-wal` back once the opener has made a new one. The live database
then opens without its committed pages. On Windows a rename also follows the open file rather
than its name, so two threads that both find the parked file can both report the swap, and the
second removes what the first promoted. A lab start of the Windows service lost every
media server and media manager row that way, with the restore still parked.

So the swap is serialized and comes first:

- `Bootstrap` calls `applyPending()` before the startup check. `MainDatabase` calls it only for a
  caller that boots without `Bootstrap`, and so without a `MainDatabasePermit`.
- `applyPending()` holds `<db>.swap.lock` and looks for the parked file again inside it. The
  first caller swaps it in, and the rest wait and find nothing to apply.
- After a refused attempt every caller goes on to open the outgoing database, so each takes the
  lock shared and keeps it until its process ends. Whoever finds it held that way leaves the
  parked file for the next start, whether it is another thread or another process. A process ID in
  the lock file could not say this, because Windows gives the ID to another process later, and a
  second process of the same start has its own.
- The swap writes `<db>.swap-journal` before its first rename and removes it after its last, and
  does not begin when it cannot write it. The journal names the recovery files, what was parked,
  and the size and time of both databases, so the next caller finishes a swap its process died in,
  or takes it back. It landed when the parked file is gone and the live database is the one that
  was parked. A `-wal` goes back only while the main file has the size and time it had. The journal
  stays, and no swap begins, while the live database is missing a file that could not go back.
- An ordinary boot finds no parked file and no journal, and takes no lock. It reads the database
  folder for staging copies, and takes `<db>.staging.lock` only when it finds one.

If another process is still up at that boot, the pending file stays parked and the next boot
tries again. The swap is the same three steps as the live one, so a refused restore puts the
outgoing database and its sidecars back and changes nothing.

### The backup at the landing

A restore that waits lands whenever the app next starts, and what was done until then is in the
outgoing database alone. The backup its request took is from before that. So the start that lands
it backs the outgoing database up first, through `App\Backup\LandingBackup`, while it holds
`<db>.swap.lock` exclusively and every other process and thread of the start waits.

| The outgoing database | What happens |
|---|---|
| Another process has it open | The restore waits. Leaving WAL mode needs the file to itself, which is how the start finds out, on every platform |
| It can be copied | `VACUUM INTO` writes `pre_restore_...` to the backup directory, gzipped as `backups.compress` says, with the current config.json in its `system_backups` row |
| The backup cannot be written, such as on a full disk | The restore waits. A disk with less free space than the copy needs is refused before the copy starts, and the log names the disk and both sizes |
| SQLite refuses it as damaged | The restore lands, and the outgoing files are set aside under a dated name |
| It is missing or empty, or `backups.auto_backup_before_restore` is off | The restore lands with no backup |

The copy has no row in the restored database, so Settings → Backups adopts the file. The report
that waits with the restore names this backup. A swap that is refused afterwards removes the copy,
because nothing was replaced. A process without `Bootstrap`'s container, such as a test, lands
with no backup.

### Canceling a waiting restore

`App\Backup\WaitingRestoreHealthCheck` shows a restore that waits as a row of Settings → Status,
and Cancel removes it. `SqliteFileSwap::cancelPending()` takes `<db>.swap.lock` shared and does not
wait for it. A start that is landing the restore holds the lock exclusively, so Cancel is refused
then, and while a journal says that one was stopped partway. A start that comes meanwhile cannot
take the lock exclusively, so it leaves the parked file and opens the current database. The page
names the restore it showed by the parked file's size, time, and inode, so a Cancel never takes a
newer one.

### The settings land only when the database does

The settings of a restore are written into the staged database itself, as "The settings wait in the
restored database" says, so they are applied only by a start that opens that database, and never
against the pre-restore one. Nothing about them is parked beside the database.

`applyPending()` renames the parked report to `<db>.restored-report` only when the database swap
succeeds, and that rename is the report's whole handshake. `PendingRestoreReport` runs at the next
boot from `Bootstrap::initialize()`, after `RestoredSettings::applyIfWaiting()`, which adds the
settings' notes to that report.

`LandedRestoreTurn` applies the settings and, through `LandedRestoreFile`, the report. Each stays
until it has been applied, and every thread and process of the start waits on `<db>.restored.lock`
meanwhile, because each goes on to read the restored settings and schedules. The system frees that
lock when the process that holds it ends, so a start that dies while applying leaves the work to the
next one in line at once. What stopped two starts is removed, so it cannot stop every one, and where
that is the settings, or where they cannot be read, the report says that they were not applied.
Exceptions in several threads of one launch count as one start. The promotion removes an older `<db>.restored-report` first, so a previous
restore's never stands in for this one's.

An ordinary boot reads one setting for the settings and costs one `is_file()` for the report, and
takes no lock. On POSIX the swap happens in place and the restore applies its own settings in the
request that asked for it. The exception is a power cut during that request, after which the next
start opens the restored database and applies what waits in it.

## The config snapshot

config.json is a file in the data root and not in the database, as DATA_DIRECTORY.md
describes. Every backup row therefore snapshots that file's bytes in
`system_backups.config_json`, beside the `app_settings` rows in `config_settings_json`, and
both are pruned with the backup.

The settings half needs nothing on restore, because those rows live in `tabularr.db` and the
swap restores them. The file half is used twice.

- `ConfigRestoreSection` applies it key by key: the portable preferences above, and the libraries
  and connections of a snapshot at config schema 4 or below.
- `recoverConfigSnapshot()` writes it in full as `config.restored-from-backup.json` beside
  `config.json` whenever it differs from the live file, and reports the path as
  `config_recovered_path`. That is the whole original, never-applied parts included, for an
  operator who wants to look.

A restore never overwrites the live config wholesale, because config.json is per machine. The
one exception cannot clobber anything: when the config file is absent, a JSON snapshot is
written as the config file itself. The web app never gets there, because the loader creates
config.json at boot, but a restore driven against a root that lost its config does. That file
leaves out every key in `SettingsRegistry::HAND_EDITED_KEYS`, so script tasks, developer mode, and
another update feed stay off until a person at the server sets them again.

The snapshot is read before `SchemaMigrator` brings the archive forward, so the restore reads
`config_json`, or `config_ini` in an archive below V89. A backup below
`SchemaMigrator::MIN_SUPPORTED_VERSION` is refused before its snapshot is read. A snapshot that
does not parse as JSON is written as `config.restored-from-backup.json`, never as
`config.json`, and never into the program tree.

## Recovery at startup

A start inspects both database files before anything opens them, and stops at one it cannot
use instead of serving a page of errors. `App\Core\Database\DatabaseStartupCheck` decides, in
`Bootstrap::initialize()`, for the web tier and every command alike.
`App\Core\Database\DatabaseFileInspector` opens each file read-only, reads the header, and
counts the tables. That costs about a millisecond on any size of database and never creates a
missing file. A file of no bytes is empty and is never opened, because SQLite deletes a `-wal`
beside one even on a read-only open. A file with no tables at schema version 0 is empty too. An
open that ends before the schema is built leaves one of 4,096 bytes.

| Main database | Opened here before, or runtime.db holds tables | What happens |
|---|---|---|
| Opens | Any | The start goes on |
| Missing or empty | No | A new database is built, as on a new install |
| Missing or empty | Yes | The start stops, with choices |
| Not a database, or damaged | Any | The start stops, with choices |
| Exists and cannot be opened | Any | The start stops, without choices |
| New, and it could not be built | Any | The start stops, without choices, and each request tries again |

A missing database on a used install stops the start because the usual cause is a drive that
is not connected, and building an empty library over it would lose nothing on disk but would
look like everything was gone. "Opened here before" is `runtime/database-opened`, which
`App\Core\Database\DatabaseOpenedRecord` writes once a start has migrated the database and
again whenever the check finds it sound. A wiped runtime folder takes it along, so `runtime.db`
says the same: it gets its tables only after the main database was built, and a damaged one
belonged to a main database too. A data root with neither never had a database, whatever its
`config.json` lists, so a new install and the first start of a container build theirs. A file that
exists and cannot be opened offers no choices, because the cause is a permission or a mount and the
file may be fine.

A build is one transaction, and the first statement that fails ends it, so the file stays empty and
`runtime.db` gets no tables. SQLite ends a transaction on a full disk by itself, and a build that
went on would commit some of its tables and read as a database too old at the next start. The page
says that the disk is full, and the next request builds the database once there is space.

### Who may create the database

`App\Core\Database\MainDatabasePermit` is the one place that says whether this process may open
the main database, and whether it may create the file. The startup check sets it and the
constructor of `MainDatabase` asks it, so every service that reaches the database, in any
process, is held to the same answer.

| The check found | What `MainDatabase` may do |
|---|---|
| No check has run | Nothing |
| A database it stopped at | Nothing |
| A database that opens | Open the file, and fail when it has gone since |
| No database, and the start goes on | Create the file |

The last row is a first start and *Start New Database*. An upgrade and a restore find a file and open it. A start that builds the database
uses the choice to start new up, so a database lost later stops a start again. A build that fails,
as on a full disk, leaves the choice and writes no record, so the next start tries again. A
connection that reopens never creates the file. While the file is gone it stays closed, and each
later boundary tries again.

A direct `new MainDatabase(...)` without a permit, as in a repository test, builds its own
database. No code under `src/`, `bin/`, or `web/` has one, and
`ContainerDefinitionsResolveTest` requires the container's instance to carry the permit.

Without the permit, a stopped start creates the file itself. It logs an error, the error becomes an
event, and the flush of events at the end of the process opens the database to write it.

The main connection has no create flag on a used install, and an `ATTACH` takes its connection's
flags, so `RuntimeDatabase` makes a missing `runtime.db` as a file of no bytes before it attaches
it. A missing or a sound `runtime.db` says nothing about the main file, which is judged first.

### What a stopped start answers

`runtime.db` holds only what the app can rebuild, so a damaged one is moved aside and the start
builds a new one, with a warning. Several processes start at once, so the move holds
`App\Core\Database\DatabaseRecoveryLock` and looks at the file again first. A slower process
would otherwise move aside the new file a faster one had already built and opened. One that
cannot be opened stops the start like the main file.

While the start is stopped, `App\Web\Services\DatabaseRecoveryGate` answers every request. A
browser gets the recovery page, `/api/health` answers `database_unavailable` with a 503, and
any other client gets the facts as JSON. A path that passed the network rule only because it
carries its own token, such as a webhook, gets a short JSON answer that names no path. Any
other request under a host name the app does not answer to gets the plain refusal
`HostNameGuard` gives every other page, so a page under a borrowed name never reads the form.
The background runner does not start. A command exits
with code 1 and the reason. Every request runs the check again, so a fixed file is picked up
without a restart.

The page names the database files, the SQLite error, the log file, and the folder of the
recovery code only to a visitor `App\Web\Security\MigrationGateVisitor::mayReadDetails()` lets
read them, which is a visitor on this computer, one that sign-in lets in without a password, or
one whose session signed in before the start stopped, as the migration page decides. Any other
visitor reads what happened and what to do, the backups by their names alone, and the name of
the recovery code's file without its folder, and a failed choice says only that it failed,
because a path names the account and the disks of the server. The JSON answer to another client
names the files under the same rule.

The page offers three choices. *Restore Backup* lists the newest 20 backups of this app in the
backup folder and puts one in place. `BackupFileProbe::mayBeOwn()` decides from the file alone,
because no database is open. It leaves out a file that reads whole and holds other tables, and
keeps a damaged backup whose rows or generated name still show. *Start New Database* lets the next start build an empty one.
*Check Again* reloads. Both changes move the current file aside under a dated
`.set-aside-` name beside it and never delete it. A restore stages and judges the backup
first, as in "A backup nobody here wrote", so a refused backup changes nothing. Each change
holds `DatabaseRecoveryLock` and looks at the file again, because the choice was made from an
earlier look. A second choice made at the same moment, from another tab or from the shell,
finds the database the first put in place and changes nothing. A restore parked for the next
start, as a Windows restore can be, is set aside with the file, because that start would
otherwise put it in place over the choice. The listing leaves out the database and
`runtime.db`, for a backup folder that is the database folder.
`App\Backup\Recovery\DatabaseRecovery` does both, and reads the backup folder rather than the
`system_backups` index, which lives in the database that failed.

A restore from here settles the staged file as every restore does, and leaves its report under
the landed name `<db>.restored-report`. The start that opens the database promotes it as it
promotes a parked restore's, so `PendingRestoreReport` realigns the schedules the backup brought
and *Restore Complete* opens. Without it every overdue schedule ran at that start.

Sign-in and the session's CSRF token both need the database, so two files in the runtime
directory stand in for them. A form token is written into the page, so another site cannot
post a choice. When sign-in is turned on, the choice also needs a recovery code that is
written only to `runtime/database-recovery-code` on the server, so making it proves the person
can read the server's files. Under the field the page gives the command that reads the code on
this kind of install, built by `App\Tools\Provisioning\RecoveryCodeCommand` from the real path:
`sudo cat` on Linux, `Get-Content` in PowerShell run as administrator on Windows, `cat` in
Terminal on a Mac, and `docker exec` or `podman exec` with the container's ID in a container, or a
placeholder for its name where the host name is not that ID. That path is the one folder the page
names to a browser on another computer, because the person has to type it on the server anyway.
Five wrong codes replace the code, so guessing starts over. A typed
code is compared and counted under one lock, so codes sent at the same moment all count. The
network access rule applies before either.

The sign-in account lives in the main database, so a new database has none. With sign-in
turned on, *Start New Database* also asks for a username and password, and saves the username
and the password's hash in `runtime/database-recovery-account` before the file is moved aside.
`App\Auth\RecoveryAccountInstaller` runs when the web app boots on the new database, before the
first sign-in check, and creates the account only when the database has none. A restore
discards the saved account, because the backup brings its own. The shell command cannot ask for
a password safely, so after `--new-database` with sign-in turned on it prints the steps in the
sign-in guide's "If you are locked out".

`bin/restore-backup.php` makes the same two changes from a shell, for a server nobody can
reach in a browser. It acts only while the start would stop.

```
restore-backup.php --list
restore-backup.php --backup=<file name>
restore-backup.php --new-database
```

It ends its boot at `DatabaseStartupCheck::look()`, which judges both files and changes nothing.
It applies no parked restore, migrates nothing, sets no damaged `runtime.db` aside, and opens no
database, so `--list`, and every choice it refuses, leave the database files as they were. A
read-only open of a database in WAL mode leaves a `-wal` and a `-shm` behind, so a look at a file
with no `-wal` and no `-journal` tells SQLite that the file does not change. A `-wal` that is there is read, as part
of the database, and SQLite may write the `-shm` index beside it. With the journal of an interrupted swap
there, it refuses both choices, because a start settles that swap. A swap it stopped after its
journal and before its rename has nothing to put back, so the start finishes it. The command lands no events,
because it has no database to land them in, and its log files hold what it did. Root's run starts
the command again as the account that owns the data root, through `App\Core\Process\DataRootAccount`, so it
leaves no log, lock, or database that the app cannot write.

## Going back to an older version

An older version that starts on a `tabularr.db` or a `config.json` a newer version wrote changes
nothing by itself, and offers to restore the backup the update made before it changed the
database. Every version from 0.2.0-beta has the offer, so it is the oldest version a user can come
back to this way. `App\Backup\Recovery\NewerDataRestore` finds the backup and restores it, and
`App\Web\Services\RestoreOfferGate` serves the page.

| What the start finds | Where the offer answers |
|---|---|
| A `tabularr.db` above `SchemaMigrator::SCHEMA_VERSION` | `Bootstrap` reads the schema read-only before anything opens the file, records `too_new`, and holds the start. `WebKernel::newerDatabaseResponse()` answers without the request pipeline, whose first step opens the database |
| A `config.json` above `ConfigSchema::VERSION` | `WebKernel::configSchemaResponse()`, before the app's own container exists, with a container of its own from `Bootstrap::restoreOfferContainer()`, whose `Config` reads the newer document only for the folders it names |

Nothing on either path opens the newer database, because Windows refuses to move a file a
connection holds, and a held start looks at the file again at every request, so a restored
database is picked up without a restart. A command still meets the refusal in `SchemaMigrator`.

The offer is the newest backup whose name `App\Backup\Recovery\PreUpdateBackupName` reads as one an
update made, `pre_update_<version>_from_v<schema>_<date>_<time>.db` or `.db.gz`, from a schema at or
above `MIN_SUPPORTED_VERSION` and at or below this version's. The name is read rather than the
`system_backups` index, because the index is in the newer database. A backup still waiting beside
the database counts too, and then the page and Setup's downgrade check both name the
`.backup-working` folder it waits in, because that is where a person who looks for it finds it.

A restore runs under `DatabaseRecoveryLock` and looks at the files again first, then:

1. stages the backup beside the database and judges it as every restore does, so a refused backup
   changes nothing;
2. when `config.json` is newer, reads the settings file the backup carries from its own newest
   `system_backups` row, and refuses a backup that carries none this version reads;
3. ends the runs that waited in the backup and raises its ID sequences above the newer database's;
4. puts the backup in place through `SqliteFileSwap::swapIntoPlace()` with a journal that names
   the `.set-aside-` names of `tabularr.db` and `runtime.db`, so `runtime.db` moves aside after the
   journal is written, the backup takes `tabularr.db`'s place, and the newer `tabularr.db` goes to
   its name, kept rather than deleted, as a parked restore keeps the database it could not copy;
5. when `config.json` is newer, moves it aside too and writes the backup's settings file in its
   place, exactly as it was, so the next start converts it. A settings file this version reads
   stays. The libraries and the connections go back to the ones of the backup, because the
   database holds them.

Nothing is deleted, and `runtime.db` starts empty, because a newer version's runtime tables may not
be this version's. A restore stopped at any rename of the swap, by a power cut or a killed
process, is settled by the next start from the journal: one stopped before the backup took
`tabularr.db`'s place is taken back, with both newer databases where they were, and the start
offers the backup again, and one stopped after it is finished, with both newer databases at the
names the journal gave them. No start finds the database missing. One stopped before the settings
file was put back leaves the settings file newer, so the start offers the backup again, and
restoring it a second time finishes the job and keeps both databases it moved aside.
`RestoreOfferInterruptedTest` stops a restore in a process of its own after each rename, and
builds the state an earlier version's restore could leave, with the newer database moved aside
and no journal, where the start shows the recovery page for a missing database.

The migration state is cleared, the restore leaves the report the next start
shows, and that start converts the backup behind the progress page.

### A restore from a gate page runs in the background

A backup of several gigabytes takes minutes to copy and judge, and a browser that waited on the
request showed nothing meanwhile, so *Restore Backup* on the offer page and on the recovery page
starts the restore in a process of its own and answers at once. `App\Backup\Recovery\BackgroundRestore`
claims the restore in `runtime/background-restore.json` under a lock, so a second press or a second
browser finds the claim and starts nothing, and `BackgroundRestoreLauncher` starts
`bin/restore-in-background.php`, which holds the record's lock while it runs and records each
`RestoreStep` as `NewerDataRestore` or `DatabaseRecovery` reaches it: copying the backup, checking
the copy, setting the other database aside, and bringing the backup up to date. While the record
says running, both gates answer every page with the progress page, which reads
`/restore-progress` every two seconds and shows how much of the backup the staging file holds, and
the app opens by itself once the record is gone. Closing the page does not stop the process. A
restore that fails records its reason, which the gate shows on its page with the choice to try
again, naming folders only to a visitor `mayReadDetails()` lets read them, and a record whose
process stopped without a word, as one the system ends does, reads as that failure as soon as its
lock is free, or `BACKGROUND_RESTORE_START_WINDOW_SECONDS` after the page claimed it when the
process never recorded its first step. `RestoreOfferTest` and `DatabaseRecoveryGateTest` hold both
pages to this, and `RestoreOfferInterruptedTest` stops the restore's own process after each rename.

A backup restored from either gate page whose schema is behind this version's is the backup of
everything the update that brings it up to date changes, so that update makes no copy of its own,
as after the restore on Settings, Backups. The restore records the update as running from that
backup with `MigrationState::startFromRestoredBackup()`, which the next start finds before it hands
the update to its runner, and the update reads the backup from the record as a retry reads the one
its failed try made. `bin/restore-backup.php --backup` records it the same way.

The newest backup an update made stays outside Retention Count, as [Retention deletes only
backups](#retention-deletes-only-backups) says, so the offer still has it weeks later. Windows
Setup asks before it installs an older version over newer data, and its downgrade check names the
backup the older version will offer, as [deploy/windows/README.md](../deploy/windows/README.md)
says. The `.deb`, `.rpm`, and Arch packages install an older version and log a line, and a Docker
image or the Mac app starts the older version as it is, so every install shape reaches the offer.
[SECURITY.md](SECURITY.md#the-restore-offer) has who may confirm it.

## Damage while the app runs

SQLite reports most damage only when a query reads the damaged page, so a file that passed the
startup check can still fail later. Three things watch for it, and each writes
`runtime/database-damage.json`, which names every file the damage may be in and which the Status
page shows as an error until Optimize Databases passes, a restore replaces the files it names, or
a start sets a damaged `runtime.db` aside.

- `App\Core\Database\DatabaseDamageWatch` sits in the one place a failed query is reported,
  and records SQLite's "malformed" and "not a database" codes on the app's own two files.
  `runtime.db` is attached to the connection of `tabularr.db`, and SQLite's answer on that
  connection does not say which file the damaged page is in, so the report names every file of
  the connection, which `SqliteConnection` keeps as it attaches and detaches them.
- Optimize Databases runs `PRAGMA quick_check` first on `tabularr.db` and then on `runtime.db`,
  each opened read-only on a connection of its own, and stops before any prune or vacuum when it
  finds damage, because rewriting a damaged file can spread it. It narrows the report to the
  damaged files. A check that SQLite stops as malformed, which it does when it cannot read past
  a damaged leaf page, counts as damage in the file it was checking, because that file is the
  only one on the connection, and on the shared connection the Events channel's write of the
  error line would also clear the error code before the check read it. A file that cannot be
  checked, such as one another process holds locked, does not stop the check of the other, and
  the report keeps naming it, because its damage is neither found nor ruled out. A restore is
  advised only when `tabularr.db` is damaged, because a backup does not hold `runtime.db`.
- A report that names `runtime.db` alone is acted on at a start: `DatabaseStartupCheck` checks
  the file and sets a damaged one aside, and the start builds a new one. It does so only when no
  other process has the file open, which leaving WAL mode tells, because a process that keeps
  the old file attached would go on writing into the file set aside. The Health row therefore
  says to restart Tabularr. A restore forgets only the file it replaced.
- The Events page reads `runtime.db`, so a search whose read fails shows why in place of its
  rows, and its advice follows the report as the Health row's does: a restart when the report
  names `runtime.db` alone, and Optimize Databases first when a failed read named both files.
  When Optimize Databases' own check named both, it says to restore a backup for `tabularr.db`
  and to restart for `runtime.db`, because the check read each file by itself. The report decides
  the advice only when the failed read is itself damage, which `ReaderMessage::isDamage()` tells
  from the failure and its causes, because a report outlives the read that wrote it: a start
  leaves it while another process holds `runtime.db`, and a busy or full disk read beside it
  then says the database was busy or the disk was full rather than that Tabularr needs a restart.
  `SettingsEventsController::readProblem()` writes the sentence, so a failed read never says
  "No events match these filters.", which is kept for a search that read and found nothing.
- Retention counts this app's backups whose file exists and deletes the oldest past the count. A row
  whose file is gone takes no place, and `runtime.db` is never listed. A file that a restore
  would refuse, because it cannot be read, has no schema version, or is from a version below
  the floor or above this one, takes no place either and is not deleted, so it never pushes out
  a backup that can be restored. `BackupFileProbe::versionRefusal()` reads only the header, and
  only the first 100 bytes of a compressed one.
- A backup's `VACUUM INTO` reads every row, so damage in a table or an index stops the copy
  and nothing is pruned. Where the copy succeeds, it is written fresh and sound. Every new
  copy is still checked before retention runs, which guards the write to the backup disk. A
  damaged copy is deleted and nothing is pruned, so the older, sound backups stay. A check
  that cannot run, such as on a file another process holds, is not a finding, so the copy is
  kept and nothing is pruned after it. The backup taken before a restore is kept even when
  it fails the check, because it is the only copy of what the restore replaces.
- A query or a check that SQLite stops as malformed or as not a database is a finding, the
  same as damage `quick_check` lists. A long-lived worker reports damage again once the
  marker is gone.

## Rules

- Never `copy()` onto a database file anything might have open. Use `SqliteFileSwap`.
- Never replace a database without moving its `-wal` and `-shm` aside first, and never delete
  them before the replacement has succeeded.
- Never assume a `close()` is the last one. Count the processes.
- A long-lived loop that holds a database connection calls `reopenIfReplaced()` at its
  unit-of-work boundary, never mid-transaction, because it closes the connection.
- Staging files belong beside the database, not in the backup directory.
- A collaborator the container has to supply needs a test the container has to pass, because
  optional constructor parameters are never autowired.
- Machine wiring never travels in a restore.
- A restore that reached the swap is a successful restore. Anything after it that fails is a
  note in the result.
- Every landing ends the unfinished runs of the file it lands and raises its sequences, through
  `RestoreSettlement`, before anything can read it.
- A restore does not begin while a task runs.
- A restore realigns the schedule ledger it landed and never lets the scheduler catch up on
  it. Next-occurrence math stays in `ScheduleCadence`, and `ScheduleRealigner` only decides
  which rows to ask about.
- Anything the user must be told about a restore goes in the report, because the response is
  discarded by `HX-Refresh`, and on the deferred path by a restart.
- Recovery moves a database file aside and never deletes it. Only a person deletes a set-aside
  file, from the Set-Aside Files section of Settings > Backups, and `App\Backup\SetAsideFiles` lets that delete reach only a
  `.set-aside-` name in the database or data folder with its own `-wal`, `-shm`, and `-journal`
  files, never a live database, a lock file, or a staging copy.
- A waiting restore lands only over a database that was backed up, that the user told the app not
  to back up, or that is set aside.
- Nothing opens a database before `DatabaseStartupCheck` has passed it, and nothing creates one
  that `MainDatabasePermit` does not let it create.
