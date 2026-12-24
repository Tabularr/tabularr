---
covers:
  - src/Tasks/Batch/Models/ReportUnit.php
  - src/Tasks/Batch/Processors/ReportUnitGrouper.php
  - src/Tasks/Batch/Processors/ReportUnitTracker.php
  - src/Tasks/Batch/Processors/ReportUnits.php
  - src/Tasks/Execution/History/JobReportUnitRepository.php
  - src/Tasks/Execution/History/OutcomeTally.php
  - src/Tasks/Execution/History/ReportUnitState.php
  - src/Web/Presenters/TaskMonitorUnitRow.php
  - src/Web/Views/partials/task-monitor-unit.php
  - src/Tasks/Batch/Results/ProcessOutcome.php
  - src/Tasks/Batch/Results/ProcessOutcomeBuilder.php
  - src/Tasks/Batch/Results/ItemResolution.php
  - src/Tasks/Batch/Results/MetadataChangeFact.php
  - src/Tasks/Execution/Models/JobLifecycle.php
  - src/Tasks/Execution/Models/TaskOutcome.php
  - src/Tasks/Execution/Models/TaskRunSummary.php
  - src/Tasks/Execution/Models/SystemTaskOutcome.php
  - src/Tasks/Execution/Models/TaskTerminalVerdict.php
  - src/Tasks/Execution/Models/TaskResultProfile.php
  - src/Tasks/Execution/Models/TaskResultWording.php
  - src/Tasks/Execution/Models/TaskResultSnapshot.php
  - src/Tasks/Execution/TaskJobLifecycle.php
  - src/Tasks/Execution/Support/TaskProgressReporter.php
  - src/Tasks/Execution/Support/TaskRunEventRecorder.php
  - src/Web/Presenters/TaskResultPresenter.php
  - src/Web/Models/TaskJobActions.php
---

# Task Outcomes

A run answers two questions about each file and one about itself. For each file, it says
whether the task evaluated it, skipped it, or failed on it, and what an evaluation changed,
matched, or would change. For the run, it says how the run ended, in one status and one
sentence. This document covers both and the way a run's progress reaches the screen.
[TASK_FILE_REPORTS.md](TASK_FILE_REPORTS.md) covers the words a run records about each file,
and [TASK_ENGINE.md](TASK_ENGINE.md) covers the engine that runs it.

## Resolution and effects

`processItem()` returns a `ProcessOutcome`, which keeps two questions apart.
[CODING_STANDARDS "ProcessOutcome"](CODING_STANDARDS.md#processoutcome--one-resolution--orthogonal-effects)
states the binding rules, and `ProcessOutcomeEffectInvariantsRule` enforces them.

| Question | Values | Rule |
|---|---|---|
| Resolution, the `ItemResolution` | `Evaluated`, `Skipped`, `Failed` | Exactly one per file. `total = evaluated + skipped + failed` |
| Effects | `changed`, `matched`, `wouldChange`, `needsUpdate` | Only on `Evaluated`. `changed` and `wouldChange` never meet |

- `changed` needs evidence of where the change landed: a `FileReplacement` that
  `FileInstaller` recorded, a declared `OutputFile`, or at least one `MetadataChangeFact`. A
  change with none is an item error, "output-identity contract violated".
- A `MetadataChangeFact` is a change that lands off the file, such as a Servarr tag, a
  corrected field, or a written sidecar. Each becomes one durable `media_file_events` row. A
  written sidecar's fact carries the path it wrote, which the task monitor opens the file by,
  and the file's time and size right after the write, which it compares the file with.
  Facts survive a failed outcome without effects and are dropped on a skipped one.
- `needsUpdate` rides with `changed` and asks for a Servarr rescan.
- A library scan's `changed` also counts the rows it marked missing, which its files total does
  not hold, so a scan of a library whose files were all deleted reports a total of 0.
- A staged outcome is evaluated with its outputs held for the user. It carries no other
  effect and no outputs, so nothing after an install runs for it.
- A deferred outcome is a skip for a file another program holds, or for a file whose value
  waits for a read Tabularr makes in the background, its Detailed MediaInfo or the program
  that wrote its statistics tags, counted apart as `result_deferred`. FILE_USE.md names the
  causes.

The absence of an effect on an evaluated file is worded by the task's result profile, and
its report says why. A file rejected before candidacy, by the include and exclude rules, has
no outcome at all. `jobs.scope_file_count` counts the files found before those rules, and
`result_total` starts after them.

The two questions stay apart because a single disposition could not say "evaluated and
matched" or "evaluated and would change", and a count of "processed" mixed files that ran
with files that were set aside.

## Accounting

A run's counts live on the `jobs` row, and they are the canonical numbers every surface
reads.

| Column | Counts |
|---|---|
| `scope_file_count` | Files discovered before the input rules |
| `result_total` | Candidate files |
| `result_evaluated`, `result_skipped`, `result_failed` | The three resolutions |
| `result_deferred` | The skipped files another program held, or whose value waited for a read Tabularr makes in the background |
| `result_changed`, `result_matched`, `result_would_change` | The effects |

A running batch writes its tally so far with each coalesced progress write, so a dashboard
read shows a running job's counts without counting its file rows. Every file hands the tally on as
it settles, a skipped file too, though a skip ticks no progress of its own.
`TaskJobLifecycle::recordTerminal()` writes the final tally, sweeps the files that never
resolved, and marks the job finished, in that order. A run that ends because it read a stop, from
Cancel, a time limit, or a stop whose signal never came, has its tally written by
`TaskJobLifecycle::recordCounts()` before the canceled write, and a stop by signal writes the tally
no progress write carried yet through `RunStopWrites`, because the canceled sentence on the Task
Dashboard is made from these columns. A count that matters gets its own
column through `SchemaMigrator` rather than being folded into another.

## Result profiles and words

Each task declares how its results are worded, through `#[Task(resultProfile: …)]`. The
profile is never inferred from a nonzero counter or from `mutatesFiles`, because a finder
can read files and a file-safe task can add an output, and neither fact selects the words.

| Profile | For | Change word | Examined word |
|---|---|---|---|
| `Mutation` | A task that changes the file, the default | `changeVerb`, else "modified" | "processed" |
| `Metadata` | A task whose change lands on a Servarr record, a tag, or a sidecar | `changeVerb`, else "updated" | "processed" |
| `Finder` | A task that finds files | The match word of `resultWords`, else "found" | "checked" |
| `Inspection` | A task that writes nothing | None | "processed" |
| `System` | Every system task, forced by `TaskDefinition` | The verb its `SystemTaskCount` names, as "saved" | "checked", or the word its count names |

A Finder names its rows with `resultWords`: `match` for a file it found, `related` for a
file it recorded as context and `not_match` for a file it checked and passed, as
`['match' => 'Untracked', 'not_match' => 'Tracked']`. An omitted word is Found, Related, or
Not a match. The task monitor's tabs of a Finder's run are its three words, and a related file,
whose `job_files` row is not a match and holds task data or a group link, counts under the
related word's tab rather than under the not-match word's, as `TaskMonitorTab::Related` reads it. A run that found nothing reads "None untracked", which needs an adjective, so a
Finder whose match word is a noun also declares `none`, as `'none' => 'No skips'`, and the
singular and plural it counts in, as `'noun' => 'skip', 'nouns' => 'skips'`, so its count reads
"1 skip" and "3 skips" where the match word, a label, would read "1 skips". A task of any profile
that reports by season or title names its unit in `noun` and `nouns`, as `'noun' => 'title folder',
'nouns' => 'title folders'`, so a run reads "2 of 2 title folders renamed", as "Report units" below says.
A unit task that names none counts in "seasons" or "titles". A task whose rows are no files, though it
reports by file, names them in `row` and `rows`, as `'row' => 'folder', 'rows' => 'folders'` on Remove
Empty Title Folders, and the task monitor's progress line, its dry-run sentence, and both Run for Real
buttons with their questions count and name the rows in them, as "3 of 3 folders" and "Run for Real on
2 Folders". It is apart from `noun`, because a unit task's noun names its unit while the same words
count the files of its units as files. `TaskResultWordsContractTest` fails on a `noun` without its
`nouns`, and on a Finder that declares `none` without both. A Finder never declares
`changeVerb`, which `TaskResultWordsContractTest` holds.
`processedVerb` overrides the examined word and never carries an accomplishment, because a
running copy that said "copied" would claim files it has not copied yet.

A task that writes anything and claims `Inspection` reads as a no-op, "1 file processed",
after a run that pinned tags. `TaskRegistryTest` fences the Metadata set and the Mutation
tasks that override the verb.

`TaskResultWording` resolves the declaration against the profile's defaults. A launch stores
the profile, the words, and the `resultLayout` as a `TaskResultSnapshot` in
`jobs.result_snapshot_json`, and the task's declared columns in `jobs.result_columns_json`.
`TaskJobLifecycleRepository::createJob()` refuses a run without a snapshot. Every reader uses
the run's snapshot, so a task whose words or layout change leaves its older runs reading as
they ran.

A task that declares `resultListsRemovedFiles: true` stores it in the snapshot too, and its
results view lists every file the run settled as changed or unchanged, live or not, in place of
the live files the run holds results for. A matched row there is a removed file, and the grid
draws its library columns struck through. List Library File History is the one such task.

A layout entry that names a result column may carry `sort`, `asc`, or `desc`. The results view
opens sorted by the first such column unless the reader chose a sort, as
[Find Renamed Title Folders](../site/content/manual/find-tasks/find-renamed-title-folders.md) opens with its
most serious differences first. `resultTasks` names the task classes the results view offers
in its strip for the rows a reader selects. Each opens that task's options for the
selection, so nothing runs without a further click.

The strip's counts come from `TaskResultPresenter::outcomesForJob()`, one badge per count. A
finder's badge leaves out how many files it checked, and its tooltip holds the whole sentence.

## Report units

`#[Task(reportUnit: …)]` declares what one row of a run's report stands for: `ReportUnit::File`,
the default, `Season`, or `Title`. The unit follows the task's name, so a run never chooses it:
Rename Title Folders to Match Media Manager counts title folders, and Find Mixed Resolution judges
a season. No task works per library, so there is no library unit.

| Unit | Tasks |
|---|---|
| `Season` | Find Mixed Audio Language, Find Mixed Release Groups, Find Mixed Resolution, Find Mixed Streaming Platforms, Find Mixed Video Quality |
| `Title` | Rename Title Folders to Match Media Manager, Find Renamed Title Folders, Ask Connections to Rescan, Delete Title, Lock Titles and Summaries in Media Servers, Unlock Titles and Summaries in Media Servers, Write .plexmatch Files, Remove .plexmatch Files, Write Artwork Files, Add Locking Tags |
| `File` | Every other task, including those that batch by season, title or folder for speed, such as Find Abnormal Episode Bitrate, Rename Files in Media Manager, and Rename Files to Episode Order |

The task runner handles the unit, and no task groups its own rows.

- `ReportUnitGrouper` groups the files a run found by the unit, each unit at the place of its
  first file. A title is the title folder. A season is the title folder with the season folder
  above the file, or with the season the library database places the file in when no season folder
  holds it, which joins the title's folder of that season when it has one, so "Season 01" and a
  loose episode of season 1 are one row, and a movie is a season of its own title. A file in no title folder is a unit of its
  own, named by its file name. Units of one name, such as a series whose folders of one name sit in
  two libraries, name where each is after the title: the library, then the library's folder when one
  library holds both, then the folder that holds the title, and a unit whose name no other unit
  shares keeps its name.
- A unit's work and its row need all of its files in one batch, so `BatchProcessor` raises a
  smaller batch mode, `--batch-mode` included, to the unit and logs that it did. A title batch and
  a batch of the whole run keep a season whole, and a directory batch keeps no unit whole, because
  the folders a run names can part a title. A stop between batches leaves whole units done or not
  reached.
- A task that compares the files of each season with each other declares
  `ComparesSeasonFilesInterface`, as the Find Mixed tasks and the Find Abnormal Episode tasks do, and
  `BatchProcessor` gives it batches of one season whatever batch mode is asked, and logs that it did,
  because the task takes its batch as the season: a title batch or a batch of the whole run would
  compare a file with other seasons, and a batch of one file would compare it with none.
  `SeasonComparingTaskInventoryTest` holds every task whose own batch mode is a season to it.
- `JobReportUnitRepository` writes one `runtime.job_data_groups` row for each unit, keyed by its
  title folder, or its title folder and season joined by `|`, with a `seq`, a `state`, the mix of
  its files in `counts_json`, and the task's report for the unit in `report_json`. Each listed
  file names its unit in `job_listed_files.unit_id`. A group that is no unit, such as Rename Files
  to Episode Order's server group, keeps a NULL `seq`.
- `ReportUnitTracker` writes and announces a unit's row when its first file starts and when its
  last file ends, never once for each file, as one `task.unit.updated` event, and the task monitor
  of a unit run pulls on that event alone.
- A unit takes the state of its worst file, in this order: Failed, Blocked, Deferred, Staged,
  Changed or Would Change, Unchanged, Skipped. `ReportUnitState` stores it, with Blocked and
  Deferred as a unit's own states, so a unit's tab is its state alone and the chips count units
  without reading the run's files. A unit that changed a file and ended skipped or deferred, as a
  title whose video went to the trash while its NFO file was in use, is counted apart in the run's
  `unit_counts_json` as `also_changed`, so the run's line reads "1 title changed; 1 file deferred
  because it is recently modified." and its row "1 title deleted; 1 deferred" rather than say that
  nothing was processed. A unit run in which nothing changed and every unit was deferred counts the
  files it deferred, not the units, because Retry Deferred retries files: two titles that deferred
  five files read "Nothing was processed: 5 files were deferred because they are recently
  modified." `TaskRunSummary::countsMessage()` writes both sentences.
- A task gives a unit its report with `AbstractBatchProcessor::reportUnit()`. A season finder
  records the season's values with `recordGroupResult()` under the unit's own key, so they land on
  the unit's row, and reports a mixed season as "The season's episodes have 3 release groups".
  Each file keeps its own outcome and report, and no file says that another file holds its title's
  row.
- Every changed file of a title keeps the title's change in its own history, because a renamed
  title folder moves each file and a locked or matched series is each file's series. The change is
  also each file's evidence for the output check, and a folder's history shows the run's changes to
  its files as one.
- The end of a run gives every unit it left queued or in flight the state of its files once they
  are swept, and counts the units again. A unit a stopped run never reached reads "Not reached
  before the run was canceled", as its files do, and a unit it was working on, whose files it left
  unfinished with one of them in work, reads "Canceled while the run was working on it". The
  progress band names each kind apart from the units it counts as done.

A job is stamped with its unit when the run starts, in `jobs.report_unit`, and keeps its unit counts
in `jobs.unit_counts_json` beside the file counts. The `result_*` columns, and `counts` in
`/api/v1`, stay file counts. `TaskJob::inReportedUnits()` reads a unit run in its units, which the
Task Dashboard with its bars, the task results list, the monitor's progress band and chips, and the
closing sentence count in, in the task's own noun, as "12 of 40 title folders renamed". A run that
counts title folders always gives both numbers, the folders it renamed or would rename and the ones it
looked at, which `TaskResultWording::partOfWhole()` words from the unit counts, and a noun that names
what the task wrote, as "2 .plexmatch files written", stands alone. The monitor reads
the unit from the job, so a run recorded before units keeps listing its files. The API adds `unit`
and `unitCounts`.

The task monitor lists a unit run's units, one row each, named by the series or movie folder or by
the show with its season. When a name runs longer than the row, the row shortens the folder's part
and keeps whole what follows it, the library that tells two folders of one name apart and the
season, because `ReportUnitGroup::nameParts()` splits the name where the unit's key says the folder
ends, and the row's tooltip holds the whole name. A browser leaves up to a character's width
empty after the ellipsis of a shortened text, so `app/task-monitor` gives the folder's
part the width of the characters that fit and the ellipsis, up to its last character that is not a
space, measured in the page's own pixels while the monitor still opens at a smaller scale, and the
ellipsis runs into what follows, as "Learned t…: Season 01". The row's result line is the task's report for the unit, and the line
under it counts the mix of its files, as "20 files: 19 renamed, 1 failed". A unit the task gave no
report reads that count alone as its result line. The row is closed until the reader opens it, and it then lists its files, each with its
own report. A search finds a unit by its own name or by its files' names. An action that picks
files of a unit run takes whole units: Retry of a failed or blocked unit, Retry Blocked, Retry
Deferred, and Read Detailed MediaInfo and Run Again run every file of each unit they pick, Run for Real takes
everything the dry run ran on, and the Run for Real button that counts found units takes every file of each
unit the dry run would change, failed on, or put off. A unit's own actions sit on its row, and a file's actions on the file's row inside it.
A file's own task history, on its page, stays one entry per file.

## Result sentence

`App\Web\Presenters\TaskResultPresenter` is the single authority for the sentence the
dashboard, the monitor, the activity cards, and the history show. It never renders an
unlabeled `X/Y` ratio. A file counts in one clause, so "processed" counts the files the task looked
at and left alone. The whole of a part, as in "9 of 73,200", is every file the task attempted.

| Case | Renders |
|---|---|
| Mutation, partial | `9 of 73,200 files modified` |
| Mutation, all modified | `3 files modified` |
| Mutation, none modified | `10 files processed` |
| Dry run | `27 of 500 files would be modified` |
| Finder, some matched | `12 untracked of 3,600 checked` |
| Finder, none matched | `3,600 checked; none untracked` |
| Metadata, partial | `3 of 10 files tagged` |
| Metadata, none changed | `10 files processed; no changes needed` |
| Inspection | `20 files processed` |
| The counts beside it, in order | `…; 2 failed; 3 blocked; 10 skipped; 3 deferred; 4 staged` |
| One count that is every file | `3 staged`, `2 failed` |
| One count, in a task's own noun | `1,100 title folders blocked` |
| Every candidate skipped | `Nothing checked; 4 skipped` |
| Zero candidates | `No matching files` |
| System task, partial | `1 of 12 titles changed` |
| System task, all of it | `32 posters saved` |
| System task, none changed | `7 connections checked; No changes needed` |
| System task with nothing to count | `No changes needed` |
| System task that counts nothing, or ran before system tasks counted | `Completed`, `Completed with errors`, or `Failed`, with no duration |
| Canceled, or failed with nothing counted | `Canceled`, `Failed` |
| Active | `8,400 of 73,200 processed`, or for a system task that knows its whole, `3 of 12 checked` |

Three rules govern every string. The sentence uses the reader's words rather than the
engine's. It is the shortest complete sentence, so a part that equals its whole collapses.
It claims nothing the counts do not support, so no sentence says "successfully" and a
failure is a count or nothing.

A run that skipped files because an output waits for them in Staged Files says so under the task's
name on the Task Dashboard, through `TaskDashboardRowPresenter::waitingInStagedFilesLine()`, as
"Skipped 3 files, because outputs of Convert to MKV were waiting in Staged Files", because `3 skipped`
alone does not say that the person has something to accept.

A canceled run's result reads `Canceled`, and its row on the Task Dashboard says under the task's
name what the run did before it stopped, through `TaskResultPresenter::canceledSentence()`, in the
task's own noun and change verb: `Canceled before any file was renamed.`, `Canceled after 2 series
were set.`, or for a dry run `Canceled after it found 52 files that would be renamed.`. A finder or
an inspection counts the files it checked, `Canceled after 120 files were checked.`, because what
it found is no change, and a system task, which counts no files, keeps its closing line. Where the
run went through more files than it counts, its skipped files among them, the line leads with
them, `Canceled after going through 40 files, and 3 files were renamed.` or `Canceled after going
through 12,603 files, before any file was checked.`, because a run that skipped every file it went
through still went through them. A failed file is one the run went through, and it is neither checked
nor changed.

The line of a run its time limit stopped says the same of the same counts, because `StoppedRunLine`
words both. It names the whole as well: `Stopped after 1 minute, the time limit per run, after going
through 47 of 247 files, and 3 files were modified.`, `…, and 40 files were checked.` for a finder or
an inspection, `…, after going through 47 of 247 files, before any file was modified.` for a run that
only skipped, `…, after 47 of 247 files were modified.` for one that changed every file it went
through, and `…, before any file was modified.` for one that went through none. A file whose work the
limit stopped counts with the files it did not reach, because the run did not go through it, unless an
earlier step had changed the file, which counts with the files the run modified. A season
or title run counts what it changed in its own noun and what it went through in files.

## Terminal status

A runner's `execute()` returns a `TaskOutcome`, which carries the run's terminal status and
its one closing sentence.

| Outcome | For | Status |
|---|---|---|
| `TaskRunSummary` | A per-item run, built from its `ProcessState` | `completed`, or `completed_with_errors` when a file failed |
| `SystemTaskOutcome` | A system task, which supplies its line and its `SystemTaskCount` | `completed`, or `completed_with_errors` when it says so, or `canceled` for a run its time limit stopped whose next run goes on from its place, through `TaskDeadline::runLimitStop()` |
| None | A payload-less success | `completed`, "Task completed." |

`failed` is never derived from counts. It belongs to a run that could not reach normal
finalization: a failure `Result` from `execute()`, a failed validation, a worker that never
started, a run time limit that stopped or skipped a file, a list of the run's files that could
not be saved, which stops the run before its first file, or a run whose every file needs a tool or
a model that cannot run here, which stops before its first file too, with one sentence that names
what is missing and where to install it, because every file would be blocked for the same cause. A run that finalized normally
is never wholly `failed` for a few failed files.

`TaskTerminalVerdict::fromOutcome()` turns the outcome into the status, the sentence, and
whether the run needs attention. A run needs attention when it failed, when files failed,
when every file was busy so nothing happened, or when it covered less than its scope. Such a
run keeps its sentence on the job row and closes at warning level. Any other run closes at
info and keeps no message. The verdict also says whether the sentence is only the count of the
run's failures, which the row keeps in `jobs.message_is_failure_count`, so the Task Dashboard
shows the run's leading failure reason in its place without matching the sentence's words.

Terminal status has one owner. `TaskWorkerService` and `TaskJobLifecycle::finalize()`, for a
CLI-owned job, both close through `TaskJobLifecycle::recordTerminal()`, and `markFinished()`
lets the first terminal write win. The write that wins raises the job's `task.finished` or
`task.failed` notification, and a cancel raises none. `BatchTaskFinalizer` flushes logs and returns the summary,
and writes no status. The worker then emits the one terminal progress event, carrying the
verdict's sentence, which is what `jobs.latest_log_line`, the monitor's "Last:" header and the
activity cards show. A task does not emit its own terminal event, because the worker's lands
after it and replaces the task's sentence.

`TaskRunSummary` takes two inputs for a run whose counts are honest and still misleading. A
closing sentence the task wrote supersedes the counts wording, as the library scan's does
for a directory it could not open. `scopeIncomplete` marks a run that covered less than it
was asked to, which needs attention without being a failure. A run that asked a media manager about
titles it has none of, in all or in one library folder, carries it too, because a wrong path mapping
answers so, unless the manager's own list showed that it does not have them at all.

A run in which files failed opens its sentence with the counts the Task Dashboard row's progress
column shows, as in "3,346 of 65,642 files failed, 62,296 were checked, and 3,171 would change."
A task that counts in its own words, a noun such as "title folder" or a phrase for its blocked
rows such as "not rescanned", names what it counts in its first count, so its closing line reads
as a sentence: "Completed: 4 title folders checked, 4 changed." and "Completed: 1,100 title
folders blocked.". A Task Dashboard row whose counts beside the headline are all it has names it
the same way, as "1,100 title folders blocked", and a task that counts plain files keeps its short
counts, as "2 blocked".
A file the task monitor lists under Blocked counts as blocked in the sentence and in its counts,
not as checked or skipped, so the sentence agrees with the monitor's chips, and the read-only
refusals and the files outside every library are among the blocked. `TaskRunSummary` keeps the
blocked skips and the blocked checks apart from the plain ones for this. A processor that adds to the sentence as a `ClosingNoteInterface` keeps its note on a run that listed
no file too, because Find Interlaced Videos says there how many HEVC videos its query could not see,
and without it the run would read as if every video was checked. Such a processor is also a
`LeavesScopeUncheckedInterface`, asked after the note, whose answer sets `scopeIncomplete`, so the run
keeps its sentence on its Task Dashboard row, in its monitor, and on the Events page. A processor that adds to the sentence as a `ClosingNoteInterface`, or as a settled folder's
closing sentence, names at most three things in each list it writes, the ones that matter most,
and says how many there are in all, because Run Info lists each one with its files, so a run of
500 names writes a sentence as short as a run of four. `ListWords::bounded()` words such a list,
and `ClosingNoteLengthTest` feeds each of these processors 500 names. The Task Dashboard row shows
the sentence in at most two lines, with the whole of it in its tooltip, and a chat notification
and the desktop app's notification cut it at `RunSentence::SHOWN` characters. The desktop app
raises its notification for a run nobody started only when `TaskOutcome::bringsNews()` says the
outcome holds news a person acts on, which a system task's outcome sets, such as Check for Updates
finding a new version, and a run over files never does. docs/DESKTOP.md has the rule.

## Events

`TaskRunEventRecorder` writes a run's two Events page rows, its start and its end, for the
worker and the CLI alike. A run a person started always records its end. A background run,
such as a schedule or a trigger, records its end only when its outcome is `notable()`: it
changed, failed, would change, hit its time limit, covered less than its scope, or did
nothing because its files were busy, read only, outside every library, or protected by a safety
policy. A scheduled scan that found nothing adds no row. The end row of a run that did nothing for
one of those reasons says why, as the run's own sentence does, and a run whose files Tabularr may
not write adds the reason the files report, such as the library folder Tabularr cannot write to,
which `ProcessState` counts by each refusal's sentence.

A failed run and a run that ended Completed with errors are both recorded as `task.failed`,
whose label on the Events page is "Task failed or finished with errors", so the sentence says
which it was. A failed run's says "'X' failed.", and a run that ended with errors says "'X'
finished with errors." followed by its own closing sentence, for a system task too, whose
outcome is no `TaskRunSummary`. The worker's own log line for such a run also says "finished
with errors", with the run's error sentence, rather than the status of the worker's own result,
which is a success.

Both rows read the job's origin, never its trigger source label. A start row is recorded only
for a person's or the CLI's origin, and a background run's end row closes with who started it,
such as "An API call started this run." for the origin `external`. An API call labeled `manual`
records no start row and ends with the API's sentence.

A run that Stop ended by ending its worker records its cancel row from
`TaskLifecycleService`, with the worker's own sentence, unless the worker stored one first. A
queued run that Stop ended before a worker claimed it records a cancel row saying it was
canceled before it started, and no start row. A cancel that lost the race to a worker records
nothing, because that worker records the run.

A run whose worker ended without recording its end records it through `StoppedRunEvent`,
because its start row may be stored already and would read as a run still going. The orphan
reconciler records it for a worker that died, at the status it ends the run with: a run the
app's stop ended, a run an update ended, a worker that never started, one that stopped
unexpectedly, or one the app could not confirm and that wrote nothing for an hour. The worker's
crash guard records it for an exception or a fatal exit. Each records once, only from the
write that ended the run and only when no end row of that kind is stored.

A system task whose work goes on after its run, as Install Update's does once Setup has started,
names what goes on in `SystemTaskOutcome::$goesOnAs`, such as "Tabularr is updating". The notification
of the window and the browser takes it as its title in place of the task's name and "finished", and the
run's end row is recorded as `task.started`, whose label is "Task started", because nothing is
finished yet.

The recorder also hands the run's `task.finished` or `task.failed` notification its Events
page sentence and whether the run changed something, which the Skip Unchanged Runs condition
reads. A user task changed something when it changed a file. A system task changed something
when its outcome is `notable()`, the same answer its Events row gets.

## Progress

`TaskProgressReporter` coalesces the progress write and its Mercure publish together.

| Rule | Value |
|---|---|
| A non-milestone update inside the window is dropped | `TASK_PROGRESS_EMIT_INTERVAL_SECONDS`, 0.35 s |
| A status change, a terminal state, a cancel request, and 100 percent flush at once | Always |
| The next line after `writeNextLine()`, which a task calls once a batch of work it cannot take back is committed, such as a purge's batch, waits for the database as a milestone does | Always |
| A line that starts work which reports nothing for a while, such as a refresh that starts fetching a chunk of titles, a scan step's opening, or a system task's step before a vacuum, is written at once, because the task calls `writeNextLine()` before it, or a service calls `LineChange::before()` on its listener, which `ScanProgressReporter` and `TaskScanProgressListener` pass on to `writeNextLine()`. `LinesBeforeSilentWorkAreWrittenAtOnceTest` lists each such line | Always |
| A non-milestone row write waits for another connection's write lock at most | `TASK_PROGRESS_WRITE_WAIT_MS`, 100 ms, then is left to the next write |
| The dashboard-wide publish rides at most once per | `TASK_PROGRESS_GLOBAL_PUBLISH_INTERVAL_SECONDS`, 1 s |
| A file names itself as current once in flight for | `TASK_FILE_IN_FLIGHT_MIN_SECONDS` |
| The process's buffered events land in `runtime.events` on the first write, then at most once per | `EVENTS_RUN_FLUSH_INTERVAL_SECONDS`, 30 s |

A failed or canceled update carries the last percent the reporter wrote rather than the one
passed to it, so the row and its event close at the percent the run reached. Only a
completed run closes at 100, as `JobLifecycle::endsAtFullPercent()` says.

An update is a snapshot that overwrites the last one, so coalescing drops intermediate
snapshots and never accumulated data. A tighter cadence is never the fix for a dropped
intermediate message. The database write is never gated on who is watching. The per-file
monitor stream and the Media Table row events are gated on whether the hub has a subscriber,
as [MERCURE_HTMX.md "Active-subscription presence"](MERCURE_HTMX.md#9a-active-subscription-presence)
describes.

## Task monitor

The Monitor button opens one of two bodies, chosen from the job's data rather than from an
allowlist of task kinds. `TaskJobActionResolver` builds `TaskJobActions`, and
`TaskJobActions::monitorMode()` decides.

| Mode | Offered when | Answers |
|---|---|---|
| `files` | The job lists files, or its task works file by file | What happened to each of my files? |
| `stages` | Otherwise, as for a library scan | Where is this up to, and is it still going? |

`files` wins when a job has both, because a task that touched files is asked about at the
level of its files. A file list is discovered as the work proceeds, so it can show only the
past. A stage list is declared before the run starts, as `ScanPlan::fromGates()` predicts a
scan's phases, so every step is on screen from the first second. The Logs button is live only
when the job captured output, and both buttons dim rather than open an empty modal.

A task adopts stages in two steps:

1. Build a `StageSnapshot` from `App\Core\Progress`, an ordered `list<Stage>` plus a `tail`
   for work belonging to no stage.
2. Hand the reporter a provider rather than a value, as
   `$reporter->setStageSnapshotProvider(fn() => $thing->stageSnapshot())`. The reporter
   invokes it only when it writes, so a task emitting once per file pays for one snapshot per
   window. The column `jobs.progress_stages_json`, the event key, and the panel follow.

`Skipped` is not `Done`. A stage reached with nothing to do says so through
`endPhase(skipped: true)`, because a phase with no work is still credited its share of the
percent bar, and a checklist that checks off work that never happened is the misreport the panel
exists to remove. `Partial` is not `Done` either. A step that finished and left part of its work
undone, such as a Save Watch History server with an account it could not read, ends through
`StepStages::doneWithErrors()`, and the panel shows it "done with errors" under a warning sign.
A run that could not do some of its work lists each piece with why through `StepStages::listFailed()`,
which `StageSnapshot::$failed` carries under the counts, the first 200 rows and how many more, as
Restore Watch History lists each mark the server did not keep. The rows are failures of the step that
runs when they are listed, so `StepStages::done()` ends that step with errors rather than done, and
lowers its count by them, so the count says how many of the items it went through did not fail, as
Restore marks counts the marks the server kept.

Batch runs declare outbound update rows when the run or file operation plan enables Servarr
updates or media server notifications. `LibraryChangeBroadcaster` reports each send from the
title group callbacks and the direct file operation tasks. A row activates for each send and
can activate again for a later title, and a row whose update was never needed is skipped
when processing ends. The observer is cleared after the batch run so a later task cannot
inherit its checklist.

A finished or canceled run offers to run its files again from the monitor's footer and from its
row on the Tasks page. Retry Failed takes the failed files, Retry Blocked the blocked ones, which
the task could not do its work on for a reason the file or the setup holds, such as a model that is
not installed, Retry Deferred the deferred ones, and Read Detailed MediaInfo and Run Again the files
that wait for their Detailed MediaInfo, each with its count. A failed row and a blocked row offer
Retry for their own file. A canceled run offers Run Again, the whole task on the same files and
options, as a failed run does on the Tasks page. Once a later run retries a run, the footer and the
row open that run instead, and Read Only Library Access turns the retries of a task that changes
files off. A retry whose cause is still missing meets the check at the start of its run, so it stops
at once and says what is missing.

### Row status

Each row of the files body takes one status from `App\Web\Presenters\TaskMonitorRowStatus`,
which is the one place that chooses the row's icon, the color of that icon, and the color of
the result line under the file name. `TaskMonitorRowStatusTest` fails when a status has no
icon, no icon color, no result color, or no line in the table below.

| Status | Icon | What the row means | Why the icon fits |
|---|---|---|---|
| `queued` | `fa-clock` | The file waits for its turn in the run. | A clock says the file is waiting. |
| `processing` | `fa-circle-notch` | The run is working on the file now. | The spinning ring is the busy sign used across Tabularr. |
| `changed` | `fa-circle-check` | The task made its change to the file. | The filled check says the work is done. |
| `would-change` | `fa-flask` | A dry run says the task would change the file, and nothing was changed. | The flask is the dry run's own icon, so the row reads as a trial. |
| `found` | `fa-magnifying-glass` | A Find task found what it looks for in the file. | The magnifying glass is the Find category's icon. |
| `passed` | `fa-circle-check` | A Check task found nothing wrong with the file. | The filled check says the file is fine. |
| `flagged` | `fa-triangle-exclamation` | A Check task found a problem in the file. | The warning triangle says the file needs a look. |
| `staged` | `fa-box-open` | The run made its output, which waits in Staged Files for Accept or Reject. | The open box is the Staged Files icon, so the row points to where the output waits. |
| `waiting-in-staged` | `fa-box-open` | The run left the file because an earlier output still waits in Staged Files. | The same box, because the file waits on that page too. |
| `unchanged` | `fa-check` | The task looked at the file, which needed nothing. | A gray bare check says the file is fine without a change, and stays quieter than a change made. |
| `skipped` | `fa-forward` | The run passed over the file, for a reason such as an earlier run having done it already. | The forward arrow says the run moved past the file. |
| `deferred` | `fa-hourglass-half` | The run put the file off, because another program was using it or a value of it waited for a read Tabularr makes in the background, and a retry can take it. | The hourglass says the file waits for a later try. |
| `blocked` | `fa-road-barrier` | The task could not do its work on the file, for a reason the file or the setup holds. | The barrier says something stands in the way. |
| `rejected` | `fa-xmark` | The run's output for the file was rejected in Staged Files, so the original stays. | The mark is Reject's own icon on the Staged Files page. |
| `restored` | `fa-rotate-left` | The original that the run replaced was put back afterward. | The turning arrow is Restore's icon, and the row also says "Original restored". |
| `failed` | `fa-circle-xmark` | The task failed on the file. | The filled cross is the failure icon used across Tabularr. |

The result line is the line of the row most people read, so it is the clearest one: the size of
the file name above it and weight 500, one step heavier, in every tone alike, while the details
lines and paths under it keep the caption size. It is never bold, because hundreds of failures in
bold are too heavy, and never underlined, because an underline reads as a link. Apart from that,
a result line takes one of four looks by its color. A good result, which is `changed`, `would-change`,
`found`, or `passed`, is in the accent color. A neutral result, such as a file that needed
nothing or was skipped, is in the strong text color, so it still reads against the file name
above it. A warning or a failure keeps its own color, and `staged` and `waiting-in-staged` take
the Staged Files tab's color. A row that is not a result yet, or no longer holds the run's
change, is muted.

Under the result line a row may carry a mark that says what happened to the file after the
run. "Original restored" comes from the `restored` column, which a `restored` event newer than
the row's result sets. "Retried in task #N", with the button that opens that task, comes from
`retried_in_job_id`, the latest retry whose target paths name the file. While a restore that
was started from the monitor runs, the row says "Restoring the original", and the rows are read
again when that task ends.
