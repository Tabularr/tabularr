---
covers:
  - src/Tasks/Batch/Contracts/HasReportMode.php
  - src/Tasks/Batch/Results/FileReport.php
  - src/Tasks/Batch/Results/FileReportDetail.php
  - src/Tasks/Batch/Results/FileReportTagTone.php
  - src/Tasks/Batch/Results/ItemResult.php
  - src/Tasks/Batch/Results/SkipReason.php
  - src/Tasks/Batch/Results/TaskSkip.php
  - src/Tasks/Execution/History/JobListedFileRepository.php
  - src/Tasks/Execution/History/JobFileResult.php
  - src/Tasks/Execution/History/JobFileState.php
  - src/Tasks/Execution/History/TaskRunHistory.php
  - src/Tasks/Execution/History/TaskFileHistoryRepository.php
  - src/Tasks/Housekeeping/TaskHistoryPruner.php
  - src/Tasks/Housekeeping/TaskResultRetention.php
  - src/Tasks/Batch/Results/ReportFormatNames.php
  - src/Web/Views/partials/task-monitor-row.php
  - tests/PHPStan/Rules/TaskResultMustCarryReportRule.php
  - tests/PHPStan/Rules/TaskSkipReasonMustBeDeclaredRule.php
---

# Task File Reports

Every per-file result a task records says in words what happened to the file, including
when nothing changed. The task monitor shows that report under the file's name, so a reader
never opens a per-file log to learn why a file shows "No Change". A run keeps a narrow list
of every file it looked at and a wide row only for a file with more to say, and both expire
on their own schedules. [TASK_OUTCOMES.md](TASK_OUTCOMES.md) covers the resolution and effects
a report accompanies.

## The contract

[CODING_STANDARDS "File reports"](CODING_STANDARDS.md#file-reports--every-result-says-what-happened-to-the-file)
is the binding statement. It lists what each result type's report says, the builder for
each, and the wording rule.

- A failure's first line is its cause, as fixed text. The failures box groups files by that
  line, so "Could not read the subtitle tracks" groups and "Failed to read /tv/Show/ep1.mkv"
  never does. A path, an ID, or a tool's output follows it.
- A Find report puts the measured value beside its threshold, as "Bitrate 2.1 Mb/s, under
  3 Mb/s". A Check report names the problem it found.
- A dry run writes the report a real run would, worded with "Would".
- A tag row names its `FileReportTagTone`, which `FileReportDetail::tags()` requires:
  `Removed`, `Added`, `Changed`, `Kept`, `Found`, or `Fact`. `BadgeTone::forReportTag()` draws
  it, and the Staged Files changes view puts a removed row in its removed column and an
  added row in its added column. The task monitor draws every tag so that it wraps, because a
  tag can be a whole file name, such as a sidecar that Rename Files renamed.
- A detail that names a track by its format keeps MediaInfo's own format, such as "MLP FBA", and
  lists it with `withFormats()`, its stream kind and format profile included, as
  `TrackLabel::format()` gives it. The task monitor, the Staged Files page, and its Changes panel
  show the media table's name for each listed format when they draw the report, TrueHD for
  "MLP FBA" and MP3 for "MPEG Audio" of Layer 3, through `ReportFormatNames` and the same
  `MediaInfoDisplayLabels` and setting the table reads, so a stored report reads right after any
  change of those names. Two tracks in one detail whose one format the table names apart, such as
  MP3 and MP2, keep MediaInfo's name there. A Choose Items adjustment lists the formats its items
  name under `ItemsAdjustment::FORMATS`, so Choose New Tracks and Keep Tracks name them the same
  way. Two texts are written once and name the formats as the setting stands when the run writes
  them: the run's log line, through `ReportFormatNames::logLine()`, and a skip's sentence that
  names a track's format, such as "The main audio track is MP3", because one stored sentence
  serves every file it names.
- A sentence that states a file's sizes before and after, as `ConversionReport` writes for Convert
  to MKV, Convert to MP4, and Remux, is made with `FileReportDetail::sizes()`, and its stored
  array carries `"sizes": true`. The Staged Files row shows the sizes beside the report, so it
  leaves that sentence out. The task monitor and a file's task card show no sizes beside the
  report, so they keep it, and the API and a task's results carry only the report's summary.
- `subject` names what a row stands for when that is more than its file, such as the series a
  `tvshow.nfo` speaks for. Write NFO Files implements `NamesRowSubjectInterface` for its rows of a
  series' or an album's file, and `BatchItemProcessor::countAndPersistOutcome()` puts its
  `rowSubject()` answer on the report, so the task monitor names the row after the title and
  shows its folder under Full paths. A task that works on whole titles reports by title instead,
  as [TASK_OUTCOMES.md](TASK_OUTCOMES.md) "Report units" says, and its unit row names the title. Rename
  Title Folders to Match Media Manager sets the subject on its report for the title, and a
  `RenameReport::NEW_NAME` tag on that report shows the folder's new name beside the title's on
  the unit row. The column keeps the field only when it is not empty.
- `written` is the time and size of the file a row that stands for no library file wrote, such
  as Write NFO Files' row of a `tvshow.nfo`, read right after the write as a `WrittenStamp`. The
  Written File dialog compares the file with it, and the column keeps the field only when a run
  set it.
- `adjustment` is the data the adjustment a task declares in its `stagedAdjustment` opens on, as
  [TASK_ENGINE.md](TASK_ENGINE.md) "Adjusting a staged output" says. Split Multi-Episode Files
  puts its timeline there, on a staged split and on a file it skipped because it found no break
  for a cut, through `FileReport::withAdjustment()` and `TaskSkip::withAdjustment()`, and a track removal
  and a join put the items a person can keep or leave out there. A join also puts the timeline of
  its joined file for Trim at the Joins in the adjustment's `also` list, which
  `FileReport::adjustmentOf()` reads. The Staged Files
  row and the task monitor's skipped row offer the adjustment only when the report carries it, and
  the column keeps the field only when a run set it.
- `subtitle_outputs` lists the subtitle tracks a run wrote into the row's video, each a
  `SubtitleOutput`: its place among the video's subtitle tracks, counted from 0 as ffmpeg's
  `0:s:N` counts it, the name the monitor shows, the text format it holds, and the place and
  format of the track that holds the text it was made from, where one does. That track stands
  beside it in the same video, as Add SRT Tracks from ASS or VTT Subtitles keeps the ASS track, or, for a
  track the run rewrote in its place, at the same place in the video the run read, which
  `before_in_source` marks. A track read from an image-based track or a blank track has no text
  before it. Every mux that writes subtitle tracks records them on the run's file as
  `WrittenSubtitleTrack`: `EmbeddedTrackRewriter::rewrite()` and `addBeside()` once each output
  is proved, `BlankForcedSubtitleInserter`, and Fix ASS Subtitle Playback for the ASS tracks its
  remux writes again. `AbstractBatchProcessor` puts them in a changed file's report through
  `WrittenSubtitleTracksReport`, so no task names its outputs itself. The task monitor's Files menu
  and the Staged Files row offer View, Compare, and Edit for each entry through
  `SubtitleOutputControls`. Compare of a rewritten track reads its text before out of the
  library's video while the output waits, and out of the original's copy in the trash once the
  output is installed, and is left out when neither is there. The column keeps the field only
  when a run set it.

## How a result carries its report

- `ItemResult::unchanged()` and `ItemResult::skipped()` in `App\Tasks\Batch\Results` return
  a success `Result` carrying the evaluated or skipped `ProcessOutcome` with its report. The
  report is what a person reads and the `Result` message is what the per-file log records,
  so each keeps its own voice and level. An empty log message logs the report's line.
- `App\Core\Models\Result` knows nothing about reports, which the layer rule requires.
  Shared code that leaves a file as it was returns a typed outcome naming what it left and
  why, as `SubtitleConversionOutcome::$left` does with a `TrackLeftReason`, and the task words
  it. Copying the shared code's log message into the summary would put a path in it and tie
  the report to a log line.
- `FileReport::failure()` makes a failure's first line the summary and turns the later lines
  and the cause chain into one `output` detail. A task wraps a shared failure in its own
  cause with `->withCause($inner)`, so the monitor reads "Could not read the subtitle tracks"
  and Details shows what the tool said. A read of a file's metadata, such as mkvmerge's, hands
  its failure on the same way, because a tool that cannot run is named among the causes and the
  report reads it there. A copy that failed because a share stopped answering
  is the exception: `FileTransfer` gives it `TransferFailure::ShareStoppedAnswering`, and the
  engine finds that reason anywhere in the cause chain and reports `TransferFailure::summary()`,
  with the copy's sentence that names the share and says what to do, and the system's own words
  as output. `BatchItemProcessor::checkItem()` reports a file it does not find the same way when
  `HoldingShare::notAnswering()` says that the share holding it does not answer, because such a
  file is not known to be gone. That file fails rather than being skipped as "File not found", and
  a share found silent stays silent for the rest of the run, so the share is not waited for once
  per file.
- The engine words its own refusals, and a task returns them as they are: the mutation claim
  finding the file gone, `FileReport::REASON_GONE_BEFORE_CHANGE`, a file that moved to a place the
  run leaves alone, with a detail that says where it is, a claim timeout, the
  file-in-use deferral with the program that holds the file, the read only refusal, the safety
  policy that protects the file, and the time limits.
- A bare no-op that still reaches the engine records an evaluated outcome with no report, and
  the monitor falls back to the profile's "No Change".

`DeferredOutcomeClassifier` keeps an evaluated outcome with a report deferrable, because a
report is not an effect. `DeferredResolutionBuffer` writes the reports of such files and sends
their live status messages in groups, through one `TaskRunHistory::addResolvedBatch()` call each, of
up to a hundred files or every second, and a Cancel or a Ctrl+C writes the group it holds before the
run's process ends, so a canceled run keeps every report, as TASK_ENGINE.md "A run that works a page of titles at a time" says.

## Surfaces that show a per-file result

| Surface | Reads the report | Notes |
|---|---|---|
| Task monitor row, `task-monitor-row.php` | Yes | The summary is the result line under the name, and the details render with Details on |
| Failures box, `TaskFileHistoryRepository::getFailureGroupsForJob()` | Yes | Groups failed files by summary |
| Staged Files list, `StagedFilesPresenter` | Yes | The chips under a name are the report's tag labels, or the summary when it has none |
| Staged Files changes view, `StagedChangesPresenter` | Yes | The report's tag rows, then the output's probe compared with the stored MediaInfo |
| Task log line, `FileReport::toLogLine()` | For changed and would-change results | `AbstractBatchProcessor::reportLine()` logs the report as the file's one result line |
| Media detail panel task history, `MediaHistoryPresenter` | Yes, while the run data lives | `FileHistoryRepository` reads the report from the run, and a change keeps its summary on its `media_file_events` row after that |
| [Accept Staged Output](../site/content/manual/manage-tasks/accept-staged-output.md)'s own row and the staging run's row | Yes | `StagedDecisionReport` keeps the task's report and adds the decision, and leaves out the ", waiting in Staged Files" a split or a join says while it waits. The task monitor shows a rejected row through `StagedDecisionReport::shown()`, which adds ", and skipped on later runs" while the skip stands |
| Dashboard and the run's closing sentence | No | They are counts from `TaskRunSummary` |
| Events page | No | It holds warning and error log lines, which come from the `Result` messages |

## The guard

`TaskResultMustCarryReportRule` checks every class under `App\Tasks\User\` and
`App\Tasks\Extraction\` that extends `AbstractBatchProcessor`. It reports six shapes, each
with its own identifier.

| Identifier | Flags | The fix |
|---|---|---|
| `taskReport.noOp` | `Result::noOp()` | `ItemResult::unchanged()` with the reason |
| `taskReport.dryRunNoOp` | `Result::dryRunNoOp()` | `markWouldChange()->report()` with the real run's report |
| `taskReport.outcomeWithoutReport` | A `ProcessOutcome` constructor without `withReport()`, or a builder built without `report()` | Attach the report |
| `taskReport.bareSuccess` | `return Result::success()` from `processItem()` | Return a `ProcessOutcome` with its report |
| `taskReport.passthrough` | `if ($r->isFailure()) { return $r; }` and its no-op siblings | Wrap the failure with `->withCause($r)`, or translate the no-op |
| `taskReport.failureCause` | A failure whose first line is not literal text | Put the cause first, and the path or message after it |

The allowlist in `phpstan.neon` maps a class to the checks it does not pass yet, and holds
only the [Rename Files](../site/content/manual/manage-tasks/rename-files.md) passthrough, which the rule cannot tell from the engine's claim. A
class that passes a listed check fails the build with `taskReport.staleAllowlist`. A claim
from `claimFileForMutation()` is exempt from the passthrough check, and `prepareDiscovery()`
is exempt from every check, because its `Result` describes the run.

The rule cannot see a task with no `processItem()`, whose base class answers every file, a
service that builds outcomes outside a processor, or whether a tag row's tone fits what it
names. A reviewer checks those.

`TaskSkipReasonMustBeDeclaredRule` holds a task's own reasons to the constants it declares,
as [CODING_STANDARDS "Skip reasons"](CODING_STANDARDS.md#skip-reasons--declared-on-the-task)
states. A reason given as text is `taskSkip.undeclared`, and a malformed declaration has
its own identifier.

## Blocked reasons

A file is blocked when the task would have worked on it and something stopped the task, such as a
name that is taken. The constant of such a reason is declared as
`#[SkipReason(when: '…', blocked: true)]`. A reason that comes from an option the person set, such as
Convert Video to MKV off, is an ordinary skip, and so is one for a file that needed nothing. A file the run found a fault in and
left is blocked even where an option kept the fix from it. A run stores the reason as text, so
`BlockedReasons::contain()` matches the text to the task's declarations, the blocked and the
ordinary ones alike, with each placeholder standing for any text.

A placeholder can hold another reason's words, so a text can match two reasons, and the one with
more text of its own decides. A second sentence of a blocked reason is advice that names an option,
so the first alone has to match, unless an ordinary reason of the task opens with the same sentence.
Then only the whole text tells the two apart, as for the reasons of Write .plexmatch Files that open
with "No .plexmatch file was written."

A run keeps the text it stored, so a blocked reason that is reworded gets its earlier words in
`BlockedReasons::EARLIER`, and one no task gives any more goes into `NO_LONGER_GIVEN`.
`BlockedReasonsTest` runs every declared reason of every task through `contain()` and `condition()`
and holds that both give what the reason declares. The engine's own blocked reasons, a tool that
cannot run, and a read only refusal hold for every task.

The task monitor and the row lane draw a blocked file in the warning tone with
`Icon::StatusBlocked`, whether its outcome is a skip or unchanged. `BlockedReasons::condition()` is
the same answer as SQL, so the monitor's Blocked tab and the count beside a result read the stored
reasons and nothing else is stored. The no-op prune clears them, so an older run counts no blocked
file.

## The run's file list

A run keeps five runtime.db tables about its files and its units, and the main database keeps two
durable ones.

| Table | Holds | Lives |
|---|---|---|
| `runtime.job_listed_files` | One row per file in the run: its `seq`, `media_file_id`, `state`, `reason_id`, `job_file_id`, and the `unit_id` of its season or title in a run that reports by one | Until a retention period clears it |
| `runtime.job_data_groups` | A task's group results, and one row for each season or title of a run that reports by one, with its `seq`, `state`, `counts_json`, and `report_json` | Until the result period |
| `runtime.job_data_group_items` | The items of the lists a group keeps, one row each with its `list_key` and `position`, such as each move a rename writes down for Undo Rename, so an append writes one row however long the list is. The move of a file is on the disk before the file moves, with `SqliteConnection::withSyncedCommits()`, because a computer that loses its power keeps the move and loses a row that was not synced | Until the result period |
| `runtime.job_file_reasons` | Each distinct reason the run gave for leaving a file alone, once per run | With the list |
| `runtime.job_files` | A detail row for a file with more to say | Until the result period, because the trash ledger and a live track edit's version live in `task_trash_copies` and `task_track_reverts` |
| `media_file_events` | One row per durable change, with the report summary in `details_json` | Never pruned |
| `task_processed_files` | The skip-processed memory and the rejection skips | Never pruned by age |

A list row's `state` is a `JobFileState` code, stored and never renumbered: queued 0,
processing 1, changed 2, unchanged 3, skipped 4, failed 5, and staged 6. Each resolved state is
one monitor tab, and queued and processing show under All only. `JobFileState::fromResult()`
maps a resolution and effect to a state: a failure and a skip outrank every effect, so a
deferral stays a skip, and an evaluated file is staged, changed when the run changed it,
would change it, matched it, or produced a file, and unchanged otherwise.

A run that reports by season or title lists its units by their own `seq`, the place of each
unit's first file, and a unit row's `state` is a `ReportUnitState` code, which adds blocked 7 and
deferred 8 to the file states, so the unit tabs read the state alone. [TASK_OUTCOMES.md](TASK_OUTCOMES.md)
"Report units" holds the rules.

The monitor lists files by `seq`, the order discovery seeded them. Discovery sorts by full
path, so `seq` order is show, then season, then episode, and a file added later appends.
Alphabetical filename order would cost a stored sort name in every row and its indexes.

A report's `code` names an action the task monitor offers on the file, or a way it draws the
row. A skip carries one with `TaskSkip::withCode()`, and a dry run of Write NFO Files carries
`CODE_NFO_COMPARE`, which opens Compare. `CODE_WHOLE_NAME` shows the file's whole name, wrapping
rather than cut at the row's edge, with the report's details shown without the Details toggle,
which Shorten Long Paths for Windows uses for a name it shortened or could not shorten enough.
A file or a title that a check of Skip Files in Use deferred carries the code
`FileUseCheckReport::CODE_PREFIX` followed by the cause's value, as `file_use:playback`, and its row's
result line gets a tooltip that names the check, as `FileUseCause::checkName()` gives it, and says
it is set at Settings → Tasks → File Use Checks. The code keeps the cause rather than the sentence,
so the sentence is written when the row is drawn. A title whose folder waits for a file in use says
in its own line which file and what the check found, such as the media server that plays it. A
title that ends deferred with no report of its own from the task takes what held its first deferred
file, which `ReportUnitTracker` keeps as the run settles each file: the file's name and what the
check found, with the check's code, or the file's own sentence when no check deferred it.

A `.plexmatch` or NFO file a run wrote opens read only from the row, through
`WrittenFileReader`. A file beside a library file is the `sidecar_written` event the run recorded,
whose `details_json` keeps the `path` it wrote, and the row's `written_files` names each such
event. A series' `tvshow.nfo` or an album's `album.nfo` has a row of its own with no
`media_file_id`, which opens when the run changed it. The request names only the run and the event
or the row, never a path, and the reader opens neither a link nor a file that is not a
`.plexmatch` or NFO file, so the view can show no file the run did not write.

The view says the file changed after the run wrote it when its size or its time, within two
seconds, no longer matches the `WrittenStamp` the run read right after the write, which the event
keeps as `written` in its `details_json` and the row of a `tvshow.nfo` keeps on its report. The
file's own time is compared with itself, so a file server whose clock runs ahead of Tabularr's no
longer makes a file nothing touched look changed. A record from before runs kept the stamp falls
back on the run's own time of the write.

A skipped or unchanged file whose report is one sentence, with no details, no code, and no
subject, keeps that sentence as a reason ID, and readers rebuild the report from it.
`JobFileResult::needsDetail()` decides when a file also gets a `job_files` row:

- Its state is changed, failed, or staged, or it carries an effect.
- Its report has details, a code, or a subject, so it is not a reason.
- It wrote a per-file log, put backup copies in the trash, or stored Finder data.
- It produced a new media file.
- It has no `media_files` row yet, so the detail row holds its path.

A result that names its file by path, as one past the run's time limit does, lands on the row the
run lists that file's ID on.

Most files in a whole-library run are skipped or unchanged, so the narrow list keeps a large
run small and fast to page.

Finalization moves every list row still queued or processing to a resolution. A canceled
run's unreached files become skipped with "Not reached before the run was canceled", and the file
it was working on, the job's `current_media_file_id` or a row a claim set to processing, becomes
skipped with "Canceled while the run was working on it". A season or title row takes the second
reason when one of its files has it and the run finished none of the others. The Task Monitor's
header counts each reason apart and neither as done, and a run from before the second reason, which
gave every unfinished file the first, still counts all of them as not reached. It counts the files
done as the larger of two whole counts, the job's own result columns and the file list's tabs, and
never adds the larger part of each, because Blocked lists the files a run checked, which the job's
columns count as evaluated, beside files it skipped, so a sum of parts counts such a file twice. The same sweep runs
where a cancel is recorded, because a terminated worker never reaches its own. A run that ended while its stage list still says it is finding files, which a run that works
a page of titles at a time writes before its list is whole, keeps none of the rows its listing
wrote: the sweep removes its file rows still queued and the season or title rows left with no
file, because a part of a list would read as the run's whole list. A run that waited and finds its
files again keeps the rows of the files its first look worked on, because they hold what it did.

## A run that only reports

`task_processed_files` is what Skip Processed Files reads, so a file it holds is passed over by
the task's next run. A dry run writes none. A run that only reports, of a task that changes files
on other runs, writes none either, so a run that changes files reaches every file a report named.
Such a task implements `HasReportMode`, whose `runOnlyReports()` answers from the run's options,
and `BatchItemProcessor` asks it before it keeps a file's result. Repair Files Missing Audio or Video
with Rebuild Unreadable Containers off is the one. The run's file list still holds every result.

A task that only ever reports writes no files and keeps marking what it checked, so a finder
passes over a file it has looked at. `TaskReportModeInventoryTest` holds the tasks with a report
mode, and fails a writing task whose option says that without it the task only reports.

## Retention

| Setting | Default | Clears |
|---|---|---|
| `tasks.prune.noop_age_days` | 30 days | The skipped and unchanged list rows, and their reasons, of runs finished before the cutoff |
| `tasks.prune.age_days` | 30 days | Every list row, reason, and detail row of runs finished before the cutoff |
| `jobs.prune.age_days` | 90 days | The job row |

`tasks.prune.enabled` governs both result prunes, and `TaskHistoryPruner` runs them from
[Prune History and Logs](../site/content/manual/system-tasks/prune-history-and-logs.md). The settings save refuses a no-op period longer than the result period,
and a result period longer than the record period. The job keeps its counts, so the monitor
reads a pruned run's tab counts from the job and says the list was cleared. A finished dry
run's real run on the files it found reads its would change, failed, and deferred rows, so
`DryRunFoundFiles` dims that button once the result prune reached the run, or once the no-op
prune reached a run that deferred a file.

Every `job_files` row prunes at its cutoff. The records an undo reads live in the main
database: the backup copies a run kept in `task_trash_copies`, which retention and Empty
remove with their copies, and a track edit's old properties in `task_track_reverts`, which
the same pass deletes once the edit's output is no longer live, because
[Restore](FILE_RESTORE.md) refuses it then.

File history outlives the run data through `media_file_events`. `TaskRunHistory` copies a
change's report summary into the event's `details_json` under `summary`, and only that
sentence, so the media detail panel still says what a task did after the run is pruned. An
unchanged file's report is never copied to the main database, which the change log keeps to
changes. A run that changed only the records about a file, such as a recorded checksum, a tag
in Sonarr, or a written NFO file, writes one row for each such change, each with the summary, and
no row of its own beside them, so File History lists the run once. A run that also made a new
file keeps its own row, because that row is the step from the old file to the new one.
