---
covers:
  - setting:trash_dir
  - setting:tasks.trash.retention_days
  - setting:tasks.trash.size_warning_gb
  - src/Core/Files/TrashDirectoryNames.php
  - src/Library/Cleanup/TrashLocations.php
  - src/Library/Cleanup/TrashPathProvider.php
  - src/Library/Cleanup/TrashFileMover.php
  - src/Library/Files/TrashRemovalReason.php
  - src/Library/Files/TrashCopyAdopter.php
  - src/Library/Files/TrashCopyRole.php
  - src/Library/Files/OwedTrashRecords.php
  - src/Library/Files/OwedTrashRecordSettler.php
  - src/Library/Files/UnrecordedTrashFinder.php
  - src/Tasks/System/RecordTrashMovesSystemTask.php
  - src/Tasks/System/FindUnrecordedTrashSystemTask.php
  - src/Tasks/System/FindUnrecordedTrashLauncher.php
  - src/Tasks/Housekeeping/TrashRetentionSweeper.php
  - src/Web/Services/TrashEmptyService.php
  - src/Web/Repositories/TrashLedgerRepository.php
  - src/Web/Controllers/SettingsTrashController.php
  - src/MediaProcessing/Pipeline/Models/TaskRunFile.php
  - src/Tasks/Execution/History/TaskRunHistory.php
---

# Trash Files Tracking

Every file the app replaces or deletes goes to a trash, never straight to deletion, and two
ledgers record each copy it puts there. The ledgers are the only list of what the trash
holds. Restore, retention, Empty trash, and Settings, Trash all read them. Only Find
Unrecorded Trash Files walks a trash folder, when a person runs it. This document is the
reference for where trash lives, what the ledgers hold, and how a new task records its copies.

## Where trash lives

`TrashLocations::rootFor()` decides the root for a file, and nothing else spells the rule.

| `trash_dir` | Root |
|---|---|
| Set | The configured directory, for every file. A missing or unwritable directory refuses the trash with a sentence naming it, and never falls back. |
| Blank | A hidden `.trash` folder at the top of the library or work folder that owns the file. A file no root owns uses `.trash` in its own folder. |

Below the root, `TrashPathProvider` adds the folder of the task that moved the file and the
file's path below its title, and appends `.trashed` to the name. A Music file keeps every
folder below its library, so an album stays under its artist.

The task's folder is a `TrashFolder`, which every method that builds a trash path takes as a
required argument, and the provider refuses a folder whose name is empty or more than a plain
name, so no path is ever built at the top of the root. A batch run passes
`TrashFolder::ofTheRun()`, which the provider reads as the running task's class name, and everything else
names the task it acts for, because outside a batch run the run's name is empty.

| Who moves the file | A trashed file lands at |
|---|---|
| A batch task, such as Move to Trash | `<root>/MoveToTrash/Show (2020)/Season 01/Show - S01E01.mkv.trashed` |
| A batch task on a Music library | `<root>/DeleteTitle/Artist/Album (1998)/01 - Track.mp3.trashed` |
| Accept or Reject on the Staged Files page | The folder of the task that staged the output, as `<root>/SplitMultiEpisodeFile/Show (2020)/Season 01/Show - S01E01.REJECTED.mkv.trashed`, or `<root>/StagedFiles/…` when that task no longer exists |
| Restore File Version, or the restore of a backup copy, moving the current file aside | `<root>/FileRestoreSystemTask/…` or `<root>/BackupCopyRestoreSystemTask/…` |
| Clean Up After Media Manager Upgrades | `<root>/CleanUpAfterUpgradesSystemTask/…` |

A copy that an earlier version put at the top of the root, as
`<root>/Show (2020)/Season 01/Show - S01E01.mkv.trashed`, stays where it is. Its record names
that path, so restore, retention, and emptying the trash still find it, and
`UnrecordedTrashFinder` reads both layouts.

A second file of the same name takes its counter before the original extension, as
`a_1.mkv.trashed`. A backup keeps its variant marker, as `Show - S01E01.en.ORIGINAL.srt.trashed`,
so a person in a file manager can tell the copies apart. `TrashDirectoryNames` holds the folder
name, the suffix, and the helpers that strip it. Every name shown to a user goes through
`withoutSuffix()`, and every extension through `FileExtension::of()`, which reads the extension
before the suffix, so a trash copy plays, previews, and shows its MediaInfo as the file it was.

## Invariants

| Rule | Failure it prevents |
|---|---|
| Trash sits on the media filesystem, at the library root unless configured. | A trash move across devices is a full verified copy rather than a rename. |
| The `.trashed` suffix is on every copy in every trash. | A media server indexes a trashed copy as media. |
| The scan, the watcher, and the untracked file counter skip `.trash` the way they skip output temp. `FileSearch`, `ScanExclusionPolicy`, `UntrackedFileCounter`, `WatchDuty`, `DirectoryChangeWatch`, and `InotifyWaitProcess` each test `TrashDirectoryNames`. A `trash_dir` inside a library is skipped by its path, through `AppFolderRule`, and a name ending in `.trashed` is never indexed anywhere. | A trashed copy is registered as a library file. |
| `TrashPathProvider` creates a `.trash` only inside a library folder that holds something, and `TrashLocations` creates nothing. | An unmounted share's empty mount point gains a `.trash` on the system disk, and retention then marks every copy under it missing. |
| `TrashPathProvider::planTrashFile()` creates nothing, and a failed move removes the folders it created. | A dry run or a refused file leaves empty folders in the trash. |
| A copy kept in the trash asks `TrashPathProvider` for its room, sized by the kind of the file it copies, before the provider makes its folder there, and a refusal is `TrashFailure::NoRoom`. | A copy refused for room leaves an empty folder in the trash. |
| A Windows `.trash` gets the hidden attribute, set through `attrib` as an argv list. A failure is a notice. | A leading dot hides nothing on Windows. |

## The two ledgers

| Ledger | Holds | Aged by |
|---|---|---|
| `media_file_trash_entries` in the main database | One row per `media_files` row whose bytes went to trash: `trashed_path`, `trash_volume`, `deleted_at`, `deleted_reason`, and the facts a purge would take with that row | The owning row's `media_files.deleted_at`, else the row's own `trashed_at` |
| `task_trash_copies` in the main database | One row per backup copy a task run kept: its path, volume, role, track, run, and source file | The row's `created_at` |

### `media_file_trash_entries`

`MediaFileLifecycleRepository::softDeleteFile()` writes the row when it is given a trashed
path, normalized and absolute. It is a side table because it is sparse, and `media_files`
takes no new columns. A trash of a row that was trashed before resets the row to in-trash.

The row outlives its copy. When the copy leaves the trash, the row is marked rather than
deleted, so the app still knows the file was once trashed.

| `deleted_reason` | Written by | Means |
|---|---|---|
| `expired` | `TrashRetentionSweeper` | Retention unlinked the copy. |
| `emptied` | `TrashEmptyService` | The user emptied it from Settings, Trash. |
| `missing` | The sweeper or Empty trash | The copy was already gone, so nothing the app did removed it. |
| `forgotten` | `TrashEmptyService::forget()` | The user forgot the copy while its trash folder was not reachable. Nothing was deleted. |
| `restored` | `MediaFileLifecycleRepository::restoreTrashedVersion()` | The file is live again. |
| `unknown` | The V71 migration | Trashed before the ledger was durable. Its `deleted_at` is a floor, so no removal date is shown. |

`deleted_at IS NULL`, `deleted_reason IS NULL`, and the copy being in the trash are one state,
and a writer never sets one column without the other. Every restore and preview read joins the
row with `deleted_at IS NULL`, so a marked row reads as absent there. Settings, Trash is the one
reader that shows marked rows.

The row has no foreign key to `media_files`, and a purge leaves it, because its copy still sits
in the trash until Empty or retention removes it. Purge step 3 first copies the file's path,
name, size, trashed time and reason, library root, and task key onto the row, with
`MediaFileRemovalRepository::carryTrashRecordFacts()`, because that step also deletes the events
the task key comes from. A reader joins `media_files` with a `LEFT JOIN` and prefers its columns,
so the carried columns are read only once the file row is gone. A purged row offers no Restore,
because the app no longer tracks that title.

### `task_trash_copies`

A task records each copy with `TaskRunFile::addTrashFile()`, which appends an entry to the
file's `__trash_files` item data. `TaskRunHistory::add()` hands the entries to
`TrashCopyRepository::record()`, which writes one row per copy for a run with a job ID. The
same entries go into the run's `media_file_events` row as `details.trash_files`, or into the
first row of the run's changes to the file's records when those rows stand for the run, as
[TASK_FILE_REPORTS.md](TASK_FILE_REPORTS.md) says.

| Column | Holds |
|---|---|
| `media_file_id` | The file the run processed. No foreign key, so a purge leaves the row |
| `source_path`, `library_root` | That file's path and library root when the copy was made, for a reader that outlives its `media_files` row |
| `job_id`, `task_key` | The run and its task |
| `role` | What the copy is, from the table below |
| `trash_path` | The copy's absolute path |
| `original_path` | Where a standalone file lived before it went to trash, when the task knew it |
| `track`, `track_json` | The track's `stream_order` and, for an extracted subtitle, its language, format, flags, and title when it has one, which the task monitor names the copy by |
| `file_size` | The copy's size when it was recorded. A copy `R38TrashRecordsToMain` moved has NULL, and the page shows Unknown |
| `trash_volume` | The volume the copy went to, as [The volume a copy went to](#the-volume-a-copy-went-to) names it |

- `record()` stores every path absolute. A path relative to a configured `trash_dir` is
  joined to it, and a bare basename from an old run names no one file and is stored as it is.
- A copy `media_file_trash_entries` already records for the same file is left out, so one
  copy never has two ages and two removal paths. That is every `original` copy the app writes
  today.
- A row that `R38TrashRecordsToMain` moved from `runtime.db` keeps the relative form until
  the Clean Up Tabularr Data pass rewrites it absolute. Every reader resolves both forms through
  `TrashLocations::recordedPath()`.
- A row is deleted when its copy leaves the trash, by Empty, by retention, or by a restore, and
  never otherwise. A purge and a job prune leave it.
- A media location move rewrites `trash_path`, `source_path`, `original_path`, and
  `library_root` with the other stored paths, as it does for the carried columns of
  `media_file_trash_entries`.

| Role | Recorded by | Copy |
|---|---|---|
| `original` | `FileInstaller::installNewVersion()` | The file a new version replaced |
| `original_subtitle` | `FileInstaller::installInPlaceEdit()` and the subtitle tasks that trash a sidecar themselves | A standalone subtitle before it was rewritten |
| `replaced` | `FileInstaller::installBeside()` and `BackupCopyRestorer::restore()` | A file at the destination an output or a restored copy took |
| `extracted_subtitle` | `SubtitlesWorkflow` | A subtitle taken out of the container before any edit |
| `cleaned_subtitle` | `SubtitlesWorkflow::cleanSubtitle()` | A subtitle after the cleaner, when it changed |
| `converted_subtitle` | `SubtitlesWorkflow::extractConvertCleanEmbed()` | A subtitle after a format conversion |
| `fixed_audio` | `AudioProcessor` | An audio track after the audio fix |
| `failed_output` | `FixAudioDelay` | An output that failed the task's checks, with no `original_path` |
| `rejected` | `StagedOutputDecisions` | A staged output the user rejected, with `original_path` set to the path it would have installed at |

The three copies a subtitle pipeline keeps of a video's tracks, `extracted_subtitle`,
`cleaned_subtitle`, and `converted_subtitle`, say what a change of the video did, so they go when
the change never came. `SubtitlesWorkflow` takes back the copies its pipeline kept, the files
through `TrashPathProvider::takeBackCopy()` and their records through
`TaskRunFile::takeBackTrackCopies()`, whenever the pipeline leaves the video as it was: a rewrite that
fails, finds nothing to change, or refuses the file, an install that fails, a later track that
fails, or a throw. A task that installs the video itself, as Clean Embedded Subtitles and Fix
Embedded Subtitles do at Wait When Unsure, passes `finalize()` the number of copies the file had
before the pipeline. The copies stay when the video was replaced or its new version waits in Staged
Files, and so does a copy an earlier step kept, and the original of a video an install moved and could not put back.
`OwedTrashRecordSettler` does the same for a run that was stopped, as "Owed records, written before
the move" below says.

`TrashCopyRole` names the roles. `TrashCopyRoleVocabulary` gives the label, the icon, and the
explanation the task monitor and Settings, Trash show, and a role it lacks shows as Backup copy.

### The volume a copy went to

Both ledgers record `trash_volume`, the volume of the copy's folder when the copy landed there.
`softDeleteFile()` and `TrashCopyRepository::record()` read it through `VolumeIdentity::of()`.

| Platform | Name | Example |
|---|---|---|
| Linux, a block device | `uuid:` and the filesystem UUID whose link in `/dev/disk/by-uuid` names the device the mount table gives | `uuid:0b6f3c1e-...` |
| Linux, anything else | The mount's type and source | `cifs://nas/media`, `nfs4:nas:/films` |
| Windows | `serial:` and the volume serial `stat()` reports as the device | `serial:6446e6ad` |
| macOS and others | `dev:` and the device number | `dev:16777232` |

A folder that does not exist, or whose volume cannot be read, records NULL. A copy trashed before
the column existed has NULL too, until
[Record Trash Drives](../site/content/manual/system-tasks/record-trash-drives.md) records it.
`FindTrashFoldersLauncher` queues that task at the first start after an upgrade while any copy has
no volume, and the Trash volumes step of
[Clean Up Tabularr Data](../site/content/manual/system-tasks/clean-up-tabularr-data.md) runs the same pass every
day for the copies a silent root kept. `TrashVolumeRecorder` pages through every row still in
the trash with no volume, asks each root once a pass through `TrashSurvey`, whose child has
30 s to start and then 3 s for its root, and records a volume only for a copy it finds on disk, because only then is its
folder's volume the one it went to. A copy with no volume is never read as gone, as
[Gone and offline](#gone-and-offline) says.

A volume matters only for a root that is missing, where [it decides gone from
offline](#gone-and-offline). macOS gives a share a new device number each time it mounts, so a
missing root on a remounted share there reads as offline, the direction that keeps records.

### Copies only the events name

`TrashCopyAdopter` records the backup copies only `media_file_events` still names, so a copy
whose record was lost with `runtime.db` comes back to the page, Empty, and retention. Clean Up Tabularr Data
runs it before the sweep, once. It walks events and never the trash, because a record the app
wrote is proof the app put the file there.

| An event's entry | Outcome |
|---|---|
| A ledger already records it | Skipped as recorded |
| A bare name from an old run | Skipped as unnamed, because it names no one file |
| The root holding it does not answer | Skipped as unreachable, and the pass stays owed |
| Not on disk | Skipped as missing |
| On disk under a recognized root | Recorded, with the event's date, so retention ages it from then |

An adopted sidecar backup, role `original_subtitle` with no track, takes the event's file path as
`original_path`, since an event names the file the run worked on. Any other adopted copy keeps
what the event recorded. `trash.event_copies_adopted` in the main database records the first pass
that read every root, so a restored backup from before it runs the pass again.

### Owed records, written before the move

The `trash-record` rows of the owed work ledger, `scan_owed_work_items`, hold each move into the trash
that the trash ledger does not record yet.
`TrashPathProvider` writes the row as it hands out a destination, through `getTrashFile()`,
`getTrashVariantFile()`, or `prepareFolder()`, so the row exists before a byte moves. The row
is committed with `SqliteConnection::withSyncedCommits()`, which syncs it to disk, because the
app writes at `synchronous = NORMAL` and a power cut can lose a commit the disk never got. A
move that a cut kept would then have no record. The sync costs about 3 ms a file on a
virtual disk. A row that cannot be written refuses the move. Three triggers delete the row in the transaction
that writes the same path to either ledger, whichever writer that is. A move that failed
takes its row back through `TrashPathProvider::forgetMove()`, and so do a put back, an install that
left the original in place, and an output held for Staged Files.

A task that moves a file beside the one it works on gives the run its trash path, or the row stays
and Record Trash Moves reports a run that ended early. A file it consumed goes in an `OutputFile` of
kind `TrashConsumed` with `trashPath`. `OutputFileReconciler` records it on the file's own row, or on
the item with `addTrashFile()` when the library does not list the file. A task whose new file takes
the old one's name calls `addTrashFile()` itself, as Write Artwork Files does. A file that goes with
another, such as a video's NFO file, takes the role `trashed_with` in its row, and the batch records
it once it recorded its own files, through `TrashedWithMoves::recordMovedHere()`, which settles each
such row of its own process that no title holds, as `OwedTrashRecordSettler` settles a stopped run's.
`OwedTrashRecords::movedWithHere()` reads those rows only after its process wrote or released one
since its last read found none, because the batch asks as each of its files ends, and a read for
each file of a run that moves none made a run of 50,000 files make 50,000 reads more.

`getTrashVariantFileReusing()` hands out the destination of a backup copy and says whether the
trash already holds the same file there, the same size and modified time and the same xxh128
hash, as a run that stopped after its copy left it, and whether the copy's owed row or its
`task_trash_copies` row names that file, through `TrashMoveRecords::recordsCopyOf()`. The record
is asked because two files can share a name in the trash, such as one episode's subtitle in an SD
and an HD folder of one library, and a copy of the other one is never this file's although its
bytes and time match. The caller then makes no second copy, and no owed row is written, because
the copy's ledger row is already there or the next pass records it.
Fix Subtitle Files, its installs, and the subtitle cleaner take a backup this way, so a run after
a stopped one leaves one copy in the trash rather than two.

A row names the process that moves the file, by its ID and start mark, and the run in
`TASK_JOB_ID`. `OwedTrashRecordDuty` in the background runner looks every 15 seconds for a row
whose owner ended: the process is gone, the run ended or no longer exists, or, for a row of no
run, an hour passed. It then queues Record Trash Moves, and `OwedTrashRecordSettler` decides
each row from the disk.

| What the disk shows | What the row becomes |
|---|---|
| A ledger records the path | Nothing more, the row goes |
| No file at the trash path | Nothing moved, the row goes |
| A file held for a title Delete Title did not remove | Put back where it was, or recorded when something took its place |
| A copy of a subtitle track whose video is still the one the run began with, and no new version of it waits in Staged Files | The copy is deleted with the empty folders it leaves, and the row goes |
| A file moved aside for another to take its name, role `replaced`, while neither name holds a file | Put back where it was |
| The source gone from a library that answers, while a live row sits there | The row is soft-deleted as `trashed` with the copy's path, as the run would have done |
| The same, for a file of role `trashed_with` that names another file, such as a video's NFO file on a library that lists NFO files | The row is soft-deleted as `trashed` with no trash entry of its own, and a `task_trash_copies` row of role `trashed_with` names the other file, so that file's restore puts it back |
| Anything else | A `task_trash_copies` row, with the role the variant marker named, else `trashed` when the source is gone or `unfinished` when it stayed |
| The trash root or the library does not answer | The row waits for a later pass |

A copy of an extracted subtitle track names in its row the video as it was before the change, its
size, modified time, and number on the disk, through `TrashRecordHint::$videoBefore`. The settler
compares the video at the anchor path with it. A run stopped inside its install left no video there
and the original in the trash, whose own row comes after the copies' rows, so the settler puts the
original back first and then deletes the copies. A video that is there and differs was changed, so
its copies are recorded, and so are the copies of a video that is gone for another reason. A row an
earlier version wrote names no video, and its copy is recorded too. Only `SubtitlesWorkflow` names
the video, because Check Subtitle Languages keeps its copies to be read after a run that changes
nothing.

Nothing in this path deletes a file of a person. A stop, a time limit, a kill, a full disk, or a
power cut at any point leaves every file in the trash recorded once the process that moved it is
over. The one thing the settler removes is the staging copy that a process left in the `.tmp/`
folder beside the trash path when it ended during a copy to a trash on another disk, through
`FileTransfer::removeAbandonedCopies()`. It names the process that made the note, which the start
mark showed to have ended, so the copy goes although another process may have that number by now.

An install and a restore move the file at a name aside before the new file takes it. Their
`TrashRecordHint` names the role `replaced` and, as `takenBy`, the path the new file takes,
which the row keeps as its anchor. A run that ends between the two moves leaves the name
empty, so the settler puts the file back, and the next run does the work again. Once the new
file holds the name, the copy is recorded as `replaced`. A put back waits while the library
does not answer, so it never makes folders on a mount point that is down.

A Staged Files row of a join or a split whose run stopped while it put the output in place names
the trash path of each file the install sends to the trash. `OwedTrashRecordDuty` queues nothing
for an owed row of such a path, and Record Trash Moves leaves it alone, through
`StagedOutputRepository::heldTrashPathKeys()`, because the row's Accept finishes the move and its
Reject puts the file back. [FILE_RESTORE.md](FILE_RESTORE.md#a-join-stopped-while-it-installs)
gives the order of a join's moves, and
[FILE_RESTORE.md](FILE_RESTORE.md#a-split-stopped-while-it-installs) the order of a split's.

Delete Title holds each file of a title whose media manager removal waits for all its files.
The run releases the hold with `OwedTrashRecords::releaseTitle()` once the removal went out,
so a run ended before it puts the title's files back, and the files, the media manager, and
the list exclusion agree.

### Files no record names

Find Unrecorded Trash Files walks the configured directory and every library `.trash` that
answers, and finds each name ending in `.trashed` that no ledger and no owed record names.
Another program's recycle bin can share a configured directory, so no other name counts. It
lists by default. Record in Trash makes a copy the trash record of the one soft-deleted row
at the path the trash layout implies, else a `found` backup copy. Delete removes the copy for
good, never through a link or outside its root, and only where `WritePolicy` lets the app
write, as Empty trash asks.

Settings, Trash starts it with Find Unrecorded Files through `FindUnrecordedTrashLauncher`,
which posts `/settings/trash/find-unrecorded` with List Only. The page follows the job and
shows its closing sentence. A sentence that does not start with
`FindUnrecordedTrashSystemTask::ALL_RECORDED` offers Record in Trash and Delete, each a new run
that walks the trash again, because the listing may be stale by then.

## Retention

`TrashRetentionSweeper::run()` expires copies older than `tasks.trash.retention_days`, which is
0, off, by default. The [Clean Up Tabularr Data](../site/content/manual/system-tasks/clean-up-tabularr-data.md) schedule runs it. It works from the two ledgers and never
walks a trash folder, because a configured trash root is shared with Sonarr, Radarr, and the
user's own backups, and a walk is one wrong glob away from deleting their files.

- Each row is gated on its own root, which `TrashLocations::rootOf()` reads from the recorded
  path. Each root is checked once per pass. An unreachable root leaves its rows untouched,
  because every `is_file()` under an unmounted share is false and would mark them all missing.
- Each root is first asked through `TrashLocations::answerOf()`, the 3 s check of
  `PathAnswerPoller`, and a root that stays silent is skipped for the pass before anything
  opens it. A root whose child did not start in time is skipped as well, without the warning,
  because a slow start says nothing about the root. Clean Up Tabularr Data already waits for every library folder through `TrashRootWait`, so this
  covers the roots no library names.
- A root can stop answering partway through a pass. A copy that reads as gone is recorded
  `missing` only while its root still answers, through `TrashLocations::stillAnswers()`.
  Otherwise the rest of that root waits for the next pass.
- A row under no recognized root, such as one recorded under a `trash_dir` the user has since
  changed, is skipped and counted.
- A copy it unlinks is `expired`, and a copy already gone is `missing`. A failed `unlink()`
  leaves the row for the next pass.
- A copy is recorded `missing` only when its root answers from the volume the copy was trashed
  on, as `TrashRootJudgment::onRecordedVolume()` reads it. The volume is read for each missing
  copy, after the copy was found missing, because a share that unmounts during the pass can
  leave a `.trash` in its mount point that answers from the disk below. A copy with no recorded volume, or
  under a root that another disk or a leftover mount point now holds, keeps its row, and the
  first such copy of a root logs a notice. A copy found at its path expires either way.
- Every file call opens the device spelling `WindowsLongPath::forPhp()` gives, as Empty's do.
  A Windows share path past `MAX_PATH` answers no plain call, so a copy there would read as
  gone, its backup row would be deleted and a deleted file would be marked `missing`.
- Age is compared with `julianday()`, so an unparseable timestamp keeps the file.
- A bare-basename entry is counted and never deleted.
- Each pass first rewrites a `task_trash_copies` path still relative to `trash_dir` as the
  absolute path it names, with retention off too.
- Expiring a copy is not a purge. The soft-deleted row and its identity chain stay, as
  [MEDIA_IDENTITY.md](MEDIA_IDENTITY.md) requires.

## Settings, Trash

`SettingsTrashController` renders the page at `/settings/trash` from `TrashLedgerRepository`,
with the three trash settings and the trash size measurement above the table. The request opens
no trash path itself. It asks `MediaFileEventRepository::splitOriginals()` which of the page's
`trashed` and `consumed` files have a `split` event, for all of them at once, so the Restore This
File dialog of a split's original says that its parts and their subtitle files move to the trash
and its own subtitle files come back. The original is `trashed`, because Split Multi-Episode
Files moves it to the trash as its output, and `RestoreDetail::SPLIT_ORIGINAL` is the sentence
that File History and the Task Monitor say too.

`TrashSurvey` asks about each trash root a request needs, the page's rows or a Delete's
selection. It starts `bin/trash-survey.php` once per root and volume, writes the question to its
standard input, and reads JSON lines back: the root's state from `TrashRootJudgment`, then whether
each named copy is a file when the root is there. It waits for all of them together for at most
`PATH_ANSWER_PATIENCE_SECONDS`, 3 s, and then ends every child still running. A root that has not
answered by then is silent, and a copy the child had not reached has no answer, so its row shows
Folder not reachable. A missing root on a `\\server\share` path whose server gives no answer on
port 445 within 1 s is silent too, because the Windows SMB client fails every call to a silent
server at once after its first timeout, and the root would otherwise read as offline. That
answer marks its storage as running out of patience does.

The child's first line says it is ready, and it writes that line before it touches the root. A
child not ready when the patience runs out is silent for that request and marks nothing, because
a slow start is not a silent root. With three busy processes per core, a start passed 3 s for 292
of 320 children on 2026-11-12, and each would have marked a healthy local disk for 5 minutes.

A request shares `UnreachableRootGuard`'s mark with every other request. A root that runs out of
patience after its child asked it for `UNREACHABLE_ROOT_SLOW_PROBE_MS`, 250 ms, marks its storage
for `UNREACHABLE_ROOT_RETRY_SECONDS`, 5 minutes, and a root whose storage is marked is silent at
once, with no child started. A silent share costs the Trash page its 3 s once in those 5 minutes,
and a share another page has already marked costs it nothing.
Delete and the volume record run in workers, so they ask every root every time and mark none.
A worker's child has `CHILD_START_SECONDS`, 30 s, to start, then the patience for its root,
and then `TRASH_DELETE_STALL_SECONDS`, 30 s, for each copy.

The child loads only the autoloader. A full boot reads every library path, so one silent share
would hold the answer about every other root. CIFS answers from its attribute cache for about a
second after the server goes silent, so a check that passes says nothing about the next call.
Only a child makes the calls, so only a child can be left waiting. A child takes about 330 ms on
Windows and 45 ms on Linux.

`TrashLedgerRepository` reads one `UNION ALL` of the two ledgers with a `kind` column, so the
filters, the sort, and the pager run once over both. A row's key is its kind and ID, `file:123` or
`copy:45`, in the checkbox and in the selection the page posts, because the two ID spaces overlap.
A backup row has no Removed state, because its row goes when its copy goes.

| Row state | Shown |
|---|---|
| In trash and on disk | View, Restore, Delete, and Log |
| In trash, its trash folder not reachable | Dimmed, with Folder not reachable, Delete, and Log |
| In trash by the ledger, gone from disk | Dimmed, with the verdict. The page writes no marking. |
| Marked removed | Dimmed, with the date and reason, except `unknown`, which shows no date |
| Restored | A Put back chip, because the file is live again |

The Trashed sort, `TrashLedgerSort::Trashed`, orders by `COALESCE(deleted_at, removed_at)`, so
a restored row, whose `media_files.deleted_at` the restore cleared, keeps its place.

Empty trash and a row's Delete queue the Empty Trash system task, `TrashEmptySystemTask`, through
`TrashEmptyLauncher`, for the rows the filters or a selection match, a selection of one for
Delete. `POST /settings/trash/empty` answers the job's ID, and the page follows the job through
its task events. The job runs `TrashEmptier`, which deletes only copies a ledger names, checks
each copy against its own root, refuses a symbolic link and a path that leaves its root, and asks
library access once per root. A backup copy's row is deleted once the copy is gone. Pruning
stops at the root, so `.trash` itself stays. The job then queues the directory measurement and
ends with a sentence that says what it deleted and what stayed. A copy that stayed for any reason
but a missing one ends the job completed with errors.

The confirmation's count comes from `TrashEmptyService::count()`, from recorded sizes and the
survey's state per root. It leaves out a copy whose root is not reachable or that library access
makes read only, and counts a copy under a gone root at no size. Library access judges a root
by its spelling, so the count opens no trash path.

In the job, each root is first asked through `TrashLocations::answerOf()`. A root silent for 3 s
is offline before any copy in it is opened, so a share whose server went silent costs one wait
rather than the mount's own timeout per copy. A root that answered from the CIFS cache in the
first second after the server went silent holds the job, not a request, until the mount gives
up or the server is back. A delete child judges its root again before it reports a copy
missing, so a share that unmounts or goes silent part way through leaves every later copy with
no outcome, and each keeps its record.

On a lab CIFS share cut by nftables with the requests sent 0, 0.5, 1, and 2 s after the cut, the
Trash page, the count, and the offline question each answered within 3.03 s, and Delete within
0.02 s.

### Gone and offline

A root that does not answer is offline unless `TrashRootJudgment` shows it is gone, and gone
needs two things:

| Unreachable root | What a pass does |
|---|---|
| Named: the configured directory, or a `.trash` in a library or work folder | Offline. Leaves every copy with its row. The answer counts them as `offline` and lists the root in `offline_folders`, and the page's message names it. |
| Named by nothing, on storage that answers | Gone, as after a library and its folder were deleted. A file entry is marked `missing` and a backup row is deleted. Count includes them at no size. |
| Named by nothing, on storage that does not answer | Offline, as after a library was deleted and then its share dropped. |

The storage answers when the nearest folder above the root that exists is on the volume the
root's copies went to, holds an entry, is not a folder drives are mounted in, and has every
configured folder below it present. A root whose copies have no recorded volume is never gone,
because a disk that took another's place cannot be told apart. A copy missing from such a root
reads as Copy not found, and Delete keeps it and offers Forget. The mount
folders are `/`, `/Volumes`, `/mnt`, `/media`, `/run/media`, or a user folder under `/media` or
`/run/media`. A root under a mount `/etc/fstab` names that is not mounted never answers, whatever
its mount point holds, as `ConfiguredMounts` reads it. An unmounted share leaves an empty mount
point or no folder at all, and the walk stops at a Windows share's root, so a share that is only
offline never reads as gone. A configured library may come back, and a root on a share that is
down may too.

A share mounted by hand or by a systemd unit, with no configured library on it, can leave a mount
point that holds files written while it was unmounted. That folder is on the disk below, not on
the share the copies went to, so the root reads as offline.

A root that exists on another volume than the one recorded is `elsewhere`, as when another disk
took a drive letter, or when a volume's name changed while its storage did not, such as a
mergerfs pool that gained a disk. Each copy under it is judged by itself. A copy found at its
path is there: the page lists it as present and Delete deletes it. A copy that is not there may
be on the volume that went away, so it is offline and keeps its row.

On Linux, of several mount table lines on one mount point the last one names the volume,
because it is the mount in use. A share behind a systemd automount is named by the share, not by
the automounter's `autofs` line, which every automount on the host shares.

A root that never comes back, such as a drive letter whose disk is gone, stays offline. Delete
then offers to forget its copies, through `POST /settings/trash/forget` and
`TrashEmptyService::forget()`. It takes the same selection as Empty, forgets only the copies
whose root is missing, or that are missing under a root on another volume, or that are missing
with no recorded volume, marks a file entry `forgotten` and deletes a backup row. It never
forgets a copy found at its path, which it counts in `reachable`, nor one whose root gave no
answer within the patience, which it counts in `silent`, because a share slow to wake answers
again with the copy on it. It deletes nothing on any disk, so a copy on a drive that does come
back stays in its `.trash` unlisted.
The page offers it when the job ends completed with errors and
`GET /settings/trash/empty-offline` counts copies of the same selection whose root is not
reachable now. Both ask through the survey.

A copy that reads as gone under a root that answered when the pass began counts as `offline`
when the root has stopped answering since, and the rest of that root's copies are left alone.
A copy under a read-only root is counted as `read_only` and left alone.

Restore on a backup row runs [Restore Backup Copy](../site/content/manual/system-tasks/restore-backup-copy.md),
and [FILE_RESTORE.md](FILE_RESTORE.md) describes where each kind of copy goes.

`TrashSizeHealthCheck` warns once the measured trash passes `tasks.trash.size_warning_gb`.
The measurement sums `TrashLocations::measuredRoots()`, which are the configured directory, or
every library and work folder `.trash` that exists. While a warning size is set, the check shows
its Not checked row when it has no figure to judge by: when the report holds no Trash folder yet,
which links to the Storage section and its Measure Now, when the report does not read, and when
the last measurement stopped short under the warning size, because its figure is then only a
lower bound.

## Adding trash to a task

A task that installs its output through `FileInstaller`, directly or through a processor or
a `SubtitlesWorkflow` method, needs no change.

A task that moves a copy to trash itself gets the destination from
`TrashPathProvider::getTrashFile()` or `getTrashVariantFile()`, which records the move as
owed, moves it through `FileTransfer`, and then records it with the path `toTrashRelative()`
gives. A `TrashRecordHint` carries what the paths do not say, such as the run a staged output
belongs to, or the role `replaced` and `takenBy` for a file moved aside so another can take its
name:

```php
$taskRunFile->addTrashFile('original_subtitle', $this->trashPathProvider->toTrashRelative($trashFile), $track->getId());
```

A new role also gets a `TrashCopyRole` constant and a label, an icon, and an explanation in
`TrashCopyRoleVocabulary`. A task that deletes a
library file goes through `TrashFileMover`, which `MoveToTrash` and `DeleteTitle` share, so the
refusals for a library root, an unknown media type, and a missing trash are the same on both
paths. A folder above a title, such as a library root or an artist's folder, is refused,
and a launch that names a library root is refused before a job exists.
