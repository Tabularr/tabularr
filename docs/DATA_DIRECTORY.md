---
covers:
  - src/Config/AppDataRoot.php
  - src/Config/Loading/DirectoryValidator.php
  - src/Config/Loading/ConfigDocumentLoader.php
  - src/Config/Writing/LibrariesAndConnectionsCopy.php
  - src/Library/Services/LibrariesAndConnectionsStart.php
  - src/Core/Files/AppDirectories.php
  - src/Core/Utils/TempPathProvider.php
  - src/Tasks/Housekeeping/RuntimeLogCapper.php
  - src/Tasks/Housekeeping/LogFilePruner.php
  - deploy/docker/entrypoint.sh
  - setting:db_backup_dir
  - setting:tasks.trash.retention_days
  - setting:logging.retention_days
  - setting:backups.retention_count
---

# The Data Directory (App Data Root)

All user data lives under one directory with a fixed internal layout, the Plex
and Sonarr model. This document is the reference for that layout, for how the
root resolves, and for what cleans each directory in it.

The program files stay replaceable, because an install is described by its data
root and nothing else. `App\Config\AppDataRoot` is the single authority. Every
path decision, for the config file, the databases, the logs, and the runtime
state, flows through it, and it is dependency-free, so even the pre-container
panic logger (`BootError`) can use it.

The default is `<app>/data`. Install the app, start it, and everything it owns
is in one folder beside the program files. There is nothing to configure,
export, or remember to set.

On macOS the default is `~/Library/Application Support/Tabularr`, because Homebrew
replaces the program folder at every upgrade and the server runs as the signed-in
user. `AppDataRoot::defaultRootFor()` and `run-app.sh` both name it, and the launch
agent sets `TABULARR_DATA_DIR` to it as well.

## Layout

```
<app>/data/
  config.json        this machine's wiring: folders, server, tool paths
                     (created on first run)
  libraries-and-connections.json
                     the copy of the libraries and the connections, written
                     after every change with config.json's permissions (see below)
  config.before-one-store.json
                     config.json as it was, kept by an update whose import
                     of its libraries the bulk deletion guard stopped, 0600
  claim-code.txt     a new install's one-time claim code when the claim code is
                     on, 0600, deleted once it is entered (see SECURITY.md)
  databases/         tabularr.db, runtime.db
  logs/              application + per-process logs
  backups/           database backups
  library-lists/     library lists, when library_list_dir is blank
  watch-history/     saved watch histories, 0700, and the notes of what the app
                     wrote to each media server
  exports/           Export Table View as CSV files, one per run
  cache/             artwork cache
  temp/              the APP's own scratch, a scratch-<process> folder for each
                     process (mediainfo/ffprobe list files, command wrappers) and a
                     scan-enrich-lanes-* folder for each scan's lanes, never media output
  transcode/         (HLS transcode work)
  runtime/           process state: sessions, pid markers, detached-worker
                     logs, boot-error fallback log, HLS segments,
                     media-server pacing locks and owed requests, the headers of the MKVs
                     that are edited where they stand, the rendered Caddyfile,
                     the live updates hub's history mercure-history.db, which every start
                     deletes, the note earlier-hub-history.txt an upgrade leaves for the
                     next start to delete an earlier history, the server's admin socket,
                     admin.sock, the record of a port change port-changed.json, which
                     waits until the webhooks Setup added follow the port
                     and keeps the apps whose webhook already did,
                     and the Tabularr Metadata Provider's key and activity
  support/           sanitized support exports
  tasks/             script tasks the user writes, one .php file each
  scripts/           programs the user's Script notification targets run
  tools/             the tools Tabularr installed, one folder each, Tesseract's models,
                     and .downloads, what an install that stopped leaves for the next
  .config/caddy/     Caddy's settings, on Linux, where the data root is the account's
                     home, and in the container
  .local/share/caddy/ Caddy's data, in the same places
```

`AppDataRoot::NAMES` holds every file and folder name Tabularr writes in the data root, by the
kind of folder it is written in, each a name or a pattern such as `folder-count-{number}.lock`.
Every writer takes its name from a constant of `AppDataRoot`, and `AppDataRoot::name()` fills a
pattern's parts. The Windows uninstaller and the command a Linux package names after its removal
delete the data from the same list, which `php tools/data-root-names.php` writes into
`deploy/windows/installer/delete-data-root.ps1` and `deploy/delete-data-root.sh`, so a writer
with a name of its own would leave its file behind. `DataRootNamesTest` fails for a path in the data
root built from a name that no constant of `AppDataRoot` holds and for a script the tool did not write
last, and `WindowsDataDeletionTest` and `LinuxDataDeletionTest` fill a data root with every name of
the list and delete it. A new name goes into the list with its writer, and the tool is run again. On
Linux nothing deletes the data root by itself, and a removal names the command that deletes only what
Tabularr made there. On a Mac nothing deletes it by itself either, and the Mac and Homebrew guides run
the same command from the app or from Homebrew's server before either is removed, which a Mac runs
with its bash 3.2. The command names each folder the settings place outside the data root and
deletes nothing in it.

The container depends on the layout above. A PUID/PGID remap walks the data root's own directories
and treats anything else at the top level as possibly somebody's media, taking it over only
while it is small and otherwise leaving it alone with a log line. The names are mirrored in
`deploy/docker/entrypoint.sh`'s `KNOWN_DATA_ROOT_CHILDREN`, and
`Tests\Unit\Deployment\ContainerUidRemapTest` derives them from the PHP that creates them
and fails when the two disagree. A new directory here reaches that list, or a container that
adopts an operator's IDs leaves it owned by the previous account and every write into it
fails after the remap.

### The copy of the libraries and the connections

The database is the one store of the libraries, their paths, the work folders, and the
connections, with every setting of each in the `libraries`, `library_paths`, and `connections`
tables and their `settings_json` columns. config.json holds only `global_config`, the wiring of
this machine, at config schema 5. `StoredLibrariesAndConnections` reads the tables, and
`LibraryRegistry` and `ConnectionRegistry` answer from it through `VersionedCache`.

After every save of the libraries or the connections commits, `LibrariesAndConnectionsCopy` writes
`libraries-and-connections.json` beside config.json, with the permissions config.json has, or
readable by its owner alone when they do not read, because it holds the API keys. It is `{"format": 1, "connections": {...}, "libraries": [...]}`, spelled as config.json
spelled the two blocks. A lock beside it orders two saves that end at once, and the file is written
to a temporary name, readable by its owner alone from its first byte, and renamed over the old one.
A temporary file that a write which stopped before its rename left is deleted by the next write,
because it holds the API keys too. A copy that fails to write is logged as a warning, the save
stands, and the next save writes it whole. A restore writes the copy again once the restored
settings are applied, because the restored database holds other libraries and connections.

Three readers take the copy, and nothing else reads it, so a hand edit of it, or of config.json,
changes nothing:

- `LibrariesAndConnectionsStart::importCopyIntoNewDatabase()` imports it into a database that holds
  no library and no connection, not even a removed one, as after Start New Database or a lost
  database. It reads the database again and imports with the copy's lock held, so of the web
  workers, the background runner, and a command-line run that start together on a new database,
  one imports the copy and every other one waits for it and then finds the libraries there.
- `deploy/windows/installer/list-library-paths.ps1`, `lock-data-root.ps1`, and
  `grant-library-folders.ps1` read the library paths from it, or from config.json while no copy
  exists yet.
- A data root that opens another root's shared database copy imports nothing of its own, see
  [RUNNING_LOCALLY.md](RUNNING_LOCALLY.md).

The first start after an update from config schema 4 or below imports config.json's two blocks a
last time, writes the copy, and writes config.json at schema 5 without them, all under the
config.json lock, so one process of a start moves them. An import that fails leaves config.json as
it was for the next start. When the import would take more files out of the Media Table than the
bulk deletion guard allows, the tables keep their libraries, config.json as it was goes to
`config.before-one-store.json`, and Settings, Status says so, see
[LIBRARY_BULK_DELETION_GUARD.md](LIBRARY_BULK_DELETION_GUARD.md#when-the-updates-import-trips-it).

Both imports run through `LibrariesAndConnectionsCopy::import()`, which holds the copy's lock, so a
save in another process waits for the import. While it runs, the importing process writes no copy,
and it writes the copy once when the import ends. When the database holds no library and no
connection after the import, as blocks that name none leave a new database, the copy is left as it
is, because a copy written from that database would erase the libraries and the connections the
new database then takes from it.

`temp/` is the app's scratch and nothing else: mediainfo and ffprobe list files, command
wrappers, the small things nothing installs anywhere. A task's media output does not go
here. It is written beside the file it will replace, in a hidden `.tmp/` directory in that
file's own folder (`<source dir>/.tmp/.<stem>.<8 hex>.<ext>.tabularr-part`), which is what makes the
install a rename instead of a cross-device copy. On the `.deb`, in Docker and under the
Windows service the data root and the media mount are different filesystems by
construction, so a `<data root>/temp` default would copy every finished file across devices
on every task that produced one. `App\Core\Utils\TempPathProvider` owns this directory,
`App\Core\Files\OutputTempPathProvider` owns the output placement, and `temp_dir` comes
back into play only when the user sets `temp_placement` to `custom`.
See [FILE_TRANSFER.md "Where output temp files live"](FILE_TRANSFER.md#where-output-temp-files-live).

`trash/` is absent from the data root. A blank `trash_dir` uses a hidden `.trash` folder
at the owning library or work folder root. A file outside every root uses `.trash` in
its own directory. A configured directory takes precedence and must already exist.
Trash stays on the media filesystem by default, so moving a file there is a rename.

### Who cleans each of these

Nothing under the root is collected by the operating system, so every directory
here needs an owner or it grows forever. Two scheduled tasks share the job, split
by what they can damage:

| Directory    | Cleaned by                                                        |
|--------------|-------------------------------------------------------------------|
| `logs/`      | `prune-history-and-logs`, which compresses rotation archives, expires them by `logging.retention_days`, and deletes a live `.log` of this app's that nothing has written to for that long. A file the app did not create is never deleted. |
| `databases/` | `prune-history-and-logs` (row pruning, then a query-planner statistics refresh) and `optimize-databases` (VACUUM, which reclaims space but never touches `sqlite_stat1`, then the same refresh). Optimize runs weekly from the `database-optimize` schedule and from Settings → Database; it is never chained off a library add/remove, a scan, or a purge. |
| `backups/`   | `BackupService`, capped by `backups.retention_count`. The count takes in the scheduled backups, the ones made by hand, the `pre_restore_` backup made before a restore, and every `pre_update_` backup made before an update converts the database except the newest one, which stays outside the count until the next update makes another, because an older version offers to restore it. A root whose `config.json` turns on both `skip_update_backup` and `development_mode` holds throwaway data and makes no `pre_update_` backup, which [RUNNING_LOCALLY.md](RUNNING_LOCALLY.md#skipping-the-backup-before-an-update) explains. A file that a restore would refuse, because it cannot be read, has no schema version, or is from a version too old or too new, takes no place in the count and is never deleted. |
| `library-lists/` | `LibraryListArchive`, capped by `backups.library_list_retention_count`. It deletes only the files an export's manifest names. |
| `runtime/watch-history-owed/` | `WatchPutBackLedgers`. A ledger goes when the watch history it owes is put back or given up. |
| `runtime/poster-saves-owed/` | Save Posters and `SavePostersDuty`. A file goes when every title it names has its poster saved or is given up. |
| `runtime/series-writers/` | `SeriesWriters`. A claim goes with its run, and the next run takes away one a killed run left. |
| `runtime/metadata-provider-turns/` | Nothing, because it holds one small file for each provider type, which each request to that provider rewrites in place. |
| `runtime/title-sorts/` | `PreparedSortFiles`. The values a slow sort of titles or folders read go an hour later, when the next one is read. |
| `watch-history/` | `WatchHistoryStore`, capped by Save Watch History's Saves to Keep. It deletes only a folder of a save's name and the files a save writes. |
| `exports/`   | `ViewCsvFileSweeper`, after Delete Runs and after Prune History and Logs prunes old runs. Each Export Table View as CSV run saves one file, which the user downloads from the run's Task Monitor, and the file goes when its run goes. It deletes only files named as an export names them. |
| `runtime/`   | `clean-up-tabularr-data`, for session files, retired-component artifacts, and a size cap on the raw stdout logs. `database-damage.json` names the database files a failed read or a check found damaged, and goes once Optimize Databases passes, a restore replaces those files, or a start sets a damaged `runtime.db` aside. A file of `held-calls/` goes once the background runner has taken its call up, while its file `room` stays and holds 2 MB. `database-compaction.lock` and `in-place-edit.lock` stay and are empty, and `database-compaction.json` names the databases a compaction holds at the moment. |
| `temp/`      | `clean-up-tabularr-data`, for the app's `scratch-*` and `scan-enrich-lanes-*` directories whose process is gone, and nothing of another name. Media output is not here. The `.tmp/` beside each source file is swept by the same task through `runtime.temp_files`, with the scan walk as a backstop. |
| `transcode/` | `clean-up-tabularr-data`, for folders named as an HLS session with no live transcode. |
| `cache/`     | `clean-up-tabularr-data`, for artwork entries past their TTL.           |
| `tasks/`     | Nothing. The user fills it by hand, and the app only creates it empty, lists it, and reads it. |
| `scripts/`   | Nothing. The user fills it by hand, and the app only creates it empty, lists it, and runs a file from it. |
| trash        | `clean-up-tabularr-data`, only when `tasks.trash.retention_days` is above 0, its default, and only for files recorded in the app's own trash ledgers. |

Both ledgers live in the main database. `media_file_trash_entries` records a superseded
version and `task_trash_copies` a task run's backup copies, so losing `runtime.db` or
pruning a run's history leaves every copy reachable by retention, Empty, and Restore.
[TRASH_FILES_TRACKING.md](TRASH_FILES_TRACKING.md) describes both.

The `runtime/` raw logs, `worker-bootstrap.log`,
`background/background-runner.log`, `migrate.log`, `embedded-text-extract.log`,
`notification-worker.log`, `script-task-probe.log`, `setup-webhook-job.log`, and
`waveform-read.log` are shell `>>` redirect targets rather than `FileLogSink` files, one per detached
launcher. Nothing rotates them and `LogFilePruner` cannot see them, because it
works inside the log directory. They stay small because `ConsoleOutput` silences
the console channel in every detached child, and `RuntimeLogCapper` in
`clean-up-tabularr-data` caps their size as the backstop. Without the silencing,
`worker-bootstrap.log` reached 321 MB on a production server. On Windows a child that
`NonInheritingSpawn` starts writes a `<log>.<16 hex>.part` file beside its log, which its
`cmd.exe` appends to the log when the child ends, so a canceled task can leave one behind, and
`RuntimeLogCapper` deletes those as it deletes an old per-job log in `runtime/task-worker/`.

Trash is not part of the root. A trash move stays a same-device rename, so
`trash_dir` overrides the default `.trash` folder inside each library. A blank setting
keeps file replacements and trash operations available without setup. Every archived
filename ends in `.trashed`, which keeps it outside media scanners' extension lists.

## How the root is resolved

1. The `TABULARR_DATA_DIR` environment variable, when it is set, which keeps user data on
   a different volume than the program files, or lets a packaged or containerized
   install mount it elsewhere.
2. `~/Library/Application Support/Tabularr` on a Mac whose environment names a home
   folder, which is where a Mac keeps an app's data.
3. `<app>/data`, the default on every other host.

That is the whole rule, which `AppDataRoot::defaultRootFor()` holds. There is no config
key that can move the root, and no legacy layout. The config file's location is derived from
the root, never the other way around.

The root is resolved once per process, at boot, so changing `TABULARR_DATA_DIR` needs a
restart like every other boot-only path.

### Per-directory overrides still work

`log_dir`, `db_dir`, `db_backup_dir`, `temp_dir`, `transcode_dir`, and
`trash_dir` in `config.json` are explicit overrides, and an empty value, which
is the default, means under the data root. Use them to put one directory on
other storage, such as a fast disk for the databases or a big disk for
transcodes, without moving anything else.

`global_config.data_dir` is ignored. The config file lives inside the root, so
honoring a `data_dir` key there would be circular. The key is accepted without
error so an older config seeded into a root still loads.

## First boot

The root is created and `config.json` written:

- From a `config.json` still sitting in the program tree (`src/Config/config.json`,
  the pre-data-root location), when one exists. Upgrading an older install is
  therefore a zero-edit move, and libraries, connections, and credentials all
  carry over on the first start.

  The seed's directory keys are dropped during the copy: `data_dir` is removed
  and `log_dir`, `db_dir`, `db_backup_dir`, `temp_dir`, and `transcode_dir` are
  blanked. Copying them verbatim would produce a data root the app then ignores,
  which is the one thing a defaulted layout must not do. `trash_dir` is
  preserved, because trash belongs on the media filesystem.
- From the bundled template otherwise (`src/Config/.config.json.template`),
  which carries no machine paths, no connections, and no libraries. A fresh
  install's Settings → Connections starts empty and the user adds their own.
  Pinned by `ConfigTemplateFreshInstallTest`.

Data files are never moved automatically. An upgraded install comes up with an
empty `data/databases` and creates a fresh database there. To keep an existing
library, stop the app and move the files before the first start:

| Into | What |
|---|---|
| `data/databases/` | `tabularr.db`, `runtime.db`, and any other `*.db`, with their `-wal` and `-shm` companions |
| `data/logs/` | the old log directory's contents |
| `data/backups/` | existing database backups |
| `data/cache/` | the old `cache/` folder |

The `-wal` file is not optional: it holds committed transactions that have not
been checkpointed into the main database yet. Moving a `.db` without it loses
recent writes.

Backups recorded in the `system_backups` table store absolute paths, so entries
for moved backup files stop appearing in the backup list until they are taken
again. The files themselves remain restorable.

## Permissions

`config.json` holds the Servarr and Plex API keys, the Mercure publisher and
subscriber secrets, and the auth policy. The app creates it owner-only (`0600`)
and creates the data root it lives in `0700`, so a fresh install is safe before
anyone thinks to harden it.

The file is reserved empty and chmod'd before any content is written, so it
never exists in a readable mode with credentials in it, not even momentarily.
Saves from the settings UI rewrite the file in place, which preserves whatever
mode it already has, so a mode set by hand survives every later write.

The app does not re-assert permissions on an existing file. A widened mode, such
as a shared group, is the deployment's business rather than the loader's.
`chmod` is a no-op on Windows, where the parent directory's ACL is what matters.

The container image is the deployment that re-asserts it, because `docker cp` and
`podman cp` leave the file at another mode. `deploy/docker/entrypoint.sh` restores
`0600` at every start. A file bind-mounted at `/data/config.json` keeps its mode,
because that mode may be how the app's uid reads it, and the log names a loose one.
A symlink is not followed.

### Databases and backups

The databases, their `-wal` and `-shm` files, and the backups are readable by the app's
account alone, `0600`, on Linux and macOS whatever the umask. They hold every connection key,
API token, and the password hash, and a process started under umask `0022` would leave
them readable by every account on the computer. The logs keep the umask's mode, which is
`0640` under the Linux packages' service and in a container, whose entrypoint sets umask `0027`.

| File | When it becomes `0600` |
|---|---|
| `tabularr.db` and `runtime.db` | Every open and every attach, before the WAL switch, so SQLite gives a new `-wal` and `-shm` the same mode |
| An existing `-wal` or `-shm` | Every open and every attach of its database |
| A backup | Created empty at `0600` before `VACUUM INTO` fills it, and the `.db.gz` takes the backup's mode before any byte is written |
| A backup already in the backup folder | Every listing of the backups and every new backup, so one written by an earlier version or copied in by hand follows. Another program's file keeps its mode |
| A restore's staged copy and a support export's working copy | Created empty at `0600` before the copy fills it |

`App\Core\Files\PrivateDataFile` holds the rule. A share that ignores modes keeps the files as
it shows them. Windows keeps no such mode, so the folder's ACL decides there.

### The boot probe

Every boot writes a small file into each of these directories, reads it back, and
deletes it, because asking the filesystem is not an answer. `is_writable()`
reads the mode bits, so it says yes for a root-squashed NFS export the app's uid
cannot write, yes for a Windows directory whose ACL denies the service account,
and whatever the mount reports for a share mounted read only. The probe deletes
its file however it ends, so nothing is left behind by a refusal or a crash.

PHP on Windows reports a directory whose ACL refuses the app as absent. The
probe asks whether opening it is refused before it calls it missing, so such a
directory reads as one the app cannot write. When the verdict changes, the boot
logs one warning, which on the Windows service names Setup's repair.

The runtime directory's probe also checks who owns the file it wrote. An NFS
export that squashes every client to one uid gives each new file to that uid,
and PHP refuses a session file another uid owns, so every page, sign-in
included, would answer 500 while every other write works. The app keeps its
sessions in the system temp directory instead, where `PrivateTmp` ends them at
each restart. Settings, Status names the folder and both uids, `/api/health`
reports `"storage": "failed"`, and provisioning prints the `anonuid` and
`anongid` that end it. Provisioning warns rather than refusing, as it refuses
SMB, because SQLite works on such an export and the app runs with its sessions
in temp.

The verdict goes into `runtime.db` and Settings, Status reads it. Databases and
runtime unwritable is an Error, because the app cannot run correctly without
them. Logs, temp, transcode, backups, and trash unwritable is a Warning, and the
row names which feature stops. Each feature then refuses by name rather than
failing partway through: transcoded playback, the backup task, a task that
sends files to the trash, and a custom temp placement each say which directory
refused and which setting points at it.

The probe runs once per boot and nothing re-runs it, so a directory fixed while
the app is running keeps its row until the app restarts. The row says to restart
after fixing, and the Measure Now button on Status is a size measurement rather
than a probe. HEALTH.md "Write probes" covers the probe and the library roots.

## Running as an always-on server

Nothing is required, because the service inherits `<app>/data`. Point
`TABULARR_DATA_DIR` at another location only when user data must live off the program
volume, for example:

```
TABULARR_DATA_DIR=D:\TabularrData
```

Set it as a service-scoped environment variable in whatever wrapper runs `php`
or FrankenPHP (NSSM, WinSW, systemd, a scheduled task). Set it for the CLI entry
points too (`bin/run.php`, the workers, the background runner). A process that does not
see it resolves the default root instead, which is a different directory than
the one the service is using.

A variable named `DATA_DIR` is not read. When it names another folder that holds a
`config.json`, `bin/provision.php` says so on every start, in the journal, the container's log,
or the Windows supervisor's log.

Detached child processes, the background runner, the task workers, and the
migration runner, inherit the root, because each launcher forwards `TABULARR_DATA_DIR`
explicitly, so a worker cannot resolve a different root than the web process that
spawned it.

### Moving the root on a `.deb`, `.rpm`, or Arch install

`TABULARR_DATA_DIR` is the packaged systemd unit's single input, and every path the unit
names, the Caddyfile above all, is written `${TABULARR_DATA_DIR}/…`, so provision, the
Caddyfile render, and the server cannot disagree about which root is live.
Override it on the distro-conventional defaults file rather than editing the
unit, which the next upgrade overwrites:

```sh
# Debian, Ubuntu and Arch: /etc/default/tabularr   RHEL and Fedora: /etc/sysconfig/tabularr
TABULARR_DATA_DIR=/srv/tabularr
```

Both paths are listed as `EnvironmentFile=-` (optional), after the packaged
`Environment="TABULARR_DATA_DIR=/var/lib/tabularr"`, so the override wins. Create
the directory and give it to the `tabularr` account before restarting, and
the service provisions the rest. Arch has neither convention, and the unit reads
either file there.

Two things still name `/var/lib/tabularr` after the move. Each package's install
script provisions it at every upgrade, because the script names that path rather
than reading the override, so a `config.json` and a `Caddyfile` the service never
reads appear there. On Arch the `tmpfiles.d` lines also create the folder again
at every boot.

The unit's `ExecStartPre=` for `provision.php` carries no leading `-`, because
its refusals are fatal by design, one of which is a database directory on a
network filesystem. Swallowing the exit code leaves a unit reporting
`active (running)` with nothing listening. If the service fails to start after a
`TABULARR_DATA_DIR` change, `systemctl status tabularr` shows the refusal's own words.

## Tests must never let the root land in the checkout

Anything that resolves `AppDataRoot` under test creates `<checkout>/data` unless
it is pointed somewhere disposable first: a real `Bootstrap`, whose
`DirectoryValidator` mkdir's the root and all eight subdirectories, a `WebKernel`
that starts a session, or `BootError` writing its last-resort log. That
directory is worse than clutter. A preview server later started from the same
checkout without `TABULARR_DATA_DIR` opens the empty `tabularr.db` inside it, so
every page renders, nothing errors, and every list is blank, which looks the
same as a filter that matched nothing.

Point it at a temp directory in `setUp()` and undo it in `tearDown()`:

```php
putenv(AppDataRoot::ENV_VAR . '=' . $tempDir);
AppDataRoot::resetForTests();
```

The `putenv` alone is not enough. `resolve()` memoizes for the process lifetime,
so by the time a given test runs an earlier one has usually resolved already and
the override never takes. `resetForTests()` drops the memo.

`Tests\Support\DataRoot\StrayDataRootGuardExtension`, registered in
`phpunit.xml.dist`, fails the run and names the tests responsible if a suite
creates the directory anyway, and deletes it again so the next run starts clean.
A root that already existed when the run began is a real development install and
is left alone.

## The startup banner tells you where the data is

Every boot logs a `Data Root:` line, giving the resolved path plus `(default)`
or `(TABULARR_DATA_DIR)` to say where it came from, followed by the resolved
`Config File:`, `Log Folder:` and `Database:` paths. If paths look wrong,
read those lines first. In a container they are in `app.log`, and its own log ends with where
the data root is kept.
