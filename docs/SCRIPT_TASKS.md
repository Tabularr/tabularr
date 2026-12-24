---
covers:
  - src/Tasks/Scripts
  - src/Core/DataFolder
  - src/Core/ScriptTaskApi.php
  - bin/script-task-probe.php
  - examples/script-tasks
  - tests/PHPStan/Rules/ScriptTaskApiOnlyRule.php
  - src/Web/Controllers/ScriptTaskController.php
  - src/Web/Presenters/ScriptTaskInstall.php
  - src/Web/Presenters/ScriptTaskRowPresenter.php
  - src/Web/Views/partials/settings/script-tasks/off.php
  - page:Settings.ScriptTasks
---

# Script tasks

A script task is one `.php` file the user puts in the data root's `tasks/` folder. A child
process checks the file and records what it declares, and a person at the server turns script
tasks on in config.json. The user then switches the script on in Settings → Script Tasks, and
from then on it is a user task like any built-in one: in the Run Task panel,
in presets, schedules, and triggers, and in `/api/v1`. The web worker never loads a script
file. Only a task worker of its own, the probe's child, and `bin/run.php` require one.

The file check governs a script's shape and is not a sandbox. Switching a script on is the
security boundary, because a script that runs can do anything the app's account can.

## The master switch

`script_tasks_enabled` in `global_config` of config.json decides whether any script task runs,
and it is off by default. `ScriptTaskMasterSwitch::isOn()` reads it with
`Config::fileSettingBool()`, and a person at the server changes it and restarts the app.

| With the switch off | Behavior |
|---|---|
| `TaskRegistry` | No script is in it, so Run Task, a preset, a schedule, a trigger, and `/api/v1` meet the launch refusal, and `bin/run.php --list` lists none |
| A launch of a script | Refused with no job: "Find Sample Files is a script task, and script tasks are off. Settings → Script Tasks says how to turn them on." |
| `ScriptTaskLoader` | Refuses before it reads the row or the file |
| `ScriptTaskWatchDuty` | Reads no file, and fails each script's queued jobs with the launch refusal on every pass |
| `ScriptTaskProbeLauncher`, `ScriptTaskProbeRun`, `bin/script-task-probe.php` | Start nothing and read nothing, and the command exits 1 |
| `ScriptTaskHealthCheck` | Raises no warning |
| Settings → Script Tasks | Shows that they are off and how to turn them on, lists no file, and refuses every write with 403 |
| Upload Files | Refuses a program that `ProgramFiles` lists, at the launch and again at the run. [SECURITY.md](SECURITY.md#the-script-task-master-switch) has the rule |
| A media tool path | Starts only a program an administrator chose, whatever the switch says. [SECURITY.md](SECURITY.md#a-tool-path-names-a-program-an-administrator-chose) has the rule |

- A row keeps its state, so a script that was On is On again when the switch comes back, with no
  new confirmation. The approval covers one fingerprint, and the first watch pass and
  `ScriptTaskLoader` still compare it, so a file edited while off becomes Changed.
- A job already running keeps running, because its worker has loaded the approved code. A restart
  that ends the worker ends the job, and
  `TaskJobLifecycleRepository::reconcileOrphanedActiveJobs()` then closes its row. Restart in the
  app keeps the workers everywhere but on Windows, so the job finishes there.
- `script_tasks` and its labels stay readable, because the task history names a script by them. A
  label is a database value and reading it touches no file.
- A restart applies a change. A process that starts after the edit reads the new value at once, so
  a worker refuses a script as soon as the file says off. The web tier and the background runner
  follow at their next read of config.json, which the restart guarantees.

The off page shows the steps of `ScriptTaskInstall::of()` alone, which reads the host, the install
shape, the container runtime, and whether the app is packaged and supervised.

| Install | Opens config.json with | Applies it with |
|---|---|---|
| Linux package | `sudoedit` | Restart |
| Docker, a folder at `/data` | `nano data/config.json` beside compose.yaml | Restart |
| Docker, a volume at `/data`, and Docker Desktop | `docker cp` out and back | `docker restart` |
| Podman | `podman unshare nano` | Restart |
| Windows service | Notepad, from PowerShell as administrator | Restart |
| Tabularr Desktop | Notepad, under the user's own account | Restart |
| Mac app and Homebrew | `open -e` | Restart |
| Nothing supervises the app, or the install is unknown | The path alone | Restart when supervised, and words otherwise |

- Restart is `system.restart`, which clicks the system menu's own item, so one confirmation and one
  overlay serve both.
- The app cannot tell a Docker folder from a volume, so that page holds both lists and asks.
- A volume gets no Restart. `docker cp` leaves config.json owned by root and readable by everyone,
  and only the entrypoint, which the app's own restart does not run, gives it back.

`ScriptTaskMasterSwitchTest` holds the list of files that name the tasks folder, so a new reader
also answers whether it asks the switch.
[SECURITY.md](SECURITY.md#the-script-task-master-switch) covers why no web login reaches the key.

## The folder

`AppDataRoot::tasksDir()` names the folder, and boot creates it empty with the rest of the
data root. `App\Core\DataFolder\HandFilledFolder` owns its rules, and the Script notification
target's `scripts/` folder follows the same class.

- The user fills the folder by hand. While script tasks are on, the app lists it, reads and
  fingerprints its files, and it never writes into it. `AppFileBoundary` refuses any write there.
- Only a regular `.php` file at the top level is a script. A subfolder, a name holding a
  separator, `.` or `..`, and a link that resolves outside the folder are refused.
- A file the app's account cannot read is listed, and its read says why. Windows names the real
  path of a file by opening it, so an account with no access to the file gets no path. The folder
  lists such a file by its name alone and hands out no path to it.
- The folder takes the data root's owner and mode, so it is writable by exactly the accounts
  that can already write the database and `config.json`.

| Shape | Owner and mode | Who puts a file there |
|---|---|---|
| `.deb` and `.rpm` | `tabularr:tabularr`, 0750, under `/var/lib/tabularr` | An administrator, with `sudo install -o tabularr -g tabularr -m 0640` |
| Docker image | The `PUID` and `PGID` account, which the entrypoint re-owns `tasks/` to at every start | Anyone who can write the mounted data folder on the host |
| Windows installer | SYSTEM and Administrators, inherited from `C:\ProgramData\Tabularr` | An administrator |
| macOS with Homebrew | The signed-in user, under `~/Library/Application Support/Tabularr` | That user |

The web server, every task worker and the background runner run as one account in each
shape, so a file the service can read is readable by each of them.

## A file's shape

A script is one file that declares one class and nothing else. `ScriptTaskFileShape` reads its
tokens before anything loads it.

- The namespace is `Tabularr\ScriptTasks`, and the class name is the file's base name. Two
  names that differ only in case are refused, because PHP reads class names without case.
- The class extends `AbstractBatchProcessor` and carries `#[Task]`.
- The file holds an opening tag, an optional `declare(strict_types=1)`, the namespace, `use`
  statements, and the class. A function, a top-level statement, an `include`, a `require`, an
  `eval`, text outside the PHP tags, and a second class are refused.
- An attribute of the class holds only literals, constants, and class constants, so reading
  `#[Task]` runs no code. A `new`, a call, and a closure there are refused.
- Every name the file uses resolves to a PHP built-in, to the public set below, or to the
  class itself. A name from `vendor/` or from elsewhere in `App\` is refused with the name.

`examples/script-tasks/FindSampleFiles.php` is the example, and the website's guide prints it
in full, because `examples/` ships in no package.

## The check

`bin/script-task-probe.php <file name>` checks one file in a child process and prints its
answer as one JSON line. The child applies the shape check, requires the file, reflects the
class, and reads `#[Task]`. A file that dies while loading ends the child, and the parent
records PHP's own error line, such as `Fatal error: … on line 31`, as the file's error. The
child prints that line beside its own stack trace, which the error leaves out. A child that
has not answered in `SettingsRegistry::SCRIPT_TASK_PROBE_TIMEOUT_SECONDS`, 10 s, is ended and
its file fails with the end of its output.

The child prints `ScriptTaskProbe::STARTED` once the app has started in it, and the file's 10 s
count from that line, because a PHP start on a busy computer takes longer than any file does. A
child that ends without that line, or takes longer than `SCRIPT_TASK_PROBE_START_SECONDS`, 120 s,
never read the file. Nothing is recorded then, an On script stays On, and the run fails with the
reason once it has checked the other files. The next check asks about the file again.

A file the app's account cannot read fails without a child, with the read failure and
`ScriptTaskProbe::UNREADABLE` as its error. An On one becomes Failed, because nothing says that
it changed. `ScriptTask::answers()` treats that answer as current while the file stays
unreadable, so the page, the watch duty, and the probe run all check it again once it can be
read, or once it changes.

The probe refuses what a script cannot declare.

| Declaration | Why it is refused |
|---|---|
| A key outside `TaskDefinition::KEY_PATTERN` | A key is eight lowercase hexadecimal characters with at least one letter |
| A `scope` other than `user` | A script is a user task |
| A `category` outside `ScriptTaskInspector::CATEGORIES`, the categories of built-in user tasks | The task picker has no section for it |
| `planClass` or `requiresPlan` | Only a built-in dialog writes a plan |
| `builtInPresets` | Built-in presets are written at every boot of the web worker |
| `stagesOutput: true` without `mutatesFiles` | Only a new version that takes the place of a file can wait in Staged Files |
| `stagedAdjustment` | Only a built-in task offers an adjustment of its staged output |
| `offersUndo: true` | Only a built-in task has an undo |
| `fileHistoryRestores: true` | Only a built-in task records the track properties that Restore in File History writes back |
| `TaskOptionSchemaProvider` or `TaskOptionValidator` | Each runs the class in the web worker |
| Options that break `TaskOptionSchemaCheck` | The built-in tasks' option rules apply to a script too. An option that holds library IDs declares `RowReference::KEY => RowReference::Library`, and one that suggests the libraries or the connections needs no more, so a settings file carries what they name and Run Task picks them by name |

`bin/script-task-probe.php unanswered` checks each file whose fingerprint has no recorded answer,
one child after another, and `every-file` checks every file. `ScriptTaskProbeLauncher`
starts it detached, under the lock file `runtime/script-task-probe.lock`. A run that finds the
lock held writes its request to `runtime/script-task-probe.request` and exits, and the run
holding the lock reads that file before it lets go, so no request is lost. The log is
`logs/script-task-probe.log`.

Three places start a check while script tasks are on, and none of them requires a file.

- `ScriptTaskWatchDuty` in the background runner compares each file's size, modification
  time, and readability every `SCRIPT_TASK_WATCH_INTERVAL_SECONDS`, 60 s, and fingerprints a file
  whose stamp moved.
- Settings → Script Tasks starts a check for any file without an answer when it opens, and
  Check Again checks every file.
- `ScriptTaskLoader` fingerprints the file before every run.

## What the check does not stop

The shape check reads names written in the file. A name built at run time reaches past the
public set, and the check does not read it. Each of these passes the check today:

- a variable function name, as in `$function()`
- `new $class`, `$class::method()` and `new ('App\\…')`
- `call_user_func('App\\…::method')`
- `ReflectionClass` over an internal class, and `Closure::bind` into an internal scope
- backticks and `shell_exec()`, which are PHP built-ins
- `new` in a static variable or in a parameter default
- a static closure in a class constant

A script that does any of these still runs as the app's account, with the app's access to
the database, `config.json`, and every library. Settings → Script Tasks says so above the list,
and the confirmation of Switch On says so again for each file.

## States

`script_tasks` in the main database holds one row per file the folder has held. Only an On
row's task is in the registry.

| State | Meaning | Launches |
|---|---|---|
| New | Found and checked, never switched on | Refused |
| On | Switched on, and the file matches the approved SHA-256 | Yes |
| Off | Switched off by the user | Refused |
| Changed | The file no longer matches its approved SHA-256, so it was switched off | Refused |
| Failed | The probe refused the file, the file did not load, the app cannot read it, or a built-in task holds its key or name | Refused |
| Missing | The file left the folder, and the row keeps its label for the task history | Refused |

- Switching on approves the latest answer and its fingerprint together, so the definition the
  web shows describes the code that runs. The confirmation asks once per fingerprint.
- A move out of On, by the user, the watch duty, the loader, or a check, fails the script's
  queued jobs with the launch refusal, through `ScriptTaskSwitch`.
- A Missing row keeps the state it had in `state_before_missing`. A file that returns
  unchanged takes that state back with no check, so an On file stays On. A file that returns
  changed is checked, and an On one becomes Changed.
- Remove deletes a Missing row for good, and its confirmation is red. No check writes it
  back, and a file that returns after it is New, without its switch or approved SHA-256.
- A New row says that it waits for its switch and does not fade, and a Missing row says that the
  file is gone.
- `script_tasks.changed` and `script_tasks.failed` raise a warning on Status that names each
  file, and each clears when no row is in its state. A list of the scripts that does not read
  gives the Not checked row `script_tasks.failed.not_checked` instead.

## Running a script

`ScriptTaskLoader` is the one place that requires a script file for a run, and only
`BatchTaskAdapter` and `BatchTaskCliExecutor` call it. `ScriptTaskLoaderFenceTest` holds that
list.

1. `script_tasks_enabled` must be on, and the row must be On.
2. The file is resolved through `HandFilledFolder` and fingerprinted. A mismatch sets the row
   to Changed and fails the job with "The script changed on disk, so it was switched off."
3. The file is required, the class is checked to exist, and the container builds it with its
   constructor's services.

A script job runs in a task worker of its own. A worker hands a claimed script job to a fresh
worker and exits, and a worker that ran one exits too. Each version of a script then loads in a
new process, and a fatal error ends only its own job, which the worker's shutdown guard fails
with PHP's message. TASK_ENGINE.md "Queue drain and recovery" has the detail.

A launch of a script that is not On is refused with no job: "Find Sample Files is a script task
that is switched off. Switch it on in Settings → Script Tasks." Every other declaration means
what it means for a built-in task: `writesFiles` under Library Access, `requiredTools`, `toolsFor`,
`requiredConnections`, `connectionKinds`, `mutatesFiles` and its claims, `movesFiles` for a run on
a whole library, `removesFiles` under a safety policy, the result profile, the parallel limits, and
`stagesOutput`, with which each output the script installs through `FileInstaller` can wait in Staged
Files under Finished Output. The engine skips a protected file
before a script sees it, whether the script claims its files or not. The declarations
behind a task's labels in Run Task, `renamesOnly`, `keepsNoCopy`, `changesConnectedApps`,
`lossy`, `experimental`, and `takesFilesOut` with the `removesFilesTitle` that words its tooltip,
work out its labels as TASK_ENGINE.md "Task labels" describes, and
a script also carries the Script label. A row stored before those declarations existed takes
their defaults.

## Keys and names

- A script declares its own key in `#[Task(key:)]`. New Task Key on Settings → Script Tasks
  prints a fresh one through `ScriptTaskKeyCheck::mint()`, because `tools/new-task-key.php`
  ships in no package.
- The probe refuses a key a built-in task holds, a key `TaskRegistry::RETIRED_KEYS` lists and
  a key another file of the folder holds, each naming the task it belongs to.
- The probe refuses a label whose command line name a built-in task or another script already
  has, because `bin/run.php --run` takes that name.
- An upgrade can bring a built-in task with a script's key or name. The built-in task wins, and
  `ScriptTaskSwitch::failClashes()` moves the script to Failed with the clash as its reason.

## The public set

A script names only PHP built-ins and the classes marked `#[ScriptTaskApi]`. Each class carries
the reason a script author needs it, and `ScriptTaskApiInventoryTest` holds the marked classes
and their reasons to the table below. A class joins the set in any release. A class leaves it, or
a public method of it changes its signature, only like this, and a script that no longer fits moves
to Failed with the reason.

| When | Rule |
|---|---|
| Before the first release | The set changes freely. |
| From 0.1.0-beta to 1.0 | Only in a MINOR release, named under Before You Update, which may be the first notice. |
| From 1.0 on | Only in a MAJOR release, announced under Before You Update at least one MINOR release before. |

| Class | Why a script author needs it |
|---|---|
| `Config\Config` | The base constructor takes it, and a script passes it on and reads nothing from it. |
| `Config\Model\MediaKind` | The one name of series, movie, and music. |
| `Connections\Registry\ConnectionRole` | A task names the connections it works through. |
| `Core\Database\BuiltQuery` | What getSearchQuery() answers. |
| `Core\Database\SqlFragment` | A search query condition with its bound values. |
| `Core\Database\SqlPlaceholderAllocator` | Names the bound values of one search query so its parts never collide. |
| `Core\Files\OutputTempPathProvider` | Where an output is written before it is installed. |
| `Core\Logging\LogCategory` | A Result names its category. |
| `Core\Logging\LogText` | A line writes a file or folder name through it, so a right-to-left name keeps the words around it in their order. |
| `Core\Logging\LoggerInterface` | The base constructor takes it, and the task log is written through it. |
| `Core\Models\LogLevel` | A Result factory takes a level. |
| `Core\Models\Result` | Every answer is a Result. |
| `Core\Models\WorkStops` | A task that goes on after a failed read asks it whether a time limit or a Stop ended that read. |
| `Core\Process\CommandLine` | The argv list CommandRunner takes. |
| `Core\Process\CommandRunner` | Runs ffmpeg, mkvmerge, or any tool, under the task's deadline. |
| `Core\Process\ExternalTool` | A task names the tools it runs. |
| `Core\Process\WindowsLongPath` | A file call on a Windows path over 260 characters. |
| `Core\RowReference` | An option that holds row IDs names their kind with it. |
| `Core\Utils\BitrateFormatter` | The one way the app words a bitrate. |
| `Core\Utils\ByteFormatter` | The single authority for sizes. |
| `Core\Utils\Cast` | Reads a mixed option value into a type. |
| `Core\Utils\CountFormatter` | The one way the app words a count. |
| `Core\Utils\DisplayUtils` | Colors a task log line as the built-in tasks do. |
| `Core\Utils\DurationFormatter` | The one way Tabularr words a span of time. |
| `Core\Utils\LanguageMatcher` | The only correct way to match a track language against an option. |
| `Core\Utils\LanguageUtils` | Language codes and names. |
| `Core\Utils\PathNormalizer` | The single normalizer for paths. |
| `Core\Utils\PlaybackClock` | A position or duration as a player shows it. |
| `Core\Utils\ResultHandler` | The base constructor takes it, and Result::log() needs it. |
| `Core\Utils\SettingsPath` | The one way Tabularr writes the name of a Settings page, so no line ends at "Settings →". |
| `Core\ValueCatalog` | An option's suggest names a vocabulary with it. |
| `Library\FileUse\FileUseCause` | Why a run leaves a file out for later, which ProcessOutcome::deferred() takes. |
| `MediaInfo\Models\MediaInfoAudio` | A record's audio tracks. |
| `MediaInfo\Models\MediaInfoRecord` | What MediaInfoService answers. |
| `MediaInfo\Models\MediaInfoVideo` | A record's video tracks. |
| `MediaInfo\Services\MediaInfoService` | A file's stored MediaInfo. |
| `MediaInfo\VideoBitrate` | The bitrate Tabularr reads for a video track, which the Bitrate column shows. |
| `MediaInfo\VideoBitrateFigure` | What VideoBitrate answers. |
| `MediaInfo\VideoBitrateSource` | Where the figure VideoBitrate answers comes from. |
| `MediaProcessing\Metadata\Providers\MkvMergeProvider` | A Matroska file's tracks as mkvmerge reads them. |
| `MediaProcessing\Pipeline\Models\TaskRunFile` | The file processItem() receives. |
| `MediaProcessing\Pipeline\Services\FileInstaller` | The single way an output replaces or joins a library file. |
| `Tasks\Batch\Contracts\ClosingNoteInterface` | A task ends its run's closing line with a sentence of its own, such as what it could not check. |
| `Tasks\Batch\Contracts\ComparesSeasonFilesInterface` | A task that compares the files of each season gets batches of one season, whatever batch mode a run asks for. |
| `Tasks\Batch\Contracts\LeavesScopeUncheckedInterface` | A run that could not check part of its folders says so, and needs attention without failing. |
| `Tasks\Batch\Contracts\RunCompletionProcessorInterface` | A task that sums up its run does so once, after the run's last batch. |
| `Tasks\Batch\Models\BatchContext` | The type of the base class's batch hooks. |
| `Tasks\Batch\Models\BatchMode` | What getDefaultBatchMode() answers. |
| `Tasks\Batch\Models\ReportUnit` | What #[Task(reportUnit: …)] declares. |
| `Tasks\Batch\Models\SearchMode` | What getDefaultSearchMode() answers. |
| `Tasks\Batch\Processors\AbstractBatchProcessor` | The base class every batch task extends, which supplies dry run, claims, and reporting. |
| `Tasks\Batch\Results\FileReport` | Every result says what happened to the file. |
| `Tasks\Batch\Results\FileReportDetail` | A report's detail lines. |
| `Tasks\Batch\Results\FileReportTagTone` | A report tag's tone. |
| `Tasks\Batch\Results\ItemResult` | A left-alone or skipped file with its reason. |
| `Tasks\Batch\Results\OutputFile` | A task that writes a new file names it. |
| `Tasks\Batch\Results\OutputKind` | What kind of output that file is. |
| `Tasks\Batch\Results\ProcessOutcome` | What processItem() returns inside its Result. |
| `Tasks\Batch\Results\ProcessOutcomeBuilder` | Builds an outcome with its evidence. |
| `Tasks\Batch\Results\SkipNote` | Why a task left one part of a file, gathered into the reason for the whole file. |
| `Tasks\Batch\Results\SkipReason` | Declares a task's own reason, so its manual page lists it. |
| `Tasks\Batch\Results\TaskSkip` | A task's own reason for leaving a file, filled in for that file. |
| `Tasks\Batch\Results\TrackLabels` | Names a file's audio and subtitle tracks in a report as the built-in tasks do. |
| `Tasks\Contracts\ReadsConnections` | The runner names the connections the run could not read, in the words the mark gives. |
| `Tasks\Contracts\Schedulable` | The attribute's schedulable takes it. |
| `Tasks\Contracts\StagedAdjustment` | The attribute's stagedAdjustment takes it. |
| `Tasks\Contracts\StagedAdjustmentKind` | The attribute's stagedAdjustment takes it. |
| `Tasks\Contracts\Task` | The attribute is the task's registration. |
| `Tasks\Contracts\Triggerable` | The attribute's triggerable takes it. |
| `Tasks\Execution\Models\TaskResultProfile` | The attribute's resultProfile takes it. |
| `Tasks\Execution\TaskRunOptions` | The only way a task reads its own options. |
| `Tasks\Facts\LibraryLookups` | Where a file sits: its title folder, its kind, its live siblings, episode labels, and extension lists. |
| `Tasks\Facts\LiveFileQuery` | A query-mode task's search query, scoped to the run's paths and extensions. |
| `Tasks\Facts\MediaInfoConditions` | Whether a file's MediaInfo passes a set of conditions. |
| `Tasks\Facts\MediaManagerFiles` | What Sonarr or Radarr records about a title's files. |
| `Tasks\Facts\ReleaseNames` | Release facts parsed from a file name. |
| `Tasks\Facts\ReleaseSamples` | Whether a video is a release's sample, by the rule Remove Release Leftover Files moves samples to the trash by. |
| `Tasks\Facts\ScopedLiveFiles` | The live files of the run's scope that meet a condition, as the run's own search reads the library. |
| `Tasks\Facts\SubtitleFiles` | Subtitle files beside a video, read from their names. |
| `Tasks\Facts\VideoCopies` | The other live videos of the episodes or the film a file holds, with their editions. |
| `Tasks\Facts\VideoPictures` | The picture a person watches in a file: its main video stream, its resolution, its dynamic range, and their search conditions. |
| `Tasks\Logging\BatchLogPresenter` | The task log's title, season, and file headers. |

The path `OutputTempPathProvider` gives an output ends in `.tabularr-part` after the output's own
extension, such as `.Movie.a1b2c3d4.mkv.tabularr-part`, so no media server reads the file while it
waits. A command a script runs through `CommandRunner` has the format of each output FFmpeg and
mkvmerge write under such a path stated for it, so a script hands them the path as it is. A script
that starts FFmpeg in another way names the format itself, such as `-f matroska`, because FFmpeg
chooses it by the last extension.

`FileTransfer` stays out, because a script installs its output through `FileInstaller`, and
moving a library file is the plan-driven tasks' work. The repository folders that hold to the
same set, `examples/script-tasks` and `src/Tasks/User/Find`, are listed on
`ScriptTaskApiOnlyRule`, which PHPStan runs over them.
