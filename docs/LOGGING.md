---
covers:
  - src/Core/Logging
  - src/Core/Events
  - src/Core/Net/AddressRedactor.php
  - src/Tasks/Housekeeping/LogFilePruner.php
  - src/Tasks/Housekeeping/EventsPruner.php
  - setting:minimum_log_level
  - setting:task_log_level
  - setting:logging.max_log_file_mb
  - setting:logging.retention_days
  - setting:events.retention_days
  - page:Settings.Logs
  - page:Settings.Events
---

# Logging and events

The app writes two records of what it does. The log is a developer's record: every line a
process emits, in files under the log directory and in each task's saved log. The event
history is the user's record: a short list of things that happened, written as sentences,
on Settings → Events. A log line is not an event, so the two are fed separately.

CODING_STANDARDS "Logging" holds the rules for code that logs. This document describes
the machinery behind them.

## The logger

`App\Core\Logging\Logger` is one object per process. Every call builds one immutable
`LogRecord`, and five channels decide independently whether to write it.

| Channel | Sink | Gate | Set by |
|---|---|---|---|
| Console | `ConsoleSink`, stdout | `consoleThreshold` | The `--log-reasoning`, `--debug`, and `--silent` flags, fixed at construction |
| Files | `FileLogSink` for the script log, and `AppLogSink` around one for `app.log` | `persistedThreshold` | `minimum_log_level`, changeable at runtime from the settings page |
| Task capture | `TaskLogCapture` | `captureThreshold` | `task_log_level`, changeable at runtime |
| Events | `EventBuffer` | Warning, fixed | Nothing |
| Live | `LiveLogSink` | `captureThreshold`, or debug while a viewer asks for detail | `task_log_level` and the task log viewer |

The thresholds live in the logger rather than in the sinks, so a change from the web
settings page takes effect on the next line. `minimum_log_level` and the CLI flags never
affect each other. A manual `bin/run.php` run therefore prints a clean console at info while
the files collect debug.

`task_log_level` is separate from `minimum_log_level`, so debug in the files does not fill
`runtime.db`, and debug in the saved task log does not fill the files. Both default to
`info`.

`RunOptions::logsToFile()` is the second gate of the file sinks. A task worker and `bin/run.php`
open a log scope for each run through `LoggerFactory::beginTaskLogScope()`, which takes the answer
of `RunLogFile::isWritten()`: an explicit `--write-log-file` for the run the command line started,
else the run's Write to Log File option, and always yes for a task that does not offer it. While
the scope of a run with the option off is open, neither the task's log file nor `app.log` takes a
line, its warnings and errors included. The saved task log, the live log, and the Events page take
them as ever, so a run that is killed still leaves its log in `runtime.job_logs` and its closing
event. The choice ends with the scope, so the worker's own lines before and after the run and the
log of its next run are written. A process the run starts learns the choice from
`RunEnvironment::WRITES_LOG_FILE`.

A message below every channel's gate returns after one integer compare, through
`$fastGateRank`. The logger does no I/O itself and never throws. A sink that fails closes
its handle, retries once on the next write, and after a second failure suspends itself for
`SettingsRegistry::LOG_SINK_RETRY_COOLDOWN_SECONDS`.

A file sink holds an exclusive `flock()` for each line, and nothing it calls under the lock
may raise a PHP diagnostic. A write that fails on a full disk raises a notice. The CLI error
handler hands it to `BootError`, which appends to `app.log` through a second handle, and that
handle waits on the first one's lock forever, with every other process that logs behind it.
`FileLogSink`, `LiveLogSink`, and `JobChildLog` therefore suppress the calls under their locks
and handle a failure as a return value. `BootError` asks for the lock without blocking, for at
most `SettingsRegistry::BOOT_ERROR_LOCK_WAIT_SECONDS`, and then appends without it, so a path
that reaches it under a held lock, a signal handler or a fatal error say, costs two seconds
rather than every process that logs. Each log handle opens with `LogPaths::APPEND_MODE`, which
is close-on-exec, so no child process holds it.

A disk that fills part way through a line takes only part of it. Each of the three sinks cuts
that part off through `LogFileAppend::cutShortWrite()` before it lets go of the lock, so the
first line written once space comes back starts a line of its own rather than ending a torn
one. The line itself is lost, as any line written to a full disk is.

Every line passes through `App\Core\Logging\LogText` first. A message holds text from outside,
such as a file name, a title, and a tool's output, so a newline in it starts a line marked with
`| `, and a reader can tell it from a record's first line. An Events row holds the whole message
without the mark. A carriage return, an escape sequence other than a color, every other control
character, a Unicode line separator, a character that changes text direction, and a byte that is not
UTF-8 are written as their escapes, so a log is always UTF-8 text. `EventRecorder` and `BootError` use the same class.
What a program wrote reaches a line through `App\Core\Process\ToolDataOutput`, which tells text from
data. Sound, a picture, a whole description of a file, and the subtitle text that Tesseract prints
are data, so the line holds only how many bytes there were, and so does a message that quotes a
failed program. The command decides it for the tools the app starts. The bytes decide it for any
other program, such as one that a script task runs, and text with a stray control character or in
UTF-16 is still text, which is written in UTF-8.
A name a line joins goes through `LogText::name()`, which puts it between a first-strong isolate
and the mark that closes it, and a path through `LogText::path()`, which does so for each folder
name between its separators and writes a Windows path with backslashes through
`PathNormalizer::forDisplay()`, as Settings shows it. Those two marks are kept while
every other direction character in the name is escaped, so a name written right to left reads in
its own direction without turning the words around it, in a log file and on the Events page.
On a Tabularr that runs on Windows a share stored as `//nas/media` is written `\\nas\media` too,
while on Linux and a Mac a `//` path is a path of its own and keeps its slashes. A message that
names two paths writes both through `LogText::path()`, so both show the same slashes, and the
PHPStan rule `LoggedPathMustUseLogTextRule` finds a path that a log line or a `Result` message
writes plainly.
A run's sentence takes the direction characters alone through `LogText::directionSafe()` where it
is stored, shown, and sent in a Mercure message, because a name that holds a right-to-left
override would otherwise turn around the rest of the sentence on the Task Dashboard row, in Run
Info, in a toast, and in a desktop notification.

Every line then passes through `App\Core\Net\AddressRedactor` before any channel sees it, so no
sink writes a public address, the user's own host names, a home folder name, or the secret part of
the Tabularr Metadata Provider's address. SECURITY.md
"Addresses in logs" describes what it masks, and what a support log masks beyond it.

## A line

A line carries its level, its timestamp in `general.timezone` with a numeric offset, an
optional category in brackets, and the message. The shared `app.log` adds the source tag
and the pid, so each line names the process that wrote it. A record inside a job carries the
job identity, and a record inside a web request carries the request ID that the response
repeats as `X-Request-Id`.

The origin, `Class::method`, renders by the record's level. Debug, verbose, warning, and
error lines show it, because those are read by someone tracing or reporting a fault. Info and
notice lines omit it. The rule depends on the level and not on a threshold, so one record
renders the same way on every install.

## Files

| File | Holds |
|---|---|
| `<log dir>/<script>.log` | One process's lines. A task worker redirects it to `<task id>.log` for the length of one job through `ProcessLogRouter`. |
| `<log dir>/app.log` | Every process's lines, named by `main_log_filename`. A process filing under a task log sends only its warnings and errors here, through `AppLogSink`, because the task log already holds the rest. |
| `<log dir>/database_errors.log`, `command_errors.log` | The detail of each `DatabaseException` and `CommandException`, written whatever the thresholds say. |
| `<runtime dir>/live/job-<id>.log` | A running job's lines for the task log viewer, removed when the job ends. |
| `<runtime dir>/live/job-<id>.active` | An empty file whose mtime is the job's last log line at any level, which `Logger::log()` touches through `LiveLogSink::markActive()` before any threshold decides, at most every `RUN_WORKER_ACTIVITY_MARK_SECONDS`, so the background runner can tell a working run from a silent one, and the task log viewer says how long ago the run was last active. `LiveLogSink::lastActiveAt()` reads it beside the live file and the job row's last write. It is removed when the job ends. |
| `<runtime dir>/boot-error.log` | `BootError`'s last resort, when the log directory cannot be written. |

`FileLogSink` rotates a file when the next line would take it past `logging.max_log_file_mb`,
or when its first line is `SettingsRegistry::LOG_ROTATION_AGE_DAYS` old. The age test lets
retention reach a log that grows slowly, because only an archive expires. The sink also
notices when an external rotator has moved its file, and reopens.

The size test waits until the process has loaded its database settings, because before that
`logging.max_log_file_mb` reads as its registry default. A process writes its first lines,
opening the database among them, before the load. Those lines go to the current file
whatever its size, and the first line after the load rotates it if it is past the user's cap.
No line is held back.

Several processes append to one log, such as `library-scan.log` from a scan and its lanes.
The one whose line crosses the cap renames the file. The others keep writing into the renamed
file until their own recheck, at most `SettingsRegistry::LOG_SINK_RECHECK_SECONDS` later, so
the archive a rotation makes stays plain. A rotation gzips the log's archives that are
`SettingsRegistry::LOG_ARCHIVE_SETTLE_SECONDS` past their stamp instead, and the sweep below
waits as long. A line written in that window lands in the older archive, after its last line.
An archive can therefore end with up to a couple of minutes of late lines from other
processes, timed after the first lines of the next file. A reader that follows a run across
a rotation merges the archives and the live log by each line's time, not by file order.

`LogArchive` owns the archive name, `<name>.log.<stamp>` with or without `.gz`, and the
predicate that recognizes it. `LogFilePruner`, a step of [Prune History and Logs](../site/content/manual/system-tasks/prune-history-and-logs.md), compresses an
uncompressed archive once it has settled, deletes archives older than `logging.retention_days`, and deletes a
live log nothing has written to for that long whose first line starts the way this app's
lines start. Every file it deletes must pass `LogArchive::isArchive()` or that first-line
test, so a log somebody else dropped in the directory is never deleted.

Settings → Logs lists the directory through `LogDirectoryLister`, which shows every `*.log`
and every archive. A request names a file by its basename, and `resolve()` accepts it only
when the name is in the listing and its real path is inside the directory.

## Saved task logs

`TaskLogCapture` buffers a job's lines and a file's lines, and the task engine stores them
in `runtime.job_logs` and `runtime.job_files`. A batch job's log holds a marker for each
file instead of the file's lines, and `TaskLogStitcher` expands the markers when the log is
read, so the text is stored once. TASK_ENGINE.md covers the task side.

A job's buffer keeps its first 5,000 lines, its latest 15,000, and up to 10,000 warnings and
errors written between them, at most 1,000 of one kind, so one warning repeated for every
file cannot crowd out the others. The lines it leaves out are counted by what they say, and one
line in their place names the counts, such as `10,002 "INFO [LibraryScanner] New file added"`.
A first scan writes a line for every new file before its warnings and its closing lines, so
those stay in the saved log however large the library is. The task's log file keeps every
line, unless the run's Write to Log File option is off.

A process the job starts, such as a scan lane or Read Missing MediaInfo's child, inherits `TASK_JOB_ID` and holds no saved log of its own. `LoggerFactory` reads the
variable at boot, and a process started with it set keeps the lines its capture admits for
that job in `JobChildLog`, `<runtime dir>/live/job-<id>.children.log`, one JSON entry each
with the time it was written. The job's own process passes its ID to `flushJobLogBuffer()`,
which takes those entries and merges them among its own lines by time. The file holds at
most `SettingsRegistry::JOB_CHILD_LOG_MAX_BYTES`, then one line saying the rest is only in
the task's log file. `LiveLogSink::end()` removes it with the live log.

Cancel ends the worker and every process it started, so nothing of the run writes its saved
log. `StoppedRunLog` copies the run's live log, which every process of the run wrote, into
`runtime.job_logs`, and the run's closing line names its percent and its last progress line.
`TaskLifecycleService` records the run's cancel event for the worker it ended, unless the
worker stored one itself.
A run whose worker died is kept the same way when the reconciler ends it. The copy holds at
most `SettingsRegistry::STOPPED_RUN_LOG_MAX_BYTES` of the newest lines, under a line saying
the start is cut.

A worker, a notification sender, or any other process `DetachedProcess` starts while a run goes
outlives the run, so it gets `RunEnvironment::blank()` and never counts as a child of that run. The
fault that keeps a quiet run's saved log or events from being stored is Tabularr's own, so the worker
ends the run's choice before it stores them, and a fatal error ends it too.

Every PHP child sets `ConsoleOutput::ENV_VAR` itself. `"0"` is for a child whose output the
parent reads, which is Read Missing MediaInfo's child alone, and `"1"` for every other, because an
inherited value is wrong both ways: a child whose lines are read writes nothing, or a child
whose pipe nobody reads fills it and blocks. `PhpChildConsoleContractTest` holds every place
that starts one to it.

## Events

An event is something the user would want in a history: a task finished, a connection was
lost, the app was updated. `App\Core\Events\EventType` is the vocabulary, and each type
belongs to an `EventDomain`, which the Events page filters by.

There are two feeders and no others.

- `EventRecorder::record()` is called at the moment something user-meaningful happens, with
  a type and a sentence. It redacts addresses the way the logger does.
- The logger's events channel admits warnings and errors at a fixed floor. Something going
  wrong is an event, whatever the log thresholds say. Refused input is not something going wrong,
  and logs at notice, as CODING_STANDARDS "HTMX/API Error Responses Must Be Logged" says. The
  row's message is the line's own words without the class name the log file puts in brackets
  before them, and the class and method stay in the row's origin, or the category when the line
  names no method. The Events page shows a row's lines on one line, so `EventSentences` ends each
  line of a message of several lines with its period, and writes each cause that `ResultHandler`
  joins after ` | cause: ` as its own sentence, while the log file keeps the line as it was.
  It also drops a part whose every word the cause after it repeats, and the request that a
  `ConnectionFailure::requestLine()` ends with, its method, its address, and the transfer
  library's or the service's words, so the row says each fact once and the request stays in the
  log file. A row never sends its reader to the Events page, so `EventSentences` drops a sentence
  such as "The Events page says why." that a Tasks page row shares with it. A failure in the words
  of `FileTransfer` or `DirectoryMaker`, with its step name, such as "archive-original", and the
  system call's message, such as "rename(): Operation not permitted", reads on the row as
  `FileSystemFailureWords` says it: the folder or file it is about and what the file system did,
  such as "The drive that holds the folder /srv/trash2/Movies is read-only.", from the kinds
  `FileSystemErrorKind` reads in the messages of Linux, macOS, and Windows. A reason of no known
  kind follows "The system said:" without the name of the call, and the log file keeps the engine's
  words whole. A folder check that found the trash, backup, working, or transcode folder cannot be
  written reads the same way, as "The trash folder /srv/trash2 is read-only.", and so does the
  startup check's line for an app folder, as "Tabularr cannot write to its folder /srv/trash2,
  because the folder is read-only.", while a reason of no known kind keeps the check's sentence
  without PHP's "Failed to open stream:".
- One cause chain is one row. `ResultHandler` gives each Result it logs at warning or error a key,
  and a Result that carries such a Result as its cause, through `withCause()`, names that key in the
  `EventChain` of its own line. `EventBuffer` then puts the new row in the place of the cause's: a
  buffered entry goes, or counts one occurrence fewer when it had coalesced repeats, and a row an
  earlier flush stored is turned into the new one by the next flush, keeping its row ID and its time,
  or counts one fewer when it had repeats. The row keeps the outermost line's words, which name
  every cause, and its origin, while every layer's own line stays in the log files. A cause whose
  outer Result is logged below warning keeps its row, because nothing takes its place. A row
  answers only to its own key and a stored row is folded once, so two faults that carry the same
  cause, as each file's failure carries the one failure a run kept, keep a row each.

`EventBuffer` holds entries in memory and does no I/O, so recording an event never takes
down the work being recorded. It caps at `EventBuffer::BUFFER_CAP` entries, and past the cap
it counts what it drops and writes one warning saying how many on the next drain. A
coalescing type that repeats before the drain bumps the buffered entry by the rule below, so
a warning logged for every file holds one entry and a run's closing event still fits. The
stored row then gains the entry's whole count.

`EventFlusher` drains the buffer into `runtime.events` only where no transaction is open on
the shared connection: at the end of a web request, after a task worker's job, and on each
background runner tick. A running task also flushes through `flushDuringRun()` from
`TaskProgressReporter`, on its first progress write and then at most every
`SettingsRegistry::EVENTS_RUN_FLUSH_INTERVAL_SECONDS`, so the Events page shows a run's start
and its warnings while it runs. That flush probes the connection first, skips while a
transaction is open, and puts the entries of a refused write back in the buffer.

A command-line process also lands a warning or an error as it is logged, so a worker killed
a moment later keeps it. `cli_boot()` gives the buffer a fault listener, which
`Logger::log()` calls through `AfterLogCallSink` once the call's lines are in every sink and
no file lock is held. The listener calls `EventFlusher::flushFault()`, which writes at most
once every `SettingsRegistry::EVENTS_FAULT_FLUSH_SECONDS`. A repeat inside that second
waits in the buffer as one entry with a count. A fault held back by that spacing or by an
open transaction lands on the run's next progress write, the next fault, or the closing
flush. The web worker installs no listener, because each request already ends in a flush.

A fatal error ends a command-line process past every `catch`, so `bin/_cli_bootstrap.php`
registers a shutdown function first, which hands PHP's last error to `BootError`. After a process
ran out of memory it first raises `memory_limit` by 32 MB, because writing the line loads classes
and allocates, and a shutdown function that runs out of memory itself ends the ones queued after
it, such as the one `StepWatch` registers to name the schema step that stopped and the flush that
`cli_boot()`'s `$landsEventsOfAnEarlyEnd` queues last to land that failure on the Events page.
`CliOutOfMemoryLeavesRoomTest` holds this in a child process.

`EventRepository::insertBatch()` writes a flush in one transaction that locks `runtime.db`
alone. `runtime.db` is attached to the main connection, where `BEGIN IMMEDIATE` would also
lock `tabularr.db` and hold up its writers, such as a scan, for the flush. It begins deferred
and runs a no-row update on `runtime.events` first, so it holds the write lock before its
coalescing lookup reads anything.

A flush between two requests of a FrankenPHP worker, through `flushBetweenRequests()`, and a
running task's `flushDuringRun()` wait at most `SettingsRegistry::EVENTS_FLUSH_WAIT_MS`, 250 ms,
for that lock, because each runs on the thread that answers the next page or carries on the task,
and a page that logged a warning while another process held `runtime.db` held its worker for the
whole busy timeout. While the lock stays held, the entries go back to the buffer, and the flushes
of the next `SettingsRegistry::EVENTS_BUSY_RETRY_SECONDS` leave them there without asking again.
A process that serves one request, a command-line process's closing flush, and the last flush of
a worker whose request loop ends, through `WebKernel::flushEventsBeforeExit()`, wait the whole
busy timeout, because nothing flushes after them.

Each flush first writes the notification outbox through the
`OutboxFlush` port, so a warning about dropped notifications lands in the same flush. A batch
task also writes the outbox after each batch through `OutboxFlush::flushDuringRun()`, so its
`file.changed` notifications leave as the run goes. That write holds what it dropped, and the
run's next full flush reports one warning per target with the run's total. A flush
that fails warns once per process and then degrades quietly. The buffer suppresses both feeders during the flush, so a warning from the insert
or the Mercure publish reaches the log files without feeding the next flush.

A type whose `coalesces()` is true and that repeats within
`SettingsRegistry::EVENTS_COALESCE_WINDOW_MINUTES` bumps the stored row's `repeat_count` and
`last_at` instead of adding a row. A repeat is the same type, origin, and message shape in the
same run, or outside any run, so a warning that repeats in the next run is counted on that
run's row. A warning's or an error's shape ignores its numbers and its IPv6 addresses, so one
host rotating through its /64 adds one row. Warnings, errors, rejected webhooks, failed
sign-ins, lockouts, and application starts coalesce, because each can flap or arrive once per
worker.
`last_at` only moves forward, so a late writer can raise the count but never move the row
back in time.

`EventsPruner`, a step of [Prune History and Logs](../site/content/manual/system-tasks/prune-history-and-logs.md), deletes rows whose `last_at` is older than
`events.retention_days`. The Events page updates live through the `MercureTopics::events()`
topic.

### Event sentences

An event is read by the user on a history page, so its sentence follows rules a log line
does not.

- One full sentence in sentence case, ending with a period.
- No class or method names, task slugs, `key=value` tails, brackets, pids, timings, or
  internal words such as worker, flush, or dispatch.
- Names the user knows: task labels, library names, connection names, and titles, with
  counts that carry thousands separators.
- The outcome first, then the trigger when the user was not it.

A background run that changed nothing records nothing. A run the user started always
records, because the user wants to know what their action did.

## Invariants

| Invariant | Failure it prevents |
|---|---|
| The logger never throws and does no I/O in its constructor | A broken log directory takes down every request or task with it. |
| Only rotation names are ever deleted from the log directory | Retention deletes a log a person put there. |
| Events flush only outside a transaction | An event insert joins, or breaks, the transaction of the work it describes. |
| The events channel's floor is fixed at warning | Info lines turn the history back into a copy of the log. |
| A job's log redirect closes in a `finally` | The next job's lines are filed under the previous task. |
