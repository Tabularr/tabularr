---
covers:
  - src/Tasks/Contracts/Task.php
  - src/Tasks/Execution/TaskHandler.php
  - src/Tasks/Execution/QueuedJobGate.php
  - src/Tasks/Execution/TaskWorkerService.php
  - src/Tasks/Execution/TaskRegistry.php
  - src/Tasks/Execution/TaskClassScanner.php
  - src/Tasks/Execution/ExecutableTaskFactory.php
  - src/Tasks/Execution/BatchTaskAdapter.php
  - src/Tasks/Execution/LaunchOptionSanitizer.php
  - src/Tasks/Execution/TaskLaunchOptions.php
  - src/Tasks/Execution/TaskDeadline.php
  - src/Tasks/Execution/JobDeadlineDuty.php
  - src/Tasks/Execution/TaskStallDuty.php
  - src/Tasks/Execution/RunWorkerPulseDuty.php
  - src/Tasks/Execution/Support/ClosingRunUpdate.php
  - src/Tasks/Jobs/RunWorkerPulse.php
  - src/Tasks/Execution/WorkerStartFailure.php
  - src/Tasks/Execution/WorkerBootstrapLog.php
  - src/Tasks/Execution/TaskPresetRepository.php
  - src/Tasks/Execution/TaskPresetBuiltInSync.php
  - src/Tasks/Execution/TaskPresetTransfer.php
  - src/Tasks/Execution/TaskPresetOptionsValidator.php
  - src/Tasks/Execution/Support/TaskOptionApplier.php
  - src/Tasks/Execution/Support/StaleTargetResolver.php
  - src/Tasks/Execution/Support/TaskTargetWait.php
  - src/Tasks/Execution/Models/TaskDefinition.php
  - src/Tasks/Execution/Models/MasterOptions.php
  - src/Tasks/Jobs/TaskQueueRepository.php
  - src/Tasks/Plans
  - src/Tasks/Staging
  - src/Tasks/User/Manage/AcceptStagedOutput.php
  - src/Tasks/User/Manage/MovedAlong.php
  - src/Tasks/Batch/Locking/FileMutationClaim.php
  - src/Config/Cli/RunOptions.php
  - bin/run.php
  - bin/task-worker.php
  - tools/new-task-key.php
  - tools/task-keys.json
---

# Task Engine

Every task runs through one engine, which the command line, the web queue worker, the API,
triggers, and schedules all drive. This document is the reference for that engine, for
anyone adding or changing a task. A user task is a class in a category folder of
`src/Tasks/User/` carrying a `#[Task]` attribute, and nothing registers it by hand. A
system task is a `TaskDefinition` in `TaskRegistry`.

Three documents beside this one cover the rest of a run.
[TASK_OUTCOMES.md](TASK_OUTCOMES.md) says how a run and each file resolve and how the result
is worded. [TASK_FILE_REPORTS.md](TASK_FILE_REPORTS.md) says what a run records about each
file. [SCHEDULING.md](SCHEDULING.md) covers schedules and the background runner that fires
them.

## Architecture

| Component                     | File                                                                |
|-------------------------------|---------------------------------------------------------------------|
| Task catalog, by discovery    | `src/Tasks/Execution/TaskRegistry.php` and `TaskClassScanner.php`   |
| Task attribute                | `src/Tasks/Contracts/Task.php`                                      |
| Batch task contract           | `src/Tasks/Batch/Contracts/ProcessorInterface.php`                  |
| Runner contract               | `src/Tasks/Execution/Contracts/ExecutableTask.php`                  |
| Launch and queue              | `src/Tasks/Execution/TaskHandler.php`                               |
| Eligibility, one authority    | `src/Tasks/Execution/QueuedJobGate.php`                             |
| Runner by task key            | `src/Tasks/Execution/ExecutableTaskFactory.php`                     |
| Batch runner                  | `src/Tasks/Execution/BatchTaskAdapter.php`                          |
| Background worker             | `bin/task-worker.php` and `src/Tasks/Execution/TaskWorkerService.php` |
| Option application            | `src/Tasks/Execution/Support/TaskOptionApplier.php`                 |
| Per-run option holder         | `src/Tasks/Execution/TaskRunOptions.php`                            |
| Real-time push                | `src/Realtime/Mercure/`, the single home for all push               |

Two contracts are easily confused. `ExecutableTask` is what a runner implements, such as
`BatchTaskAdapter` or `BackUpDatabaseSystemTask`, and it is what `ExecutableTaskFactory`
resolves a task key to. `ProcessorInterface` is what a task implements, almost always by
extending `AbstractBatchProcessor` and overriding `processItem()`. A new user task
implements the second and never touches the first.

A runner's `execute()` hands back a `TaskOutcome`, which the worker reads to end the run.
[TASK_OUTCOMES.md "Terminal status"](TASK_OUTCOMES.md#terminal-status) describes it.

`TaskWorkerService` counts again each count that every page reads and that the task's writes left
stale, through `SharedCountRefresher::refreshAfterRun()`, right after `execute()` returns and before
it ends the run, also for a run that was stopped or failed after it wrote. A page shows the stored
count while a run is running, so the count is made once for every web worker by the process that
wrote, and FILTERS.md "Kept match sets" describes the store. The same call counts the default
Folder view again, which CACHING.md describes. Before `execute()`, the worker calls
`SharedCountRefresher::prepareBeforeRun()`, which builds the Folder views a page read in the last day
before the run's first write, so no page opened during the run builds one, as CACHING.md "Kept Folder
views" says. `bin/library-scan.php` makes it before the scan, and `bin/run.php --run` before a batch
task. A run from the command line makes the same call as it ends: `bin/library-scan.php` before it ends its job, and `bin/run.php --run` after a batch task, which
runs outside the worker. A system task run there goes through `TaskWorkerService::runJob()`, which
already makes it. A run the command line opens writes its line and its step list as a run of the
worker does: `bin/library-scan.php` through a `TaskProgressReporter` and `ScanStageChecklist`, and
`bin/run.php --run` through `BatchProgressBridge` with a `BatchRunStages` and the lines of
`ConnectionUpdateLines`, so the Tasks page follows it to its end. A scan `bin/library-scan.php` runs
tells the media servers what it found as the Library Scan task does, by handing its changed-title
ledger to `LibraryChangeBroadcaster::afterScanLedger()` once the scan ended, so Plex, Jellyfin, and
Emby are sent the same library scans of the folders that changed, for files added and files gone
alike, through the same guard, and never a metadata refresh. A scan that failed or opened nothing
sends nothing.

## Execution flow

Both front doors converge on the same runner and the same option applier.

| Step | Command line | Web, API, trigger, and schedule |
|---|---|---|
| Entry | `bin/run.php --run <handle> --dir <path> [--option key=value]` | `TaskHandler::launch()`, which creates the `jobs` row and queues it when a gate says so |
| Runner | `CliTaskRunner`, then `BatchTaskCliExecutor` | `bin/task-worker.php`, then `TaskWorkerService`, then `ExecutableTaskFactory` and `BatchTaskAdapter` |
| Options | `TaskOptionApplier::apply()` | `TaskOptionApplier::apply()` |
| Work | `BatchProcessor::run()`, then `processItem()` per file | The same |
| End | `TaskJobLifecycle::finalize()` | `TaskJobLifecycle::recordTerminal()` in `TaskWorkerService` |

The command line reads the connections and the libraries from the database, their one store, as
the web app does, so a task run from the command line checks and runs against the same libraries.
The start of every process, the command line's included, imports config.json's libraries and
connections once, on the update from a version that kept them there, and imports the copy of the
libraries and the connections into a new database, see
[DATA_DIRECTORY.md](DATA_DIRECTORY.md#the-copy-of-the-libraries-and-the-connections).

`TaskJobLifecycle::openCliJob()` creates a command-line run as running, with its own process as the
worker and its start time, in the write that creates the row. A drain claims only queued runs, so it
never starts a second worker for a run the command line is already doing.

`BatchTaskAdapter` runs the task in the worker's own process and spawns no `run.php`
subprocess. Both front doors end a run through `TaskTerminalVerdict`, so a run ends the same
way whichever process ran it.

`bin/run.php` exits 1 when a run was refused, failed, was stopped by its time limit, or ended with
errors, such as a failed file or a connection a sync could not reach, and 0 otherwise. In a run that
searches for its files, a `--file` that is not there, or that a folder above it hides from this
account, is named and counts as a failed file, and the run goes on with the others. A skipped file is
not a failed one. Neither is a file another program is using, a name with a backslash, or a folder a
scan could not read, so such a run exits 0 and says what it left.

What a run was given to work on is in `job_inputs`, one row for each run that has any of it: its
list of files or folders, the files a folder watcher's events named, and its plan. It is apart from
the run's row in `jobs`, because SQLite writes a row whole for each change of one column, and a run's
progress changes its row several times a second. A move of 50,000 files has a list and a plan of 30 MB,
which each of those updates would write again. `jobs.target_count` and `jobs.has_plan` say what a run
has there, and the launch writes both rows in one transaction. The entries of a plan are rows of
`job_plan_entries`, one each, and `job_inputs.plan_json` holds the rest of the plan, as "Targets" below says.

A `TaskJob` read from its row holds neither the list nor the plan. `targetPaths` reads the lists of
every run of the same read with one query when the first of them is asked, `planChoices()` does the
same for the plans without their entries, and `plan()` reads the one plan that is asked for, so a page
of runs never asks once for each run, and a reader that asks for none loads none. Whoever runs or
repeats a run, a retry of some of its files and a dry run made real included, asks `readInputs()` first.
It fails when the run's row says that it has a list or a plan that cannot be read, because a run without
its list would work on its task's whole scope. A worker that meets such a run ends it as failed before it
changes a file. Undo reads neither, because it takes the moves the run recorded in its results: Undo
Rename through `RenameUndoLauncher`, and Undo Move in its own run, which `MoveBackPlan` gives the moves
at its start in pages of 2,000, so a damaged list or plan leaves Undo as it was.

A task that moves or renames files writes each move into that list, synced to the disk, before the file
moves, and writes what Sonarr or Radarr records for the file, synced too, so a computer that loses its
power keeps both. The sidecars that follow the file, as the sidecar row the task wrote down before holds
them, go into the list in the same write, before the file's move, so a run stopped after a file and its
subtitle moved leaves Undo knowing both, even where Replace Special Characters cleaned the subtitle's own
ending and its old name cannot be read from the new one. A sidecar that did not move leaves the list again
once the file's step ends. Rename Files, Rename from Template, and Rename
to Episode Order write their list themselves and their sidecars the same way, each sidecar before its
file's move and in the same write, and the files of a trade of names go into the list with their sidecars
before the first of them is renamed. A sidecar Sonarr or Radarr renames for Rename Files in Media Manager
goes into the list by the name its row expects, and a name of Sonarr's own format replaces it once the
file's step finds it. Every run whose Undo puts files back writes down before its first file whether it
asks connections to rescan, Scan Requests included, because a run that took the choice from its option
tiers stores it nowhere else, so its Undo asks the same servers as the run did.

A task that knows where its files go before it works on them takes `WritesMovesAheadInterface` and says so
through `movesAheadOf()`: Move Files and Undo Move from their plan, Import Files from the plan of a moving
import, and Rename Subtitle Files from the plan of its dialog. The batch processor then has it write down
the moves of the next files together before the first of them moves, `SettingsRegistry::MOVES_WRITTEN_AHEAD_PER_SYNC` files at a time and never part of a batch: the
title folders the media servers are owed for, the Sonarr and Radarr records, and the list for Undo, with
one sync of each where each file took two. Each file's own step then writes only what differs, as for a
file that got another name at its new folder, whose earlier move and record go. A move written down that
its file did not make leaves the list before the next files are written down and at the end of the run,
and a run killed in the middle leaves it to the next start, which finds the file at its old path, as it
finds one whose move was written down right before a kill. Rename Files in Media Manager makes its plan
for each title from what Sonarr or Radarr suggests, so it writes the moves of a title's files down the
same way at the end of its `beforeBatch()`, through `writeMovesAheadOfBatch()` and its own
`movesAheadOf()`, and the batch takes the moves it did not make out at its end. Rename Files, which Bulk
Rename and Undo Rename run, writes its list for Undo itself, so it takes `WritesMovesAheadInterface` with
its own `writeMovesAhead()`: it works the new name of each of the next files out from its plan as the
file's step does, with the log silenced because the step works it out again, and writes each file's
sidecars and then its rename into the list with one sync for the files and one for the Sonarr and Radarr
records. A file of a trade of names, whose trade writes it down, a file whose new name is taken, and a run
that renumbers episodes, which writes each file's line as it moves, write nothing ahead. The other rename tasks
find each new name in the file's own step and write each move as it comes: Rename from Template renders
the name from the file's MediaInfo, which may wait for its Detailed MediaInfo, Rename from MediaInfo reads
it, Shorten Long Paths for Windows fits it to the names its folder holds then, Replace Special Characters
in Filenames and Move Episodes into Season Folders work it out from the file and its folder, and Set
Languages of Undetermined Subtitle Files reads the language from the subtitle itself.

A run of a task that moves files, which `TaskDefinition::movesFiles()` says, also writes down each title
folder it takes files from or puts files into before it touches it, in `job_held_folders`, so a library
scan that runs beside it leaves those folders to it. LIBRARY_SCAN_CONTRACT.md
[A scan leaves a running move alone](LIBRARY_SCAN_CONTRACT.md#a-scan-leaves-a-running-move-alone)
describes both sides. A new task that moves or renames files answers `movesFiles()` with true.

Move Files tells Sonarr and Radarr the new folder of each title it moved whole at its end, which a run
that was canceled, or whose worker or Tabularr was killed, never reaches. So a run that moves folders
writes a row of the reason `stopped-move` in `scan_owed_work_items` before its first file moves, through
`StoppedMoveTitles::open()`, and takes it away once it told them. When a run is over,
`HeldFolderScans::settle()` asks `StoppedMoveTitles::tellOf()` first, from the worker for a canceled or
failed run and from `HeldFolderDuty` for a run whose worker or Tabularr is gone. A row that is still
there names a stopped run, so it reads the run's plan, finds the titles whose every file is at its new
path and none at its old one, and has each of them take its new folder in Tabularr and, when the run
asks connections, in Sonarr and Radarr, with one request for each title through
`MediaManagerChangeSink`, which changes the title's folder and is never a refresh of the series or the
movie. A title moved in part is not told. That comes before the library scan of the folders the run
held, so the scan finds each title at its new folder.

A run that changed files writes, through `MediaServerAppChangeReads`, the reads each media server owes
those files, 500 files to a write, once its read of the files has ended. A write made while that read
was still open ran on the read's snapshot, which SQLite refuses at once as locked when another process
wrote in between, such as a Read Detailed MediaInfo that starts, so the reads were lost. Written after
the read, each write waits for a busy database as the other writes at a run's end do.

A task handed a file that no library scan has met yet asks first whether it is a file the library lists
at another path, which was renamed or moved after the last library scan, as
[MEDIA_IDENTITY.md "On-the-fly registration is episode-aware too"](MEDIA_IDENTITY.md#on-the-fly-registration-is-episode-aware-too)
says, so the file keeps its line and its history.

Data lands in two places, with different lifetimes:

- The main database holds the `jobs` metadata, `job_inputs`, `job_plan_entries`, `job_held_folders`, `job_path_locks`, `job_settings`, and the
  durable `media_file_events` change log and `task_processed_files` memory. A job's
  inputs, settings, and locks go with it through their foreign keys, the change log and the memory
  keep their rows with the job cleared, and a job that still holds a staged output cannot
  be deleted. Pruning skips such a job, and the task history's Delete keeps it and says
  how many it kept until each of its staged files is accepted or rejected. A rejected
  output that can still return keeps its run the same way. Delete also
  keeps a queued or running job until it finishes, because its worker still writes the run.
  The change log and the memory also name their file with a foreign key, so a library
  purge deletes them before the file. A staged output names no file that way, because it
  finds its original by path and waits through a purge.
- runtime.db holds the per-run bulk: the file list, the reasons, the detail rows, Finder
  groups, the unit rows of a run that reports by season or title, and logs.
  [TASK_FILE_REPORTS.md](TASK_FILE_REPORTS.md) describes those tables and how long each lives.

[Settings storage](CODING_STANDARDS.md#settings-storage--one-owner-per-key) says which of
those is pruned and which is durable by design.

A batch run lists its files in runtime.db before it works on the first, and that list is the record
of what it changed, so a run whose list cannot be saved, such as one whose runtime.db is on a full
disk, stops there and fails with "Stopped before working on any file, because the list of the run's
files could not be saved." and the reason. `DiscoveredFilesRecorder::record()` gives the failure
back, the progress listener keeps it as `listNotWritten()`, and `BatchProcessor::run()` stops on it.

Skip Processed Files reads the task's processed memory for a chunk of 2,000 of the run's own listed
files at a time, in the order the run works them, through `ProcessedFilesWindow` and
`TaskRunHistory::fetchProcessedAmong()`, never the whole memory, which holds every file the task
ever processed in every library. A file the run reaches out of the list's order, such as one that
moved while the run ran, is read on its own, and the id-keyed check for a file renamed since it was
processed asks about that one file.

A running card on the dashboard counts its elapsed time on in the browser every second, from
the seconds since the run started that the server renders as `data-task-elapsed-seconds`, so
the count asks the server for nothing and does not depend on the browser's clock matching the
server's. `task-activity-refresh.js` owns it beside the card's staleness note, counts only a
card in a worker status, and therefore stops on the run's last event. A card that turns
running after it was drawn counts from that event. The count follows the browser's clock, so
the time a PC slept is counted, and a clock that is set back during a run does not stop it,
because the module adds what the clock fell behind the time the page counted. A clock that
jumps ahead reads like a PC that slept, so that jump stays in the time shown until the card is
drawn again.

Running task log dialogs load available saved file output once, then follow the existing
task log by byte offset while visible. Both dashboard and monitor use the same viewer and
the same follower as the Logs settings page. Records carry job, process, and sequence identity so
the viewer excludes concurrent jobs and deduplicates captured output. Closing or pausing
the dialog stops reads. Completion loads the final saved log after the worker flush.

A system task's run reports its count as a user task's run does: the task passes a
`SystemTaskCount` to its `SystemTaskOutcome`, the worker stores it in the run's result columns and
its noun and verb in the run's result snapshot, and the Tasks page writes it under the run's
results bar, as "1 of 12 titles changed", "32 posters saved", or "No changes needed", and while the
run works toward a whole it knows, as "3 of 12 checked", through
`TaskProgressReporter::systemCount()`. The line under the task's name holds only what is not a
count, as CODING_STANDARDS "A run's counts go under its results bar" says. The closing message the
notifications, the Events page, the task monitor and the Active Now card read is that line
followed by the count's sentence, so they still read a whole sentence, and a run whose line is
empty names its task first on the Events page and in its notifications, as "'Measure Folder Sizes'
finished: 7 data folders measured.", as a library scan's run does. A library scan passes the walk's
count of the files it checked to the bar while the walk runs, as "2,550 of 3,181 checked", so the
walk's line says only "Scanning files" and its step. Each progress push of a run that holds a count,
a user task's run or a system task's, carries its counts as `result_counts`. The Tasks page writes
them under a running card whose results name their word in `data-live-tally` and draws its results
bar again when the bar names its first part in `data-live-bar`, and the task monitor writes its
count marked `data-live-counts`, so the counts move with the run on a page left open. A run that
reports by season or title has no such mark, because a push counts its files. A library scan's
finished count reads the new files
apart, as "3,181 files added" for a first scan or "3 of 3,181 files added; 5 changed", from the
`result_matched` column, which no other system run uses. A run that finished before
system tasks counted stored no noun, so it reads as it did, "Completed" under its bar and its whole
closing sentence under its name.

### A run that works a page of titles at a time

A batch run works a page of whole batches at a time and holds no list of the whole run, so its
memory does not grow with its scope, unless its batch is every file or its task relocates the files
the run names one by one. `BatchProcessor::runsByPage()` decides it. A run in batches of every file,
`--batch-mode all`, asks for the whole run in one batch, so it holds the whole list and an item for
every file, as a run with the whole list does. It does not hold every file's report, because
`BatchContext::itemFinished()` hands each file it has finished to the run before the next file
starts, in a batch of any size, and the run lets the file's report go. The row of a file whose
outcome changed nothing, which `DeferredResolutionBuffer` holds, is written in a group of up to
`SettingsRegistry::TASK_DEFERRED_FLUSH_MAX_ITEMS` files, or once the group has waited
`TASK_DEFERRED_FLUSH_MAX_AGE_SECONDS`, as the next file starts or ends, because a write for each
quick file made a run of 50,000 skipped files take half as long again and write six times the
bytes. A Cancel and a Ctrl+C write the group a run holds before its process ends, so a canceled run
keeps the result of every file it finished, whatever its batch mode, and a run whose process ended
without either keeps every group it wrote. A processor with its own `afterBatch()` reads the reports of the whole batch when the
batch ends, so its run keeps every report until then. A task that compares the files of each season,
through `ComparesSeasonFilesInterface`, gets batches of one season whatever mode is asked, so an
All run of it works by pages, as TASK_OUTCOMES.md "Report units" says. Only the command line's
`--batch-mode` reaches a run: a launch with the Run button or from a schedule carries no batch
mode, because the task handler drops an option the task does not declare, and the API refuses a
preset or a job that names one as an option the task does not have.

A run of a task that settles its own library files, through `SettlesLibraryFilesInterface`, as List
Library File History and Add Titles Back to Media Manager do, works by pages too, and each page's
files are settled under the library ID its list names them by. A run of a task that relocates
sources, through `RelocatesSourcesInterface`, works by pages over the folders it walks, as Shorten
Long Paths for Windows does, and over files named by reference, as a Run for Real on a dry run's
found files names them, and the named files that its processor says are elsewhere now are listed
after the files the walk found, as a run with the whole list lists them. Such a run keeps its whole
list when the run names its files one by one, as Move Files and Accept Staged Output do with the
files their plan names, because the run holds the named files already, so a working table saves it
no memory, and a real move of many files took longer by pages. A batch of a named folder holds
every file of that folder, which is what the mode asks for, and the rest of the run holds a page.

A run that names files without holding them, Run for Real on the files a dry run found and a run
with title tags, reads its files a page at a time. Run for Real names the dry run by its ID in the
job's options, `TaskJob::FOUND_BY_DRY_RUN_OPTION`, keeps the dry run's scope as its targets, which
its path locks hold, and reads the found files from the dry run's rows by
`TaskFileHistoryRepository::foundFilePageOfDryRun()`. A run with title tags reads the files of its
tagged titles by `TitleTagTaskScope::resolve()` with a page. `BatchTaskAdapter` hands either one to
the walk as `NamedFilePages`, which takes each page through the steps a list of named files takes:
a file that moved is named at its place now, its sidecars join it, and the title tags keep the
files they pick. The walk reads such pages with no map of the files it has seen, and the working
table counts each file once. A path that is a folder now is walked as a folder after the pages.

Such a run keeps its files in `RunList`, temporary tables on the worker's own connection, which
SQLite writes to a file of its own under the system's temporary folder and frees with the
connection, however the worker ends. It works in three passes, with the same files, batches,
order, rows, counts, and requests to other apps as a run with the whole list, which
`BatchRunResultsTest` compares case by case:

- The search. A processor that provides its own files, through `ProvidesOwnFilesInterface`, gives
  them as before, and the run lists them as given, in the processor's order, with no step taken over
  them, as `discover()` hands them over. Any other run's `BatchFileDiscoverer::listInto()` walks
  the run's scope with the walk's own rules and spellings and hands each accepted file to the
  working table as it meets it, and a database read
  reads the library on a read-only connection of its own (`LibraryListingReader`) one row at a
  time. A named folder inside another named folder is walked once, as its own root. The table
  gives the files back sorted byte by byte and each once, the order `sort()` gives the whole list,
  and the named files that are gone after every other file. `FoundFileSteps` takes the processor's steps over
  them a buffer of found files at a time, as `discover()` takes them over the whole list: a
  processor that carries sidecars gets no sidecar of a video, with each folder's video names read
  once while the listing is inside the folder, and a processor that narrows is asked in the three
  steps of `NarrowsFoundFilesInterface`, so it sets up its run, and asks another app what it asks,
  once. A processor that orders the found files is asked about one folder at a time once every
  file is listed, through `RunList::reorder()`, a title folder or the folder that holds files that
  are titles of their own, such as a library's own folder, so the run holds that folder's files at
  most.
- The run's start. A task that looks at the whole run before its first file, through
  `RunStartProcessorInterface`, is given the run's title folders by `beforeRunOfTitles()`,
  `RunList` over its `temp.run_titles`, each with its first file and its
  count, in the order of its first file, and reads one title's files at a time. A run with the whole
  list calls `beforeRun()` with it, which `StartsRunFromTitles` hands to the same method grouped by
  title folder. Rename Title Folders from Template and Rename Title Folders to Match Media Manager
  keep each title's new path for the clash check, and Rename Files to Episode Order plans each
  series with the files of every title folder that holds one of its files.
- The listing. The run numbers its files in that order with each one's title folder, and in a run
  in batches of a named folder with the deepest named folder that holds the file, or the folder it
  is in when none does, as `BatchFileDiscoverer::folderBatchOf()` decides, and names the
  season or title row of each a page of whole titles at a time, and writes the Task Monitor's list
  from the working table in SQL, `JobListedFileRepository::seedFromWorkingTable()`, so no path of
  the list passes through PHP. The "Found N files" announcement names the first 500 of them, as
  `SettingsRegistry::TASK_LISTED_ANNOUNCE_IDS` sets. A row's place is the place of its first file, and rows that
  share a name are named apart once all are written, as a run with the whole list names them.
  Before the first row, `onListingStarted()` writes the run's stage list with Find Files still
  on, and `onListComplete()` writes it done once the list is whole, with the counts and the
  "Found N files" announcement. While Find Files is on, the Task Monitor shows no rows and
  "Finding files", and a run that ends then, stopped, failed, or killed, keeps none of the rows its
  listing wrote: `TaskJobLifecycleRepository::finalizeUnresolvedJobFiles()` removes its file rows
  that no file was worked on yet and the season or title rows left with no file, and its Task
  Monitor says the task was canceled, or stopped, while it was finding files, so it has no file
  results. A run that waited and finds its files again keeps the rows of the files its first look
  worked on, and its Task Monitor shows them. Stop is read between the listing's pages.
- The work. The run reads a page of whole titles at a time in the order of each title's first
  file, or of each named folder's first file in batches of a named folder, or of each season or
  title row's first file for a run that batches by them, or a page of files in the list's order
  for batches of one file. A title takes its count from the whole list, so a title whose files
  come apart in the list's order, such as the files outside every library in two named folders,
  completes once, after its last file, which is when the run asks the media manager and the media
  servers about it. Skip Processed Files reads the processed memory of each
  page, and Stop is read between batches as before. A task that writes files reads the identity
  rows of the page's own listed files through `MediaFileScopeRepository::findLiveFilesByIds()`
  when the page's first file asks, where a run with the whole list reads the rows of its whole
  scope, and only up to 100,000 files, so the rows it holds are a page's at any size.

## Launch

`TaskHandler::launch()` is the one launch path for the browser, the API, a trigger, a
schedule, and a retry. It either refuses before a job exists or persists a job, and a
persisted job is never dropped.

Before the checks, `LibraryPathGuard::wholeParentFolders()` puts a parent folder in place of the
folders a launch names when they are two or more and every entry of that parent, dot names
included, and the parent sits inside a library. A lone folder stays itself, because its parent
finds the same files no faster and a scan of it would read more than was asked. A run then walks
one folder rather than thousands, and a run that reads the library database binds one path range
rather than one for each folder. A run of more than 64 folders that stay apart binds them as one
JSON list, which `QueryPathFilter` reads with `json_each()`, because SQLite refuses a chain of
about 330 folder conditions as an expression tree deeper than 1,000. The swap repeats up the tree while it still holds, stops at a library's own
folder for a task that removes files, so `pathsHoldingARoot()` below keeps refusing what it
refused, and leaves every other path in its place and order. A stray file in the parent, such as
`.DS_Store`, keeps the named folders. An entry no run reads, which is Tabularr's `.trash` and
`.tmp` and every name `SystemFolderNames` knows, such as `@eaDir`, is left out of both lists, so
a library that holds its own trash still gives way to its folder. Only folders are swapped: when
one of the named paths is a file, the launch keeps them all, because the files a trigger or a
person names are walked whatever the task reads, while a folder may be read from the library
database, which would add the files of other folders that the database holds under it.

A launch is refused, with no job, when any of these holds:

| Refusal | Where |
|---|---|
| The server runs no jobs, as a [preview](RUNNING_LOCALLY.md#preview-isolation) | `ProcessSwitch::Jobs`, ahead of every write |
| The task key, a preset, or a plan is unknown or invalid | The registry, `TaskPresetRepository`, and the task's `planClass` |
| The key belongs to a script task that is not switched on, refused as "Find Sample Files is a script task that is switched off. Switch it on in Settings → Script Tasks.", or to one a built-in task's name keeps out, refused with that clash | `TaskRegistry::scriptLaunchRefusal()` |
| An option named in `requiresOneOf` is unset after every tier resolves | `TaskLaunchOptions::resolve()` |
| A tool the task declares in `requiredTools` is missing | `TaskToolPreflight`, which `bin/run.php` asks too |
| No usable connection serves a role the task declares in `requiredConnections`, refused as "Add Release Group Tags cannot run: no Radarr or Sonarr is connected. Add one under Settings → Connections." | `TaskConnectionPreflight`, which `bin/run.php` asks too |
| The task implements `WritesNfoFiles` and Allow Tabularr to Write NFO Files is off, refused as "Write NFO Files cannot run, because Allow Tabularr to Write NFO Files is off in the NFO Files section of the Settings → Scanning page.", a dry run too. Run Task shows the sentence on the tile from `setting_refusal` | `TaskNfoPreflight`, which `bin/run.php` asks too |
| The task writes files and Library Access is read only | `WritePolicy::isReadOnly()` |
| A target lies outside every library and work folder, and Tasks Outside Libraries is off, except the exact temp path of an SRT file that waits in Staged Files from Add SRT Files from Image-Based Subtitles or Convert Image-Based Subtitles to SRT Files, for a run of Edit Subtitle Files, and the exact temp path of a copy of a video that waits in Staged Files with subtitle tracks its run wrote, for a run of Edit Subtitle Tracks in Staged Files, because Save in the Edit step writes such a file where it waits, which a Custom Folder puts outside every library, and except a file that the Undo of Move Files brings back into a library or a work folder. The batch run asks the processor the same through `TakesFilesOutsideLibrariesInterface` | `LibraryPathGuard`, and `WaitingSubtitleFiles::at()`, `WaitingVideoTracks::at()`, and for the exceptions the plan's `returning` entries, and `MovePlan::readsMovesAtStart()` for an Undo Move that reads its moves at its start, whose run then skips a file outside every library that does not come back into one |
| A task that takes the files it is given out of the library, Move to Trash or Delete Title, is given a folder that holds a library, or `run_all`. Remove Release Leftover Files, which declares `removesOnlyWhatItFinds` because it takes out only the leftovers it finds among its files, is made for such a run | `TaskDefinition::refusesWholeLibraries()`, `LibraryPathGuard::pathsHoldingARoot()`, and `everyLibraryRefusal()`, which `bin/run.php` asks for `--run-all` too |
| A target sits in a library the app may not write | `WritePolicy::verdictFor()` |
| The folder a Copy or Move plan writes into is one the app may not write, such as a read-only library or a folder that runs programs at sign-in | `WritesIntoFolder`, asked of `WritePolicy::verdictFor()` and `AppFileBoundary::diskRefusal()` |
| A target is a file a title tag safety policy protects, or is or sits in a protected title's folder | `TitleTagPolicyService::guardLaunch()`, which `bin/run.php` asks too |

A refusal comes back as a warning `Result`, which is its one Events row where nobody waits for
the launch, as with a schedule, a watched folder, or a run that follows another one. A schedule
logs its own wrapper of the refusal at debug, so it is one row too. A page or the API shows the
refusal in its answer, so its controller logs the Result through `asAnswer()`, at notice. A launch
that passes every check while Tasks Outside Libraries is on makes a work folder for each
outside target before the job is created.

### Safety policies in a run

The launch judges only the targets it names, so the run judges the rest, as Library Access does
in [LIBRARY_ACCESS.md "The three layers"](LIBRARY_ACCESS.md#the-three-layers).

1. `BatchItemProcessor` reads `TitleTagPolicyService::protectedFiles()` once, before its first
   file, and skips each protected file before a TaskRunFile exists. A hook of the task never sees
   it, a file no scan has read is not registered, and a run queued before the policy was added is
   held to it. A file whose policies cannot be read fails.
2. `claimFileForMutation()` asks `protectionOf()` again at the moment of the change, about the
   file, the file its links lead to, its sidecars, and the files that move with it, so a policy
   added during the run holds too. It answers with or without a job. A step that moves a whole
   folder calls `folderRefusal()`, which asks about every title and live file in it.
3. A write that takes another file's name asks `protectionFromReplacement()`, which every policy
   type refuses. A task that does it calls `replacementRefusal()`.

`TaskDefinition::runEffect()` says what a run does: it changes files when the task declares
`writesFiles` and `mutatesFiles`, it removes them when the task declares `removesFiles`, and
`runsDry()` says whether the launch is a dry run, from its options or the task's own default. A
block on changes or on removals holds in a dry run too, so a dry run reports what the real run
would do.

### Files that move along

A claim holds the file a task changes and every file the change moves with it, so no other run
changes one of them at the same moment. `claimFileForMutation($file, $alsoChanges)` passes the
others to `TaskQueueRepository::tryClaimFileForProcessing()`, which claims them all in one
runtime.db transaction or none, so two runs that each want the other's file wait in turn and
never hold half.

| Task | Files that move along |
|---|---|
| [Move Files](../site/content/manual/manage-tasks/move-files.md) | The video's sidecars, every file of a sidecar folder, and every file below a folder link it renames |
| [Move Episodes into Season Folders](../site/content/manual/manage-tasks/move-episodes-into-season-folders.md) | The video's sidecars and every file of a sidecar folder, which `FollowingSidecars::planAlone()` finds for a video no plan names |
| [Rename Files](../site/content/manual/manage-tasks/rename-files.md), [Rename from Template](../site/content/manual/rename-tasks/rename-from-template.md), and [Rename Files to Episode Order](../site/content/manual/rename-tasks/rename-files-to-episode-order.md) | The video's sidecars and every file of a sidecar folder |
| [Shorten Long Paths for Windows](../site/content/manual/rename-tasks/shorten-long-paths-for-windows.md) | The video's sidecars and every file of a sidecar folder, and each sidecar the run lists claims itself again when its own item reports the rename, which `relocatedSource()` finds at its new path |
| [Join Video Parts](../site/content/manual/manage-tasks/join-video-parts.md) | The later parts and every part's subtitles, which go to the trash |
| [Accept Staged Output](../site/content/manual/manage-tasks/accept-staged-output.md) | The archived files of a join, which leave with the original |

A task that renames a title folder takes every file in it along. `claimFolder()` claims the folder
and each file below it before the folder moves, and `releaseFolder()` lets them go once it has
moved, which for Rename Title Folders to Match Media Manager is when Sonarr or Radarr says so. It
holds the files that are free while it waits for one another run has in work, because a run on a
whole library takes a title's files one after the other and would otherwise claim the next one
first. The folder's own path is claimed before any file, so of two runs that rename one folder the
second waits with nothing held. After `tasks.file_lock_timeout_seconds` the title is deferred with
the name of the file, and the folder stays where it is. A run on a library that comes to
a file whose folder has moved meanwhile works on it in the folder's new place, see
[A file that moves before the run reaches it](#a-file-that-moves-before-the-run-reaches-it).

| Task | When it claims the folder |
|---|---|
| [Rename Title Folders to Match Media Manager](../site/content/manual/rename-tasks/rename-title-folders-to-match-media-manager.md) | Before it asks Sonarr or Radarr. A title whose folder keeps its name waits for no file |
| [Rename Title Folders from Template](../site/content/manual/rename-tasks/rename-title-folders-from-template.md) | Once the folder's new name is known |
| [Rename from Template](../site/content/manual/rename-tasks/rename-from-template.md) with *Rename Title Folders* on | After the title's files have their new names, which they keep when the folder stays |
| [Shorten Long Paths for Windows](../site/content/manual/rename-tasks/shorten-long-paths-for-windows.md) with *Shorten the Title Folder* on | Before it asks Sonarr or Radarr, and it lets the folder go before it renames the files, each of which has its own claim. Every file that needs the shorter folder is deferred when the folder could not move in time |

A run never waits for a folder while it holds a file of its own in work. [Rename Subtitle Files](../site/content/manual/subtitle-tasks/rename-subtitle-files.md)
and [Extract Subtitles](../site/content/manual/subtitle-tasks/extract-subtitles.md), which replace a
second file, claim the file and the ones it replaces together, all of them or none, because a run that held the first
and waited for the second would wait for a folder rename that waits for the first.

Rename Title Folders to Match Media Manager asks one title at a time and waits for Sonarr or Radarr
to finish, up to 10 minutes. When one has not finished by then, that title fails, and every later
title of the run that the same Sonarr or Radarr manages is deferred without being asked for, because
it works through its moves one after the other and each title would wait its own 10 minutes. Shorten
Long Paths for Windows defers its later titles the same way.

Every one of these renames ends in `MovedTitleFolder`, whatever gave the folder its name. It waits
until this host sees the folder at its new path, has the library's rows of the title and its files
follow it, and then tells the media servers, so the runs that hold a file of the title find it
without a library scan. `KeptTitleFolderMove`, which gives a folder a name Tabularr made, such as one
Shorten Long Titles cut, and keeps that name on purpose, ends there too, and its callers hold the
folder around it. A scan that the folder watcher starts during the move can be faster. When it has
moved the title itself, there is nothing left to do, and when it has only added a title at the new
folder, it merges the two as it ends, because each file of the old one is in the new one, see
[MEDIA_IDENTITY.md "A title whose folder moved merges by itself"](MEDIA_IDENTITY.md#a-title-whose-folder-moved-merges-by-itself).

[Rename Files in Media Manager](../site/content/manual/rename-tasks/rename-files-in-media-manager.md)
holds only the video, so it moves the video's subtitles and other sidecars without holding them.
Tabularr learns of them only after Sonarr or Radarr has renamed the video, when
`SidecarFiles::renameWith()` moves them, so they cannot be in the claim the run took before the
rename, and a run that works on one of those files at that moment can find it renamed.

A sidecar is named as its video in the letter case the folder compares names in. `FolderCase` asks the
folder: one of its names in the other letter case opens the same file on NTFS, a default APFS volume, and
an ext4 or F2FS folder with the casefold attribute, and nothing or another file where case counts. So
`zodiac alone (2007).nfo` follows `ZODIAC ALONE (2007).MKV` in every rename and move task, in Move to
Trash and Delete Title, and in Restore File Version there, while two files whose names differ only in case
stay two files on a disk that tells case apart. A sidecar whose rename changes only its letter case is
renamed through a temporary name where the disk keeps the old spelling, as `FileTransfer::rename()` does
for any file.

A run can end after the video moved and before its sidecars followed, because its worker was
ended or the computer stopped, and the sidecars then keep the video's old name, which no video
has any more, so no later run would find them. Every task that moves a video with its sidecars
writes the sidecar moves down as a `sidecar-move` row of the owed work ledger before the video moves,
through `SidecarFiles::writeDown()` or `writeDownMoves()`, and deletes the row once they followed.
The moves name the video's `.trickplay` folder and its folder in `Subs` too, which
`SidecarFiles::folderMoves()` finds for every task that renames or moves a video, so a folder named
after the video never keeps the old name. Move Files takes a folder only to a folder on the same
device, which `FileTransfer::mayRenameFolderInto()` answers, because a folder is only ever renamed.
Each place that writes the moves down calls `SidecarFiles::release()` in a `finally`, so a task
that throws in between settles the row when the video never moved and hands it to the next pass
when it did, and the row never waits under a worker that goes on to other jobs.
`StoppedSidecarMoves` makes the moves of every row whose process is gone. `StoppedRenamesDuty` in the
background runner looks for such a row at its start and every 15 seconds, reads only the database and
whether the process runs, and queues Finish Stopped Renames, which makes the pass. A run of a task that
writes files makes it too, before it finds its files. `OwedRenameRows::takeOver()` writes the process
that finishes a row into it, so of two that begin at once only one does. No web request makes the pass.
A sidecar moves only
when its video is at the new name and no video has the old name again, and one whose new name
another file has stays where it is. The row names the run that wrote it, and `StoppedRunRecord` adds the
sidecar moves to that run's list for Undo, so Undo brings them back with the video, and to the list
`finished_after_stop`, which the run's Run Info shows as Finished After the Task Stopped. The run of an
Undo reads its list again for each video, because its own recovery can add to it after Undo was launched. `StoppedMoveLibraryRows` then has the library row of the video and of each
sidecar follow its file, keeping the item and the MediaInfo as a rename the scan finds keeps
them, so the next library scan counts nothing as missing, and the files of a sidecar folder
follow as the sidecars do. It leaves a file whose size or time changed to that scan, because a new
version a task installed under a new name needs its MediaInfo read again. `StoppedMoveUpdates`
then sends what a finished rename sends: Sonarr or Radarr and the media servers are asked for a library
scan of the title's folder, when the stopped run was one that asks connections to rescan, and an open
Media Table replaces the row of each file whose library row followed. No metadata refresh is asked for.
A row goes only after that, so a pass that is stopped itself leaves the next one to tell the connections.

A run of a task that writes an Undo list, every task of `RenameMoveList::TASK_CLASSES`, also writes a
`rename-run` row before its first file, through `StoppedRunLists::begin()` in `BatchProcessor`, and
deletes it once the run ended whole. A run that throws hands the row on with no process, because its
worker may go on to other jobs. A row whose process is gone names a run that was stopped after a rename
reached the disk and before the library row followed it, which no `sidecar-move` row names when the
video has no sidecar or its sidecars had followed. The pass reads that run's Undo list after the
sidecar and trade rows, and `StoppedMoveLibraryRows::followToAFreePath()` has the library row of each
rename the disk shows made follow its file: the folder lists the file by exactly its new name and no
longer by its old one, and the library lists no file at the new path, because two paths alone do not
tell the row of a file that left a path from the row of the file that took it, as after files traded
names. A file that a `name-trade` row still holds is the trade's. The subtitles and other files beside
each such video follow it too, by the video's new stem in its folder and its `Subs` folder, and one the
list did not name yet is written into it through `StoppedRunRecord::writeBesideForUndo()`, so Undo puts
it back with the video. Nothing moves and no row is deleted.

Rename from Template and Shorten Long Paths for Windows rename title folders too, and write each folder's
move into the list's `folders` before the folder moves, through `RenameMoveList::recordFolder()`, and take
it back through `RenameMoveList::takeBackFolder()` when the folder stays. The pass has the library follow
each folder move the disk shows made, where the folder above lists the new folder by exactly its name and
no longer lists the old one: `MovedTitleFolder::follow()` gives the title and every file below the folder
their paths in the new folder, as the run does once a folder moved, and the moves of the files are read
through `RenameMoveList::followingFolders()`, as Undo reads them, so a file the library still lists by its
old name follows into the new folder with its new name. A folder move the disk does not show made, from a
run stopped before the folder moved, is taken out of the list through `StoppedRunRecord::takeBackFolder()`,
so Undo looks for the files where they are. Both the pass and Undo read a folder move through
`RenameMoveList::folderMoveOnDisk()`, and Undo Rename and Undo Move follow only the folder moves it shows
made, through `RenameMoveList::foldersMadeFromGroupValues()`, so an Undo launched before the pass took such
a move back looks for the files where they are too.

Rename Title Folders to Match Media Manager writes no Undo list, and Sonarr or Radarr moves its folders, so
it writes each move down as a `title-folder-move` row right before it asks for the move, through
`StoppedTitleFolderMoves::begin()`, and deletes the row once the library has the new folder. A run that is
stopped in between leaves the row, and a move the run did not see through, because Sonarr or Radarr had not
finished it in time or the database did not take the new path, is handed on with no process. The pass has
the library follow the folder when `RenameMoveList::folderMoveOnDisk()` shows it moved. The first attempt
is due half a minute after the row was written, so a stopped move is usually finished within a minute. While
the folder is still at its old path, the pass looks again after 30 seconds and then after twice the wait
before, because the request can wait behind the media manager's other work, and after
`SettingsRegistry::STOPPED_FOLDER_MOVE_LOOKS` looks, about 45 minutes, the row goes. The row also waits,
and Settings → Status says why, while the database does not take the new path and while both folders are there
and the library holds no title at the new one, as when the media manager copies the folder file by file. A
folder at neither path was moved again or deleted, so the row goes and the next library scan finds the files.
No other app is asked anything for it. A task that moves a folder and wrote no such row leaves one, through
`MovedTitleFolder::followLater()`, when the database does not take the new path.

The row waits while a library folder of the files does not answer or is not there, as
`StoppedRenameFolders::whyLibraryAway()` reads it. The row keeps the volume of each library and work folder
that answers when the run begins, through `StoppedRenameFolders::libraryFolders()`, because a library on a
share that is not connected is an empty folder on the system disk then, so the row also waits while a
library folder is on another volume than that and holds none of the run's files.

A run leaves out of its own files, through `StoppedSidecarMoves::leftOut()` and
`BatchFileDiscoverer::discover()`, every file that a row another live run holds names, and each
sidecar a row still owes a move, when the task carries sidecars. Of two runs that start at once
after a stop, the one that does not take the row never takes those sidecars as files of its own
under the old name of their video, and its log says that another run moves them. A dry run moves nothing and changes no row, and
`StoppedSidecarMoves::wouldFinish()` names in its log each move the real run would make first,
and leaves those sidecars out of the dry run's files too.

A row stays for a later attempt when it cannot be finished now: its folder is away, as with a share that
is not connected, a file could not be moved, as one another program holds open on Windows cannot, or
Sonarr or Radarr may still make the rename, which `UnfinishedManagerRenames` asks it about by its list of
commands. `OwedRenameRows::waits()` writes why, how many attempts failed, and when the next one may
begin, 30 seconds later at first and 15 minutes later at most, into the row. A row is never given up on.
`StoppedRenamesHealthCheck` names each row that waits on Settings, Status, with the hidden folder, the
reason, and what a person can do, and the line goes with the row. Finish Stopped Renames ends Completed
with errors when a row has a new reason to wait, and says nothing new while the reason stays.

`StoppedRenameFolders` tells a folder that is away from one that is gone. A row holds the volume of each
folder it names, as `VolumeIdentity` reads it, so a missing folder is gone when the volume it was on
answers without it, or when a folder beside it is there, and a folder that is there on another volume
counts only while it holds one of the files, because the empty place of a share looks like a folder too.
A row whose folders are gone ends with nothing to do, and so does one whose hidden folder a person
emptied or put right by hand.

Files that trade names wait in a hidden folder while the others are renamed, see
[MEDIA_MANAGERS.md](MEDIA_MANAGERS.md), and a run can end there as well. `NameTrades` writes the
members of a ring, each file it puts aside, and each place it gives one back to in a `name-trade` row of the
owed work ledger before it makes the move. Each of these writes, and the write of a `sidecar-move` row,
goes through `SqliteConnection::withSyncedCommits()`, because a computer that loses its power keeps the
files where they were moved and can lose the last commits, and then nothing would know of the hidden
folder. `StoppedNameTrades`, which `StoppedSidecarMoves` runs in the same
pass, reads from the names on the disk how far the trade came: where no file of the ring was
renamed yet, the one that waits goes back to its name, and otherwise the rest of the ring is
finished on the disk. The sidecars go with their videos, and those of a video the finish moves wait in the hidden
folder, written down in the row, before the video moves, so a finish that is stopped too leaves them to the
next one rather than at names the sidecars of another video take. The library rows follow all at once, the hidden
folder is removed, and the run's list for Undo says what happened. Restore Watch History After Renames
leaves a title alone while a trade of its files is not finished, because no server lists them yet.

Every task that renames or moves files lets them trade names through `NameTrades`, with `RenameTurns`
finding the rings. The batch engine keeps the files of a ring in one batch, through
`KeepsFilesTogetherInterface`, claims them together with everything that goes along, and settles them
together at the moment they landed, so a canceled run, a run with several workers, and Run Again each
find the whole ring done or the whole ring left. Where one file of a ring cannot be renamed, `RingStop`
names it, and every file of the ring keeps its name and says which one stopped it and why.

A video waits only after everything beside it waits, and takes its new name before anything beside it
does. No subtitle or NFO file is therefore ever at the name of a video that is not there, which matters
because a library scan of Sonarr or Radarr that finds a video gone deletes the files it knows beside it.
With each rename Sonarr makes, it also renames every subtitle it knows of in the series after the video that
has the episode in the subtitle's name, which here is another file's video. What is beside the videos that get
another number in a run of *Rename Files in Media Manager* therefore waits until Sonarr has renamed its video,
and in a trade until Sonarr has renamed the last one.
A library scan of Tabularr leaves the files of an unfinished trade as they are, see
[LIBRARY_SCAN_CONTRACT.md](LIBRARY_SCAN_CONTRACT.md#files-that-trade-names-are-left-as-they-are).

`FileTransfer::isThere()` reads those names. An NFS client keeps showing the old name of a file for more
than a minute after a process was killed in the middle of the rename, and finds the file at both names,
while a listing of the folder is right at once, so a name counts only while the folder lists it. Undo,
Restore File Version, the restore of a backup copy, Record Trash Moves, and Accept and Reject of a staged
output call `FileTransfer::forgetFormerName()` for the two ends of a move that an earlier run may have been
stopped in, before they decide by what is at either path.

A claim is a mark on the run's own list row, so each such file is in the run's list while the
claim holds it. A file the run lists, by its library ID or its path, takes the mark on its own
row and goes back to queued at the release, so the run still reaches it. Any other is listed by
its path with a `job_files` row whose status is `processing`, which no other row carries, and
the release takes it out of the list again, because the item's report names the files that went
with it. A file the run has already finished keeps its result and no mark. Another run asks
about these rows as it asks about any file in work, by its path under every spelling, so a run
that lists a sidecar by its library ID waits too. `ConcurrencyStressTest` claims files that
move along against the plain claims of five other workers.

`ProcessState::recordProtected()` counts the skips by policy. `TaskRunSummary` names each policy
beside its count, and a run that got at nothing because its files are protected says so. The
first read costs one query per run and one hash read per file.

### The records of renamed files

What Sonarr, Radarr, or Lidarr records for a file is written down as a `file-record` row of the owed work
ledger before a task renames the file, and the same run gives the record back, see
[MEDIA_MANAGERS.md](MEDIA_MANAGERS.md#files-tabularr-renames-keep-their-records). A row that a run leaves, because
the run was stopped or the media manager did not answer, is finished by `StoppedFileRecords`, which Finish
Stopped Renames runs after the trades and the sidecar moves, so every file has its name by then.
`StoppedRenamesDuty` finds such a row as it finds the others, `OwedRenameRows` holds the tries and the time of
the next one, and `StoppedNameTrades` tells the row the name each file of a stopped trade ended with.
The row asks the manager for a library scan of the title first, because the manager may not know the new
names yet.

### A file that moves before the run reaches it

A run lists its files when it starts, and another run, Sonarr, or Radarr can rename a file or its
title folder before the run gets to it. When a listed file is not at its path, `MovedFileFollower`
asks `StaleTargetResolver` where the file is now, by its ID in the library, and the run works on it
there. It asks before the work starts, again when the file turns out to be gone once the run has
claimed it, and again after a failure of a task that claims nothing. A file at its path is never
asked about, so a run in which nothing moved reads nothing more from the database.

`StaleTargetResolver` answers for a launch too, whose targets can have moved since a person or a
trigger chose them, and applies the same rules in this order:

| Rule | The file is at |
|---|---|
| The library row of the file's ID still lives at another path, as it does after a rename of its title folder | That path. A launch, which has only paths, finds the folder's new name in the Title History |
| `media_file_events` says that a rename, a move, or a new version replaced the file | The end of that chain |
| The file's item holds other live files on the disk | The one with the same content, or the only one, when it is of the same kind and was found within a day of when the file left |

No rule matches a similar name. A file in the trash is never followed, and a task that declares
`removesFiles` follows only the same content, so Move to Trash never takes the new version of a file
for the one a person chose. A file the library does not know the new place of reads as gone, and one
on a share that does not answer fails, as before.

A followed file is still one the run was given, or the run leaves it out with a reason, and the
result says where the file is:

| The file is now | The result says |
|---|---|
| In the trash | "Moved to the trash before the run reached it" |
| Outside the folders the run was given. A folder of the run that was renamed where it stands still counts, and a file chosen by itself is followed anywhere | "Moved out of the folders of this run" |
| Outside every library | "Moved out of every library" |
| In a library that is read only | "Moved to a library that is read only" |
| Of a kind the task does not take, as after a conversion | "Now a kind of file this task does not take" |
| Where the run's own filters leave it out | "Moved to a place the filters of this run leave out" |
| Replaced by another file, for a task that declares `removesFiles` | "Another file took its place, and this task leaves that one alone" |
| A file the run lists already | "This run works on the file at its new place already" |
| With another run of the same task | "Another run of this task has the file at its new place" |

A file a safety policy protects is skipped at its new place as it is at any other. `TaskJobLifecycleRepository::followJobFile()` moves
the run's own list row to the new path and ID in one transaction, which refuses when the list holds
that file already, so the Task Monitor shows the file once and no file is worked on twice. The
group a title or season belongs to, the unit of the run's report, and the entry of a plan such as
Reorder Files' follow the file too. Files that moved out of one batch run in a batch of their own,
by the title or season they are in now. A file that keeps moving is followed 5 times at most.

Retry starts a run on what the earlier run was given. When that was a season folder, or another
folder inside a title folder, that was renamed since, the new run does not find it, because the
Title History holds title folders and no others.

### A launch is never dropped, and an exact repeat is never stacked

Every gate after the refusals queues rather than refuses, and the job is persisted either
way. Nothing re-implements that rule by refusing to launch, and no button is disabled to
prevent a second launch, because a disabled scan control would also block queueing a
different scan action behind a running one.

| Queue reason | Holds when |
|---|---|
| `active_path_conflict` | A mutating task's target is held by another active mutating job, see [Which runs take turns on a path](#which-runs-take-turns-on-a-path) |
| `task_conflict` | A task that conflicts with this one is running |
| `active_count` | Another run of this task is active and `allowDuplicateWhileRunning` is off |
| `parallel_limit` | The task's running count reached its `parallelLimit` |
| `global_worker_cap` | `tasks.max_parallel_workers` workers are already running, or the memory holds no more runs, see [Background tasks on a server with little memory](#background-tasks-on-a-server-with-little-memory) |
| `work_pause` | A Linux package replaces the program, see [PACKAGING.md](PACKAGING.md#while-a-package-replaces-the-program), or a database is compacted, see [DATABASE.md](DATABASE.md#while-a-database-is-compacted). The queue claims no run until it is over |
| `not_before` | The launch is delayed through `launchDelayed()`, by at most `TASK_LAUNCH_DELAY_LIMIT_SECONDS`, a day. A wait farther ahead was set while the clock ran ahead, and the queue starts the job. Until its start the run shows nowhere that shows what runs now, see [A run that waits for its start time](#a-run-that-waits-for-its-start-time) |

A system task's `TaskDefinition` declares its conflicts in `conflictsWith`, and the registry
makes each one symmetric. Optimize Databases conflicts with every other task, built-in or
script, which `TaskRegistry::conflictingTaskKeys()` adds whatever registers after it, because
no other process may write a database while the vacuum holds it. The three scheduled scan
levels conflict with each other. A schedule never queues one behind another that covers
its folders at its level or higher, or behind a library's first scan: `ScanScheduleSkips`
skips the occurrence before the launch, see [SCHEDULING.md "Scan skips"](SCHEDULING.md#scan-skips).
A person's launch still queues. A job queued
for a conflict stores "Waiting for a conflicting task to finish.", and the Tasks page and the
Monitor window show instead the run that holds it back, such as "Waiting for Rebuild File Added
Dates #6000 to finish.", which `QueuedRunWaits` works out from the active runs each time the page
is drawn, so the line follows the queue as runs end. The atomic queue claim in
`QueuedJobGate` repeats the conflict check, so concurrent drains cannot start both jobs.
Queued jobs do not block one another.

#### A run that waits for its start time

A queued run whose `not_before` is still ahead waits for a start time set on it, such as the run
the Task Dashboard's history shows as Queued with "Starts at 12:55 AM", a run held for the end of
[the startup wait](#the-startup-wait), or a run that went back to the queue to look again later.
It is not supposed to run yet, so nothing that shows what is running or about to run shows it: it
has no card in the Task Dashboard's Active Now and is not in Active Now's count, the top bar's
task count leaves it out, and so do the sidebar's Task Activity, the task chips of the Media Table,
and the scan button. A schedule that runs at midnight must never sit on every page all day as a
queued run.

A run that waits only because of a concurrency limit, a conflicting task, or another run, a queue
reason other than `not_before` in the table above, is really waiting to run, so it keeps its card
and its count. A start time the clock left farther ahead than `TASK_LAUNCH_DELAY_LIMIT_SECONDS` is
no wait, because the queue starts that run at once.

`StartTimeWait` is the one authority. Its `aheadSql()` and `overSql()` are the two sides of one
condition, and `TaskQueueRepository` claims by `overSql()`, so a page never shows a run as waiting
that the queue would start, nor the reverse. `ActiveNowCards` draws the card of a waiting run
hidden and marked, so the run's events find it, and gives its start as the next moment Active Now
changes. `TaskJobRepository::countRunsDueNow()` counts for the top bar and names the first start,
and the chips' and the sidebar's answers and the scan button carry that start too. Each place reads
itself again then, through `scheduleStartTimeReads()` in `web/assets/js/app/task-activity-refresh.js` for the regions that carry
`data-next-start-ms`, because a run whose time comes while a concurrency limit holds it sends no
event, and nothing polls. A run that starts sends its own event, which shows it at once everywhere.

A run brought forward, such as the runs whose line says "Starts now, because ...", shows at once.
`TaskHandler::wakeWaitingRuns()` moves its start and announces it with a `queued` event, which the
pages take as a change, even when the run then waits behind another run. A run that goes back to
the queue sends a `queued` event too, and the pages read themselves again, so its card leaves while
it waits. Every `queued` event counts as a change, a second one of the same run included, because
moving the start of a run that went back to the queue, as a series read that falls due sooner does,
sends one while the run stays queued.

A run whose start moves later goes the other way, and is announced the same way. A delayed launch
that joins a waiting run, as Bazarr's folder webhook does for each file it writes into one folder,
moves the run's start out through `TaskQueueRepository::deferQueuedJob()`, or through
`ScanFoldersOwedRepository::addToWaitingScan()` for a scan, and a run whose start had come while it waited behind another run
had a card, a chip, and a place in the top bar's count. `TaskHandler` sends a `queued` event with
`start_moved` when that write moved the start, which `QueuedJobDeferral::Moved` and
`JoinedScan::$startMoved` say, so Active Now and the chips read themselves again rather than change
the run's card in place, as they do for the other events of a queued run, and the top bar reads its
count again, and each leaves the run out until its new start. A repeat that leaves the
start where it was sends nothing, and a launch made while a page renders sends no event at all.

Only what is shown changes. `TaskJobRepository::listActiveJobs()` and `countActiveJobs()` still
return every unfinished run, so `ScanScheduleSkips`, `RecentChangesScheduleSkips`,
`ActiveLibraryScans`, and `FirstScanRuns` still see a run that waits and queue no second one, and
`ConnectionReadCheck` reads only runs that start or run, as before. The history keeps the run's
row with its start time, and its Active filter lists it, because the filter names the runs that
have not ended and is where a person finds a waiting run to stop it. The API's system summary
leaves it out of `tasks.queued`, because `TaskJobRepository::countUnfinished()` filters by
`StartTimeWait::dueSql()`, so a monitoring dashboard never shows a task queued all day for midnight.

A place that lists the runs it shows reads the runs due now and the waiting runs apart, through
`TaskJobRepository::listRunsDueNow()` and `listStartTimeWaits()`, the second soonest start first,
because hundreds of waiting runs, such as a webhook's runs for a large import, would fill one
limit and push a run that works now out of the page. The path bar's scan button and the scan
button's slow fallback ask `GET /ui/tasks/scan-state`, which answers from the state the Scan
Libraries button is drawn from, so a scan that waits for its start time holds neither busy.

#### Which runs take turns on a path

A run whose task has `mutatesFiles` locks each of its target paths in `job_path_locks` in the
transaction that starts it, and its locks go when it ends. Only such runs take turns with each
other. A library scan, a scan the folder watcher queues, a read Tabularr starts by itself, and
every task that only reads or makes new files takes no lock and waits for none.

| The two runs that change files | Take turns |
|---|---|
| On one file, or on one folder | Yes |
| One on a folder smaller than a library, the other on a file or a folder under it | Yes |
| One on a whole library, the other on a file or a folder in it | Only when the task of the run on the library renames, moves, or deletes the files it is given |
| On two files of one folder, or on two folders neither of which holds the other | No |
| One of them a dry run, which changes nothing | Only on the same path |

A lock on a folder holds what is under it because the run may rename, move, or delete what the
other run was given, so a join of two parts beside a rename of their series' folder found neither
part. A run on a whole library is one whose folder is a library's folder or holds one. Such a run
can work for days, and every import into the library would wait for it, so it holds what is in the
library only when its task's `movesFiles()` is true, and otherwise holds the library's folder
alone. A conversion or a track edit puts a new version of a file in its place and does not count.
A run over every library names no folder, so it locks the folder of each library when its task
moves files, and nothing otherwise. `RunReach` holds these rules, and `WholeLibraryFolders` knows
the folders that are or hold a library's.

| Tasks whose `movesFiles()` is true | Why |
|---|---|
| Every task that declares `renamesOnly` | It renames files or folders |
| Delete Title, Move to Trash | They declare `removesFiles` |
| Move Files, Import Files | They take the file to another folder |
| Join Video Parts, Split Multi-Episode Files | The parts, or the file that was split, go to the trash |
| Accept Staged Output | It installs the output of a join or a split too |

A run on a library then works beside a run on one file or folder in it, and the claim each takes on
a file while it changes it keeps the two apart, see [Files that move along](#files-that-move-along).

A path is under a folder by whole names, so `/tv/Show 2` is not under `/tv/Show`, and case,
Windows paths, network shares, and two spellings of one place follow the rules for one path.

`PathHolds` answers which run holds another, from the target paths of the runs at work, for
`QueuedJobGate` and for the line on a waiting run's card, which names that run. The claim,
`claimQueuedJobWithPathLocks()`, asks the same of the lock rows and decides. Where names are
compared exactly it seeks the lock table's own index, one statement for the locks on its paths, one
for those on the folders above them, and one for those under them, however many paths there are.

A run that waits for a path alone keeps its turn: no run queued after it starts on a path that
overlaps its own, or a run on a whole library would wait for as long as imports keep arriving. It
gives up its turn while a run at work it waits for started `QUEUE_TURN_YIELD_SECONDS`, ten minutes,
ago or earlier, because every import of the library would otherwise wait for a conversion of hours
together with it. The turn comes back once every run at work it waits for is younger than that, so
short runs cannot keep it waiting. `QueuedJobGate::longSince()` is the cutoff for the queue and for the
cards alike.

A run of a task that declares `neverGoesAhead` stays behind a waiting run on its files all the same.
Convert to MKV and Convert to MP4 declare it, because each works for long and three of them run at
once, so a line of them queued after a rename of the library would keep the rename waiting until the
whole line is done. The rename now starts as soon as the conversions at work end, and the queued ones
on its files start after it. A conversion that stays behind holds back no import and no other task on
its file, only other conversions, and a conversion of files that nothing waits for starts as it
always did. A conversion queued before the rename is ahead of it and keeps its place. Every other
task may still overlap itself or another for longer than ten minutes at a time and keep a run
waiting. `TaskNeverGoesAheadInventoryTest` lists the tasks that declare it.

The queue is read when a run ends, when one is launched, and at
each scheduling pass of the background runner, so a run that may go ahead starts within
`SchedulingDuty::TICK_SECONDS`, 30 seconds, of the ten minutes when nothing else happens. A run
that also waits for its task's own limit, for a conflicting task, or for a later start holds no
turn yet. Each run waits only for runs at work and for runs queued before it, and no run waits for
another while it holds a lock, except for a file claim, which gives up after
`tasks.file_lock_timeout_seconds`, so no two runs wait for each other for good.

Duplicate suppression lives here, where every caller passes. Two checks do it, and they are
not interchangeable:

|                            | matches                                            | scope                                              | for                                                   |
|----------------------------|----------------------------------------------------|----------------------------------------------------|-------------------------------------------------------|
| `findQueuedJobForPath()`   | the same file, task, and compiled plan              | single-path launches carrying no plan of their own | webhook storms, such as Sonarr re-firing a hook for one file |
| `findQueuedDuplicateJob()` | task key, target-path set, and options, all exact   | any path count, no plan                            | a user pressing the same control again                |

Both compare paths with `SameFileOnDisk`, so a launch collapses only into a job that names the same
file on this host. Two names that differ only in case are two files on Linux. On Windows and macOS
they are one file where the disk gives them one device and inode, or gives no answer, as
[PATHS.md "Comparison keys"](PATHS.md#comparison-keys) says. The folders a waiting scan takes in
compare the same way. A job on a folder does not answer a launch for a file in it, because its run
may leave that file out, and a job on a file does not answer a launch for the folder. The check that
makes a launch wait, `hasActiveJobForPath()` for a launch of one file or folder and
`hasActiveJobForAnyPath()` for a launch of more, compares by one key for every spelling of a file on
every host, because it only delays. The second reads the paths of the waiting and running jobs once
for the whole launch, because one question for each file of a move of 50,000 files takes minutes. The lock a job claims on each file holds the path the job was
given, and a claim reads every lock that shares its key and asks `SameFileOnDisk` about another
spelling, so two spellings of one file or folder are one lock and two files are two. The claim on a file inside
a run, `tryClaimFileForProcessing()`, asks the same about the files other runs work on, because the
library can hold one file under two spellings and a file outside it has only its path. It asks on
every host, because one run can list a file by its path before a scan registers it and another by the
library's ID. The disk is asked before the writer lock is taken, and again about a lock planted
meanwhile. Each of these reads narrows the jobs to those that may name the file before it takes its
window of 500, so a repeat finds its file's job behind thousands of others after a burst of triggers.
`ConcurrencyStressTest` runs six workers on one data root against these claims.

The path check refuses multi-path launches, because collapsing a batch into a queued job
that covers only part of it drops the rest. Exact matching has no such ambiguity, which is
what makes it safe for a library scan, whose target paths are every library path. A launch
carrying its caller's plan collapses through neither, because the plan is the work and two
moves of one file to different folders are two jobs. An [Edit Tracks](../site/content/manual/edit-tasks/edit-tracks.md) preset launch compiles
its plan at launch, so its storm still collapses, into a job with the same plan. Both return
the existing job with `deduplicated => true`, and both run only when the new launch would
have had to wait anyway, because a launch that can start now has nothing to collapse into. A
delayed launch collapses only into a job that is itself delayed and may still wait long enough,
and pushes that job's start out to cover both. A person's or a schedule's launch with no wait
collapses into no job whose `not_before` is still ahead, such as a run that waits for the end of
[the startup wait](#the-startup-wait), because joining it would hold their run
until that time, so it queues a job of its own. `TaskHandler::launchNow()` goes further for a
launch that a person's save, restore, or settings import makes, such as the File Added dating and
the merge of the titles a connection turned on or off left waiting: it brings each such waiting
run of the task forward to now and starts it, and the launch joins it, because the person waits
for no delay Tabularr chose for itself, and `ConnectionUseOwedDuty` queues those two runs for
after the startup wait when it starts them in the first minutes. A launch that declares a
[writer handover](FILE_USE.md#writer-handover) collapses only into a job on the same files and
renews that job's declaration, and queues its own when the job has just started. A retry or a Run for real that collapses names the run it repeats on the
existing job, in `retry_of_job_id` or `real_run_of_job_id`, unless that job already names one.

Identity includes the options. `scan` and `force-populate-mediainfo` both run as Library
Scan, and only the recorded `scan_gates` tells them apart, so a task key alone would collapse
a requested MediaInfo rebuild into a plain discovery scan. A metadata provider's
`search-missing-<type>` and `fetch-owed-<type>` run under its Get Latest task the same way, and a
repeat collapses only into another of the same preset.

A person's scan that collapses makes the queued job's origin theirs, which the bulk-deletion guard
reads, and queues its own beside a watch scan or a Get Recent Changes from Managers and Servers scan. See
[LIBRARY_BULK_DELETION_GUARD.md](LIBRARY_BULK_DELETION_GUARD.md#which-scans-count).

A user task's launch also collapses only into a job started the same way, by a person, a
schedule, or the CLI, or by anything else. File List Source's Automatic reads the library for the
first and walks the disk for the second, so a trigger's launch folded into a person's queued
job would miss a file no scan has read. `TaskHandler::launch()` passes both checks that test
of the queued job's origin, which the launch's route names apart from its trigger source label.
A system task reads no File List Source and passes none.

### One waiting scan of each kind

A scan that has to wait adds its folders to a scan of the same kind already waiting, so a burst
of imports, folder changes, and presses behind a running scan leaves one waiting scan.
`TaskHandler::launch()` asks `ScanFoldersOwedRepository::findOrQueueWaitingScan()` after the two
checks above, for every scan-family launch that names folders, whoever queued it. A first scan of 138,000
files runs for hours, and on 2026-11-25 production queued 125 Library Scans behind one, nearly
all from Sonarr and Radarr import hooks.

The waiting scan holds no folders of its own. Each folder it owes is a row of the main database's
table `scan_owed_folders`, which names the job, the folder, the source that asked for it, and the
number of the write that last touched it. A launch that no waiting scan takes in queues its own
scan, whose folders `holdFoldersOf()` then moves into the table and whose options it marks
`owed_folders`, so the launches after it add theirs to it. `TaskJobRepository::JOB_COLUMNS` reads
a marked job's rows as its target paths, so the task list, the queue, and every other reader see
its folders. The worker that starts the job takes the rows into the job's own target paths,
`takeForRun()`, so the run's record names what it scans, and a job whose every folder a running
scan took meanwhile ends at its start with nothing to do. Every write of a row takes the next
value of the sequence `scan_owed_sequences.scan_owed_folders` in the same transaction, which never goes
back, so a running scan tells a folder written after its read from one it read without comparing
clocks. The table is in the main database and not in runtime.db because a lost row is a change no
scan reads until a whole scan, and because the take ends a waiting job in the same transaction as
its last rows, which SQLite makes atomic only inside one database file. A launch that waits finds
the waiting scan of its kind, or queues it and moves its folders into the table, inside one write
transaction, `findOrQueueWaitingScan()`, so two launches that find no waiting scan at the same
moment leave one, because the second waits for the first's transaction and then joins its scan.

| A waiting scan joins a launch when | Because |
|---|---|
| It has the same task key, presets, and options, the scope keys and `watched_files` aside | A scan never grows into a different scan, so Re-read MediaInfo never joins a plain scan |
| A person started both, or neither | `MissingFilesGuard` judges a person's scan apart, see [LIBRARY_BULK_DELETION_GUARD.md](LIBRARY_BULK_DELETION_GUARD.md#which-scans-count) |
| It waits long enough for a delayed launch | The launch's files settle before the scan reads them, and the join moves the start out |
| It is of the launch's own trigger source, for a caller that asks | Check Files on Disk finds its scans by `auto-missing`, so it joins only its own |

A launch from the watcher names the files its events named in the job option `watched_files`,
which the scan reads the edge hash of, as FILESYSTEM_WATCHING.md "A file replaced in place" says.
A join adds them to the waiting scan's inside SQLite, and a running scan that takes a waiting scan
in takes them with its folders. No PHP process but the scan's own worker ever holds the list,
because it grows with the changes a long scan waits behind: on 2026-11-27 a waiting scan held
about 14 MB of JSON, and the background runner died 23 times at its 128 MB limit
decoding it. `TaskJobRepository::JOB_COLUMNS` leaves `watched_files` out of every job read,
`TaskJobRepository::watchedFiles()` reads it for the worker that runs the scan, and the join
merges the new files in one `UPDATE`.

A waiting scan whose scope holds every folder takes the launch in unchanged, and its answer
says `deduplicated`. An ancestor folder covers its descendants, and a scan of every library
covers every folder inside a library. It walks no work folder, so a launch that names one
queues its own scan. A waiting scan that names its folders takes the new ones and answers
`joined`, unless a schedule, a retry, or a Run for Real queued it, because their records name
that run. A launch from a schedule, a retry, or a Run for Real queues its own run, and a schedule
skips one a waiting scan covers, as `ScanScheduleSkips` says. A scan of every library that
arrives while a scan of some folders waits queues its own, and the running scan takes the
smaller one in, see [LIBRARY_SCAN_CONTRACT.md "A full scan takes in the folders that changed
while it ran"](LIBRARY_SCAN_CONTRACT.md#a-full-scan-takes-in-the-folders-that-changed-while-it-ran).

Whoever launched sees the job that scans its folders. A trigger answers 202 with it, and its
receipt names it. A scan button says "Added 3 folders to the scan already queued as job #42."
The job vouches for its files, as a [writer handover](FILE_USE.md#writer-handover), only while
every launch in it did, and the join keeps its `queued_at`, so a join never vouches for a file
nobody vouched for. A Library Scan reads no handover itself, because the file use probes are a
batch task's. The waiting scan's option `scan_requests` counts the launches of each trigger
source that asked for it, and the task list and the task monitor name them as its Sources.

### The job row carries the gates

`launch()` records `scan_gates` in the job's options for every scan-family task: the kind the
launch names, or the task's own scan preset when it names none. A Library Scan from the Run
Task panel, the API, or a schedule therefore records `scan`, as a watch scan of the same
folders does, and the two collapse. A scan run from the command line records its kind too:
`bin/run.php` the task's own scan preset, and `bin/library-scan.php` the `scan-and-update`
it carries out, under the Scan & Update task that runs that kind. `LibraryScanSystemTask::resolveScanGates()` reads
the gates from its config, falling back to the task's own scan preset for a job written
before every scan job recorded one. A retry passes the job's `scan_gates` back as a launch key, because
the option sanitizer drops a key no task declares, and `TaskJob::taskOptions()` leaves it
and `run_all` out of the options it repeats. The API answers it as a job's `scanKind`, in snake_case, and
the task's own scan preset for an older scan that records none. Neither side uses the process
environment. A job can run in a process
the launching request never spawned, a finishing worker chaining on or a scheduler tick, and
a worker drains many jobs, so a value left in its environment belongs to another job.
Anything a queued job needs is written to the job row.

The same holds for presets. `launch()` copies the preset options into the job's options and
snapshots each preset, so the worker never rereads a live preset and a queued job stays
reproducible when a preset is edited or deleted before pickup.

### Before a library's first scan

A user task on a library whose first scan has not finished warns and never blocks. It still
works, but it reads each file's MediaInfo first, so it runs slower, and it finds no Sonarr,
Radarr, Lidarr, or media server IDs. `TaskFirstScanGate` decides what each door does, and
`LibraryFirstScans` answers which libraries are pending from `library_paths.first_scanned_at`,
and which have not started from `first_scan_started_at`, which only a library scan sets,
counting only a path whose folder holds something, and Purge Scanned Data makes a library
pending again. A system task never hears about it, with one exception: a scan the folder
watcher, Get Recent Changes from Managers and Servers, a trigger from Sonarr, Radarr, Lidarr, or Bazarr, or a schedule
queued leaves out every folder of a library whose first scan has not started, and queues nothing
when no folder is left. A schedule's scan names the libraries it left out in its task log. LIBRARY_SCAN_CONTRACT.md "Before a library's first scan has started" covers it.

| Door | What happens |
|---|---|
| Run Task, a pinned task, and a folder's context menu | The launch answers `first_scan_notice` with no job. The browser shows the notice, and Run Anyway posts the launch again with `first_scan_acknowledged` |
| An automatic schedule run, `schedule` or `schedule-catchup` | Skipped. The launch fails with a warning naming the task and the library, which is its one Events row, and `SchedulingDuty` moves the schedule to its next run, which asks again |
| Run Now on the Schedules page, `schedule-manual` | Runs, because a person asked, and the answer carries the notice |
| The API, a trigger, and a script | Runs, and the job answer carries the notice under `warnings` |
| `bin/run.php` | Prints the notice and runs, as Run Anyway does |
| The Move, Copy, and Rename dialogs | Run with no notice. They act on files a scan already found and read no media server IDs |

A scheduled run is skipped rather than held, so a library path that never finishes a walk,
such as one whose share stays offline, costs one warning per due run and never a job that
waits without end. A scheduled scan of any level is also skipped while a library's first scan is
active or queued, which `ScanScheduleSkips` reads from the jobs and the stamps alone.

A scan that added titles queues one Update Library Statistics run after its last pass, through
`UpdateLibraryStatisticsTaskLauncher` past its cool-down, so statistics a visit computed while the first
scan still walked are counted again with the new titles.

## Job states

`src/Tasks/Execution/Models/JobLifecycle.php` is the authority, and every reader asks
`JobLifecycle::isTerminal()` rather than listing statuses by hand.

| State | Means | Terminal |
|---|---|---|
| `queued` | Persisted and waiting for a drain | No |
| `starting` | Claimed, with a worker being spawned | No |
| `running` | The worker marked it running | No |
| `cancel_requested` | A running job with `cancel_requested_at` set, as the dashboard and monitor show it | No |
| `completed` | Finished normally with no failed file | Yes |
| `completed_with_errors` | Finished normally with one or more failed files | Yes |
| `failed` | Crashed, never started, failed validation, or reached its run time limit, apart from the tasks "Time limits" below names | Yes |
| `canceled` | Stopped by the user, or by its run time limit in a system task whose next run goes on from the place this one reached | Yes |

`TaskJobLifecycleRepository::markFinished()` writes a terminal state once, and the first
terminal write wins. One job ends without a worker: a waiting Library Scan whose folders a
running Library Scan walked and then took, in `ScanFoldersOwedRepository::takeWalked()`. It turns
`completed` at 100 percent with the line "Scanned by the library scan that was already running,
#N." and has no log of its own, because the running job's log holds the walk. A waiting scan
whose last folder that take ended after its worker claimed it ends `completed` at its start, with
the line "A library scan that was already running scanned every folder this scan was waiting
for."
[LIBRARY_SCAN_CONTRACT.md](LIBRARY_SCAN_CONTRACT.md) covers which folders it takes. Only `completed` and `completed_with_errors` write 100 percent, as
`JobLifecycle::endsAtFullPercent()` says. A failed or canceled row keeps the percent it
reached, and every event that closes it repeats that stored percent.

Cancel is immediate. `TaskLifecycleService::cancel()` turns a queued job `canceled` at once.
For a starting or running job it records `cancel_requested_at` and terminates the worker's
process tree, and the job is finalized `canceled` when no live worker remains. On Linux and macOS
it first sends the worker `RunStopSignal::number()`, SIGUSR1, and waits up to
`TASK_TERMINATE_STOP_WRITE_GRACE_MICROS` for it to end, because the worker's handler,
`RunStopSignal`, writes the results the run holds through `RunStopWrites::writeNow()` and then ends
the worker as SIGTERM would. The same handler takes SIGTERM, which a stop of Tabularr's service
sends the worker, so a service stop also keeps every file the run finished. FrankenPHP's own threads take SIGINT and SIGTERM, and the bundled runtime's pcntl patch passes them
to the PHP thread, where the handler runs (docs/PACKAGING.md "The Linux build"). `RunStopWrites::writeNow()` first rolls back a transaction the signal came in, which
the process never commits because it ends, so the results and the run's end are written on their
own. A run that writes into a person's own MKV where it stands holds the lock of `InPlaceEdit`, and
while one is held, `TaskLifecycleService::endsInTime()` waits up to
`TASK_TERMINATE_IN_PLACE_EDIT_GRACE_MICROS`, a minute, because a worker that is ended while it puts such
a file back leaves the file damaged. A Ctrl+C on `bin/run.php` reaches `BatchProgressBridge`'s handler, which calls the same
`writeNow()` before it marks the files not reached, and so does the SIGUSR1 of a Cancel of a run
started on the command line, whose default action would end the process before it wrote what it
holds.

While Optimize Databases holds a database, no cancel can be stored. A cancel of Optimize Databases itself ends its
process first and stores the cancel afterwards, because SQLite takes a compaction back when its process ends. A
cancel of another run ends nothing and answers that the task goes on, see
[DATABASE.md](DATABASE.md#while-a-database-is-compacted).

Windows has no signals, so `WindowsConsoleStop` takes their place with the console's Ctrl+C and
Ctrl+Break, which PHP's command line hands to a handler through `sapi_windows_set_ctrl_handler()`. A
task worker runs in a hidden console of its own, which the `cmd.exe` of `NonInheritingSpawn` opens,
and `RunStopSignal` sets the handler there. Cancel and a run's time limit first send the worker a
Ctrl+Break through `bin/windows/console-stop.php`, which attaches to the worker's console, and wait
up to `TASK_TERMINATE_STOP_WRITE_GRACE_MICROS` for it to end before they end its process tree, and
`deploy/windows/stop-service.ps1` sends the same to every task worker of the install before a stop of
the service ends them, waiting up to five seconds, or up to a minute while `InPlaceEdit` is held. The Ctrl+Break reaches every process of the
console, the worker's tools and its `cmd.exe` included, so the helper sends it only to a console
that holds nothing but the worker, what it started, and what started it. A run that a person
started with `bin/run.php`, whose console holds that person's own programs, gets no Ctrl+Break:
`BatchTaskCliExecutor` binds the run's `TaskDeadline` with `readsStopOf()`, which reads the Stop
request and stores no deadline, so the run reads Cancel between two groups as a worker's run does,
and `BatchProgressBridge::endCanceledByCancel()` then writes what it holds, marks the files it did
not reach, and ends the job canceled with "Canceled by user (Cancel).", and the process returns.
Cancel waits for such a run as long as it waits for a worker it asked, and ends what is left of the
process after that. A Ctrl+C in that person's console reaches `BatchProgressBridge`'s handler, as SIGINT does on
Linux, so the run writes what it holds and ends canceled. `WindowsConsoleStop::quietly()` keeps a
stop waiting while a group is written, as the signal mask does in `RunStopWrites::quietly()` on
Linux. A worker ends with `STATUS_CONTROL_C_EXIT`, the code a Ctrl+C gives, through
`TerminateProcess()`, so no shutdown function says the run failed after its handler said why it
stopped. A second
Cancel of a job whose request went unheeded force-cancels it. A worker that survives also
reads the flag through `isCancelRequested()` before and after `execute()`, and a batch run reads
it between two files through `TaskDeadline::stopAsked()`, so the flag alone stops a run whose
worker no signal ended. `BatchProcessor::run()` asks before each batch, `BatchItemProcessor`
before each path of a batch, and `AbstractBatchProcessor::processBatch()` before each file. The
file in work is finished and no other is started, and the files that were not reached are
recorded as "Not reached before the run was canceled". A read that takes long and is safe to end,
which is a checksum task's, asks for the Stop as it reads and ends on it, and its failure is logged
at Info, because the person asked for it. A file the run had not finished when it
ended, because a signal or a dead worker ended it mid-file, is recorded as "Canceled while the run
was working on it": the file the job's last progress write named in `current_media_file_id`, which
every write that ends a canceled job reads before it clears it, and any file the run held a claim
on. The job's row is read at most once a second, because a run over a whole library asks between
every two of its files.

A worker the signal ended never cleans up after the file it was writing, so its unfinished output
stays in the hidden `.tmp/` folder beside that file. Cancel therefore asks `EndedOutputTemps` to
remove the outputs that `runtime.temp_files` records for the worker once it finds that worker
gone, and the sweep of orphaned runs does the same for each run it ends because its worker is
gone, so a canceled run's "Canceled before any file was modified." stays true. FILE_TRANSFER.md
"Abandoned temp files" says which files it removes and which it leaves.

`TaskLifecycleService::runForReal()` takes a dry run that waits or works as well as one that
finished, and refuses one whose stop was already asked. For a dry run that has not finished it
launches the real run first, with the dry run's whole scope, plan and options and
`real_run_of_job_id` naming it, and then calls `cancel()`, so a launch the task is refused, such
as one while Library Access is read only, leaves the dry run running. The real run of a file the
dry run still holds queues behind it until the stop lands, and it starts at once when the stop
ended the dry run's worker, as the next section says. The dry run ends `canceled`, and its
monitor opens the real run through `TaskJobRepository::realRunIdsOf()`. A finished dry run that ran for real
opens it the same way, in place of Run for Real, and a second press, such as one from another tab,
is refused with a sentence, after which that tab's footer is drawn again and offers the real run.

A finished dry run can also run for real on the files it found alone, which the footer offers as
"Run for Real on 5 Files" beside Run for Real. `runForReal($jobId, true)` asks
`DryRunFoundFiles::filesFor()` for the dry run's files that would change, that failed, or that
were deferred, read from `job_listed_files` by `TaskFileHistoryRepository::foundFilesOfDryRun()`,
which takes the whole unit of a unit run and leaves out what a person unchecked. The real run gets
those paths as its target, and a task with a plan gets the plan's own entries for them, read again
from the files' detailed MediaInfo, so each file is judged again as it is now. Such a run is refused
for a dry run that has not finished, because it has not judged every file yet. The footer counts
the units of a unit run and the files of any other run, from the same rows the run would take, and
it dims the button and says why once `TaskResultRetention::resultsCleared()` or the clearing of the
dry run's no-op rows took away rows that the run would need. The check box that replaces the flask
on a finished dry run's row or unit posts to `POST /ui/tasks/{id}/found-files`, and
`DryRunLeftOutRows` keeps each unchecked row or unit in the run's own `job_data_groups` row, so
the choice is cleared with the run's other rows and needs no schema step. A file left out is not
excluded anywhere, so the next run finds it again.

A worker drains the queue on one process, so neither Stop nor `JobDeadlineDuty` may signal a
worker that has moved on to another run. Each stores a stop request with a write that changes
the row only while the run is still going, `requestCancel()` for Stop and
`requestStopOfOverdueRun()` for the duty, which also requires the worker and the time limit
that the duty read, and each signals the worker only after its write changed the row. A request
that reaches a run that has already ended changes no row, so nothing is signaled, and `cancel()`
answers that the run has ended. A request that reaches a run that is still going is stored
before the run's terminal write, and `TaskWorkerService::runJob()` takes another run only after
a run that holds no stop request and has ended in its row, so a signal sent after the request
reaches only the worker of the run that it was meant for. A run whose terminal write did not
land still reads as going, which is why its worker takes no other run either, and the sweep of
orphaned runs ends the row. The next drain starts the runs that wait.

On Linux and macOS each worker starts in a session of its own, through `setsid` on Linux and Perl's
`POSIX::setsid` on a Mac, which `ProcessUtils::detachedShellCommand()` prefixes when it is asked for
one. Stop ends a worker's process group and the members of its session, so a worker that another
worker started is in neither and goes on. Windows has no sessions, and a stop there ends the
worker's process tree, which `WindowsProcessTree` walks by parent process ID, so each worker on
Windows starts through `NonInheritingSpawn` in `TaskWorkerLauncher::spawnOnWindows()`. Its
PowerShell starts a `cmd.exe` that starts the worker and waits for it, and then exits itself, so
the worker's parent is that `cmd.exe`, which no worker's tree holds, and a worker that another
worker started goes on when the first is stopped. The start costs about 235 ms more than `proc_open()`, and for that time, while
PowerShell runs, the new worker is still in its starter's tree.

A worker that reads the duty's request between two files, in the moment before the signal,
ends its run as canceled rather than failed with its time limit, because the first terminal
write wins.

### A run that waits goes back to the queue

A task whose work waits for something outside it, such as Ask Connections to Rescan for a title
whose files are still being copied, asks `RunWait::waitUntil()` for a time to look again and the
sentence that says why. When the task returns without a failure, `TaskWorkerService` calls
`TaskJobLifecycleRepository::returnToQueue()`, which sets the same job back to `queued` with that
time in `not_before` and the sentence in `latest_log_line`, clears its worker, its time limit and
its progress, and releases its path locks. It stores the run's stage checklist as
`StageSnapshot::waiting()` gives it, so every stage the run had not finished reads waiting and a
finished stage stays done, and `TaskJobRepository::progressStages()` reads a queued run's
checklist the same way, for a run stored before this rule. The write changes the row only while
the run is `running` with no stop asked, so a Stop that came first ends the run as usual. The
worker then publishes the `queued` progress event with that checklist, which changes the run's
row and its Stages list in place on every open page, and the run holds no worker and no place
under Max Parallel Workers while it waits. While it waits it has no card or count on any page,
as [A run that waits for its start time](#a-run-that-waits-for-its-start-time) says. The drain
claims it again once `not_before` passes. Work that falls due before that time moves the wait
sooner through `TaskHandler::wakeWaitingRuns()`, which changes only a queued run with no stop
asked that would look later and announces each run it changed, as `FinishMediaServerReadsDuty`
does for a series read through `AfterStartupLauncher::moveStartSooner()`, see SCHEDULING.md
"Media server follow-up reads".

A run claimed again keeps its first `started_at`, because `markClaimedRunning()` writes it only
when it is empty, and `RunWait::beginRun()` tells the worker and the task that the run is looking
again. That run records no second start on the Events page, and `BatchTaskFinalizer` adds its log
after the log of each earlier look rather than replacing it. Its file results replace those of the
earlier look, as every run of a job's batch does. Stop cancels a run that waits as it cancels any
queued run.

A worker ended this way writes neither its closing line nor its saved log. The closing line
becomes "Canceled (worker process terminated) at N%." followed by the last progress line the
worker wrote, read from the job row after the worker is gone. `StoppedRunLog` copies the
job's live log, which the worker and its children wrote, into `runtime.job_logs`, and ends
the live log. Only the call whose terminal write won keeps it, so a stop that lost the race
to the worker's own finish keeps no second copy. The orphan reconciler keeps the log of a run
whose worker died in the same way.

## Background tasks on a server with little memory

Five tasks run beside every other one, so that a task a person starts never waits for them: Read
Detailed MediaInfo, Read New Subtitles, Read Audio for Subtitle Checks, Rebuild Episode Matches,
and Save Posters, which `TaskRegistry::keysBesideEveryTask()` names. They take no place under
`tasks.max_parallel_workers`. On a server whose memory holds one run, two runs side by side can use
up the memory, and then Linux ends the web server or a worker, so there the five wait while another
run works.

`BackgroundTaskRoom` gives the one answer. `QueuedJobGate` asks it for every queued run,
`TaskHandler::launch()` for every launch, the duties that start the tasks and the schedule of Read
Detailed MediaInfo before they launch, and the tasks themselves between two files.

| Question | Answer |
|---|---|
| How many runs does the memory hold? | `AutomaticSettings::tasksTheMemoryHolds()`: the memory, or the limit of the container or the service where one is set, less 512 MB, in shares of 384 MB, and at least one. The Automatic value of Max Parallel Workers is held to the same figure. 1 GB holds one run, 2 GB three, and 4 GB eight |
| When does one of the five start beside other runs? | While fewer runs work than the memory holds and 384 MB are free now. The free memory counts too, because a large run can hold twice its share and other programs use the same memory. With no other run at work it always starts |
| When does one that works end? | Between two files or batches: when the runs at work leave no place for it, when a run waits in the queue on a server that holds one, and when less than 128 MB are free beside another run. It keeps what it read and says that it paused. The read of a film's audio, which takes minutes, goes on to its end unless less than 128 MB are free |
| What does Max Parallel Workers set by hand change? | Nothing for the five. It covers the tasks it always covered, and the memory goes on deciding the five |
| What when the memory cannot be read? | The five start as on a server with room |

A run a person started of one of the five is a run as any other a person starts. It waits for a
place, it holds its place under Max Parallel Workers where the memory holds no more runs than that,
and it ends for no other run. A server whose memory holds more runs starts it beside them.

A run that Tabularr starts by itself and that has no room makes no job, so it has no card, no row in
the history, and no skipped run. Its duty asks again at its next look, and the schedule of Read
Detailed MediaInfo asks again after a minute while its row on the System Schedules page says
"Waits until another task leaves enough memory for it." A run that already waits in the queue for
the end of [the startup wait](#the-startup-wait) has its start moved, so it keeps no card either.

`BackgroundTaskTurns` keeps which of the five waits and since when, in
`background-task-turns.json` under the runtime directory, which the background runner and the
workers both read. A server with room never writes it. No task waits for ever:

- Where another of the five waits, the one at work ends after 5 minutes, and the one that waited
  longest goes next.
- A task that waited an hour has a turn of 5 minutes beside the runs at work, at once while 256 MB
  are free. With less free, its turn comes when the runs at work end, and until then no run that
  Tabularr, a schedule, or a trigger starts begins. A run a person starts always begins.
- A check a person waits for, as in Sync to Audio, goes before the other four, and its run starts
  beside the runs at work while 256 MB are free.

No run waits for one of the five, so a wait never holds what it waits for. Sync Subtitle Files reads
the audio it needs in its own run, and Read Detailed MediaInfo and Run Again reads each file itself.
Only the Sync to Audio panel waits for a run of the five, and it is a page, which holds no memory of
a run.

## Queue drain and recovery

No daemon polls the queue. A `queued` job starts only when something drains it:
`TaskHandler::launch()` on a fresh launch, a finishing worker chaining the next job through
`TaskWorkerService`, a stop that ended a run's worker, or the scheduling duty's tick. A worker
that Stop ends with a signal, or one that was gone already, chains into no next run, so
`cancel()` calls `TaskHandler::startWaitingRuns()` once the run is ended, and the runs that
waited behind it, such as the real run Run for Real queues on its dry run's files, start in
the same request rather than at the background runner's next sweep. A reboot that leaves jobs `queued`, or
`queued` behind a job that was `running` when the machine went down, needs one of those, and
the killed job shows `running` until something notices its worker is dead.

A drain reads the waiting runs a page of `SettingsRegistry::QUEUE_DRAIN_PAGE_SIZE` at a time, oldest first, to the end of the queue.
`QueuedJobGate::claimNextEligible()` judges each task's own limits once per drain and leaves a
task that cannot start out of the later pages, so the imports of a whole series that wait
behind the one run their task allows cost one page, and a run of another task behind them still
starts.

A worker chains built-in jobs on one process. A script job runs in a worker of its own, so a
worker that ran one, or that claims one, hands the claimed job to a fresh worker through
`TaskHandler::startClaimed()` and exits. Each version of a script then loads in a new
process, and a fatal error while one loads ends only its own job, which the shutdown guard
fails with PHP's message. `ScriptTaskLoader` requires the file in that worker only after the
row is On and the file matches the fingerprint the user approved. A file that changed is
switched to Changed and its job fails with "The script changed on disk, so it was switched
off." `ScriptTaskLoaderFenceTest` holds the loader to the two batch adapters and the probe
child `bin/script-task-probe.php`. A script that stops being On, switched off on Settings →
Script Tasks or switched to Changed by the runner's `ScriptTaskWatchDuty` or by the loader, has
its queued jobs failed by `ScriptTaskSwitch` with the launch refusal, because no worker would
claim them. With `script_tasks_enabled` off in config.json, the runner's `ScriptTaskWatchDuty` fails
every script's queued jobs the same way on each pass. SCRIPT_TASKS.md "The master switch" has the
detail.

Two callers reconcile orphaned jobs, and the second exists because the first can fail with
the same cause as the worker:

- `SchedulingDuty::tick()` calls `TaskHandler::resumePendingJobs()` on every pass. It
  force-reconciles orphaned active jobs, which flips dead-worker `running` rows terminal and
  frees their path locks, and then drains the queue through the same `QueuedJobGate` path a
  launch uses. The background runner is alive after boot, so pending jobs start within one
  tick with no web request and no schedule due.
- `WebRuntimeBootstrapper::beginRequest()` calls
  `TaskJobLifecycleRepository::reconcileOrphanedActiveJobs()` on every request, throttled to
  `SettingsRegistry::ORPHANED_JOB_RECONCILE_INTERVAL_SECONDS`. The background runner is
  spawned by the same launcher pair and interpreter as a task worker, so whatever stops a
  worker from starting usually stops the runner too, and then only the web tier reaps.
  `launch()` reconciles as well before it decides anything.

The reconcile that ends a run records its end row on the Events page through
`StoppedRunEvent`, because the run's start row may be stored already. TASK_OUTCOMES.md
"Events" has the rule.

`web/index.php` calls `WebKernel::ensureBackgroundServices()` unconditionally at worker
boot, and `WebEntryPointBackgroundServicesTest` fences that. A gate on the boot call would
leave a deployment with no scheduler, no queue drain, and no idle memory release until the
first request arrives.

### A worker that never started

A claimed job has `ORPHANED_JOB_NO_PID_GRACE_SECONDS` to record its worker, 300 by default. The
claim stores the steady clock's reading it ends at in `jobs.deadline_clock`, so a clock set forward
while a worker starts reaps nothing. `RunWorkerLiveness` reads it. A worker that comes to a job that
has ended leaves it, because `markClaimedRunning()` changes only a job at `starting` and the
job's locks are gone.

The claim also records the process that made it, the launcher, in `jobs.launcher_pid` and
`jobs.launcher_start_mark`. `TaskHandler::startClaimed()` clears them in the write that records
the worker it spawned, `recordStartedWorker()`, and a worker that runs the job itself clears them
in `markClaimedRunning()`. A job at `starting` that still names a launcher which is gone was
claimed by a process that stopped before it started a worker, so nobody will start the job. The
sweep of orphaned runs queues it again at its next look rather than after the grace, through
`TaskQueueRepository::requeueAfterStoppedLauncher()`, which frees its path locks and counts the
retry in `jobs.launch_retries`, up to `SettingsRegistry::RUN_LAUNCH_RETRY_LIMIT`, which is 1. The
worker that later runs it writes "This run started late, because the Tabularr process that was
starting it stopped before the run began, so Tabularr queued the run again." into the task log.
A job whose launcher stops once more fails with "The task did not start, because the Tabularr
process that was starting it stopped before the task began, and it stopped again when Tabularr
tried a second time. Run the task again to start it." A launcher that still runs, or whose mark
cannot be confirmed, leaves the job to the grace above, and so does a job that a version before
schema step 247 claimed.

A worker that was started for a claim that the sweep withdrew finds the job queued or claimed
again. `markClaimedRunning()` changes only a job at `starting`, so the first worker to arrive
runs it and any other leaves it. `TaskWorkerService::executeJob()` asks for that claim before it
writes anything, so a worker that loses it records no start or cancel event, never marks the run
finished, and adds nothing to the run's log. A spawn that reports no pid, as on Windows, records no worker,
so a worker that claimed a script job and handed it to a fresh worker is not taken for that
job's worker after it exits, and the fresh worker records itself.

### A worker another process has the pid of

Every write of `jobs.worker_pid` writes `jobs.worker_start_mark` with it: the claim, the
launcher once it spawned the worker, and the worker when it attaches. `RunWorkerLiveness`
judges the pair as PROCESS_LIFECYCLE.md "Stored processes" describes.

- A worker whose pid another process has is gone. Its run fails at the next sweep with "Its
  worker process is no longer running", or is canceled when a cancel was asked, and its files
  and paths are free at once.
- A worker whose mark cannot be confirmed keeps its run while the run writes to its row. A
  run quiet for `UNCONFIRMED_WORKER_QUIET_SECONDS` fails and says that the app could not
  confirm that its worker still runs.
- Cancel and `JobDeadlineDuty` signal only a confirmed worker. Cancel on an unconfirmed one
  asks the worker to stop, and a second Cancel ends the run.
- Schema step 241 gave every started run with a worker `ProcessIdentity::EARLIER_VERSION_MARK`,
  because the update that ran it stopped the version whose workers those were. Such a run is
  canceled with "The task stopped when the app was updated", and nothing is signaled.

A job reaped at `starting` is `failed`, and it says why. A worker that never reached
`markRunning()` never had a logger, so the one record is whatever the child wrote to
`<data root>/runtime/worker-bootstrap.log`. `WorkerBootstrapLog`, shared by the launcher that
writes it and the reaper that reads it, hands those lines to `WorkerStartFailure`, which
turns them into `error_message`.

`WorkerStartFailure` says the cause plainly when the text is unambiguous and keeps the raw
line when it is not, because a confident wrong summary is worse than a technical right one.
It names a missing runtime, a permissions refusal, an exhausted machine, and a missing
extension. A missing runtime reads "This installation cannot run background tasks: the PHP
runtime they need is missing or cannot be run. Reinstalling the app restores it." A pattern
that can mean more than one thing gets no sentence, which is why `Killed` is left out.

That file holds only pre-boot output. `ConsoleOutput` silences the console sink in every
detached child, because the same records already reach the task log, `index.log`, and
`app.log`, all of which rotate. `RuntimeLogCapper`, a step of [Clean Up Tabularr Data](../site/content/manual/system-tasks/clean-up-tabularr-data.md), caps the file as a
backstop. `App\Core\Process\PhpCliCommand` resolves the interpreter a child runs under, and
its class docblock says why an empty `PHP_BINARY` cannot answer which binary is running. On a
Mac, where `frankenphp run` leaves `PHP_BINARY` empty, it asks the kernel for the running
executable through libproc's `proc_pidpath` in `MacProcessPath`, and asks `lsof` only where PHP
has no FFI, because `lsof` reads every open file of the account, and a file on a share whose
server has gone silent holds it, and the worker launch with it, until macOS unmounts the share. On
Windows `PHP_BINARY` is written in the ANSI code page, with a question mark for each letter that
code page lacks, so in a program folder named with such letters it names no file and a worker
could not start. `PhpCliCommand::hostBinary()` then takes the file of the same name in the
program folder's `runtime/frankenphp`, and every spawn and the worker's start banner use it.

## Targets

`BatchTaskAdapter` turns a job's targets into files in the same order for every trigger.

1. `StaleTargetResolver` re-resolves a file target that no longer exists to the live file
   with the same durable identity, through `media_file_events` replacement hops and then the
   file's media item. It never matches by name. It runs for every task whose `#[Task]`
   leaves `resolvesStaleTargets` on, so a later webhook task processes the file an earlier
   one renamed. A target whose row, replacement, or chain end the database does not answer about
   keeps the path it was given, as a target with no row does, because the media item's other
   files could then hold another file than the one the chain names. A plan's target that the task
   says is somewhere else now, through `RelocatesSourcesInterface::relocatedSource()`, keeps its
   path too, because the task knows where the file is and another file of the same item is not
   that file. Accept of a split whose stopped install sent the original to the trash is the case:
   the original's NFO file is often the item's one other live file, and the split would otherwise
   be booked on its row.
2. `TaskTargetExpander` expands a video path into its sidecars for a task that declares
   `resolvesSidecars`. The opposite holds for a task that renames or moves a video and takes its
   sidecars along: it implements `CarriesSidecarsInterface`, and the next step leaves every
   sidecar out of its files, because the video's rename moves the sidecar before the run would
   reach it.
3. `BatchFileDiscoverer` walks the targets, queries the library, or asks the task, as
   [SEARCH_MODE.md](SEARCH_MODE.md) describes. A named file that is not at its path is reported
   as not found, except one the task says is somewhere else now, which stays an item under its own
   path, so its row is the one the run books, and the run checks the file where it is. In a run the
   worker starts, a named file that nothing is at is an item after the files the task took, so the
   item check lists it as a row "File not found", skipped and blocked, while the command line
   names it in the closing line and fails it, as `CommandLineFailedFileTest` holds. Before the run starts, the adapter records
   whether a person, a schedule, or the CLI started it, from the job's origin, because the File
   List Source option's Automatic walks the disk for every other run. The trigger source labels
   the run, so an API call labeled `manual` still walks, and it decides one other thing: a
   subtitle file that a `bazarr` run registers for the first time arrives in the subtitle checks
   from Bazarr rather than from a task, as [SUBTITLE_MANAGER.md](SUBTITLE_MANAGER.md#subtitle-checks)
   describes, which is why the adapter also copies it onto the run options. Every place that says who started a
   run reads the origin too: the Events rows, a notification's Started By, the jobs page, and
   the API's `origin`. A label that differs follows the origin in parentheses. The adapter
   also records the run a retry retries, from the job's `retry_of_job_id`, and the dry run a
   Run for real carries out, from the job's `real_run_of_job_id`, so the start banner says
   which run's File List Source the new run kept. Neither link lives in `options_json`. A run
   whose origin is `read-detailed-retry`, which Read Detailed MediaInfo and Run Again starts on a
   finished run's files that wait for their Detailed MediaInfo, is a person's run that reads each
   such file's Detailed MediaInfo before it acts on the file, as a trigger's run does, and the
   adapter records that on the run options too.

A job with no targets runs only when its options carry `run_all`, which covers every library.
The adapter refuses any other, so `TaskDefinition::needsTarget()` names the tasks it runs, and
`POST /api/v1/jobs` and a script trigger refuse such a launch before it is queued, as
[API.md "Launching a task"](API.md#launching-a-task) describes. The scan family's worker
refuses a job with no targets, no `run_all`, and no `library_ids` too, so those two refuse a
scan launch unless its preset or options set one of them, through
`TaskDefinition::optionsGiveScope()`. A title tag scope on a
`run_all` run asks the tags across every library, and the tagged files become the run's whole
scope.

A plan-driven task takes a third input beside targets and options. Its `#[Task]` names a
`planClass` implementing `PlanInterface`, whose `fromArray()` validates untrusted JSON.
`TaskHandler` validates the plan once at launch and stores it, so an invalid plan never creates a job.
Each entry is a row of `job_plan_entries` with its place in the plan, its path, and the folder a move or
a copy puts its file into, each in the spelling the run compares paths by, and `job_inputs.plan_json`
holds the rest of the plan. `TaskJob::plan()` reads the whole plan with its entries back in their order
when it is first asked for, decodes it once, and keeps the array, for a task whose plan is small. A list
that shows what a plan says of the whole run asks `planChoices()`, which reads the plans of every listed
run without their entries in one query. A plan with no explicit targets supplies them. In the
worker, the registry is seeded with each entry's own path, so the task can say where a planned
file is now, then each entry's path is re-resolved through `StaleTargetResolver`, except one the
task says it knows the place of, and the registry is seeded again with the resolved paths, where
`processItem()` finds its entry by the file's real path. A task
with `requiresPlan` cannot launch without one and never appears in the Run Task modal.

A plan class that implements `PlanReadInPagesInterface`, which `MovePlan` and `CopyPlan` do, is read in
pages, so a move or a copy of 200,000 files never holds its plan whole. Its worker is given the plan without its entries, and
`BatchTaskAdapter` seeds `TaskPlanRegistry::initializeInPages()` with a `PlanEntriesInRows`, which reads
the entries 2,000 at a time in the order of their path. The run's named files are the plan's paths a page
at a time, each page re-resolved as a whole plan's paths are, and the registry looks up each file's entry
in the page that starts at its path, because the run works its files in that order. A task reads the rest
of the plan through `TaskPlanRegistry::index()`, a `PlanEntryIndex` that gives the entries in or below a
folder, the entries that go into a folder, and every entry a page at a time, and answers the same from a
plan held whole, as a test or the command line launches one. Move Files works out the folders it moves
whole, the files it tells Sonarr, Radarr, and the media servers about, the `.plexmatch` it carries, the
names it fits, and the files it leaves behind from those pages, and writes down only the names it fitted.
The end of its run gives the changes it tells about as `PathChanges`: the folders it moved whole, and the
files of folders it moved in part a page of the plan at a time. The media servers are sent one request for
each folder whatever page its files were in, and ask the plan's entries that go into a folder whether a file
there came with the move, and Sonarr and Radarr rescan each title once across the pages, so every server and
manager is sent what it is sent for a plan held whole.
`StoppedMoveTitles` reads a stopped move's plan the same way, because the background runner asks it. Copy
Files reads the names it fits from the entries that go into the copy's folder, the files a video never
takes along from the entries in its folder, and tells the copies it made a page of the plan at a time.
Rename Files, Import Files, Upload Files, Upload Subtitles, Edit Tracks, the subtitle tasks, and Accept
Staged Output read their plan whole from the rows until a large plan of one of them is measured.

The dialogs of Move Files and Copy Files write the entries of a move or a copy of whole folders a page at a time into
`PlanEntryDraft`, a temporary table of its request's own database connection, asks each page whether a
destination is taken or not answering, asks the draft whether two files go to one path, and launches
with the plan without its entries, `plan_from_draft`, and its folders as the run's list. `createJob()`
gives the run the draft's rows in the transaction that inserts it. A retry of such a run copies its rows
into the draft the same way, and so does Run for Real of such a dry run. Retry Failed Files, Retry Blocked
Files, Retry Deferred Files, Read Detailed MediaInfo and Retry, and Run for Real on the files a dry run
found copy only the rows of the files they run on, picked in SQL by the key of each file's path
(`PlanEntryDraft::fromRunAt()`), so none of them reads the plan whole. The run of the Undo of Move Files writes the entries it reads from the undone
run's moves as the run's rows, a page of moves at a time, and its plan holds none.
[Move Files](../site/content/manual/manage-tasks/move-files.md), [Copy Files](../site/content/manual/manage-tasks/copy-files.md), [Rename Files](../site/content/manual/manage-tasks/rename-files.md), [Import Files](../site/content/manual/manage-tasks/import-files.md), [Upload Files](../site/content/manual/manage-tasks/upload-files.md), [Upload Subtitles](../site/content/manual/subtitle-tasks/upload-subtitles.md), Rename
Subtitles, and [Accept Staged Output](../site/content/manual/manage-tasks/accept-staged-output.md) require a plan. [Edit Tracks](../site/content/manual/edit-tasks/edit-tracks.md) and the other subtitle tasks
accept one, which Edit Subtitles authors. A planner that has no confident plan
for a file skips it with a reason rather than guessing.

A delayed launch of Edit Tracks with presets, such as a Bazarr trigger's, plans its files when
the run starts rather than at the call, so a video that lands in a named folder during the wait
is planned and a file that changes during it is planned from its tracks then. The launch runs the
checks that need no plan and keeps the presets, the IDs of the files it named, and whether it walks
its folders on the job under `TrackEditPlanAtStart::OPTION`. `BatchTaskAdapter` asks a processor
that implements `PlansAtRunStartInterface` for the plan when the job carries none, and a refusal
only the plan finds fails the run with its reason, which the task log and the Tasks page show.

An Edit Tracks plan made from a fast MediaInfo read carries `fast_read` on its entry, and the
worker never applies such an entry, because a detailed read can change the track it names.
docs/MEDIAINFO_PARSE_SPEED.md "Tasks that need Detailed MediaInfo" has the rule.

### A task over a share that does not answer

A task waits for the folders its targets live on before it touches them, and says which one
it waits for. `TaskWorkerService` marks the job running, writes "Worker started", and then
asks `TaskTargetWait` before the task's `validate()`, which is the task's first touch of a
target. A folder silent for `SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS` puts "Waiting for
/media/Movies to answer, silent for 2 minutes." on the job and one notice in its log, the wait
goes on, and "Every folder answered. The task goes on." follows when it answers. On a Mac, a
share or a protected folder adds `PathAnswerWait::promptSuffix()`, which says macOS may be
asking on the Mac's screen and that a share that is not answering looks the same. Stop ends the worker's session, the probe's child with it.

A scan-family task is not held here. The scan asks the same folders itself through
`LibraryRootWait` and goes on without its silent folders once their silences add up to
`SettingsRegistry::SCAN_SILENT_FOLDER_LIMIT_SECONDS`, which a wait here would defeat. A scan
of folders inside its libraries that opened none of them completes at warning level with its
"Nothing to scan" sentence rather than failing, so it raises no failed-task alert. A scan
whose every path was left out because its server stayed silent ends the same way, whether it
named a title folder or a library path, because the storage did not answer, which the Status
page's checks report. A scan named at a library path itself that opens nothing for any other
reason fails, as a whole-library scan does.

`TaskTargetWait` asks about the library folder or work folder holding each target, plus the
first target itself, rather than every file, because one launch can name thousands of files
on one share. `PathAnswerWait` does the waiting for it and for the scan's `LibraryRootWait`.

A share that stops answering after the task has started on its files is noticed by the
background runner, because the worker waits in that file's call and cannot write.
`TaskStallDuty` reads the running jobs every 3 s. A job whose worker has written nothing for
`PATH_ANSWER_PATIENCE_SECONDS`, and whose folder from `TaskWaitFolders::forJob()` has not
answered an open from a child of the duty's own `PathAnswerPoller` for as long, which on Linux
also asks the folder's server through `PathAnswerChild::POSIX_FOLDER_AND_SERVER_SCRIPT` because
an SMB client answers the open from its cache, gets
"Waiting for /media/Movies to answer, silent for 1 minute." on its row and one notice in
`app.log`. A slow file on a share that answers leaves its folder answering at once, so a slow
task is never called waiting. "Every folder answered. The task goes on." follows when the
folder answers before the worker writes again, and the worker's next write replaces either
line. The duty never touches `updated_at`, which stays the worker's last write. It reads a job's list a
path at a time through `TaskJob::eachTargetPath()`, out of slices of 1 MB of the stored text, so a list as
long as a move of 200,000 files never passes whole through the runner's 128 MB, which it once used up at
each start beside such a move. SQLite's `json_each()` is not used there, because it parses the whole list
first, which took the runner to 234 MB.

A run's card on the Task Dashboard tells a working run from a stuck one through
`RunWorkerPulseDuty`, which reads every running job each `RUN_WORKER_PULSE_SECONDS` and
publishes one `task.worker` event for it. `RunWorkerPulse` calls the worker `gone` when
`ProcessIdentity::presence()` says its process no longer runs, `stopped` when Linux reports
the process stopped, as by SIGSTOP, and `silent` when the job has written nothing for
`RUN_WORKER_SILENT_LIMIT_SECONDS`, and `working` otherwise. The job's last write is the later
of its `updated_at` and the mtime of `<runtime dir>/live/job-<id>.active`, which
`LiveLogSink::markActive()` touches for every log line the worker logs, debug lines included,
at most every `RUN_WORKER_ACTIVITY_MARK_SECONDS`, so a run whose line stays the same still
shows that it works. The card's note says the run is still working while the pulse is
`working`, and says it may be stuck only for the other three. The silent limit of 15 minutes
is more than twice the longest quiet stretch measured in a working run, the six-minute vacuum
of Optimize Databases, while one request waits at most `HTTP_TIMEOUT_SECONDS`. The duty only
reads, and it ends no run, which the reaping in `RunWorkerLiveness` still does. A card leaves
Active Now only on a `task.progress` event with a terminal status, so `ClosingRunUpdate`
publishes one with the state the row ended in for a run its worker did not end. A canceled
run's update carries the last line the run wrote, such as how far a purge got, because the reason
the cancel records names the worker process and is for the log, and the cancel's own update in
`TaskLifecycleService::cancel()` carries the same line. The reaper in
`TaskJobLifecycleRepository::reconcileOrphanedActiveJobs()` calls it in the write that ends the
run, so a run that no runner watched, such as one reaped by the first request after a restart,
leaves Active Now too. Each pass of the duty calls it again for every run that ended since the
pass before it, which `TaskJobRepository::runsEndedSince()` reads from `finished_at` through
`idx_jobs_finished`, and for every run it pulsed that has ended since. That covers an update the
hub did not take and an end event the page missed while it stayed connected, and a run shorter
than one pass, which the duty never pulsed, is closed by the first of the two. The first pass
looks back one pulse, so a run that ended while the background runner started is closed too, and
a pass closes at most 500 runs, the newest first. A run can therefore get its final update
twice, which changes nothing on the card, and `desktop-notify.js` announces each job and status
once.
`TaskWaitFolders` names the folders a job's targets live in, and the folders the trash lives in
for a task whose definition sets `readsTrash`, as [Clean Up Tabularr Data](../site/content/manual/system-tasks/clean-up-tabularr-data.md) and [Measure Folder Sizes](../site/content/manual/system-tasks/measure-folder-sizes.md) do,
because they walk the trash with no target naming it.

A MediaInfo read that hits its time limit is read again once its folder answers, and the
unreadable verdict needs two timeouts in a row after each of which the folder answered at
once. `MediaInfoService::readAgainAfterTimeout()` asks the folder through `PathAnswerWait`,
so a silent share is waited for and logged rather than written off. A timeout in a pool
worker is read again after the pool finishes. A file whose folder goes silent on each of
three reads fails for that run with no verdict, so the next scan reads it again.

Scan tasks default to no run time limit. Their monitor records the effective library scope and
the applied PHP worker memory limit at execution. Explicit paths override the library
selector. Older runs infer scope from current library roots and label memory as requested.

## Time limits

`TaskDeadline` owns elapsed time limits for every task. A value of zero means no limit,
and both clocks read `AwakeClock`. The batch mode never changes either limit.

| Limit | Default | Clock |
|---|---|---|
| Time limit per file | 3600 seconds for user tasks, 7200 for [Check Video Integrity](../site/content/manual/check-tasks/check-video-integrity.md), and 14,400 for [Record File Checksums](../site/content/manual/check-tasks/record-file-checksums.md) and [Check Files Against Checksums](../site/content/manual/check-tasks/check-files-against-checksums.md) | Starts before `beforeItem()` and ends after `afterItem()` in the per-file `finally`. It includes claim waits and excludes pacing. |
| Time limit per run | Zero for user tasks, and each system task declares its own value | Starts at `BatchProcessor::run()` or immediately before a system task executes. It includes discovery and pacing. |

`CommandRunner` receives the earlier active deadline through the Core `CommandDeadline`
port. A smaller command-specific limit still applies. Commands started between files have
no file budget. A system task's commands share its run budget throughout execution.

The engine sleeps `delay_seconds` between processed files, before starting the next file clock.
The first processed file has no delay. Skipped files add no delay, and the run time left
caps each pause. A mutation claim waits no longer than the active time left.

PHP work finishes its current unit before the engine checks the deadline. A successful
file keeps its outcome even when it finishes just past its limit. A failure counts as a stop only
when it says that a stop ended the work, never because the clock has passed a limit. What ends the
work puts a `WorkStop` on its failure: `CommandRunner` for a command it did not start or ended
because the time had passed, `FileMutationClaim` for a wait the limit cut short, and
`FileChecksumReader` for a read whose own check answered. `WorkStops::in()` looks for that mark along
the chain of causes, so code that words a command's failure anew keeps it with `withCause()`, which
`CommandFailureKeepsItsCauseTest` holds. A file whose failure carries `FileStop` records `Failed`
with the limit's reason, "Stopped after 1 hour, the time limit per file.", and the next file runs. A
file whose failure carries `RunStop::TimeLimit` is
`Skipped` with `FileReport::REASON_RUN_TIME_LIMIT_STOPPED`, "Stopped at the time limit per run",
and its failure is logged at Info rather than at its own level, because the next run does its work
from the start and an Error would make an Events page row for a stop the limit asked for. A file
that an earlier step of the same work had already replaced on disk is a changed one instead, whether
the limit or a Stop ended the later step. It reads `FileReport::CHANGED_BEFORE_RUN_TIME_LIMIT`,
"Changed, but not finished before the time limit per run", or `CHANGED_BEFORE_CANCEL`, it counts with
the files the run modified, and the version it was given stays recorded. It gets no run history, so
the next run takes it again. Every other failure, and every exception, keeps its own result, cause, and level, whatever the clock says.
Every stopped file's normal `finally` releases the claim, closes capture, and discards incomplete
output. `AbstractBatchProcessor::processBatch()` decides this for every batch task.

A run limit prevents any further file from starting. Files not reached are `Skipped` with
`FileReport::REASON_RUN_TIME_LIMIT`, including files in later batches, and they and the file the
limit stopped count as not reached. Finalization still
runs, persists the counts, and ends the job as `JobLifecycle::Failed`. Its closing sentence
names the duration, the limit, the files the run went through, the skipped and the failed ones too,
and what it did, in the task's own words, as "Stopped after 1 minute, the time limit per run, after
going through 47 of 247 files, and 3 files were modified." TASK_OUTCOMES.md "Result sentence" has
each shape of it. A run fails this way only when the
limit stopped or skipped a file, which `TaskDeadline::markRunLimitApplied()` records. Such a run
did not reach every file, so `BatchTaskAdapter` and `BatchTaskCliExecutor` leave its Process files
step unended, through `BatchTaskFinalizer::stoppedAtTheRunTimeLimit()`, as for a run that read a
Stop, and the Task Monitor shows the step failed, as the run is, and Finish not reached. A
clock that passes during the last file's install or the teardown stops nothing, and the run
completes. A system task that fails after its limit passed reports the limit, and one that
succeeds keeps its outcome.

A system task whose next run goes on from the place this one reached ends a run its limit stopped
as `JobLifecycle::Canceled` rather than `Failed`, through `TaskDeadline::runLimitStop()`, because
nothing it did is lost and nothing is wrong. Its line says what the run did and that the next run
goes on, such as "Rebuild File Added Dates stopped at its time limit of 30 minutes after the File
Added date of 153,110 files changed, and the next run goes on from there." These are Rebuild File
Added Dates, Rebuild Episode Matches, Save Posters, Fetch Other Orders, Record Trash Moves, Mark New
Subtitles as Checked, Restore Watch History After Renames, and Find Unrecorded Trash Files when it
records or deletes. Each keeps what it did not reach owed or waiting, so its next run takes only
that. Find Unrecorded Trash Files reads its limit only once a run that records or deletes has handled
a file, because listing a large trash can take longer than the limit, and a run that stopped before
its first file would leave its next run at the same place. Every other system task starts over at its next run, so `TaskDeadline::runLimitFailure()`
ends its run as Failed with "Stopped after 30 minutes, the time limit per run."

`AwakeClock` is the time this machine has been awake, the same reading in every process. A
clock set forward or back does not move it, and neither does the machine's sleep. `hrtime()` leaves
sleep out on Linux and macOS and counts it on Windows, 121 s over a hibernation of 120 s, so Windows
reads its unbiased interrupt time. A reading of it is never compared with one of `hrtime()` or of
`SystemMonotonicClock`, which every other duration uses and which count a Windows machine's sleep.

A task never reads a time-limit option or calls `set_time_limit()`. The engine begins,
checks, and ends the deadline. System tasks with checkpoints check between libraries,
databases, housekeeping steps, tag reconciliation stages, or tool packages. Scans and
Read Missing MediaInfo and Re-read MediaInfo have no default run limit because their duration
grows with the library. Their command and stall limits remain active. [Install Update](../site/content/manual/system-tasks/install-update.md)
checks before the installer launch and clears its deadline before starting the installer.

The worker binds `TaskDeadline` to its job and stores the earlier active deadline in
`jobs.deadline_clock`, as a reading of that clock. `jobs.deadline_reason` stores the resolved
duration and scope in the same write. A run with both limits at zero writes nothing.

The stored deadline is never earlier than the true one, and a file deadline is stored with
`TASK_DEADLINE_PUBLISH_HEADROOM_SECONDS` of headroom, 300 seconds by default. A file that
starts inside that window reuses the stored value, so a fast task writes about once per
window rather than twice per file. A committed write costs a median of 0.748 ms on a copy of
a large library, and a finder task spends about 0.8 ms per file. The stored file deadline is
withdrawn when it comes within the headroom at a file's end, and after every batch of more
than one file, because the engine work after such a batch grows with it. The backstop compares
the stored reading with its own, so a first time sync after boot, a clock set by hand, or a
suspended machine stops no run.

`JobDeadlineDuty` checks every 60 seconds for running jobs more than
`TASK_TIME_LIMIT_BACKSTOP_GRACE_SECONDS` past their deadline. The grace defaults to
300 seconds. It stores a stop request on the run in a write that changes the row only while the
run is still going with the worker and the limit it read, signals only a worker it confirms by
its start mark and only after that write changed the row, as "Stop" above says, leaves gone and
unconfirmed workers to orphan reconciliation, fails the job with the recorded limit reason and
marks unresolved files skipped. Windows termination goes through `WindowsProcessTree`, which
ends the worker's whole tree through kernel32 and starts `taskkill /T /F` only where FFI
cannot reach kernel32. POSIX workers
lead their own session and process group. Termination signals the group, then every process
still in the session, because GNU `timeout`, which wraps each MediaInfo read on Linux, puts
its command in a group of its own. A Mac wraps it in `PosixTimeout`'s `perl` watchdog
instead, because macOS 15 has no `timeout`, and the watchdog leaves the worker's group and
starts its command in a group of its own in the same way.
`SessionMembers` reads the session from `/proc`, and on a Mac from `ps` and `getsid()`.

Limits that wait for something else or detect a stall keep their own controls. Their UI
labels name the wait, idle, or stall condition. The File Lock Wait setting remains
`tasks.file_lock_timeout_seconds`.

## Unreadable sources

No task that writes a new media file keeps one made after a read error of its input. FFmpeg ends with 0
on a read error, mkvmerge with 0 or 1, and their output plays and is too short.

| What says it | Covers | Read by |
|---|---|---|
| A line of the tool | Every read error of FFmpeg. mkvmerge on an MP4, and on an MKV when it stops | `UnreadInput` |
| The video frames the source states and the output holds | An unreadable area of an MKV that mkvmerge skips, with exit code 0 and no line | `UnreadSource` |
| The video length an AVI states and the output holds | An AVI, whose video ends at the error while its audio goes on | `UnreadSource` |
| The video frames the index of an MP4, M4V, or MOV states and the MKV made of it holds | The end of an H.265 video that mkvmerge leaves out, though the source can be read | `Mp4VideoEnd` |

- The frames are those mkvmerge counted as it wrote the source, and counts again for the output, so
  nothing is read twice. A count of another program, or one older than its file, is not compared. The
  audio decides only where an output has no video. PCM is not compared, because mkvmerge 103 writes it in
  other frames than 92, and neither are VC-1 and Dirac, of which no file was there to compare. Apart from
  PCM, 4,600 tracks of 70 files gave one count through mkvmerge 31, 52, 74, 92, and 103.
- A Join adds the counts of its parts.
- mkvmerge names damage it reads past with "Resyncing". The loss is the source's own, so it passes.
- `--ignore-errors` of `bin/run.php` keeps what a tool wrote, as it does for a failed tool.
- Repair Files Missing Audio or Video and Repair Duration Mismatch keep what could be read. Their
  `remux(isRepair: true)` answers what is missing, and `UnreadPart` adds it to the file's report.

mkvmerge 92 leaves out an H.265 video from its last keyframe on where a subtitle or audio track of the same MP4, M4V, or
MOV ends before that keyframe. It lost 191 of 1,440 frames of a file whose text ended at 33 of 60 seconds,
and nothing of an MKV, a TS, or a video in H.264, MPEG-4, AV1, or VP9. Measured on a lab guest on 2026-12-23.

- `Mp4VideoFrames` counts the frames in the tables of the MP4, and in its fragments, so no file is read
  whole. `Mp4VideoEnd` compares them with those mkvmerge states of its output.
- A video that lacks frames is read again by itself, which mkvmerge does whole, into a second MKV that takes
  every other track, the chapters, the tags, and the attachments from the first. The video starts there
  at the time the first MKV has it, because mkvmerge starts a file it reads at its own first frame, so
  without that time the picture would move against the sound.
- Where frames are missing after that too, the file fails with how many, and the original stays. An MP4
  whose edit list plays several parts of its video has fewer frames in an MKV on purpose, so the lengths
  decide there.
- `MkvMergeProcessor`, `SubtitleEmbedderUsingMkvMerge`, and `PartJoiner` ask it, which are the three
  writers that give mkvmerge a file other than an MKV and put the result in its place. A Join whose
  frames are missing is made again from an MKV of each such part.

Not found: a hole in an MKV that another program than mkvmerge wrote, one in an AVI that a Join
appends, and a hole in a stream no tool reads to its end.

## Task options

A run's options arrive in tiers, and a later tier only overrides the ones below it:

1. the engine baseline, the `CliOptions` property initializers
2. the master defaults in `app_settings`, `tasks.default_*`, applied at hydration
3. the task's `#[Task(defaults: …)]`
4. preset options
5. per-run options, from the Run Task panel, the API, a trigger, or the CLI
   `--option key=value`

Finished Output is the one option whose tiers 2 and 3 do not simply override each other. The stricter
of the setting and the task's own value holds, where `always-wait` is stricter than
`wait-when-unsure`, and that than `install`, because a person who chose Always Wait in Safety is told
that every new version waits. `FinishedOutput::underSetting()` decides it, and `TaskOptionApplier`,
the panel through `MasterOptions::resolveDefaults()`, and the notes of the dialogs all read the
defaults through it. Tiers 4 and 5 still win. Run Task, the API, and a preset send every value the
panel shows, so `TaskHandler::launch()` and `TaskPresetEditor` leave out a Finished Output that equals
the default of that moment through `FinishedOutput::withoutDefault()`, and the run or the preset
follows the setting. A run started again compares its value with the default its first run recorded,
through `RepeatedRunOptions`.

The CLI refuses an `--option` key the task does not declare, and nothing runs. The panel,
the API, and a trigger drop such a key with a warning instead, through
`LaunchOptionSanitizer`, because a form posts every field. `--dry-run` asks for a preview, in
any position on the command line, and `--option dry_run=true` is refused with the flag to use.
A system task that declares no `dry_run` refuses `--dry-run`, and one that declares it takes the
flag as its option. Every other flag is its option key with dashes, so `--delay-seconds` sets
`delay_seconds`, and the help names the command that starts `bin/run.php` on that copy of the
app, through `ScriptCommand`.

`TaskOptionArgParser` reads each `--option` value by the type the task declares for its key,
which `LaunchOptionSanitizer::valueShapes()` gives. A list option takes a JSON list or the
comma shorthand `en,eng`. A text option takes the value as written, so JSON such as
`upgrades_json` stays text. A checkbox or number takes a JSON scalar.

An explicit CLI flag beats all five through `cliOverrides`, for the run the command line started and
for no other. `bin/run.php` takes the runs that wait in the queue after a system task it ran, and
`RunOptions::beginRun()` rebuilds the whole stack at every job boundary, so such a run keeps its own
folders, files, and options. Only the options that describe the process reach it, which
`OptionSpec::$ofProcess` marks: `silent`, `debug`, `errors-only`, `show-progress`, and `formatting`
say what the console shows, and `defines` names the database file. What a program in `bin/` sets for
itself at its start, as `bin/task-worker.php` sets `formatting`, holds for every run it takes.

Write to Log File is read before the rest, because it decides where the run's first line goes.
`RunLogFile::isWritten()` answers it as the run's log scope opens, and [LOGGING.md](LOGGING.md#the-logger) has what a
run with the option off still keeps.

`App\Config\Cli\RunOptions` owns tiers 1 to 5 and the `cliOverrides` that outrank them. It
is the object to inject when a task or service needs to read a master option, and it is read
live rather than latched in a constructor, because one worker drains many jobs.

Two channels carry the options, and both are needed. `RunOptions::setScriptDefaults()`
applies only the master keys, meaning those `OptionSpecRegistry` knows, and ignores the
rest. `TaskRunOptions` carries the full merged map and is the only way a task-specific key
reaches a task. `TaskOptionApplier` is the one place that knows this.

A job's `options_json` holds every option the run resolved, whichever way it started, and the
task monitor's Run Info panel reads it. A launch stores every field the panel posts. A
command-line batch run stores `TaskOptionApplier::resolvedOptions()`, which applies tiers 2, 3,
and 5 and the flags in the same order, and records `defaultsInEffect()` in `job_settings` as
`BatchTaskAdapter` does, so the panel compares each value with the default it replaced. A
command-line system task stores its defaults under the sanitized `--option` values, the merge
the worker makes from the job.

A task controls which master options its panel shows. `sharedOptions: false` hides the
section, `hiddenSharedOptions` drops single keys, and `acceptedSharedOptions` names the keys a
task honors with the section off, as the plan-driven file operations do for
`check_file_use`. The panel and `GET /api/v1/tasks` list a shared option only where the task
reads it, so a launch, a preset, or a trigger that names another is refused or dropped as any
undeclared key is. Finished Output appears only for a task that declares `stagesOutput`,
Update Filename Version Tag only for a task that mutates files and can install a rewritten one,
and Remove Temporary Tracks only for a task of `MasterOptions::TEMP_TRACK_TASKS`.
`MasterOptionsReadTest` holds both to the code each task reaches.
File List Source, `file_source`, sits under Advanced for every task with the section, and a
task that provides its own files has the section off, because it never searches.

Skip Files in Use, `check_file_use`, and Skip Processed Files, `skip_processed`, take their
value in each task from what the task does to files, as `TaskDefinition::effect()` reads it
from the declarations. A task that writes, moves, or deletes a file declares no
`check_file_use`, so it follows `tasks.default_check_file_use`, which is on for a new install,
or declares `true`, because a file another program is still writing or playing is the case
that corrupts. A task that writes no file, a report or one that changes only a connected app,
declares `check_file_use => false`, because reading a file in use harms nothing, and a file
that a trigger names at its import is still inside the check's two minutes then. A task that
only reports declares `skip_processed => false`, so each run lists every file that matches. A
task that changes files takes its own `skip_processed` or the setting by what a second pass
over a file would do, so no rule holds there. A task that departs from its side is named with
its reason in `RunOptionValuesFollowWhatATaskChangesTest`, which fails for a new task that
takes neither side: the NFO and `.plexmatch` tasks write no media file or subtitle, and Check
Video Integrity decodes the whole file, so it skips a file still arriving and a file it already
checked. Settings → Tasks lists every task that has each of these options and Finished
Output, with the value it runs with and whether the setting or the task sets it, through
`TaskOptionValues`.

`renderOptionFields()` in `app/task-picker-fields` draws the form as two tabs, Task Options for
the task's own options and Run Options for the master options, with the `mode` field as the
Live and Dry Run switch beside them. A task with run options and none of its own still shows
the Task Options tab first, which says so, because without it the run options read as the
task's own, and Edit Tracks' tab points at the presets chosen above the tabs. A task with only
options of its own has no tabs. Both panels
stay in the page and the one not shown is `hidden`, so `collect()` in `app/task-options-editor`
reads every option whichever tab is open. The frame around the preset and the form holds what
a preset keeps, and the target sits outside it. `app/task-run-summary` writes the line that
says what will run, from the schema and the collected values alone.

### Saved options across versions

A preset, a schedule, a trigger, a run, the presets a run kept, and the defaults a run recorded
store their options under the names they were saved with, and each row records the version of
the options in `options_version`, which is `TaskOptionHistory::VERSION` when it was written. No
schema step rewrites them. `SavedTaskOptions` reads every one through what each option declares
it was before, `earlier_keys`, `earlier_values`, and `earlier_defaults`, so a renamed option or
value and a changed default reach every saved set when it is loaded:

| Saved set | Read by | What applies |
|---|---|---|
| A preset | `TaskPresetRepository` when it reads the row | Earlier names, earlier values, and every default changed after its version |
| A schedule's own options | `ScheduledTaskLauncher` when it launches the run | The same, and a kept default only for a schedule with no preset, because its presets hold the options it leaves out |
| A trigger with no preset | `TriggerHookController` when it launches the run | The changed defaults of its version |
| A run in the queue | `TaskJobRepository` and `TaskQueueRepository`, and `QueuedJobGate` writes the run's options at the current version when a worker claims it | The same as a preset |
| A run that started or finished, the presets it kept, and the defaults it recorded | `asRan()` and `recordedDefaults()` | Earlier names and values only, so the Task Monitor shows the values it ran with |
| Retry and Run for Real | `TaskLifecycleService::relaunchOptions()` | The source run's options with every default changed after its version |
| A settings file and a preset string | `SettingsBundleService` and `TaskPresetTransfer` | The version the file gives, and the first version for a file that gives none |

A changed default declares `FOLLOW` or `KEEP`. `FOLLOW` drops an old default that a set saved
before the change holds, because the Run Task panel saves every value it shows, and `KEEP` gives
the old default to a set saved before the change that leaves the option out. A value a person
chose is never changed. A task that changed its own default of a master option declares the old
default in `sharedOptionEarlierDefaults` on its `#[Task]`, which `SavedTaskOptions` reads with that
master option's own declarations for the task alone. Fix Subtitle Files declares Required Extensions
`srt` before version 1 with `FOLLOW`, so a set saved before then that holds `srt` alone takes `srt`
and `vtt`, and one that holds any other list keeps it. `TaskOptionHistory::shown()` takes the declarations out of every schema
the panel, the API, and a settings page read, so only `SavedTaskOptions` sees them.

[CODING_STANDARDS "Task options"](CODING_STANDARDS.md#task-options--three-tiers-one-owner)
holds the full rules, the add-an-option checklist, and the traps.

## Task presets

A preset is a named set of tier 4 options for one task, stored in `task_presets` and owned by
`TaskPresetRepository`.

| Rule | Where it holds |
|---|---|
| A name is unique ignoring case within its task, and two tasks may share one | `idx_task_presets_task_name`, and the refusal on create and rename |
| A preset keeps its task | `TasksController::savePreset()` refuses a task change |
| A preset in use is not deleted | `deletePreset()` names every schedule and trigger from `usageOf()` |
| A copy takes the first free name | `copyName()`, "Name (Copy)" and then "Name (Copy 2)" |
| A built-in is read-only | `updatePreset()` and `deletePreset()` refuse it, and an import skips its name |
| An imported string makes a user preset under a free name | `TaskPresetTransfer::import()` and `freeName()`, "Name" and then "Name (2)" |
| Every preset has a portable ID that never changes | `task_presets.uid` and `idx_task_presets_uid`, written by `TaskPresetUid` on every insert |
| A preset saved with no name is `Preset - <task> - <time>`, and the task's name in it follows a rename of the task | `GeneratedName::newPreset()`, `name_kind`, and `GeneratedNameSync` |

Run Task, the Task Presets settings page, and the schedule dialog edit presets through the
`/ui/tasks/presets/*` endpoints and `app/task-preset-dialog`, which mounts
`app/task-options-editor`. An [Edit Tracks](../site/content/manual/edit-tasks/edit-tracks.md) preset is a recipe, so its editor and its copy
belong to the Tracks Preset Builder. Edit Tracks takes several ordered presets, and every
other task at most one.

A task ships built-in presets through `#[Task(builtInPresets: …)]`, each with a stable kebab
key, a name, a description, and options. `TaskPresetBuiltInSync` writes them on web and
background-runner boot under `task_presets.builtin_key`, as `<task key>:<preset key>`. A
missing one is inserted, a changed one is rewritten in place, and one that leaves the code
loses its key and stays as a user preset, so no schedule or trigger loses its row. A
declaration's `replaces` lists the keys of built-ins it takes the place of: the sync moves
every schedule and trigger link of such a built-in to the declaring one, drops a link that
would then repeat, and deletes the old row, because its choices live on in its successor. A
settings bundle that names a replaced key finds the successor through
`TaskPresetReferences`. A user preset of the built-in's task holding its name takes a suffix
such as `(2)`.
`BuiltInPresetContractTest` holds every declaration to its task through
`TaskPresetOptionsValidator`, which checks each option key and value type without coercing, and refuses
an option whose field declares `TaskPresetOptionsValidator::OF_ONE_RUN`, such as the run Undo Lock names. A
settings bundle carries no built-ins. A launch and a preset sent to `/api/v1` come as JSON too, so
`V1TaskOptions` refuses through `valueProblems()` a value its type does not take, where
`LaunchOptionSanitizer` would read `"dry_run": "y"` as false.

Every preset menu draws a preset through `TaskPresetMenuOption`, or `app/task-preset-menu` in
the browser: built-ins first under a Built-in heading with a lock, and each preset's
description as a second line. A menu that lists presets of more than one task groups them by
task. A built-in opens read-only, with Duplicate.

`TaskPresetTransfer` moves one preset between installs as a JSON string with `format`
`task-preset`, `version` 5, `task_key`, `task`, `name`, `description`, `options`, and
`options_version`, which the import reads the options through as [Saved options across
versions](#saved-options-across-versions) says. Copy JSON
on the Task Presets settings page and in the preset editor exports it, and Import Preset reads it. An
import refuses another format, a newer version, or a task key this install lacks. A version 1 string
is read under the option keys schema step 238 renamed. A string older than version 3 comes from
before seven tasks turned their extra work off by default, so each such option it leaves out arrives
on, through `V326TaskDefaultsMatchTheirNames::options()`, as schema step V326 holds it in a stored preset. A string older than version 4 comes from before
Write to Log File decided for a run, so a preset of one of the 15 tasks whose default was off arrives
with the option on, through `V337SavedRunsWriteTheirLogFile::options()`. A string older than version
5 holds the Auto-accept Output switch, which Finished Output reads as its earlier name. A name
Tabularr made from the task's name, under the name the task has now or had before, is saved with the
task's name here, and stays one Tabularr made unless another preset holds it. It lists and
drops the options `TaskPresetOptionsValidator` refuses, and passes the rest through
`LaunchOptionSanitizer`. A library, a connection, or a rename preset travels by name under
`references`, through `TaskOptionReferences`. An import that finds none of what an option names is
refused, and one that finds some lists what it goes without. A row ID in an option is refused. The preview shows the names. An Edit Tracks recipe goes through its own parser and takes new rule
IDs, as a copy does, and a recipe the parser refuses refuses the import. A settings bundle
stays the way to move every preset at once.

A settings bundle matches presets on their `uid` rather than their row ID, which is local to
one installation. Its schedule and trigger rows refer to a built-in by `builtin_key` and to a
user preset by `uid`, with the name as the fallback, through `TaskPresetReferences`. A preset
matched on its `uid` keeps its local name, so a rename survives restoring an older bundle. Options name
what their row IDs are, as [SETTINGS.md "What a file names"](SETTINGS.md#what-a-file-names) says. The
JSON string carries no `uid`, so its import is always a copy.

A trigger is a stored launch of one task with its presets, fired by the app that holds its
URL. Its presets are its only options. [API.md "Firing a trigger"](API.md#firing-a-trigger-at-hookstriggersuid)
describes the endpoint, its tokens, and its receipts.

## Staged output

A live run of a task that declares `stagesOutput` can hold each successful output for
approval instead of installing it. The output is staged: it waits beside its original until
the user accepts it, which installs it, or rejects it, which moves it to the trash or deletes
it. It is a master option
on a live run, Finished Output, `finished_output`, and not a third run mode, so a dry run still
writes nothing. `FinishedOutput` holds its three values:

| Value | What a verified output does |
|---|---|
| `install` | Takes the original's place at once |
| `always-wait` | Waits in Staged Files until a person accepts or rejects it |
| `wait-when-unsure` | Takes the original's place unless the task is unsure of it by its own measure, and then waits with a review reason that says why |

The setting stands in Safety on Settings, General, and in Setup's Safety step, where `install` is
named Automatic, because a few tasks make their output wait by themselves. `SafetyChoices::finishedOutput()`
gives both pages the names and effects.

`tasks.default_finished_output` is `install`, because a staged video takes its disk space a second
time until it is accepted, and a scheduled run whose outputs wait installs nothing until a person
comes back. [Split Multi-Episode Files](../site/content/manual/manage-tasks/split-multi-episode-files.md),
[Join Video Parts](../site/content/manual/manage-tasks/join-video-parts.md), and
[Add SRT Tracks from Image-Based Subtitles](../site/content/manual/subtitle-tasks/add-srt-tracks-from-image-based-subtitles.md),
[Convert Image-Based Subtitles to SRT Tracks](../site/content/manual/subtitle-tasks/convert-image-based-subtitles-to-srt-tracks.md), and
[Convert Image-Based Subtitles to SRT Files](../site/content/manual/subtitle-tasks/convert-image-based-subtitles-to-srt-files.md) declare
`always-wait`, and the three that read image-based subtitles hold every output whatever the run says, because Tesseract misreads some cues, and [Fix Audio Sync Delay](../site/content/manual/audio-tasks/fix-audio-sync-delay.md),
[Convert Dolby Vision Profile 7 to 8.1](../site/content/manual/convert-tasks/convert-dolby-vision-profile-7-to-8-1.md),
and [Remove Dolby Vision Layer](../site/content/manual/convert-tasks/remove-dolby-vision-layer.md) declare
`wait-when-unsure`, which gives way to a stricter setting as [Task options](#task-options) says. `AbstractBatchProcessor::holdsOutput()` reads the value, and
`waitsWhenUnsure()` tells a task whether to hold an output it is unsure of, which
`holdWhenUnsure()` does with the clause that says why. `WaitWhenUnsureSentence` writes the review
reason around that clause, the whole sentence the task monitor shows, and takes the clause back out
of it as a sentence of its own for the row of the Staged Files page, which already shows that the
output waits, so a row stored before the page did so reads the same way. Each task's clause starts
with a plain word, because that word gets the capital letter. These tasks have a measure of their own:

| Task | Unsure of |
|---|---|
| Split Multi-Episode Files | A cut at a nearly black screen, at a scene change during a silence, or at the even share of the runtime, or a cut whose black screen or chapter mark lies more than half the search window from where it was expected |
| Join Video Parts | A part a fifth of the longest part or shorter |
| Fix Audio Sync Delay | A delay only one of mkvmerge and MediaInfo reads |
| Convert to MP4 | A subtitle left out, or an ASS or SSA subtitle kept without its styling |
| Clean Subtitle Files, Clean Embedded Subtitles, and Fix Subtitle Files and Fix Embedded Subtitles with Subtitle Cleaning on | A cue the cleaner removed with a score of exactly the Removal Score Threshold, which `SubtitleAdDetector` records as a threshold removal, the extract, clean, and embed workflow carries out in `SubtitleConversionOutcome::$thresholdRemovals`, and `FixPreview` carries out of a fix in its `thresholdRemovals` |
| Convert Dolby Vision Profile 7 to 8.1 | A file whose enhancement layer, which the conversion drops, is full, as dovi_tool reads the RPUs of the whole video |
| Remove Dolby Vision Layer | A profile 7 file, whose enhancement layer the removal drops |
| Retime Subtitle Files, Retime Embedded Subtitles | A sync against the audio whose match `SpeechCertainty` calls Fairly sure, which `SpeechCheckWords::weakMatch()` words |

Every other task installs under `wait-when-unsure`. Clean Subtitle Files cleans a copy of the
file while its run may hold the output, through `SubtitlesWorkflow::cleanSubtitleCopy()`, and
installs a copy it is sure of as Accept would, and Clean Embedded Subtitles and Fix Embedded
Subtitles embed first and install after their measure, so the hold is set before the install reads it. A hold for a look, such as a split whose subtitle file cannot be cut, holds
under every value. Schema step 343 moved every stored value of the old switch, `auto_accept`, to
`install` or `always-wait` in the setting, presets, schedules, and runs, and the API and the
command line take only the new values.

With Finished Output at `always-wait`, a successful output stays at its temp path in `<source dir>/.tmp/`,
which the scan and the watcher ignore, under a name that starts with a dot and ends in
`.tabularr-part`, which no media server lists, see [MEDIA_SERVERS.md](MEDIA_SERVERS.md#what-each-app-reads-in-a-hidden-folder). Nothing after the install happens: no
`OutputFileReconciler` pass, no Servarr rescan or media server notification, no version tag,
and no `task_file_processed` row. The outcome is `ProcessOutcome::staged()`, and the file's
state is staged.

An edit that changes only the titles, languages, or flags of an MKV never waits, because the file is
edited where it stands and a copy of the whole video would wait for a few kilobytes.
`FinishedOutput::WRITTEN_AT_ONCE` and `UNDO_AT_ONCE` hold the words that say so in the Run Options of
each such task, in the row in Safety, and in the note `StagedOutputNote` writes beside Apply. A task
that only renames, moves, or deletes, and one that writes a file where none was, makes no new version
either. `TaskStagesItsNewVersionsInventoryTest` fails a task that changes files and declares no
`stagesOutput`, unless its list names the task with the reason.

A subtitle file a task takes into the new video, as Embed Subtitles does, is held as
`StagedFile::$embeddedFiles` with an entry that sends it to the trash, and stays beside the video
until Accept. Accept leaves a file that changed since staging where it is and names it, because the
new version does not hold the change. A task may also stage an output for a look whatever Finished Output says,
through `ProcessOutcome::needingALook()`, and the reason shows on the Staged Files page.

| Part | What it does |
|---|---|
| `staged_outputs` | One row per staged original in the main database, because staged output is user work in progress. It holds the run, the original's size and modified time at staging, each output with its probe, the report, and the total bytes. |
| `StagedOutputHolder` | Holds the verified outputs and writes the row. |
| `TempDirectorySweeper`, `EndedOutputTemps`, `OrphanedOutputTempSweeper` | Consult `staged_outputs` before deleting under `.tmp/`, because a staged output outlives its run and the sweep age. |
| [Accept Staged Output](../site/content/manual/manage-tasks/accept-staged-output.md) | A plan-driven user task hidden from the modal, launched by Accept. It checks the original still has its recorded size and modified time, ends every player conversion still reading an output, installs through `StagedOutputInstaller`, which leaves the output waiting when the install fails, places the files staged beside a replacement before the replacement, so a stop between the two leaves the original whole and the next Accept passes over a file an earlier attempt placed, keeps a file staged beside the original at its temp when it cannot be placed, and refuses a file staged beside the original, such as a cover, when a file took its name, the file at its name is gone, or that file changed since staging, saying which: every refusal carries a `StagedInstallRefusal`, so the run's row leads with a sentence of that kind that names no file and the failures box groups by it, and the installer's sentence that names the file is the cause, in the file's details. It writes the original task's processed-file row for a replacement, and for the installed file too when that task declares `outputIsProcessed`, resolves the staging run's file to changed and deletes the row. It carries the staging run's push choices. |
| Reject | Ends every player conversion still reading an output, writes the row to `staged_output_rejections`, keyed by run and file, then moves the outputs to the trash, recording each as a `rejected` copy in `task_trash_copies`. With no trash to move to, it deletes them and keeps no snapshot. With Skip on later runs checked, it writes a `task_processed_files` row with status `rejected`. The staging run's row of the file offers Allow Again while that row stands, which the monitor's `skip_stands` column reads, and a later run's row that passed over the file offers it too. The row's stored report says only "Rejected in Staged Files", and `StagedDecisionReport::shown()` adds ", and skipped on later runs" while `skip_stands` holds, so the words follow the skip as the button does. A decided row also leaves out the ", waiting in Staged Files" a split or a join says while its output waits. Reject with the skip, Allow Again, and Return to Staged Files tell the open monitors of the runs that rejected the file through `StagedOutputNotifier::skipChanged()`, so the button and the words change on those rows without a reload. |
| `StagedOutputReturner` | Return to Staged Files on Settings, Trash, run by [Restore Backup Copy](../site/content/manual/system-tasks/restore-backup-copy.md). It moves every file of the output into a fresh output temp, writes the `staged_outputs` row back, deletes the snapshot and the copies, lifts a skip on later runs, and sets the run's file back to staged. It refuses while a file is gone from the trash, while another output of that task and file waits, and when the original's size or modified time no longer match. A purge does not refuse it, because a staged output finds its original by path. |
| `staged_output_rejections` | The snapshot a return reads. Its foreign key to `jobs` refuses to lose the run, so `JobsPruner` and the bulk delete keep the run while the snapshot lasts. `TrashCopyRepository::delete()` deletes a snapshot once its last copy is gone, whichever of Delete, Empty, or retention removed it, which releases the run. It releases only the outputs of the copies it deletes, because Reject writes the snapshot before it moves the files, and a snapshot with no copy yet belongs to a Reject still moving them. |
| `StagingSkipSet` | Skips a file whose output already waits, "Output is waiting in Staged Files", and a rejected file, "Rejected on <date>, so this task skips it". A task that declares `mutatesFiles` also skips a file whose output from another task waits, "The output of <task> is waiting in Staged Files, so accept or reject it first", with the code `FileReport::CODE_STAGED_BY_OTHER_TASK`, because the changed original is a new file with a new row, so the waiting output would have no original to replace and its own rerun would stage a second row beside it. Accept Staged Output is the one task that changes files and skips no waiting output. None of these skips depends on Skip Processed Files, because the user decided each file by name. The run counts the files each waiting output made it skip, by the task that made it, in `ProcessState::recordWaitingInStagedFiles()`, for its closing sentence, and `TaskFileHistoryRepository::waitingInStagedFilesForJobs()` counts them for its row on the Task Dashboard. |
| `WaitingOutputCheck` | Answers `App\Library\Restore\WaitingOutputs` for the restores, which change an original outside a task run: Restore File Version refuses when an output waits for the file it puts back, for the live version it sets aside, or for a split part it sets aside, and Restore Backup Copy refuses when an output waits for the file its copy replaces. Each refusal names the task and changes nothing. |
| `StagedSizeHealthCheck` | Raises a health issue past `tasks.staged.size_warning_gb`, reading the `bytes` column and never the disk. |

`/staged` is the Staged Files page, reached from its alert in the top bar at any count, which is
its icon alone while nothing waits, from the More Pages menu once the alert folds into it, and from
a run that staged files. A row that an unfinished
Accept run's plan names reads as being accepted, through
`StagedOutputRepository::idsBeingAccepted()`, and Reject and a second Accept leave it alone. A
split's parts install only when every part's final name is free. A row with the reason
`StagedOutputRepository::INSTALL_UNFINISHED` whose own run has not ended is one that run is
putting in place now, so the page shows it with an Installing label through
`StagedOutputRepository::idsBeingInstalled()`. Such a row waits for nobody, so every read that
counts waiting rows leaves it out: `countWaiting()` for the top bar, `waitingSummary()` for the
page's totals, its chips, and its menu of runs, `countsByJob()` for the count of a run on the Task
Dashboard, and `totalBytes()` for the size warning. `waitingPage()` leaves it out of the list and the
pager too, so each number stands over exactly that many rows, and gives it apart with the first page,
which draws it under the heading Being installed now, above the rows under Waiting for approval. A
filter on a task, a run, or a file name narrows both lists, and Needs a look shows no row that is
being installed. Every other row counts, with or without a
review reason, while its run works and after it. `review_reason` is NULL on most rows, so the
condition compares it with `IS NOT`, because an `=` inside a NOT would leave those rows out while
their run works.

A row of the page reads from its first line, as a row of the Task Dashboard's history does: the
file name, with the task, the run, the tags, the review reason, and the report's sentences under
it, then the sizes with their difference, the date, and the four buttons. Every cell starts on the
first line whatever the row's height. The percentage and the bar show only where the exact sizes
differ by more than 1 percent, which `StagedFilesPresenter` decides.

A split or a join that is installed at once writes its row first, through
`StagedOutputHolder::recordBeforeInstall()`, with the reason
`StagedOutputRepository::INSTALL_UNFINISHED`, and deletes it once the install is done. Before
the row is written, `StagedInstallPreparer` brings the row's list of files up to date, so every
file the install moves is named in the row with the path it moves to, and Accept does the same
and writes the list back with `StagedOutputRepository::replaceFiles()` before its first move. A
run stopped partway through the install leaves that row, so the output waits on the Staged Files
page, where Accept puts the rest in place, because `StagedOutputInstaller` passes over every move
already made. Such a row starts to wait when its run ends, although no row changes then, so each
write that ends a started run calls `StagedOutputNotifier::runsEnded()` after it, which publishes
`StagedOutputsChangedEvent` once when the run left such a row and nothing for any other run. A
service that stops ends its runs while the connection to the pages goes down too, so Staged Files and
the top bar's counts also read again when a page's connection opens. A run
whose install succeeds sends no message of its own, so a page that read the list during the install
reads it again when the run's progress names another file or its end, which `staged-files.js` hears. A failed split install that placed nothing deletes the row and discards the parts,
and one that placed a part keeps the row and the parts' temps. A failed join install puts every
move back through `JoinedInstallUndo` and deletes the row, and keeps it only when a move could
not be put back. `idsBeingAccepted()` also names a row with that reason while its run has not
ended, so Accept and Reject leave it to the run that is installing it.

A run that replaces a staged output of the same file, as Run Again with Other Options and Adjust
Cuts with Install at Once start one, writes no such row, because the database holds one staged
output per file and the old one stays until the new one is in place. `replacedByInstall()` then
rejects the old row as replaced, which puts back none of its moves, because the row never
installed and the moves its paths show are the new install's. An install that fails leaves the
person's waiting output and its row as they were.

### Adjusting a staged output

A task that declares `stagesOutput` also declares, in its `#[Task]` attribute's
`stagedAdjustment`, the way its staged output can be adjusted, a `StagedAdjustmentKind`:
`Timeline`, `ChooseItems`, `OpenEditor`, or `None`. `StagedAdjustmentDeclarationTest` fails a
stager that declares nothing, and a script task may not declare one. Split declares the timeline:

```php
stagedAdjustment: new StagedAdjustment(StagedAdjustmentKind::Timeline, [
    'label' => 'Adjust Cuts', 'mark' => 'cut', 'marks' => 'cuts', 'adds' => true, 'keyframes' => true,
]),
```

A `None` declaration names its `reason`, a sentence for a reviewer that says why the output holds
nothing a person could correct, and `StagedAdjustment::problems()` fails a `None` with no reason,
an Open Editor that names an editor Tabularr does not have, and a parameter a kind does not take.

A task may declare a list of adjustments of different kinds, one button each in its order, as
Join Video Parts declares Choose Parts and Trim at the Joins. `TaskDefinition::stagedAdjustments()`
lists them, and `stagedAdjustmentOf()` finds one by its kind. A task with one kind reads as before,
and `StagedAdjustmentDeclarationTest` fails a list that names a kind twice or None beside another.

| Kind | Parameters | Tasks | What a person does |
|---|---|---|---|
| `Timeline` | `label`, `mark`, `marks`, `adds`, `keyframes`, and `removes` | Split Multi-Episode Files, and Join Video Parts with `removes` | Moves, adds, or removes marks on the original's timeline, or with `removes` marks stretches of the output to cut out |
| `ChooseItems` | `label`, `item`, `items`, `orders`, and `kept` and `left`, the lines an item whose box the person changed shows | Add AC3 Track from DTS or TrueHD, Add Stereo AAC Track, Join Video Parts, Remove Audio Tracks, Remove Subtitle Tracks, Remove Audio in Other Languages, Remove Subtitles in Other Languages | Keeps, leaves out, or orders the items the task chose |
| `OpenEditor` | `label`, `editor`, and `step` for Edit Subtitles | Clean Embedded Subtitles, Clean Subtitle Files, Cover Burned-in Subtitles, Fix Subtitle Files, Fix Embedded Subtitles, Retime Subtitle Files, Retime Embedded Subtitles, Add SRT Files from Image-Based Subtitles, and Edit Tracks with the editor `track-editor` | Opens the editor on the original with the staging run's options, and Edit Tracks with its presets and plan. For Add SRT Files from Image-Based Subtitles it opens the Edit step on the waiting SRT file beside its video, whose Apply writes the corrections into that file, as [SUBTITLE_MANAGER.md](SUBTITLE_MANAGER.md) says |
| `None` | `reason` | Every other stager | Run Again with Other Options only |

The data an adjustment opens on travels in the file's report, `FileReport::$adjustment`, so a
staged row and a skipped file carry it with no column of their own. A task of several kinds puts
the data of each kind after the first in the adjustment's `also` list, and
`FileReport::adjustmentOf()` reads the data of one kind. Choose Items reads
`{kind: 'choose-items', items: [{id, label, detail, kept, fixed}]}`, each item named by an ID the
task gave it, `stream:3` for a track and `part:2` for a part. A fixed item stays where it is and
stays kept, as a join's part 1 does, because the joined file takes its place. `ItemsAdjustment`
draws the dialog from the report and runs the task again through `StagedRerun` with a
`ChosenItemsPlan`, which the task declares as its `planClass` and reads through
`TaskPlanRegistry::entryForPath()`. A track removal keeps every track the plan keeps, whatever
its options say, and lists it as kept as the person chose, and a join joins the kept parts in the
plan's order after part 1 and leaves a part out in its folder. Apply refuses a choice that is what
the output already has. A report whose items are what the task takes out of the file, as a track
removal's are, says so with `keeping_all_is_original`, `ItemsAdjustment::KEEPING_ALL_IS_ORIGINAL`,
and there Apply also refuses a choice that keeps every item, which is the original as it is and
which Reject keeps, while every part of a join kept is the whole join. A report whose items are
what the task adds to the file, as the new tracks of Add Stereo AAC Track are, says so with
`keeping_none_is_original`, `ItemsAdjustment::KEEPING_NONE_IS_ORIGINAL`, and there Apply refuses a
choice that keeps no item. The Changes panel of a Choose Items row lists each item
the task left out with Keep This and the item's name, such as Keep This Track, which opens the
dialog with that item checked.

Trim at the Joins opens the Timeline dialog on the joined file that waits, which it plays and
reads keyframes from, with a line at each join from the timeline's `joins`, no mark set, and a Keep
box on each stretch the marks bound. The `joins` count from the start of the file, as the chapters
do, and the dialog's times from the start of the video, so the dialog reads the video's start as it
opens and draws each join that much earlier. Apply sends each stretch left unchecked, in the output's own
time, and `TimelineAdjustment` moves it to the time of the parts joined whole past the stretches
the output already lost, from the timeline's `kept`, joins it with those, from its `trims`, and
runs the join again with the output's parts and every stretch in the `ChosenItemsPlan` entry's
`trims_ms`. `PartJoiner::trim()` cuts them out of the joined file with mkvmerge's split by parts,
each stretch kept starting and ending on the first keyframe at or after its mark, moves the
chapters with them, and `SubtitlePartJoiner::trimmed()` cuts the joined subtitles at the same
times. The marks and `kept` count from the start of the video, while mkvmerge, the chapters, and the
subtitles count from the start of the file, so those take `JoinedParts::keptInFile()`, which adds the
video's start. Choose Parts joins the parts again with no trim, because a stretch marked on one order of
the parts lies elsewhere in another.

`EditorAdjustment` opens Edit Subtitles from a staged row, `GET /partials/subtitles?staged_id=`,
on the original: a subtitle file checked in its folder, or a video with its text tracks checked,
on the declared step, which is Sync to Audio for a retime whose method is against the audio, with
the staging run's own options. The dialog carries the row, and the run its Apply starts names it in
`replaces_staged` with Finished Output `always-wait`, so `StagedReplacement` sends the old output
to the trash once the new one waits beside it, and only for a run of the same task on the same
file. Each step the dialog draws sends the row too, so the sentence beside Apply says the new file
takes the place of the output waiting in Staged Files, in place of where the originals go.
It opens Edit Tracks the same way, `GET /partials/ctx-dialog/edit-tracks?staged_id=`, on the
original video with the presets of the staging run, which `EditDryRunOptions::presetsOf()` finds,
and the run's plan entry for the video, which the dialog lays over the presets as hand edits, so
the tracks show what the output holds. Its Apply posts `replaces_staged` with Finished Output
`always-wait`.

The file menu's Edit, Episode Cuts shows only on a video whose split waits in Staged Files or
whose last run with a timeline skipped it. The menu asks `GET /ui/timeline/offered` when it opens,
so the Media Table reads nothing for it. Split's report holds its timeline: the runtime, the cuts it sent FFmpeg, each cut's
expected place and search window, every black stretch, chapter mark, nearly black screen, and scene
change during a silence found, and the episodes a part may become. Every one of these times counts from
the start of the video, as the cut that is made and the dialog's own times do. FFmpeg's filters count
from the start of the file, which comes first where the sound starts before the video, and FFprobe gives a
chapter mark in the file's own timestamps, so `SplitCutFinder` takes the video's start off each, as
`FfprobeClient::videoTiming()` reads it. The chapters and the subtitle files of a part count from the
start of the file, so they are cut later than the video by as much, at `SplitSegment::startInFile()`.
A cut the task found is sent a thousandth of a second before the keyframe nearest
it, which `SplitCutFinder::keyframeCuts()` reads within 15 seconds of the cut, because the stream
copy starts a part on the first keyframe at or after the time sent, and the timeline carries that
time so the dialog's keyframe line names the keyframe the part starts on. The keyframes come from
`FfprobeClient::keyframeTimes()`, which takes the packets flagged as keyframes, the ones the segment
muxer starts a part on, and counts them from the video stream's start as a read of the stream alone
gives it, which is the time the stream copy compares a cut with. A cut a person set is
sent as set. With Exact Cuts the frames from a cut to the next keyframe are re-encoded by a command
sought to a second before the keyframe they are decoded from, because FFmpeg's seek to the cut itself lands
on the keyframe after it in an MPEG transport stream, TS and M2TS alike, and can in a fragmented MP4.
FFmpeg names the time of the first and the last frame it re-encoded, and `ExactCutter` fails the exact cut
when they are not the frames asked for, so the file is cut on keyframes and its row says so. The start of each
part is read once the part is written, because FFmpeg can leave the first frame out, with every frame up to the
next keyframe, and end with no error, and a part that lacks them fails the same way. So does a part whose end is
not as planned, which `ExactCutter::endsAsPlanned()` reads with it: the frames of the last second before the next cut,
which each `ExactCutPoint` names, and for each audio track a packet as late as the source has one there. The merged
Matroska file of a part has no index, so `MatroskaVideoMerge::merge()` gives the byte its last seconds start at, and
an MP4 part and the source are read by a seek. A part between two keyframes, or after the last one, holds no frame a
copy can start on, so it is re-encoded whole, and `ExactCutPlan` counts its seconds at the cut that starts it. Frames are told apart by their times, so a
VOB or MPG file, and a file whose frames near a cut have none, as an AVI's have not, is cut on keyframes too. The other
tracks are copied between the two cuts, and a subtitle line that runs past the end of its part or stretch is
ended at the cut by FFmpeg's `setts` filter, because mkvmerge starts the next stretch of a trim only where
the longest track of the one before it ends, and the last picture would stand still until then. A line that
runs into a part from before its cut starts at the cut, for as long as it had left, though FFmpeg leaves out a
packet that starts before the cut. In an MP4 the `setts` filter moves it there. In every other file the copy of
the video, which reads the whole file, also writes the subtitle packets to a working file, and
`SubtitleLinesAtCuts` makes the lines at the cuts from it, which `MatroskaVideoMerge` puts into the part. A PGS
line carries no length and leaves the screen with the next packet of its track, so the class draws the one on
the screen at the start of a part there, and writes an empty picture at the cut that ends the part. DVB
subtitles go the same way, drawn by the packets since the last page that starts afresh, as `DvbPagesAtCuts` tells, and
ARIB captions are copied as they are. A split on keyframes gives its parts the same lines: the command that cuts writes
the subtitle packets beside the parts, and `KeyframePartLines` makes a file of the lines of each part that has one
across a cut, counted from the keyframe the part starts on. FFmpeg's segment list names that keyframe a few
hundredths late, so it is looked for in the source. `SplitPartWriter` then copies that part alone once more. A track FFmpeg writes into no Matroska file, such as
teletext, keeps the whole file on keyframes, and `ExactCutTracks` tells it from the streams before anything is
encoded. The first part of an MP4 keeps a sound packet that starts just before zero, which an encoder writes
and the edit list hides only in part. A trim on keyframes writes each stretch to a file of its own with mkvmerge, which then appends them. Told to append
the ranges of one file, mkvmerge counts what it left out up to the end of the last packet it left out, so a subtitle line
that ran over the start of a stretch moved that stretch back by as long as the line had left. `StretchLineEnds` ends the
lines of each stretch where it ends. After a trim's stretches are
joined, `PartJoiner::placesOfStretches()` reads the pictures and the sound around each mark, and a trim whose times
step back there is not kept. A picture that stands
there over 0.15 seconds longer than in the joined file puts an exact trim on keyframes, with the reason in the
row and the mark and the time in the log. The sound's last packet can hold the picture for almost its own
length, measured as 0.03 seconds with AAC and 0.1 with the longest packets of Opus, 0.12 seconds. The chapters
and the subtitle files of the trimmed file are placed by the first picture of each stretch it read, so those
hundredths do not add up over the marks. The chapters and the subtitle files of a later part count from where
the part's own file starts in the join, `JoinedParts::ownStarts()`, which comes before the first picture, where
mkvmerge marks the part, when its video starts after its sound. An exact cut that a time limit or a Stop ends
logs it at Info and starts no keyframe cut, which would be stopped too. A cut with no
keyframe within 15 seconds on one side puts the whole file on keyframes too, as `ExactCutPoint::inRead()`
answers for the run. The dialog's read of the packets near a cut asks the same function about every place in
it, through `TimelineKeyframes::places()`, and the answer's `exact_places` lets the callout say what the run
will do as a cut is dragged, with no other question. A place that read does not tell is read again, from
twice as far and then around the cut itself, exactly as the run reads it. A skip because a cut was found nowhere carries the same timeline, with the cuts it found
where they are and each missing one at its even share.

`SplitCutFinder::find()` looks for each cut by itself, in this order: a black screen, a chapter mark,
a nearly black screen during a silence, and a scene change during a silence. The last two take a
second FFmpeg run over the window, `FaintCutDetector`, which only a window with neither of the first
two gets, and which is left out when the episodes' stored runtimes say the file holds fewer episodes
than its name gives. A nearly black screen that the sound goes on through is no break, because it is
most often a dark scene inside an episode, but in a file with no audio stream, which FFmpeg's list of
streams shows, every nearly black screen is one. `FaintCuts::$silentBlacks` holds those that are
breaks, while `$blacks` holds every one for the timeline. A cut found nowhere is in
`SplitCutPlan::$missing`, and the task cuts there only when Split Evenly When No Break Is Found is on.
`SplitCutPlan::$blacksOverSound` keeps the nearly black screen nearest such a cut that the sound went
on through, which the row of a file left whole names. A search or a read that fails for a cause of its
own goes on with what the others find, and the plan's notes say so. One that a time limit or a Stop
ended makes the plan a failure with that as its cause, so the file ends as stopped and nothing is cut,
because nobody finished looking.

`SplitCutSearch::episodesHeld()` says a file may hold fewer episodes than its name gives only when
two things agree: the file runs less than 0.6 of the runtimes Tabularr stores for its episodes, and
its length is about that of fewer episodes of the series, the median length of the series' files
that hold one episode each, which `SeriesEpisodeLength` reads from the same season when it has at
least three and otherwise from the whole series. Either alone named files that hold every episode
their names give. The row then carries a sentence that says so, and the sentence changes no cut.

`StagedRerun` runs a task again for staged files, for Run Again with Other Options on the Staged
Files page and for Apply in the timeline dialog, `TimelineAdjustment`. It launches the task on the
originals with the options of the run that staged them, and names the rows in the run's
`replaces_staged` option, `TaskJob::REPLACES_STAGED_OPTION`. `StagingSkips` lets those files
through the "Output is waiting in Staged Files" skip, and `StagedReplacement` rejects each old row
once the run has a new output for its file, whether the output waits or is installed at once,
and writes "Replaced by the output of a later run" on the old run's row. A run that fails, is
stopped, or skips the file leaves the old row as it was. A run that names no row, from the Tasks
page or a schedule, replaces the task's row at the file's path whose original's row has ended,
because another program changed the original and the scan gave the file a new row, which the
skip does not know, and `StagedOutputHolder::mayReplace()` asks this only for a task with an output
waiting. A row with the reason
`INSTALL_UNFINISHED` is the one exception: `StagedRerun` rejects it before the launch, which puts
the original back from the trash, because the run reads the original. Apply hands Split its cuts,
in milliseconds, and the episode of each part through the task's `planClass`, `SplitCutsPlan`.

A join stages a `StagedFileRole::Joined` output, which replaces part 1 under the joined name,
the joined subtitles as `JoinedSidecar`, one `Archive` entry per later part and per part's
subtitle, and a `ReplacedPart` entry for part 1 with its trash path. Each archive entry and the
`ReplacedPart` entry keep the file's size and modified time, and the install refuses the whole
row when one changed. The archive entries' kind is `OutputKind::TrashJoined`, so their rows end
as `joined` with their trash paths, which Restore reads. Each file named after part 1, such as
its NFO file, is a `FollowingSidecar` entry with the joined name it takes. The install makes its
moves in the order [FILE_RESTORE.md](FILE_RESTORE.md#a-join-stopped-while-it-installs) gives,
part 1 last, and Accept of a row whose part 1 is already in the trash takes the joined file as
the item under part 1's path, through `AcceptStagedOutput::relocatedSource()`, as it takes a
split's original at its trash path, which
[FILE_RESTORE.md](FILE_RESTORE.md#a-split-stopped-while-it-installs) describes. Reject of a join puts each move back
through `JoinedInstallUndo` before it removes the outputs, so the parts are whole in their folder
again wherever the run stopped. Once the moves of a row are back, Reject asks
`FileTransfer::removeAbandonedCopies()` for each file the install was sending to the trash, which
removes the part-made copy a run left in the trash's `.tmp/` folder when it was ended during a
copy to a trash on another disk.

A split stages each part's cut of a subtitle file of the original, beside it or in its `Subs`
folder, as a
`StagedFileRole::PartSidecar` output after the parts, whose `from_path` names the subtitle it was
cut from, and each subtitle file it cannot cut as an `Archive` entry of kind
`OutputKind::TrashConsumed`, which keeps the file's size and modified time like a join's and goes
to the trash with the original, and stays in the folder when the trash cannot take the original.
The other files named after the original, such as its NFO file and its thumbnail, and the files
of the Jellyfin `.trickplay` folder named exactly after it, are `Archive` entries of kind
`OutputKind::TrashConsumed` too, but with no size or modified time, because a media manager may
write an NFO file again while the split waits, and the install moves the file as it is then and
passes over one that is gone. `SplitCompanionFiles` lists them when the task cuts the file, and
`StagedInstallPreparer` lists them again before the install, so one that arrived while the split
waited goes to the trash with the original too. The install removes the `.trickplay` folder once
it is empty, and a `.trickplay` folder of any other name stays. It also removes each folder below
the original's folder that a subtitle of the original went to the trash from once it is empty,
such as the original's own folder in a `Subs` folder and the `Subs` folder itself, and
`SplitInstallUndo` removes each folder a part's subtitle left empty when Reject takes it back,
such as the part's own folder in a `Subs` folder, which the install made. Before the cut, `SplitSidecarRows` registers
each of these files that has no `media_files` row, so the split's event names it and Restore
brings it back. The install refuses a split whose original
has a subtitle file, beside it or in its `Subs` folder, that no part sidecar and no `Archive` entry names, because that file arrived after the
cut and no part holds its cues. `OutputFileReconciler` registers a part sidecar as its own file
and reports it as an `IndependentAdded` fact that names the file it was cut from, outside the
split's own fact, so the subtitle checks give it that file's row. Restore of the original moves
the video parts aside with the files named for them, as [FILE_RESTORE.md](FILE_RESTORE.md)
says.

A cover of Cover Burned-in Subtitles stages a `StagedFileRole::Beside` entry, a new file beside
the original under a name of its own, whose source size and modified time are those of the file at
that name when it was staged, or none when the name was free, and with Keep Original Subtitle off
an `Archive` entry of kind `OutputKind::Trash` for the subtitle itself. The install refuses the
whole row when the file at a Beside entry's name is not the one that was there, then installs the
entry through `FileInstaller::installBeside()`, which sends the file at the name to the trash and
records it on the item, and sends the subtitle to the trash path the row names through
`FileInstaller::trashOriginal()`, which records it as the original subtitle, so Restore finds each.
Reject moves the new file to the trash and leaves the subtitle and the file at the name as they
were.

Accept writes run history for an output that replaces the original, because the event it writes
is what a Restore follows from the original to the file in its place.


A task whose reason for holding a file for a look is the same for every file, as the tasks that
read image-based subtitles say that Tesseract can misread a cue, declares `reviewReasonForEveryFile`,
and Staged Files shows the reason as the tooltip of the file's Needs a look chip rather than as a
line under the row, because a line that says the same on every row is read by nobody. A reason
about the file itself, such as a split's cut times, stays on the row.
`ReviewReasonForEveryFileInventoryTest` holds the tasks that declare it. Such a task's report says
only what is news on the row, and gives the cue count of each subtitle output as an `OutputCues`
entry of the report, which the Outputs table shows in its Cues column with a note of the cues the
run left out.
## Run Task modal eligibility

The modal is a launch authoring surface rather than a catalog of every registered task. A
task appears only when the modal can express its complete, safe launch using the targets,
options, and presets it owns. `TaskDefinition::isTaskPickerEligible()` is the single rule,
`showInTaskPicker` and not `requiresPlan`, exposed to the browser as `task_picker_eligible`.
Task scope is not part of it. [TASK_CATALOG.md](TASK_CATALOG.md) lists the finders the
modal leaves to the command line. `TaskDefinition::startsFromAnotherApp()` adds the scan tasks,
and is what a trigger and `POST /api/v1/jobs` start. They start nothing else, as
[API.md "Launching a task"](API.md#launching-a-task) says.

- Regular user tasks appear by default.
- A task with `requiresPlan: true` does not appear. Its dedicated dialog authors the
  validated plan, such as a destination and a collision rule, that the generic modal cannot.
- A system task appears when it is a meaningful manual operation against the modal's
  selected paths: the three scan levels, [Get Latest from Media Managers](../site/content/manual/system-tasks/get-latest-from-media-managers.md), the Get Latest tasks of
  the media servers, [Re-read Absolute Numbers](../site/content/manual/system-tasks/re-read-absolute-numbers.md), [Re-read Release Facts](../site/content/manual/system-tasks/re-read-release-facts.md), [Rebuild Music Credits](../site/content/manual/system-tasks/rebuild-music-credits.md),
  [Rebuild Title Metadata](../site/content/manual/system-tasks/rebuild-title-metadata.md), [Sync Title Tags](../site/content/manual/system-tasks/sync-title-tags.md) and [Re-read MediaInfo](../site/content/manual/system-tasks/re-read-mediainfo.md).
- A task whose target is the media table's view declares `targetsTableView`, exposed as
  `targets_table_view`. [Export Table View as CSV](../site/content/manual/export-tasks/export-table-view-as-csv.md)
  is the one. The modal offers it in the Media Table alone, reads its target as This view, and
  launches it with the table's query string in its `view` option and no files or folders.
- A system task that reads no file or folder its launch names declares `fixedTarget`, what
  it covers in words, such as `every trash folder`, exposed as `fixed_target`. The modal
  skips the folder step for it, offers it whatever the selection holds, names that as its
  target, and launches it with no files or folders. `TaskRegistryTest` fails on a Run Task
  system task whose class reads no target and declares none, and on one that reads its
  targets and declares one.
- Internal synchronization, cache, and statistics work, pruning, database optimization, and
  recurring maintenance stay out. They remain registered for schedules and other explicit
  launch surfaces. Optimize Databases is the weekly schedule and the button on the Database
  settings page rather than a follow-on of adding or removing a library.

When adding a task, ask whether a user can make every required decision inside this
modal. If not, set `showInTaskPicker: false`, or declare the required plan, and give the
task its dedicated surface or unattended trigger.

`showInTaskPicker` defaults to `true`, so a task that says nothing ships visible. That is
right for a user task and wrong for most system ones. `TaskRegistryTest` derives the system
tasks from `TaskRegistry` itself and asserts set equality, so a newly registered system task
fails the build until it is listed in `expectedSystemKeys()` and its modal visibility is
recorded in `pickerSystemKeys()`. A fence anchored on a hand-kept copy of the registry only
fails when someone remembers to update the copy.

## Scheduling a task

A person's schedule runs its task unattended and over and over, so the Add Schedule dialog
on the Schedules page offers a task only when the task needs no plan or dialog, and when
running it again is safe. Running it again is safe when the task only reports, or when it acts
only on the files that still need it without counting on Skip Processed Files, which a
schedule's preset can turn off.

Every task answers with `schedulable`, a `Schedulable` case. A user task gives it on its
`#[Task]` attribute and a system task on its `TaskDefinition` in `TaskRegistry::build()`.
`Schedulable::Yes` lets a schedule run the task, and every other case is the reason a person
reads when Tabularr refuses one:

| Case | What the task needs | Examples |
|---|---|---|
| `Yes` | Nothing, so a schedule may run it | Library Scan, Fix Audio Sync Delay, Find Mixed Resolution |
| `NeedsAPlan` | A plan its own dialog writes, such as a destination | Move Files, Rename Files |
| `RemovesPickedFiles` | A person to pick the files it removes | Delete Title, Move to Trash |
| `NeedsAJudgment` | A judgment a person makes about each file | Retime Subtitle Files, Join Video Parts |
| `RepeatsEveryRun` | Nothing, but it redoes the last run's work on every file | Remux, Extract Video, Extract Audio |
| `UndoesAChoice` | A person who means to undo something | Remove .plexmatch Files |
| `OneOffAction` | A reason to run it once | Install Update, Export Support Logs |
| `RepairAfterAChange` | A change a person made, which it follows | Change Media Location, Re-read MediaInfo |
| `StartedByTabularr` | The work Tabularr finds and starts it for | Clean Up After Media Manager Upgrades |
| `NeedsItsDialog` | The choices its own dialog asks for | Restore Backup Copy, Empty Trash |

The answer has no default. `TaskRegistry` refuses to build a built-in task with no answer, and
`TaskScheduleInventoryTest` lists every task's answer by its label, so a new task fails the
build until its answer is listed there. A script task that gives no answer runs on a
schedule, because the person who wrote it decides how it runs.

A task that is safe under its defaults but redoes its work under one option implements
`ScheduleOptionGuard`. Its `scheduleOptionRefusal()` reads the options a schedule runs with,
which are the task's defaults with the presets over them as `TaskLaunchOptions` resolves them
for a launch, so most tasks read the first preset and Edit Tracks reads every recipe of its
chain as `track_recipes`. The options a schedule holds itself, which only a settings import
writes, are read over the presets, because the launch reads them over the presets too. It
returns a sentence naming the option when that option makes each run redo the last.
`TaskScheduleRefusal` applies the answer and then the guard. Remove Audio Tracks and Remove
Subtitle Tracks refuse a preset whose only rule is a list of track positions, because each
run removes the track that has moved into that position. Add Blank Forced Subtitle Tracks
refuses Skip Already Forced Files turned off, Embed Subtitles refuses Keep Embedded Subtitle
Files turned on unless Keep Existing Subtitle Tracks and Convert Video to MKV are on too,
Extract Subtitles refuses Replace Existing Output Files turned on, Write Artwork Files refuses
Replace in Existing Artwork Files, and Convert to MKV and Convert to MP4 refuse a list of
extensions that names their own container. Edit Tracks refuses no preset, although a rule that
removes or keeps a track by its position, or by a value the recipe gives to a track by the track's
position, would change a file at every run, because such a recipe is caught at the launch instead:
`TrackEditRepeatGuard` compiles each file of a schedule's run a second time, on the file as the
first plan leaves it, changes a file whose second plan still changes it once, and skips it at a
later run, as TRACK_PRESETS "A preset that never settles" describes.

The answer holds wherever a person's schedule is made or run:

- Add Schedule lists only the tasks that answer `Yes`, which `ScheduleController` reads.
- Saving a schedule on the Schedules page refuses a task that answers anything else, or a
  preset its guard refuses, with the sentence `Schedulable::refusal()` or the guard gives, and
  turning such a schedule on is refused with the same sentence. There is no `/api/v1` endpoint
  that saves a schedule.
- `ScheduledTaskLauncher` refuses such a schedule before the task engine sees it, which covers
  Run Now and a schedule that came due.
- `SchedulingDuty` turns off a person's schedule whose task answers anything but `Yes`, and logs
  a warning that the Events page lists. Nothing deletes the row, because a person made it, so
  the Schedules page shows it as Off with the reason, and its menu offers Edit and Delete.
  A schedule whose preset the guard refuses stays on and waits, and its row says which option.
- Importing a settings file brings a schedule of a task that answers anything else in turned
  off, and a schedule whose preset the guard refuses as it is, and the import summary says why
  for each.

A System Schedules row is not a person's schedule, so it runs whatever its task answers.
`ScheduledSystemTaskValidationTest` proves that every system task answering `Yes` passes the
worker's `validate()` with only its defaults, once with no target and once with one library.
The Run Task dialog, triggers, and presets read other rules, which this section leaves alone.

## The startup wait

Nothing Tabularr starts by itself runs in the first minutes after it starts, so the person who
opens its pages meets a calm app, the way Windows starts its secondary programs a while after
sign-in. The wait is `SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS`, five minutes.

It counts from the background runner's first start in the launch of the server, which
`RunnerStartupWait` keeps in `runtime/runner-first-start.json`, keyed to
`ServerProcess::launchKey()`. `BackgroundRunner::run()` records it once it holds the lease and
before its first pass. A runner that recycles, or one the server starts again after one ended,
names the same launch and finds the start on file, so the wait does not begin again, and a
restart of the server is a new launch, which waits again. A process of the launch whose runner
has not started, as `bin/migrate.php` before it starts the runner, reads the whole wait from now.
The wait is measured on the system's monotonic clock, `hrtime()`, which every process of the
machine reads alike and which a change of the time of day does not move, so a clock set back
never holds a run past the wait and a clock set forward, as when a machine without a
battery-backed clock learns the time after it booted, never ends it early. A start on file that
lies ahead of that clock was written before the machine last started, so it is not this launch's.

A background runner duty that starts a task when a start or an update left it work launches
through `AfterStartupLauncher`, which is how a duty joins the wait. While the wait lasts, the
launch goes through `TaskHandler::launchDelayed()` with what is left of it, so the run waits on
its `jobs` row, a restart keeps that start, and the Tasks page shows "Starts at" on its card
until it runs. Once the wait has ended, the launch starts at once. The duty's own rules are
unchanged, so it queues nothing while its run waits, as it queues nothing while its run works.

| Duty | Task it starts | Waits |
|---|---|---|
| `ConnectionUseOwedDuty` | Rebuild File Added Dates, over the files a media server turned on or off left, and Rebuild Title Metadata, over the titles a connection turned on or off left | Yes, they read the whole library |
| `RebuildEpisodeMatchesDuty` | Rebuild Episode Matches | Yes, it reads the whole library |
| `FetchOtherOrdersCatchUpDuty` | Fetch Other Orders | Yes, it reads the whole library |
| `ReadNewSubtitlesDuty` | Read New Subtitles | Yes, it reads the whole New Subtitles page |
| `ReadSpeechProfilesDuty` | Read Audio for Subtitle Checks | Yes, except while a check a person asked for waits |
| `SavePostersDuty` | Save Posters | Yes, after a first scan it fetches the poster of every title, except when a person started the scan or the Get Latest run that fetched one of the titles |
| `WatchPutBackDuty` | Restore Watch History After Renames | No, it finishes a person's rename that a stop left, on the files it renamed, and puts back the marks a media server still owes once that server lists the renamed files |
| `OwedTrashRecordDuty` | Record Trash Moves | No, it reads only the database and records the moves of a stopped run |
| `StoppedRenamesDuty` | Finish Stopped Renames | No, it reads only the database, and a video in a hidden folder is missing everywhere until the task gave it a name |
| `ReorderRenameDuty` | Rename Files to Episode Order | No, it queues the rename a person asked for in Reorder Files when a stop came before it was queued |
| `ConnectionDataClearDuty` | Clear Connection Data | No, it finishes a person's removal of a connection, whose data the pages show until it ends |
| `FinishMediaServerReadsDuty` | Finish Media Server Reads | Yes for a run of files alone, because the files a scan left waiting can be most of a library after its first scan and a restart finds every read that fell due while Tabularr was down; no for a series read, which falls due at the time a person's Set Episode Order set |
| `SchedulingDuty` | A schedule's task | Yes for a schedule whose time fell in the `SCHEDULE_MISSED_GRACE_SECONDS`, fifteen minutes, before the first runner of a new launch started, as after a restart or an update just past a daily scan's time, whose run is queued at once with what is left of the wait; no for one due after that start, which a person's schedule set, and for one that a recycle within the launch passed, which runs at once. A schedule missed while Tabularr was down waits `SCHEDULE_MISSED_CATCHUP_DELAY_SECONDS`, an hour |
| `CompressUpdateBackupsDuty` | Compress Update Backups | Yes, it reads a copy of the whole database. It looks once, in the first pass of the launch's first runner, and queues the task while a backup from before an update waits uncompressed and Compress Backups is on, so a copy an earlier update left plain waits no longer than the next start |
| `ScanFeedFollowUpDuty` | Get Recent Changes from Managers and Servers | No, it follows a scan within minutes and reads only the feeds |
| `RefusedShareScanDuty` | A library scan of the folders a share kept from a scan | No, it follows a share that answers again |
| `HeldFolderDuty` | A library scan of the folders that scans left to a run that moved files and was stopped | No, it reads only those folders |
| `WatchDuty` | A watch scan of a changed folder | No, it follows a change on disk |
| `ScriptTaskWatchDuty` | The check of a changed script | No, it switches off a script whose file changed |

The other duties start no task. Compress Update Backups, which `bin/migrate.php` queues after an
update, launches through `AfterStartupLauncher` too, so it waits for the end of the same wait, or
the whole wait when the runner has not started yet, and `CompressUpdateBackupsDuty` queues nothing
beside that run. The duty's look is not repeated by a runner that a recycle starts after the wait
has ended, so a run that fails is not queued again at every recycle.

`SchedulingDuty` tells the two schedules in the grace apart by the launch's first start, which
`RunnerStartupWait::firstStart()` reads on the monotonic clock. A due time before that start
waits for the end of the wait, through `TaskHandler::launchDelayed()`, so the schedule moves on
to its next time at once and the Schedules page does not read the occurrence as missed, and a
runner that a recycle starts inside the wait queues it with what is left of the same wait. A due
time between that start and the runner's own boot fell into a recycle's gap and fires at once. Clean Up After Media Manager Upgrades, which a
webhook queues at any hour, does not wait.

A person is never held by the wait. A person's Run Task queues a run of its own beside a run that
waits, as "A launch is never dropped" says, and a job a person queued before a restart starts as
the queue allows. A save, a restore, or a settings import that leaves titles owed a merge launches
through `TaskHandler::launchNow()`, which brings the waiting merge forward and starts it, and
`ReadSpeechProfilesDuty` starts its run at once, or brings a waiting one forward through
`AfterStartupLauncher::bringForward()`, while a check a person asked for, as from Sync to Audio,
waits.

A run that `AfterStartupLauncher` launched carries the mark `TaskJob::STARTUP_WAIT_OPTION` among its
options, and so does a schedule's run that waits for the end of the wait. No launch differs from another
by the mark, and a retry leaves it out. `StartupWaitDuty` reads it twice in a launch of the server:

- When the first runner of the launch starts, before the scheduling duty starts anything, the start of
  each queued run that carries the mark moves to the end of the new wait, because a run that waited for
  the earlier start's wait, or for a worker, would otherwise start in the first minutes of the new one.
  A queued run that a schedule started at its time moves too, as a schedule due right before the start
  waits. A run a person started and one another app asked for keep their start, and so does a run of a
  duty that the table above says does not wait.
- Once the wait has ended by the monotonic clock, each run that carries the mark and whose `not_before`
  still lies ahead starts, because the start on the row is a time of day, and a clock set back during
  the wait would hold the run for as long as the clock went back. A start time a person, a schedule, or
  another app chose carries no mark and stays.

A run loses the mark when its start gets another reason: when it is brought forward, or when it goes back
to the queue to look again later.

## Starting a task from a trigger

A trigger runs its task once, unattended, on the files another app just told Tabularr about,
such as an episode Sonarr imported, so the Trigger dialog on the Triggers settings page offers a
task only when it is right to run it on every such file without a person looking at it first.
Remux and Extract Audio are, because each new file is one they change once, and so are Re-read
MediaInfo and Re-read Absolute Numbers, which read again what the new files hold.

Only a task another app may start answers, which `TaskDefinition::startsFromAnotherApp()`
decides: a task Run Task offers, or a scan. Such a task answers with `triggerable`, a
`Triggerable` case, beside `schedulable` on its `#[Task]` attribute or its `TaskDefinition`.
`Triggerable::Yes` lets a trigger start it, and every other case is the reason a person reads:

| Case | Why a trigger cannot start the task | Examples |
|---|---|---|
| `Yes` | A trigger may start it | Remux, Clean Subtitle Files, Re-read MediaInfo |
| `NeedsAJudgment` | It changes each file by a judgment a person makes about that file | Retime Subtitle Files, Split Multi-Episode Files |
| `UndoesAChoice` | It undoes a choice a person made | Remove .plexmatch Files, Add Titles Back to Media Manager |
| `NeedsItsDialog` | It needs the choices its own dialog gives | Export Table View as CSV |
| `WorksOnAFixedTarget` | It reads no target paths, so it works on its fixed target and not on the files that just changed | Rebuild Title Metadata, Save Watch History, Find Unrecorded Trash Files, Get Recent Changes from Metadata Providers |

A task that answers `WorksOnAFixedTarget` declares its `fixedTarget`, the target Run Task shows
in place of files and folders, such as every title or the media servers, because its refusal
names that target, and a script, which declares none, gets a sentence with examples instead.
`TaskTriggerInventoryTest` holds every task with a fixed target to this answer, because such a
task reads no path from a trigger and would do all of its work again at every call. Get Recent
Changes from Metadata Providers is a scan, and a scan reads its paths, but its preset runs only
the providers' Refresh pass, which reads each provider's change feed from the stored cursor and
fetches the titles the feed names in the whole library, so it answers `WorksOnAFixedTarget` with
the target "every title a metadata provider changed".

The answer has no default. `TaskRegistry` refuses to build a built-in task that another app may
start and that gives no answer, and one that answers while no other app may start it, and
`TaskTriggerInventoryTest` lists every task's answer by its label. A script task that gives no
answer may be started by a trigger, because the person who wrote it decides how it runs.

The answer holds wherever a trigger is made or fires:

- The Trigger dialog lists only the tasks that answer `Yes`, which `TriggerController` reads.
- `TriggerRepository` refuses to store such a trigger turned on, with the sentence
  `Triggerable::refusal()` gives, which covers the dialog and the `/api/v1/triggers`
  endpoints. It stores one turned off, as a settings import brings one in, keeps one off when
  it is edited, also when the edit gives it a task a trigger may start, so a person turns it on
  rather than the edit, and refuses to turn one on while it has such a task.
- A trigger a person saved before its task stopped answering `Yes` is never deleted, because a
  person made it. The Triggers list shows it as off, with a switch that cannot turn it on and
  the sentence `TriggerTaskRefusal` gives, and its first request turns it off, logs a warning,
  and keeps an Ignored receipt with that sentence in its Activity.
- Importing a settings file brings such a trigger in turned off, from a sealed file too, and the
  import summary says why.

A task that answers `Yes` can still refuse one of its options on a trigger, by implementing
`TriggerOptionGuard`. Another app calls a trigger more than once for the same video, Sonarr and
Radarr at an import, an upgrade, and a rename, and Bazarr once for each subtitle it saves beside
the video, and Skip Processed Files does not hold the later calls back, because the task wrote a
new version of the file and the library gave it a new row. So `triggerOptionRefusal()` returns a
sentence for an option whose second run takes something more from the video, adds something
more to it, or replaces it with a new file and puts the old one in the trash. Remove Audio Tracks
and Remove Subtitle Tracks refuse a preset whose only rule is a list of track positions, for the
reason a schedule refuses it: the next track has moved into the position by the next call. Edit
Tracks allows every preset on a trigger as on a schedule, because a trigger's launch compiles
each file twice too.
Add Blank Forced Subtitle Tracks refuses Skip Already Forced Files off, because each call adds
another blank forced track, Embed Subtitles refuses Keep Embedded Subtitle Files on with the
exception a schedule makes, because each call embeds the kept files in the video again, and
Convert to MKV and Convert to MP4 refuse their own container in Required Extensions, because each
call converts the video into its container again and puts a whole copy of it in the trash. The
guard refuses fewer options than `ScheduleOptionGuard` does, because an option that only makes a
call write its own files again leaves the video as the first call left it: Extract Subtitles with
Replace Existing Output Files on and Write Artwork Files with Replace run on a trigger.
`TriggerTaskRefusal::ofOptions()` reads the options as a launch resolves them, and the sentence
holds in three places:

- `TriggerRepository` refuses to store such a trigger turned on, to edit one, and to turn one
  on. It stores one turned off, as a settings import brings one in.
- The Triggers list shows "Cannot run." and the sentence on the row, because the list reads the
  presets as they are now, so a preset edited after the trigger was saved is caught.
- `TriggerHookController` answers a call to such a trigger 200 with `ignored` and the sentence,
  starts nothing, records a Webhook rejected event with the sentence for the Events page, and
  keeps an Ignored receipt in its Activity. The trigger stays on, because changing its preset
  mends it.

Run Task, a schedule, and the `/api/v1` jobs endpoints read none of this answer.

## Task labels

Run Task shows labels beside a task's name on its tile and on its options step, so a user
knows what a task does to their files before choosing it. `TaskEffect` names the one effect
every user task has, and `TaskDefinition::effect()` works it out from declarations, so no user
task names its own. A system task that Run Task offers declares its effect as `systemEffect`,
because its declarations do not say it: Library data for the scans and the tasks that read
again what Tabularr knows, Connected apps for Sync Title Tags, Tabularr's files for Compress
Update Backups, Save Watch History, and Export Table View as CSV, which work only on files in
Tabularr's own folders, and Irreversible for Find Unrecorded Trash Files, whose Delete removes
files for good. The website's page of a system task labeled Tabularr's files says the label's
sentence, where another system task's page says whether it changes files in the libraries. `SystemTaskLabelsTest` fails a system task that Run Task offers with
none. A system task that Run Task does not offer shows no labels and has none.

| Effect | Label | Rule, tried in this order |
|---|---|---|
| `ReportOnly` | Report only | `writesFiles` false and `changesConnectedApps` false |
| `ConnectedApps` | Connected apps | `writesFiles` false and `changesConnectedApps` true |
| `LibraryData` | Library data | Declared by a system task that changes no file and only updates what Tabularr knows |
| `TabularrFiles` | Tabularr's files | Declared by a system task that writes only files in Tabularr's own folders, such as its backups, and changes no media file |
| `RemovesFiles` | Removes files | `deletesWrittenFiles` true: the task deletes files Tabularr wrote beside the videos, as Remove .plexmatch Files does |
| `AddsFiles` | Adds files | `mutatesFiles` false |
| `Renames` | Renames | `renamesOnly` true |
| `Irreversible` | Irreversible | `keepsNoCopy` true, `offersUndo` false, and `fileHistoryRestores` false |
| `Modifies` | Modifies | Every other task that writes files |

- A replacement through `FileInstaller::installNewVersion()` moves the original to the trash,
  staged or not, and refuses when no trash folder can take it. So a task keeps no copy only
  where it edits a file in place, as `MkvPropEditProcessor` and `renameInPlace()` do, and that
  task declares `keepsNoCopy`. `TaskEffectInventoryTest` fails a task that names either and
  does not declare it.
- `offersUndo` and `fileHistoryRestores` are the two ways back that keep an in-place edit off
  the Irreversible label. `offersUndo` means that the task monitor offers Undo on a run, which
  it does for the renames that record a move list. `fileHistoryRestores` means that Restore in
  File History writes a run's in-place edits back, because the task records the track
  properties each edit changed in `task_track_reverts` through `TrackPropertyRecorder`, as
  Edit Tracks and Remove Words from Track Titles do. `TaskEffectInventoryTest` holds each declaration to
  the tasks that have that way back, and the script check refuses both on a script task,
  because only a built-in task records either.
- `removesTracks` marks a task whose run can leave a video without some of the tracks it had,
  and adds a Removes Tracks label right after the effect, beside it and never in its place, in the
  danger tone. Its tooltip says the run removes tracks from the video and keeps the original video
  in the trash. A track removal declares it, and so do Edit Tracks, the Convert tasks that put an
  SRT track in the place of the track they read or remove the image-based tracks their SRT files
  were read from, and Convert to MP4, whose Drop Tracks leaves out a subtitle MP4 cannot hold.
- `replacesTracksWith` names what a task that declares `removesTracks` puts in the place of the
  tracks it takes out, a `TrackReplacement` case such as SRT tracks where ASS tracks were or SRT
  files beside the video where image-based tracks were. Such a task shows Replaces Tracks, in the
  same danger tone and place, instead of Removes Tracks, and the case's tooltip says what the run
  takes out, what it puts in their place, and that the original video stays in the trash. The four
  Convert tasks that make SRT declare it, and the track removals, Edit Tracks, and Convert to MP4
  do not, because nothing takes the place of what they remove.
  Remove Dolby Vision Layer and Convert Dolby Vision Profile 7 to 8.1 do not, because the layer
  they drop is part of the video track, which stays.
- `removesFiles` and `takesFilesOut` mark a task whose run can take a file or a folder out of the
  library and put nothing in its place under its name, and add a Removes Files label after Removes
  Tracks, in the danger tone. `removesFiles` speaks for the files the task is given, as Move to
  Trash takes them, and `takesFilesOut` for every other such file: one the run sends to the trash
  as an `OutputKind::Trash`, `TrashConsumed`, or `TrashJoined` output, an original its new version
  replaces under another name, as Convert to MKV and Edit Tracks' conversion to MKV replace one,
  and an empty folder Remove Empty Title Folders removes. A file replaced under its own name, as a
  rewrite replaces a video, does not count, because its new version takes its place. A task that
  declares `deletesWrittenFiles` shows no Removes Files for what it declares through
  `takesFilesOut`, because it deletes only files Tabularr wrote, which its Removes files effect
  names, and no file of the library goes. Remove .plexmatch Files is such a task.
- `removesFilesTitle` is the tooltip of that label, a sentence of the task's own that says what the
  run takes out, what takes its place where something does, and where the original goes, as Split
  Multi-Episode Files says "Puts a new file for each episode in place of the original video, which
  goes to the trash." It names the option it depends on where there is one, and never says that a
  file goes to the trash where the run deletes it. Every built-in task that shows the label declares
  it. A script task may leave it out, and its label then says only that the script can remove files
  or folders from the library.
- The Irreversible effect takes the danger tone too, so no label looks riskier than it.
- `TaskRemovalLabelsInventoryTest` holds the tasks of both labels, and fails a task that removes
  tracks through the shared track removal, or names a trash output in its code, without its label,
  unless its effect is Removes files. It also fails a built-in task that shows Removes Files with no
  `removesFilesTitle`.
  The labels come from the declarations and never from a list of names, so a new task gets its
  label from what it declares.
- `lossy` marks a task that re-encodes audio or video, and adds a Lossy label after the effect and
  the removal labels. A stream copy is not lossy.
- `experimental` holds the reason a task is experimental, and adds an Experimental label whose
  tooltip is that reason.
- `deprecated` holds the reason a task is deprecated, and adds a Deprecated label after
  Experimental whose tooltip is that reason. A deprecated task still runs, for the people who
  use it, and the label tells everyone else not to start.
- A task whose class implements `UsesDetailedMediaInfoInterface` gets a Detailed MediaInfo
  label after Script, in the muted tone the Script label has, because it informs and warns of
  nothing. Its tooltip is the class's own `detailedMediaInfoLabelTitle()`, which says when the
  task waits for a file's Detailed MediaInfo, so the label follows the interface and no list of
  such tasks is kept by hand. Bulk Rename draws no task labels, so it shows none.
- `App\Web\Presenters\TaskLabels` turns the effect and the markers into the `labels` list of
  the Run Task payload, with the Script label for a script task. The browser draws the list as
  it comes, and `tools/export-task-catalog.php` writes the same list for the website's task
  pages.
- `TaskEffectInventoryTest` holds every user task's effect and the lossy tasks, so a change of
  label is a reviewed diff.
- `requiredConnections` names the connection roles a task cannot work without, and
  `connectionKinds` narrows a media manager role to the managers of those media kinds. A task
  built for one media server or one metadata provider, such as Get Latest from Plex or Get
  Latest from TMDB, names that type as `mediaServerType` or `providerType`, which narrows its
  role to that one service. Each
  connected service that serves the task adds a label with its name, such as Sonarr or Plex,
  from `TaskConnectionPreflight::connectedServices()`. The label carries the connection type as
  `color`, which names the service's token in `tokens.css`, and the badge leads with a dot in
  that color, as the detail panel's sources do. With none connected the payload's
  `connection_refusal` says which services would, the tile shows that reason with a link to
  Settings → Connections, and every launch door refuses the task. An enabled connection that only
  lacks its API key is named instead, and `connection_fix` says to enter the key.
  `TaskConnectionPreflight::needOf()` turns the declaration into a `ConnectionNeed`, and
  `ProviderAvailability::meets()` answers it, so a schedule of the task reads the same answer: the
  scheduler passes the schedule over with no log line while it is not met, and its row says what
  it needs, such as "Needs a media manager or media server". A system task declares it too, as
  Get Recent Changes from Managers and Servers does. CODING_STANDARDS "Work that needs a
  connection" has the rule for features, notification events, and Setup.
- Tools every install ships, ffmpeg, MKVToolNix, and MediaInfo, get no label.

## Task search terms

A task declares `searchTerms`, words a person may search for it by that its name and description do
not hold, such as OCR for the tasks that read image-based subtitles, or demux for Extract Audio.
Nobody sees them. Run Task's search matches them as it matches the name and the description, through
the `search_terms` of the Run Task payload, and so do the task choices of Schedules, Triggers, and
Task Presets, through the `search` of `TaskChoiceOptions` and the `keywords` of a combobox option, and
the website's search, which adds them to the record of the task's page from `site/data/tasks.json`.
`TaskSearchTermsTest` fails a term the name or the description already holds, because Run Task
finds the task by it anyway.
## Task identity

A task has a key, a class, a label, and a handle. The key is eight lowercase hexadecimal
characters with at least one letter, minted once and never changed, and it is the only task
identity the database, the triggers, the API, and the real-time payloads carry. PHP code names
a task by its class. People read its label. The handle is the label in kebab case, which
`bin/run.php --run` takes and a log file is named after. A rename changes the label and the
handle and nothing that is stored, and needs no schema step. A name Tabularr made from the label,
a preset saved with no name, a schedule the scheduler seeds, or the name the trigger wizard
offers, stores the text around the label with its kind in `name_kind`, `name_prefix`, and
`name_suffix`, and `GeneratedNameSync` writes it with the new label when the web server and the
background runner start, while a name a person gave stays as it is. Its runtime step gives old
events the new handle. Its manual page moves to the new
handle's address, and the old address answers as a page that does not exist, because
Tabularr keeps no paths for old names.

A retired task's key stays in `TaskRegistry::RETIRED_KEYS` with the name it was issued to,
which `tools/task-keys.json` holds. `RETIRED_NAMES` gives a readable name to a key that was
issued to a handle, such as Ask Media Servers to Rescan, and `retiredName()` answers it. A past run, a preset, and a schedule of it show that name with
"(Retired)" after it, which `nameOf()` and `labelFor()` answer, and a search of the task
history finds its runs by that name. A schedule of it never launches and says so, a trigger of
it stays off with a reason that names the task and says it is no longer a task, which
`TriggerTaskRefusal::forTask()` writes, and a launch of its key, of the handle it was issued to,
or of its readable name's handle answers that it is no longer a task.

`TaskRegistry` answers by key with `get()`, by class with `forClass()` and `keyFor()`, by
scan preset with `scanTaskFor()` and `scanKeyFor()`, and by handle with `forHandle()`, which
serves the command line only. `forClass()` answers null for a class that runs several tasks,
such as `LibraryScanSystemTask`. JavaScript reads keys from the `#task-keys` map the layout
renders from `TaskKeyRoles`, through `taskKey(role)` in `dom.js`. `runtime.tasks` holds the
same names for SQL, so a query joins it to read a label. CODING_STANDARDS "Task identity"
states the rule and what enforces it.

The web server and the background runner, which start every run, bring `runtime.tasks` up to
the registry when they boot, through `TaskCatalogTable::sync()`, and the same call writes
`TaskDefinitionCache`, the user tasks' definitions as read from their classes, to a file under
the data root's `runtime` folder. A task worker does neither. It reads the user tasks'
definitions from that file, so it loads only the class of the run it runs, and of each run it
takes from the queue after it, rather than every task class, which cost every run about 11 MB
of PHP memory on a lab guest. The background runner reads the file too, because it is always
there and asks about only a few tasks, and it reads the classes and writes the file only when
the file is missing or was written for other code.

The file names the code it was read from: the program folder, the version, every user task file,
and every file of the app that the process which wrote it had loaded once it had read the
definitions, with a hash of the contents of each. A definition is made only from code that was
loaded, such as the options class a schema takes its choices from or the connection types, so the
file names all of it and nobody keeps a list. A process whose code differs in any of those files
reads every class as before, so no run starts with an old definition.

The letter in every key stops `json_decode()` and PHP array keys from turning a key such as
`12345678` into an integer. `tools/task-keys.json` records every key ever issued and lists
retired keys, which are never issued again.

A media server's two Get Latest tasks are built once per connection type from the
keys on its `ConnectionTypeDescriptor`, which is why several rows below share a class.
`TaskEngineTaskTableTest` holds these tables to the registry.

### User tasks

| Label | Handle | Key | Class |
|---|---|---|---|
| [Accept Staged Output](../site/content/manual/manage-tasks/accept-staged-output.md) | `accept-staged-output` | `484d8c6c` | `AcceptStagedOutput` |
| [Add AC3 Track from DTS or TrueHD](../site/content/manual/audio-tasks/add-ac3-track-from-dts-or-truehd.md) | `add-ac3-track-from-dts-or-truehd` | `a0c5135a` | `AddAc3TrackFromDtsOrTrueHd` |
| [Add Blank Forced Subtitle Tracks](../site/content/manual/subtitle-tasks/add-blank-forced-subtitle-tracks.md) | `add-blank-forced-subtitle-tracks` | `e14e526a` | `AddBlankForcedSubtitleTracks` |
| [Add Locking Tags](../site/content/manual/connection-tasks/add-locking-tags.md) | `add-locking-tags` | `9c14f09e` | `LockTitlesToReleases` |
| [Add Release Group Tags](../site/content/manual/connection-tasks/add-release-group-tags.md) | `add-release-group-tags` | `5184af5c` | `AddReleaseGroupTags` |
| [Add SRT Files from Image-Based Subtitles](../site/content/manual/subtitle-tasks/add-srt-files-from-image-based-subtitles.md) | `add-srt-files-from-image-based-subtitles` | `38fe7369` | `AddSrtFilesFromImageBasedSubtitles` |
| [Add SRT Tracks from ASS or VTT Subtitles](../site/content/manual/subtitle-tasks/add-srt-tracks-from-ass-or-vtt-subtitles.md) | `add-srt-tracks-from-ass-or-vtt-subtitles` | `b8e4abd5` | `AddSrtTrackFromAssOrVtt` |
| [Add SRT Tracks from Image-Based Subtitles](../site/content/manual/subtitle-tasks/add-srt-tracks-from-image-based-subtitles.md) | `add-srt-tracks-from-image-based-subtitles` | `2cb5ac23` | `AddSrtTrackFromImageBasedSubtitles` |
| [Add Stereo AAC Track](../site/content/manual/audio-tasks/add-stereo-aac-track.md) | `add-stereo-aac-track` | `ee4009d0` | `AddStereoAacTrack` |
| [Add Streaming Service Tags](../site/content/manual/connection-tasks/add-streaming-service-tags.md) | `add-streaming-service-tags` | `ae01d58d` | `AddStreamingServiceTags` |
| [Add Titles Back to Media Manager](../site/content/manual/connection-tasks/add-titles-back-to-media-manager.md) | `add-titles-back-to-media-manager` | `3fc27da9` | `AddToMediaManager` |
| [Ask Connections to Rescan](../site/content/manual/connection-tasks/ask-connections-to-rescan.md) | `ask-connections-to-rescan` | `eb7dd9e5` | `AskConnectionsToRescan` |
| [Check Actual Subtitle Language](../site/content/manual/check-tasks/check-actual-subtitle-language.md) | `check-actual-subtitle-language` | `1a61c5be` | `CheckSubtitleLanguages` |
| [Check Browser Stream Skips](../site/content/manual/check-tasks/check-browser-stream-skips.md) | `check-browser-stream-skips` | `f87fd7d4` | `CheckBrowserStreamSkips` |
| [Check Files Against Checksums](../site/content/manual/check-tasks/check-files-against-checksums.md) | `check-files-against-checksums` | `874df7b5` | `CheckFilesAgainstChecksums` |
| [Check Keyframe Gaps](../site/content/manual/check-tasks/check-keyframe-gaps.md) | `check-keyframe-gaps` | `f85b4440` | `CheckKeyframeGaps` |
| [Check Video Integrity](../site/content/manual/check-tasks/check-video-integrity.md) | `check-video-integrity` | `0c099b81` | `CheckVideoIntegrity` |
| [Check Video Truncation](../site/content/manual/check-tasks/check-video-truncation.md) | `check-video-truncation` | `0efa4f47` | `CheckVideoTruncation` |
| [Clean Embedded Subtitles](../site/content/manual/subtitle-tasks/clean-embedded-subtitles.md) | `clean-embedded-subtitles` | `d306d14d` | `CleanEmbeddedSubtitles` |
| [Clean Subtitle Files](../site/content/manual/subtitle-tasks/clean-subtitle-files.md) | `clean-subtitle-files` | `4b48ea81` | `CleanSubtitleFiles` |
| [Convert ASS Subtitles to SRT Tracks](../site/content/manual/subtitle-tasks/convert-ass-subtitles-to-srt-tracks.md) | `convert-ass-subtitles-to-srt-tracks` | `5ae46524` | `ConvertAssToSrt` |
| [Convert Dolby Vision Profile 7 to 8.1](../site/content/manual/convert-tasks/convert-dolby-vision-profile-7-to-8-1.md) | `convert-dolby-vision-profile-7-to-8-1` | `56e572fc` | `ConvertDolbyVisionProfile7To81` |
| [Convert Image-Based Subtitles to SRT Files](../site/content/manual/subtitle-tasks/convert-image-based-subtitles-to-srt-files.md) | `convert-image-based-subtitles-to-srt-files` | `e3d29fdc` | `ConvertImageBasedSubtitlesToSrtFiles` |
| [Convert Image-Based Subtitles to SRT Tracks](../site/content/manual/subtitle-tasks/convert-image-based-subtitles-to-srt-tracks.md) | `convert-image-based-subtitles-to-srt-tracks` | `fe2ebb3f` | `ConvertImageBasedSubtitlesToSrtTracks` |
| [Convert Subtitle Files](../site/content/manual/subtitle-tasks/convert-subtitle-files.md) | `convert-subtitle-files` | `a5f62764` | `ConvertSubtitles` |
| [Convert to MKV](../site/content/manual/convert-tasks/convert-to-mkv.md) | `convert-to-mkv` | `4c0462e8` | `ConvertToMkv` |
| [Convert to MP4](../site/content/manual/convert-tasks/convert-to-mp4.md) | `convert-to-mp4` | `e40c0c9c` | `ConvertToMp4` |
| [Convert VTT Subtitles to SRT Tracks](../site/content/manual/subtitle-tasks/convert-vtt-subtitles-to-srt-tracks.md) | `convert-vtt-subtitles-to-srt-tracks` | `4f522198` | `ConvertVttToSrt` |
| [Copy Files](../site/content/manual/manage-tasks/copy-files.md) | `copy-files` | `24498c2a` | `CopyFiles` |
| [Cover Burned-in Subtitles](../site/content/manual/subtitle-tasks/cover-burned-in-subtitles.md) | `cover-burned-in-subtitles` | `47b73511` | `CoverBurnedInSubtitles` |
| [Delete Title](../site/content/manual/manage-tasks/delete-title.md) | `delete-title` | `b03d51b3` | `DeleteTitle` |
| [Edit Embedded Subtitles](../site/content/manual/subtitle-tasks/edit-embedded-subtitles.md) | `edit-embedded-subtitles` | `b6201732` | `EditEmbeddedSubtitles` |
| [Edit Subtitle Files](../site/content/manual/subtitle-tasks/edit-subtitle-files.md) | `edit-subtitle-files` | `364c2758` | `EditSubtitleFiles` |
| [Edit Subtitle Tracks in Staged Files](../site/content/manual/subtitle-tasks/edit-subtitle-tracks-in-staged-files.md) | `edit-subtitle-tracks-in-staged-files` | `c0729c4a` | `EditSubtitleTracksInStagedFiles` |
| [Edit Tracks](../site/content/manual/edit-tasks/edit-tracks.md) | `edit-tracks` | `c89a360c` | `EditTracks` |
| [Embed Cover Art in Music Files](../site/content/manual/metadata-tasks/embed-cover-art-in-music-files.md) | `embed-cover-art-in-music-files` | `67054a09` | `EmbedCoverArtInMusicFiles` |
| [Embed Subtitles](../site/content/manual/subtitle-tasks/embed-subtitles.md) | `embed-subtitles` | `22da6dcb` | `EmbedSubtitles` |
| [Extract Audio](../site/content/manual/audio-tasks/extract-audio.md) | `extract-audio` | `180b9ff0` | `ExtractAudio` |
| [Extract Subtitles](../site/content/manual/subtitle-tasks/extract-subtitles.md) | `extract-subtitles` | `df956d14` | `ExtractSubtitles` |
| [Extract Video](../site/content/manual/convert-tasks/extract-video.md) | `extract-video` | `f3dfaf96` | `ExtractVideo` |
| [Find Abnormal Episode Bitrate](../site/content/manual/find-tasks/find-abnormal-episode-bitrate.md) | `find-abnormal-episode-bitrate` | `fb40e011` | `FindAbnormalEpisodeBitrate` |
| [Find Abnormal Episode Duration](../site/content/manual/find-tasks/find-abnormal-episode-duration.md) | `find-abnormal-episode-duration` | `b7aeb8e3` | `FindAbnormalEpisodeDuration` |
| [Find Abnormal Episode Size](../site/content/manual/find-tasks/find-abnormal-episode-size.md) | `find-abnormal-episode-size` | `3c52d11c` | `FindAbnormalEpisodeSize` |
| [Find Audio Start Offsets](../site/content/manual/find-tasks/find-audio-start-offsets.md) | `find-audio-start-offsets` | `3fbf06e9` | `FindAudioStartOffsets` |
| [Find Duplicate Episode Files](../site/content/manual/find-tasks/find-duplicate-episode-files.md) | `find-duplicate-episode-files` | `b055f6c7` | `FindDuplicateEpisodeFiles` |
| [Find Duplicate Movie Files](../site/content/manual/find-tasks/find-duplicate-movie-files.md) | `find-duplicate-movie-files` | `b54ea11e` | `FindDuplicateMovieFiles` |
| [Find Interlaced Videos](../site/content/manual/find-tasks/find-interlaced-videos.md) | `find-interlaced-videos` | `f75a07c5` | `FindInterlacedVideos` |
| [Find Low Bitrate for Resolution](../site/content/manual/find-tasks/find-low-bitrate-for-resolution.md) | `find-low-bitrate-for-resolution` | `ee821e77` | `FindLowBitrateForResolution` |
| [Find Mixed Audio Language](../site/content/manual/find-tasks/find-mixed-audio-language.md) | `find-mixed-audio-language` | `e6079b05` | `FindMixedAudioLanguage` |
| [Find Mixed Release Groups](../site/content/manual/find-tasks/find-mixed-release-groups.md) | `find-mixed-release-groups` | `7d7227cb` | `FindMixedReleaseGroups` |
| [Find Mixed Resolution](../site/content/manual/find-tasks/find-mixed-resolution.md) | `find-mixed-resolution` | `5b39c7e4` | `FindMixedResolution` |
| [Find Mixed Streaming Platforms](../site/content/manual/find-tasks/find-mixed-streaming-platforms.md) | `find-mixed-streaming-platforms` | `c3c0d7e8` | `FindMixedStreamingPlatforms` |
| [Find Mixed Video Quality](../site/content/manual/find-tasks/find-mixed-video-quality.md) | `find-mixed-video-quality` | `4ae5171c` | `FindMixedVideoQuality` |
| [Find Renamed Title Folders](../site/content/manual/find-tasks/find-renamed-title-folders.md) | `find-renamed-title-folders` | `cdcdeb71` | `TitleFolderReport` |
| [Find Tracks Longer Than Video](../site/content/manual/find-tasks/find-tracks-longer-than-video.md) | `find-tracks-longer-than-video` | `ced1521b` | `FindTracksLongerThanVideo` |
| [Find Untracked Episode Files](../site/content/manual/find-tasks/find-untracked-episode-files.md) | `find-untracked-episode-files` | `15b5854f` | `FindUntrackedEpisodeFiles` |
| [Find Upgradable Format Score](../site/content/manual/find-tasks/find-upgradable-format-score.md) | `find-upgradable-format-score` | `c15d4521` | `FindUpgradableFormatScore` |
| [Find Video Start Offsets](../site/content/manual/find-tasks/find-video-start-offsets.md) | `find-video-start-offsets` | `2e9d5a3e` | `FindVideoStartOffsets` |
| [Fix AAC 5.1 Channel Layout](../site/content/manual/audio-tasks/fix-aac-5-1-channel-layout.md) | `fix-aac-5-1-channel-layout` | `44b898bb` | `FixIncompatibleAac` |
| [Fix ASS Black Screen](../site/content/manual/subtitle-tasks/fix-ass-black-screen.md) | `fix-ass-black-screen` | `5eb1adbc` | `FixAssSubtitlePlayback` |
| [Fix Audio Sync Delay](../site/content/manual/audio-tasks/fix-audio-sync-delay.md) | `fix-audio-sync-delay` | `0add3a7e` | `FixAudioDelay` |
| [Fix Embedded Subtitles](../site/content/manual/subtitle-tasks/fix-embedded-subtitles.md) | `fix-embedded-subtitles` | `2b024fe0` | `FixEmbeddedSubtitles` |
| [Fix IsStreamable](../site/content/manual/fix-tasks/fix-isstreamable.md) | `fix-isstreamable` | `03f0ea67` | `FixIsStreamable` |
| [Fix Subtitle Files](../site/content/manual/subtitle-tasks/fix-subtitle-files.md) | `fix-subtitle-files` | `dca621c0` | `FixSubtitleFiles` |
| [Import Files](../site/content/manual/manage-tasks/import-files.md) | `import-files` | `70f261a3` | `ImportFiles` |
| [Join Video Parts](../site/content/manual/manage-tasks/join-video-parts.md) | `join-video-parts` | `5819ec84` | `JoinVideoParts` |
| [List Library File History](../site/content/manual/find-tasks/list-library-file-history.md) | `list-library-file-history` | `f40cb90c` | `ListLibraryFiles` |
| [Lock Titles and Summaries in Media Servers](../site/content/manual/metadata-tasks/lock-titles-and-summaries-in-media-servers.md) | `lock-titles-and-summaries-in-media-servers` | `20c92dd9` | `LockMetadataInPlex` |
| [Mark Commentary Tracks](../site/content/manual/audio-tasks/mark-commentary-tracks.md) | `mark-commentary-tracks` | `1bc47f76` | `MarkCommentaryTracks` |
| [Move Episodes into Season Folders](../site/content/manual/manage-tasks/move-episodes-into-season-folders.md) | `move-episodes-into-season-folders` | `1cd7fc9a` | `MoveEpisodesIntoSeasonFolders` |
| [Move Files](../site/content/manual/manage-tasks/move-files.md) | `move-files` | `61183c70` | `MoveFiles` |
| [Move to Trash](../site/content/manual/manage-tasks/move-to-trash.md) | `move-to-trash` | `cb0081ea` | `MoveToTrash` |
| [Name Tracks from MediaInfo](../site/content/manual/edit-tasks/name-tracks-from-mediainfo.md) | `name-tracks-from-mediainfo` | `3294319a` | `NameTracksFromMediaInfo` |
| [Rebuild Frame Count Metadata](../site/content/manual/fix-tasks/rebuild-frame-count-metadata.md) | `rebuild-frame-count-metadata` | `229f8faa` | `RebuildFrameCountMetadata` |
| [Rebuild Track Size Metadata](../site/content/manual/fix-tasks/rebuild-track-size-metadata.md) | `rebuild-track-size-metadata` | `aaaae92c` | `RebuildTrackSizeMetadata` |
| [Record File Checksums](../site/content/manual/check-tasks/record-file-checksums.md) | `record-file-checksums` | `1ef99d2f` | `RecordFileChecksums` |
| [Remove .plexmatch Files](../site/content/manual/metadata-tasks/remove-plexmatch-files.md) | `remove-plexmatch-files` | `7338df0c` | `RemovePlexmatchFiles` |
| [Remove ASS Tags from Embedded SRT](../site/content/manual/subtitle-tasks/remove-ass-tags-from-embedded-srt.md) | `remove-ass-tags-from-embedded-srt` | `f57a4307` | `RemoveAssTagsFromEmbeddedSrt` |
| [Remove ASS Tags from SRT Files](../site/content/manual/subtitle-tasks/remove-ass-tags-from-srt-files.md) | `remove-ass-tags-from-srt-files` | `49f1f2b8` | `RemoveAssTagsFromSrtFiles` |
| [Remove Audio in Other Languages](../site/content/manual/audio-tasks/remove-audio-in-other-languages.md) | `remove-audio-in-other-languages` | `3bb18fdb` | `RemoveNonEnglishAudio` |
| [Remove Audio Tracks](../site/content/manual/audio-tasks/remove-audio-tracks.md) | `remove-audio-tracks` | `57ce6efd` | `RemoveAudioTracks` |
| [Remove Dolby Vision Layer](../site/content/manual/convert-tasks/remove-dolby-vision-layer.md) | `remove-dolby-vision-layer` | `8b800b18` | `RemoveDolbyVisionLayer` |
| [Remove Empty Title Folders](../site/content/manual/manage-tasks/remove-empty-title-folders.md) | `remove-empty-title-folders` | `cc2632c1` | `RemoveEmptyTitleFolders` |
| [Remove Image Tracks](../site/content/manual/edit-tasks/remove-image-tracks.md) | `remove-image-tracks` | `c4b90b07` | `RemoveImageTracks` |
| [Remove Release Leftover Files](../site/content/manual/manage-tasks/remove-release-leftover-files.md) | `remove-release-leftover-files` | `c68ca265` | `RemoveReleaseLeftoverFiles` |
| [Remove Subtitle Tracks](../site/content/manual/subtitle-tasks/remove-subtitle-tracks.md) | `remove-subtitle-tracks` | `8ee24614` | `RemoveSubtitleTracks` |
| [Remove Subtitles in Other Languages](../site/content/manual/subtitle-tasks/remove-subtitles-in-other-languages.md) | `remove-subtitles-in-other-languages` | `5cf91dee` | `RemoveNonEnglishSubtitles` |
| [Remove Words from Track Titles](../site/content/manual/edit-tasks/remove-words-from-track-titles.md) | `remove-words-from-track-titles` | `247a092a` | `CleanTrackTitles` |
| [Remux](../site/content/manual/convert-tasks/remux.md) | `remux` | `48523bc2` | `Remux` |
| [Rename Files](../site/content/manual/manage-tasks/rename-files.md) | `rename-files` | `ee3206ea` | `RenameFiles` |
| [Rename Files in Media Manager](../site/content/manual/rename-tasks/rename-files-in-media-manager.md) | `rename-files-in-media-manager` | `cff71ed8` | `RenameFilesInMediaManager` |
| [Rename Files to Episode Order](../site/content/manual/rename-tasks/rename-files-to-episode-order.md) | `rename-files-to-episode-order` | `3b3ffe32` | `RenameToEpisodeOrder` |
| [Rename from MediaInfo](../site/content/manual/rename-tasks/rename-from-mediainfo.md) | `rename-from-mediainfo` | `fa5b0d84` | `RenameFromMediaInfo` |
| [Rename from Template](../site/content/manual/rename-tasks/rename-from-template.md) | `rename-from-template` | `edf12298` | `RenameFromTemplate` |
| [Rename Subtitle Files](../site/content/manual/subtitle-tasks/rename-subtitle-files.md) | `rename-subtitle-files` | `007417ad` | `RenameSubtitles` |
| [Rename Temporary Episode Titles](../site/content/manual/rename-tasks/rename-temporary-episode-titles.md) | `rename-temporary-episode-titles` | `b5c1ca5e` | `RenameTemporaryEpisodeNames` |
| [Rename Title Folders from Template](../site/content/manual/rename-tasks/rename-title-folders-from-template.md) | `rename-title-folders-from-template` | `dc7f9e6d` | `RenameTitleFoldersFromTemplate` |
| [Rename Title Folders to Match Media Manager](../site/content/manual/rename-tasks/rename-title-folders-to-match-media-manager.md) | `rename-title-folders-to-match-media-manager` | `79c42c09` | `SyncTitleFolderName` |
| [Repair Duration Mismatch](../site/content/manual/fix-tasks/repair-duration-mismatch.md) | `repair-duration-mismatch` | `8721b91f` | `RepairDurationMismatch` |
| [Repair Files Missing Audio or Video](../site/content/manual/fix-tasks/repair-files-missing-audio-or-video.md) | `repair-files-missing-audio-or-video` | `0714303e` | `RepairUnreadableContainers` |
| [Replace Special Characters in Filenames](../site/content/manual/rename-tasks/replace-special-characters-in-filenames.md) | `replace-special-characters-in-filenames` | `d40f1014` | `StripSpecialCharacters` |
| [Retime Embedded Subtitles](../site/content/manual/subtitle-tasks/retime-embedded-subtitles.md) | `retime-embedded-subtitles` | `b3fc5052` | `SyncEmbeddedSubtitles` |
| [Retime Subtitle Files](../site/content/manual/subtitle-tasks/retime-subtitle-files.md) | `retime-subtitle-files` | `e4fe9391` | `SyncSubtitleFiles` |
| [Set Audio Languages in Media Manager](../site/content/manual/connection-tasks/set-audio-languages-in-media-manager.md) | `set-audio-languages-in-media-manager` | `1d5e6e3f` | `UpdateMediaManagerFileLanguages` |
| [Set File Titles from Media Titles](../site/content/manual/edit-tasks/set-file-titles-from-media-titles.md) | `set-file-titles-from-media-titles` | `49e33208` | `SetFileTitlesFromMediaTitles` |
| [Set Languages of Undetermined Audio Tracks](../site/content/manual/audio-tasks/set-languages-of-undetermined-audio-tracks.md) | `set-languages-of-undetermined-audio-tracks` | `cf3a9da4` | `SetUndeterminedAudioLanguages` |
| [Set Languages of Undetermined Subtitle Files](../site/content/manual/subtitle-tasks/set-languages-of-undetermined-subtitle-files.md) | `set-languages-of-undetermined-subtitle-files` | `f9075c79` | `SetLanguagesOfUndeterminedSubtitleFiles` |
| [Set Languages of Undetermined Subtitle Tracks](../site/content/manual/subtitle-tasks/set-languages-of-undetermined-subtitle-tracks.md) | `set-languages-of-undetermined-subtitle-tracks` | `de89cee9` | `SetLanguagesOfUndeterminedSubtitleTracks` |
| [Shorten Long Paths for Windows](../site/content/manual/rename-tasks/shorten-long-paths-for-windows.md) | `shorten-long-paths-for-windows` | `180674e4` | `ShortenFilenames` |
| [Show Custom Format Score](../site/content/manual/find-tasks/show-custom-format-score.md) | `show-custom-format-score` | `4517b819` | `ShowCustomFormatScore` |
| [Split Multi-Episode Files](../site/content/manual/manage-tasks/split-multi-episode-files.md) | `split-multi-episode-files` | `0dd0c39e` | `SplitMultiEpisodeFile` |
| [Trim Embedded Subtitles to Video Duration](../site/content/manual/subtitle-tasks/trim-embedded-subtitles-to-video-duration.md) | `trim-embedded-subtitles-to-video-duration` | `bc92b037` | `TrimSubtitlesToVideoDuration` |
| [Unlock Titles and Summaries in Media Servers](../site/content/manual/metadata-tasks/unlock-titles-and-summaries-in-media-servers.md) | `unlock-titles-and-summaries-in-media-servers` | `f716a4f8` | `UnlockMetadataInPlex` |
| [Upload Files](../site/content/manual/manage-tasks/upload-files.md) | `upload-files` | `b985d9d8` | `UploadFiles` |
| [Upload Subtitles](../site/content/manual/subtitle-tasks/upload-subtitles.md) | `upload-subtitles` | `8dd9d4f9` | `UploadSubtitles` |
| [Write .plexmatch Files](../site/content/manual/metadata-tasks/write-plexmatch-files.md) | `write-plexmatch-files` | `1708a5da` | `WritePlexmatchFiles` |
| [Write Artwork Files](../site/content/manual/metadata-tasks/write-artwork-files.md) | `write-artwork-files` | `bb911f39` | `ExportArtwork` |
| [Write NFO Files](../site/content/manual/metadata-tasks/write-nfo-files.md) | `write-nfo-files` | `7587aec0` | `WriteNfoFiles` |
| [Write ReplayGain Tags](../site/content/manual/metadata-tasks/write-replaygain-tags.md) | `write-replaygain-tags` | `278169b7` | `WriteReplayGainTags` |

### System tasks

| Label | Handle | Key | Class |
|---|---|---|---|
| [Ask the Subtitle Manager](../site/content/manual/system-tasks/ask-the-subtitle-manager.md) | `ask-the-subtitle-manager` | `86b07fbf` | `AskSubtitleManagerSystemTask` |
| [Back Up Database](../site/content/manual/system-tasks/back-up-database.md) | `back-up-database` | `8edff3d9` | `BackUpDatabaseSystemTask` |
| [Change Media Location](../site/content/manual/system-tasks/change-media-location.md) | `change-media-location` | `f728f9a2` | `ChangeMediaLocationSystemTask` |
| [Check for Updates](../site/content/manual/system-tasks/check-for-updates.md) | `check-for-updates` | `67c2f357` | `UpdateCheckSystemTask` |
| [Clean Up After Media Manager Upgrades](../site/content/manual/system-tasks/clean-up-after-media-manager-upgrades.md) | `clean-up-after-media-manager-upgrades` | `82dce7a0` | `CleanUpAfterUpgradesSystemTask` |
| [Clean Up Tabularr Data](../site/content/manual/system-tasks/clean-up-tabularr-data.md) | `clean-up-tabularr-data` | `aa11a5b7` | `FileCleanupSystemTask` |
| [Clear Connection Data](../site/content/manual/system-tasks/clear-connection-data.md) | `clear-connection-data` | `c1ea4d0a` | `ConnectionDataClearSystemTask` |
| [Compress Update Backups](../site/content/manual/system-tasks/compress-update-backups.md) | `compress-update-backups` | `54e25720` | `CompressUpdateBackupsSystemTask` |
| [Deep Scan & Update](../site/content/manual/system-tasks/deep-scan-update.md) | `deep-scan-update` | `46b98506` | `LibraryScanSystemTask` |
| [Delete Provider Details](../site/content/manual/system-tasks/delete-provider-details.md) | `delete-provider-details` | `5e7bdd12` | `DeleteProviderDetailsSystemTask` |
| [Empty Trash](../site/content/manual/system-tasks/empty-trash.md) | `empty-trash` | `a7e6fd3d` | `TrashEmptySystemTask` |
| [Export Library List](../site/content/manual/system-tasks/export-library-list.md) | `export-library-list` | `f1a3180f` | `LibraryListExportSystemTask` |
| [Export Support Database](../site/content/manual/system-tasks/export-support-database.md) | `export-support-database` | `a7825133` | `CreateSupportExportSystemTask` |
| [Export Support Logs](../site/content/manual/system-tasks/export-support-logs.md) | `export-support-logs` | `d1f1d7e4` | `SupportLogsExportSystemTask` |
| [Export Table View as CSV](../site/content/manual/export-tasks/export-table-view-as-csv.md) | `export-table-view-as-csv` | `09d9afa7` | `ExportAsCsvSystemTask` |
| [Fetch Other Orders](../site/content/manual/system-tasks/fetch-other-orders.md) | `fetch-other-orders` | `6e993606` | `FetchOtherOrdersSystemTask` |
| [Find Unrecorded Trash Files](../site/content/manual/system-tasks/find-unrecorded-trash-files.md) | `find-unrecorded-trash-files` | `ee46c31f` | `FindUnrecordedTrashSystemTask` |
| [Finish Media Server Reads](../site/content/manual/system-tasks/finish-media-server-reads.md) | `finish-media-server-reads` | `aaae34bd` | `FinishMediaServerReadsSystemTask` |
| [Finish Restores](../site/content/manual/system-tasks/finish-restores.md) | `finish-restores` | `8e1ef84d` | `FinishRestoresSystemTask` |
| [Finish Stopped Renames](../site/content/manual/system-tasks/finish-stopped-renames.md) | `finish-stopped-renames` | `c5a94e17` | `FinishStoppedRenamesSystemTask` |
| [Get Latest from All Emby Libraries](../site/content/manual/system-tasks/get-latest-from-all-emby-libraries.md) | `get-latest-from-all-emby-libraries` | `17fdcb5c` | `MediaServerSyncSystemTask` |
| [Get Latest from All Jellyfin Libraries](../site/content/manual/system-tasks/get-latest-from-all-jellyfin-libraries.md) | `get-latest-from-all-jellyfin-libraries` | `506e6fc9` | `MediaServerSyncSystemTask` |
| [Get Latest from All Plex Libraries](../site/content/manual/system-tasks/get-latest-from-all-plex-libraries.md) | `get-latest-from-all-plex-libraries` | `e2c0a608` | `MediaServerSyncSystemTask` |
| [Get Latest from Emby](../site/content/manual/system-tasks/get-latest-from-emby.md) | `get-latest-from-emby` | `b299c95a` | `LibraryScanSystemTask` |
| [Get Latest from Jellyfin](../site/content/manual/system-tasks/get-latest-from-jellyfin.md) | `get-latest-from-jellyfin` | `73a56416` | `LibraryScanSystemTask` |
| [Get Latest from Media Managers](../site/content/manual/system-tasks/get-latest-from-media-managers.md) | `get-latest-from-media-managers` | `0a44d5f0` | `LibraryScanSystemTask` |
| [Get Latest from NFO Files](../site/content/manual/system-tasks/get-latest-from-nfo-files.md) | `get-latest-from-nfo-files` | `7c1de84a` | `LibraryScanSystemTask` |
| [Get Latest from Plex](../site/content/manual/system-tasks/get-latest-from-plex.md) | `get-latest-from-plex` | `035ebe58` | `LibraryScanSystemTask` |
| [Get Latest from TMDB](../site/content/manual/system-tasks/get-latest-from-tmdb.md) | `get-latest-from-tmdb` | `2522e26c` | `LibraryScanSystemTask` |
| [Get Latest from TVDB](../site/content/manual/system-tasks/get-latest-from-tvdb.md) | `get-latest-from-tvdb` | `92a9f0b3` | `LibraryScanSystemTask` |
| [Get Recent Changes from Managers and Servers](../site/content/manual/system-tasks/get-recent-changes-from-managers-and-servers.md) | `get-recent-changes-from-managers-and-servers` | `8f33f57a` | `RecentChangesSyncSystemTask` |
| [Get Recent Changes from Metadata Providers](../site/content/manual/system-tasks/get-recent-changes-from-metadata-providers.md) | `get-recent-changes-from-metadata-providers` | `dd26fdf5` | `LibraryScanSystemTask` |
| [Install External Tools](../site/content/manual/system-tasks/install-external-tools.md) | `install-external-tools` | `34c8eda0` | `InstallExternalToolsSystemTask` |
| [Install Update](../site/content/manual/system-tasks/install-update.md) | `install-update` | `a41edb3f` | `InstallUpdateSystemTask` |
| [Library Scan](../site/content/manual/system-tasks/library-scan.md) | `library-scan` | `bb3ab062` | `LibraryScanSystemTask` |
| [Look for New Orders](../site/content/manual/system-tasks/look-for-new-orders.md) | `look-for-new-orders` | `bc2eaf70` | `LookForNewOrdersSystemTask` |
| [Mark New Subtitles as Checked](../site/content/manual/system-tasks/mark-new-subtitles-as-checked.md) | `mark-new-subtitles-as-checked` | `d6082dac` | `MarkNewSubtitlesCheckedSystemTask` |
| [Matcher Calibration](../site/content/manual/system-tasks/matcher-calibration.md) | `matcher-calibration` | `afd4e3e8` | `MatcherCalibrationSystemTask` |
| [Measure Folder Sizes](../site/content/manual/system-tasks/measure-folder-sizes.md) | `measure-folder-sizes` | `82ba9f5d` | `MeasureFolderSizesSystemTask` |
| [Optimize Databases](../site/content/manual/system-tasks/optimize-databases.md) | `optimize-databases` | `a5f0a296` | `DatabaseOptimizeSystemTask` |
| [Prune History and Logs](../site/content/manual/system-tasks/prune-history-and-logs.md) | `prune-history-and-logs` | `748b6b6d` | `PruneHistoryAndLogsSystemTask` |
| [Purge Scanned Data](../site/content/manual/system-tasks/purge-scanned-data.md) | `purge-scanned-data` | `b4631100` | `PurgeScannedDataSystemTask` |
| [Re-read Absolute Numbers](../site/content/manual/system-tasks/re-read-absolute-numbers.md) | `re-read-absolute-numbers` | `0f412423` | `LibraryScanSystemTask` |
| [Re-read MediaInfo](../site/content/manual/system-tasks/re-read-mediainfo.md) | `re-read-mediainfo` | `3dd385ff` | `RereadMediaInfoSystemTask` |
| [Re-read Release Facts](../site/content/manual/system-tasks/re-read-release-facts.md) | `re-read-release-facts` | `05b7ea32` | `RereadReleaseFactsSystemTask` |
| [Read Audio for Subtitle Checks](../site/content/manual/system-tasks/read-speech-profiles.md) | `read-audio-for-subtitle-checks` | `55d2172f` | `ReadSpeechProfilesSystemTask` |
| [Read Detailed MediaInfo](../site/content/manual/system-tasks/read-detailed-mediainfo.md) | `read-detailed-mediainfo` | `344efb6d` | `ReadDetailedMediaInfoSystemTask` |
| [Read Missing MediaInfo](../site/content/manual/system-tasks/read-missing-mediainfo.md) | `read-missing-mediainfo` | `a3596770` | `MediaInfoSyncSystemTask` |
| [Read New Subtitles](../site/content/manual/system-tasks/read-new-subtitles.md) | `read-new-subtitles` | `ea79ef4f` | `ReadNewSubtitlesSystemTask` |
| [Rebuild Episode Matches](../site/content/manual/system-tasks/rebuild-episode-matches.md) | `rebuild-episode-matches` | `2546dd68` | `RebuildEpisodeMatchesSystemTask` |
| [Rebuild File Added Dates](../site/content/manual/system-tasks/rebuild-file-added-dates.md) | `rebuild-file-added-dates` | `a37d48ec` | `RebuildFileAddedDatesSystemTask` |
| [Rebuild Music Credits](../site/content/manual/system-tasks/rebuild-music-credits.md) | `rebuild-music-credits` | `e6bac94b` | `RebuildMusicCreditsSystemTask` |
| [Rebuild Title Metadata](../site/content/manual/system-tasks/rebuild-title-metadata.md) | `rebuild-title-metadata` | `ea85805a` | `RebuildTitleMetadataSystemTask` |
| [Record Trash Drives](../site/content/manual/system-tasks/record-trash-drives.md) | `record-trash-drives` | `07c478db` | `FindTrashFoldersSystemTask` |
| [Record Trash Moves](../site/content/manual/system-tasks/record-trash-moves.md) | `record-trash-moves` | `54415b89` | `RecordTrashMovesSystemTask` |
| [Restore Backup Copy](../site/content/manual/system-tasks/restore-backup-copy.md) | `restore-backup-copy` | `7a631241` | `BackupCopyRestoreSystemTask` |
| [Restore File Version](../site/content/manual/system-tasks/restore-file-version.md) | `restore-file-version` | `397a792f` | `FileRestoreSystemTask` |
| [Restore Watch History](../site/content/manual/system-tasks/restore-watch-history.md) | `restore-watch-history` | `56b77da5` | `WatchHistoryRestoreSystemTask` |
| [Restore Watch History After Renames](../site/content/manual/system-tasks/restore-watch-history-after-renames.md) | `restore-watch-history-after-renames` | `6f3d725e` | `WatchPutBackSystemTask` |
| [Save Posters](../site/content/manual/system-tasks/save-posters.md) | `save-posters` | `a858a242` | `SavePostersSystemTask` |
| [Save Watch History](../site/content/manual/system-tasks/save-watch-history.md) | `save-watch-history` | `eaed39c0` | `WatchHistorySaveSystemTask` |
| [Scan & Update](../site/content/manual/system-tasks/scan-update.md) | `scan-update` | `df67aee3` | `LibraryScanSystemTask` |
| [Set Episode Order in Media Servers](../site/content/manual/system-tasks/set-episode-order-in-media-servers.md) | `set-episode-order-in-media-servers` | `79e7bc1a` | `SetEpisodeOrderSystemTask` |
| [Sync Title Tags](../site/content/manual/system-tasks/sync-title-tags.md) | `sync-title-tags` | `15411cb5` | `SyncTitleTagsSystemTask` |
| [Update Library Statistics](../site/content/manual/system-tasks/update-library-statistics.md) | `update-library-statistics` | `02abd637` | `UpdateLibraryStatisticsSystemTask` |

## Adding a new task

These steps add a built-in task. A user adds a task of their own as one file in the data
root's `tasks/` folder, which [SCRIPT_TASKS.md](SCRIPT_TASKS.md) describes. Steps 2 to 6 apply
to a script too, except that a script cannot declare a `stagedAdjustment`.

1. Create the class in `src/Tasks/User/`, extending `AbstractBatchProcessor`, and give it a
   `#[Task(key: …, label: …, writesFiles: …, description: …, icon: …, category: …)]`
   attribute. That is the registration, and `TaskClassScanner` discovers it. There is no
   factory entry to add and no registry list to append to. The class goes in the folder its
   category names: `Find`, `Check`, `Audio`, `Export`, `Fix`, `Manage`, `Metadata`, `Rename`, `Report`,
   `Subtitles`, or
   `Convert`. The one `edit` task sits in `Convert` with the other container rewrites, and the
   `connections` tasks sit in `Manage`, where they were before that category was split from it,
   because a class file that moved would stay behind on every upgraded install. A new category
   takes its place in `TaskCategories::ORDER`, which every list of categories follows.
   `UserTaskFolderTest` holds the map. The label names no product, which
   `TaskLabelNamesAProductTest` checks.

   The key is the task's permanent identity, and nobody edits it. Run
   `php tools/new-task-key.php "<label>"`, which records a fresh key in
   `tools/task-keys.json` and prints it. `TaskKeysLockTest` fails a task with no key or with
   a key the lock never issued. Add the task's row to the tables under
   [Task identity](#task-identity), which `TaskEngineTaskTableTest` prints when they differ.

   The picker shows up to two lines of `description`. The options panel repeats the full text.
   An optional `notice: ['message' => '…', 'type' => 'info']` adds a callout above the options.
   Notice types are `info`, `warning`, and `danger`. The message is plain text and describes
   a task-wide rule or consequence that the option descriptions do not cover.

   `requiresOneOf: ['option_key', …]` names options of which at least one must be set.
   Lists need a nonblank item, checkboxes must be true, numbers must be positive, and text
   must be nonblank. Each named key belongs to `optionsSchema` and has an unset default.
   The panel shows an info notice above the task's own notice and disables Run until a
   named option is set. Web, API, trigger, schedule, and CLI launches enforce the same rule
   after defaults, presets, and per-run options resolve. `keep_forced` alone does not enable
   [Remove Subtitle Tracks](../site/content/manual/subtitle-tasks/remove-subtitle-tracks.md) because it removes nothing.

2. Override `processItem(TaskRunFile $taskRunFile): Result<ProcessOutcome>`. Return a
   `ProcessOutcome` that says what happened, with its `FileReport`, and mark a change only
   when the task made one. [TASK_OUTCOMES.md](TASK_OUTCOMES.md) describes the resolution, the
   effects, and the evidence a change needs, and [TASK_FILE_REPORTS.md](TASK_FILE_REPORTS.md)
   the report every result carries. A dry run returns a would-change outcome with the report
   a real run would write, never `Result::dryRunNoOp()`.

   Declare the result profile and its words on the attribute. `resultProfile` is `Mutation`
   by default, `Metadata` with a `changeVerb` for a task whose change lands on a Servarr
   record or a sidecar, `Finder` with `resultWords` for a finder, and `Inspection` only for a
   task that writes nothing. Set `changeVerb` when "modified" would mislead, as on a copy,
   move, rename, convert, or extract.

   A task whose work and verdict cover a whole season or title declares
   `reportUnit: ReportUnit::Season` or `ReportUnit::Title`, and names its unit in the `noun` and
   `nouns` of `resultWords`, as 'title folder'. The runner then gives each unit one row, raises a
   smaller batch mode to the unit, and counts the run in units. A task that reports by file but
   whose rows are no files, as Remove Empty Title Folders' folders, names them in the `row` and
   `rows` of `resultWords`, so the task monitor counts them as folders. The task gives each file its own
   outcome, and the unit its report with `reportUnit()`. A task that only batches by title for
   speed, as a media manager rename does, keeps `ReportUnit::File`.
   [TASK_OUTCOMES.md](TASK_OUTCOMES.md) "Report units" holds the rules.
3. Declare real options rather than baking numbers into the body, following the checklist in
   CODING_STANDARDS "Task options". Set `mutatesFiles: true` if it writes, renames, or
   deletes the file in place, and have its `processItem()` call `claimFileForMutation()` once
   it has decided a change will happen.
4. Declare `writesFiles`. It is required and has no default: true when the task can create,
   change, move, or delete a file that is not inside one of the app's own directories, and
   false for a finder, an analyzer, or a task whose whole output is metadata. It is not
   `mutatesFiles`, which says whether its runs take turns on a path and is false for Copy
   Files and [Extract Subtitles](../site/content/manual/subtitle-tasks/extract-subtitles.md), both of which write beside the user's media.
   `TaskWritesFilesInventoryTest` fails the build on a task that leaves it out, and
   [LIBRARY_ACCESS.md](LIBRARY_ACCESS.md) is what reads it.
   Declare `schedulable` too, which also has no default. It is `Schedulable::Yes` when a
   schedule may run the task again and again, and the case that says why not otherwise, as
   [Scheduling a task](#scheduling-a-task) describes. `TaskScheduleInventoryTest` takes the
   new task's answer. A task that Run Task offers declares `triggerable` as well, which has no
   default either, as [Starting a task from a trigger](#starting-a-task-from-a-trigger)
   describes, and `TaskTriggerInventoryTest` takes that answer. A task that rewrites or renames a
   file in place also declares `leavesDiscTreesWhole`, which `TaskDiscTreeInventoryTest`
   checks.
   Declare `outputIsProcessed` when the task replaces a file and has no reason of its own to
   leave a file alone, as Remux has none. The library gives the replaced file a new row, and
   Skip Processed Files knows a file by its row, so without it a second run takes the first
   run's output. A staged output that a person accepts later is marked the same way, because
   Accept Staged Output writes the row of the file it installed once the library has that row.
   Declare `removesFiles` when the task takes its files out of the library and puts nothing made
   from them in their place, which the Block Move to Trash safety policy refuses. Such a task is
   refused a folder that holds a library and a run over every library, unless it also declares
   `removesOnlyWhatItFinds`, because it takes out only the files it finds to be of its kind among
   those it is given, as Remove Release Leftover Files does. A task that
   trashes another file to take its name calls `replacementRefusal()` first.
   `TaskRemovesFilesInventoryTest` holds both.
   Declare `movesFiles` when the task moves or deletes the files it is given and declares neither
   `renamesOnly` nor `removesFiles`, so a run of it on a whole library takes turns with the runs in
   that library. Add the task to one of the two lists of `TaskMovesFilesInventoryTest`.
   Declare what the task's label needs: `renamesOnly` for a rename, `keepsNoCopy` for an
   in-place edit, `fileHistoryRestores` beside it when the task records its track properties
   for File History, `changesConnectedApps` for a task that writes no file and changes a
   connected app, `#[ChangesMediaServer]` beside `#[Task]` for the change in a media server it
   exists to make, `lossy` for a re-encode, `removesTracks` for a run that can leave a video
   without some of its tracks, and `takesFilesOut` for one that can take files out of the library
   with nothing in their place. A task that declares `takesFilesOut` or `removesFiles` also declares
   `removesFilesTitle`, the tooltip of its Removes Files label. [Task labels](#task-labels) lists the rules, and
   `TaskEffectInventoryTest` and `TaskRemovalLabelsInventoryTest` take the new task's rows.
   Declare `searchTerms` for words a person may search for the task by that its name and
   description do not hold, as [Task search terms](#task-search-terms) says.
5. Declare `requiredTools` for an external tool no file the task can take works without, so
   a launch on a machine without it is refused before a job exists. A task with a file that
   works without the tool, such as one with nothing to fix or one read from a stored reading,
   declares it in `toolsFor` instead, keyed by the files that need it, such as `ToolFiles::MKV`,
   so the task's manual page names every tool a run can reach. A file that needs a tool that
   cannot run is skipped with the tool's own diagnosis as its reason, such as "mkvmerge is not
   installed, or not on this machine's PATH", and the step that mends it below, because
   `CommandRunner` gives the refused command the tool as its failure reason and the batch
   processor finds it in the cause chain. A wrapper of a command's failure keeps it with
   `withCause()`. Run Task names a `toolsFor` tool that cannot run, and a model of `models` that
   is not installed, on the task's row while the task stays launchable, and a run whose every file
   needs one stops before its first file with one sentence that names it and where to install it,
   which `TaskNeeds` and `RunStartNeeds` decide, each step right after the causes it mends. A task
   whose files need a model for only some of their tracks, as the four tasks that read image-based
   subtitles need a Tesseract model per language, implements `ChecksFileNeedsInterface`, which reads the stored tracks of each file
   through `ImageBasedModelNeeds`, and `TasksThatReadWithTesseractCheckTheirModelsTest` holds every
   task that needs Tesseract to it. `TaskManualPagesTest` fails a task page that names a
   tool its task declares neither way. Declare `stagesOutput` when the task produces a file
   that replaces or splits the original, which `TaskStagesItsNewVersionsInventoryTest` checks. A task
   that also edits an MKV where it stands takes `FinishedOutput::DESCRIPTION_WITH_MKV_EDITS` in
   `sharedOptionDescriptions`.
6. Emit progress through the reporter, and check `isCancelRequested()` in a long loop that
   runs no external command.
7. Test it. `AbstractBatchProcessor` gives dry-run for free, and a dry-run test that only
   asserts `isNoOp()` asserts nothing. The CODING_STANDARDS trap list has the detail.

## Notes

- A system task of several steps declares them with `StepStages`, and the task monitor lists them. A task
  of one step declares none, and the monitor shows its progress line and then its closing sentence.
- The engine covers every user task, the finders included. They are ordinary engine tasks.
- Per-run data is pruned through `tasks.prune.*` and job metadata far later through
  `jobs.prune.*`, and the durable change log is not pruned.
  [TASK_FILE_REPORTS.md "Retention"](TASK_FILE_REPORTS.md#retention) has the periods.
- `php bin/run.php --list` prints every task's label, handle, and key, and the Run Task panel
  shows the ones it can launch.
