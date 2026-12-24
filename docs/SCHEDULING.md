---
covers:
  - src/Scheduling
  - src/Core/Background
  - bin/background-runner.php
  - src/Web/Controllers/ScheduleController.php
  - src/Tasks/System/FinishMediaServerReadsDuty.php
  - deploy/linux/tabularr.service
---

# Scheduling

Schedules fire tasks on a cadence, and one always-on background process fires them. The
scheduler enqueues and never executes: a due schedule becomes an ordinary
`TaskHandler::launch()`, and a short-lived task worker does the work. Every scheduled thing is
therefore a registered task, with a job, a log, a monitor, and a terminal status like any
other. [CODING_STANDARDS "Scheduling"](CODING_STANDARDS.md#scheduling--the-scheduler-enqueues-it-never-executes)
states the binding rules. [TASK_ENGINE.md](TASK_ENGINE.md) covers what happens after the launch.

## Schedules

A schedule is a row in `schedules` in the main database, with its presets in
`schedule_task_presets`. A schedule runs one task with its presets, options, and target
paths, every `interval_value` minutes, hours, or days counted from `start_date`, weekly on the
weekdays in `run_days`, or monthly on the day of the month in `run_days`, at `anchor_time`.
Its runs are its history: each fired job carries `jobs.schedule_id`, and the row keeps
`last_job_id`.

| Kind | Made by | Editable |
|---|---|---|
| System | `ScheduleSeeder`, under a fixed `system_key`, on the background runner's first pass | Cadence, mode, and enabled state, and never renamed or deleted |
| User | The Schedules page | Everything |

A system schedule is named as its task, which the seeder reads from the registry.

The seeded system schedules:

| `system_key` | Name | Default cadence |
|---|---|---|
| `library-scan` | [Library Scan](../site/content/manual/system-tasks/library-scan.md) | Every day at 02:00 |
| `scan-and-update` | [Scan & Update](../site/content/manual/system-tasks/scan-update.md) | Every Monday at 03:00 |
| `deep-scan-and-update` | [Deep Scan & Update](../site/content/manual/system-tasks/deep-scan-update.md) | On the 1st of every month at 05:00 |
| `clean-up-tabularr-data` | [Clean Up Tabularr Data](../site/content/manual/system-tasks/clean-up-tabularr-data.md) | Every day at 03:30 |
| `maintenance` | [Prune History and Logs](../site/content/manual/system-tasks/prune-history-and-logs.md) | Every day at 04:00 |
| `title-tag-reconcile` | Sync Title Tags | Every day at 04:00 |
| `update-check` | Check for Updates | Every day at 06:00 |
| `metadata-provider-refresh` | [Get Recent Changes from Metadata Providers](../site/content/manual/system-tasks/get-recent-changes-from-metadata-providers.md) | Every day at 06:30, skipped while no metadata provider connection is enabled, with a connection that only lacks its API key named |
| `recent-changes` | [Get Recent Changes from Managers and Servers](../site/content/manual/system-tasks/get-recent-changes-from-managers-and-servers.md) | Every 15 minutes at :05, passed over with no log line while no media manager or media server is connected, which its row says, and skipped by `RecentChangesScheduleSkips` while a scan level covers a whole library or no connection has a change feed |
| `read-detailed-mediainfo` | [Read Detailed MediaInfo](../site/content/manual/system-tasks/read-detailed-mediainfo.md) | Every 15 minutes at :10, skipped by `DetailedMediaInfoScheduleSkips` while Detailed MediaInfo is Fast Scan Only, while no file holds a fast read, while a library scan runs or waits, and while every file that holds a fast read is on a share a run gave up and that has not answered since. While the server has no memory for it beside the runs at work, it is asked about again every minute, see TASK_ENGINE.md "Background tasks on a server with little memory" |
| `database-optimize` | Optimize Databases | Every Monday at 00:30 |
| `database-backup` | Back Up Database | Every 3 days at 01:00, counted from 2026-01-01 |

Every install runs the seeded schedules on the same days, whatever day it was installed on,
because each names its weekday or its day of the month, and the backup counts from
`ScheduleSeeder::BACKUP_START_DATE`, which every install shares. A daily schedule counts from
the day it is seeded.

Schema step 250 moved an existing install's seeded rows that still held the cadence they
were seeded with, which were every 7 days at 07:00 for Optimize Databases, every 7 days or
Automatic at 03:00 for Scan & Update, and every 30 days or Automatic at 05:00 for Deep Scan &
Update, and it gave the backup at every 3 days at 01:00 the shared start date. A row a person changed
keeps its cadence. The step leaves a moved row's `next_due_at` empty, because its next run
depends on `general.timezone`, which a schema step cannot read, and `ScheduleSeeder` works it
out from now on its first pass, which comes before the scheduler reads a due time. A settings
file written before format 18 carries the old cadences, so its import moves the same rows by
`ScheduleSeeder::currentSeedFor()`.

A connection whose title tag sync runs on its own schedule gets one more system row, keyed
`title-tag-sync:<connection id>`, which runs [Sync Title Tags](../site/content/manual/system-tasks/sync-title-tags.md) for that connection alone and
waits while the connection is disabled or deleted.

A scan schedule with no target paths resolves every active library at each launch, through
`ScheduledTaskLauncher`, so its scope follows the libraries. `scan_gates` travels as a
top-level launch key and never as an option, because `TaskHandler` drops an option the task
does not declare.

A user schedule runs only a task that answers `Schedulable::Yes`, because it runs
unattended and over and over. The Add Schedule dialog lists only those tasks, a save names the
reason it refuses any other, and [TASK_ENGINE.md "Scheduling a task"](TASK_ENGINE.md#scheduling-a-task)
lists the answers and where each is enforced. A system schedule runs whatever its task answers.

To make something schedulable, add a system task rather than teaching the scheduler the work.

## Cadence

`ScheduleCadence` is the only next-occurrence math. Nothing else computes a next due time.

- A weekly cadence runs on each weekday in `run_days`, as ISO numbers from Monday as 1 to
  Sunday as 7, and a monthly cadence on the day in `run_days`, from 1 to 28 or `last` for the
  last day of each month. Both run at the full anchor `HH:MM`.
- A days cadence runs on `start_date` and every `interval_value` days after it, at the full
  anchor. Its days are local dates of the zone of `general.timezone`, counted as calendar days,
  so the moment the next run is worked out from never moves them: a made-up run, a restart,
  Run Now, a re-enabled schedule, a saved time zone, and a new Automatic day count all leave it
  on its own days.
- Each of those is a calendar, and a run follows the wall clock across a daylight-saving
  change, so a 00:30 run stays at 00:30. A time the clocks skip on the night they spring
  forward runs an hour later that night, and the night they fall back runs it once.
- A minutes or hours cadence aligns to the anchor's minute past the hour, so "every 15
  minutes at :00" lands on :00, :15, :30 and :45.
- A days cadence without an anchor, which a connection's own tag sync uses, and a minutes or
  hours cadence without one, are a plain offset from now. `ScheduleSeeder` gives an anchored
  days row without a start date the local date of its next run as its start date on its first
  pass, so a schedule that ran every 7 days on Thursdays goes on running on Thursdays.
- The next due time is always the earliest occurrence after now. An outage of several
  occurrences collapses to one catch-up run, and three days of downtime give one backup rather
  than three.

`ScheduleClock::now()` is the instant every due time is computed from, in the zone of
`general.timezone`. The process's own zone is not that setting: it is the host's on Linux and
macOS, and php.ini's `UTC` on Windows. `SchedulingDuty` hydrates the settings on each pass,
because the runner is one long process. Saving a Timezone that changes the zone recomputes each
schedule's due time from now, as saving the schedule does, through `ScheduleZoneRealigner`. A
schedule then runs on the next of its own days at its time of day in the new zone, or a whole
interval from now without a time of day, whenever it last ran. A row that cannot be written is named in the save's answer. A save
that leaves the zone as it was moves nothing, Automatic named as the zone it resolves to
included. `ScheduleZoneTest` refuses a due time computed from any other clock.

`schedules.minimum_interval_minutes`, 15 by default and set in the Scheduler section of the
Tasks settings page, is the shortest interval the Schedules and System Schedules pages and
Setup's Automation step accept. `ScheduleIntervalFloor` holds the
rule for both, and measures a weekly cadence by its two closest weekdays and a monthly one by
the shortest month. A weekly cadence with no weekday and a monthly one with no day are refused.

## Firing

`SchedulingDuty::tick()` runs at most once every 30 seconds. Each pass resumes the queue,
offers the web tier an idle memory release, and then fires every enabled schedule whose
`next_due_at` has passed.

Before it reads a due time, the pass turns off a user schedule whose task can no longer run on
one, or whose task Tabularr no longer has because an update retired it, through
`UnschedulableTaskSchedules`, and logs a warning that the Events page lists. The row stays, and
the Schedules page shows it as Off with the reason, which for a retired task names the task it
was and says to change its task or delete it. `ScheduledTaskLauncher`
refuses the same schedule too, so Run Now never starts it, and neither does a pass whose
switch could not be written.

For each due schedule, `fireDue()` asks in order, and the first that answers decides:

| Check | Result |
|---|---|
| The schedule's task needs a connection that no usable connection serves, which `UnschedulableTaskSchedules::connectionReason()` reads from `ProviderAvailability` | The occurrence is skipped with no log line, `next_due_at` advances, the schedule stays on, and its row says what it needs, such as "Needs a media manager or media server", or names a connection that lacks its API key. The row's menu offers no Run Now, because a run would only be refused for the same need, and the list reads itself again on `connections-changed`, which every save of the connections announces, so the row shows its next run once a connection is added in any tab |
| The first preset, or the schedule's own options over it, sets an option its task's `ScheduleOptionGuard` refuses | The occurrence is skipped, `next_due_at` advances, and the row names the option |
| `ScanScheduleSkips` gives a reason | The occurrence is skipped, and `next_due_at` advances |
| `TitleTagSyncScheduleSkips` gives a reason | The occurrence is skipped, and `next_due_at` advances |
| The schedule's last job is unfinished | The occurrence is skipped as an overlap, and `next_due_at` advances |
| `claimOccurrence()` finds the due time moved | Another runner fired it, and nothing happens |
| The launch fails or returns no job | `next_due_at` advances |
| The launch returns a job | `markFired()` records the job and the next due time |

A skip still advances, so a wedged job never causes a storm of launches when it finishes. The
claim comes before the launch, so no two runners fire one occurrence, and a runner that dies
between the two loses that occurrence rather than firing it twice.

A launch carries one of three `trigger_source` values, which only label the run:

| Value | When |
|---|---|
| `schedule` | A pass found the schedule due |
| `schedule-manual` | Run now on the Schedules page |
| `schedule-catchup` | A make-up run for an occurrence missed while the app was down |

### Turned off by Tabularr

A schedule or trigger that Tabularr itself turned off, rather than a person, holds the sentence
its row shows in `off_reason`, and the row shows it while the row stays off. Turning the row on
clears it, through `ScheduleRepository::setEnabled()` or a save that turns it on, and
`TriggerRepository::setEnabled()`, and the Triggers page drops the line as soon as the switch
turns on. A save that gives the row another task clears it too, on a schedule and on a trigger,
because the sentence names the task the row was turned off for, and a save that keeps the task and
leaves the row off keeps it. A row a person turned off has no sentence. Schema step 254 and step 262 write it for a
schedule or trigger of Add Release Group Tags whose first preset, or whose own options, had the Add
Release Group Tags switch off when the task was Add Locking Tags, because such a row only removed
duplicate tags and the task now always adds them. Step 262 reads that switch for a database that
ran step 254 before it did this, from the last run before the update, which `jobs.options_json` and
`job_preset_snapshots` keep, when the preset was not changed after it, and leaves a row with no
such run as it is. A settings import writes it for the same rows of a file written before the
split, as SETTINGS.md says.

### Missed occurrences

An occurrence whose due time predates the runner's boot by more than
`SCHEDULE_MISSED_GRACE_SECONDS`, 15 minutes, was missed while the app was down. Its make-up
run is held for `SCHEDULE_MISSED_CATCHUP_DELAY_SECONDS`, an hour, dropped when the next
regular run falls within `SCHEDULE_MISSED_CATCHUP_DEDUP_WINDOW_SECONDS`, and skipped when
`schedules.run_missed_on_startup` is off. Every built-in schedule is anchored overnight, so
firing them all on boot would start them together on a machine someone just turned on.

Only an occurrence the schedule had is made up. Every due time is worked out forward from the
moment it is written, so a schedule made on a Tuesday with a Monday cadence is first due the
next Monday, and a restart on Wednesday finds nothing to make up. A settings import, a
restore, and schema step 250 each work out due times from now, so none of them leaves an
occurrence from before Tabularr was installed. A due time from before the row's `created_at`,
which only a database copied in while Tabularr was stopped can hold, is moved to the next run
without a make-up run.

A due time inside the grace fell into a gap the app made itself, a recycle, a restart, or an
upgrade, and is not missed. One inside the grace before the first runner of a new launch of the
server started, as a restart or an upgrade just after a schedule's time leaves it, is queued on
the first pass with what is left of [the startup wait](#the-startup-wait), so it starts five
minutes after that runner started and the schedule moves on to its next time at once. One that
a recycle within the launch passed fires at once on the new runner's first pass. The launch's
first start comes from `RunnerStartupWait`, read on the monotonic clock, so a runner that a
recycle starts inside the wait still queues a due time from before the launch with what is left
of the same wait. The hold of a missed occurrence lives in memory and re-arms on every restart,
so a development machine never builds a backlog. `ScheduleRealigner` moves
every overdue row forward without running it after a database restore, because a restore
replaces the due-time ledger and nothing was missed.

### A clock that was set back

Every due time is computed from the clock when it is written, so it lies at most the longest
gap between two runs ahead, or on a start date still to come, plus an hour across a daylight
saving change. A wall clock that ran ahead and was set right leaves due times farther away,
and the schedule would run nothing until the clock reached them. A pass moves such a due time
to the schedule's next run from now, without running it, once it lies more than
`SCHEDULE_CLOCK_SET_BACK_SLACK_SECONDS`, two hours, past that next run. The longest gap comes
first as a cheap bound, so only a due time past it is compared with the calendar. An Automatic
schedule is measured by the interval it would take now. The
runner's lease does the same: a heartbeat more than `BACKGROUND_STALE_SECONDS` ahead is stale.

The stored retry times outside the scheduler follow one rule, `DueTime`: a time is due once it has
passed, or once it lies farther ahead than the longest wait its writer sets, plus a minute.

| Retry time | Longest wait |
|---|---|
| `scan_owed_work_items.due_at` of a `media-manager-read` row | The last of `MEDIAMANAGER_OWED_READ_DELAYS_HOURS`, a day |
| `scan_owed_work_items.due_at` of a `media-server-read` row | The last of `MEDIASERVER_OWED_READ_DELAYS_SECONDS`, 15 minutes |
| `scan_owed_work_items.due_at` of a `provider-fetch` row, `metadataprovider_episode_orders.next_try_at` | `MetadataProviderOwedFetchRepository::longestWaitSeconds()`, 64 hours |
| `tag_mapping_titles.available_at` | Every attempt's delay, `TITLE_TAG_PUSH_MAX_ATTEMPTS` times `TITLE_TAG_PUSH_RETRY_SECONDS` |
| `runtime.notification_deliveries.next_attempt_at` and a claim's `claimed_at` | The last retry delay, six hours, which outlasts a capped `Retry-After` and the longest claim |

## Automatic intervals

[Scan & Update](../site/content/manual/system-tasks/scan-update.md) and [Deep Scan & Update](../site/content/manual/system-tasks/deep-scan-update.md) can space their runs automatically, because their run
time grows with the library. `schedules.interval_mode` is `fixed` or `automatic`. The seeder
writes both as fixed, every Monday and on the 1st of each month, because an Automatic interval
is a count of days and cannot name a weekday, and a person can turn Automatic on in the
schedule's editor. `AutomaticScheduleInterval` is the only resolver: the scheduler, the
Schedules page, and the settings bundle importer all use it. Automatic changes the day count
and never the anchor time or the start date, so a schedule at 03:00 always starts at 03:00,
and its days count from the same date whatever day count it takes.

The resolver reads the schedule's recent runs and derives a day count:

1. Read the schedule's `completed` and `completed_with_errors` runs with a start, a finish,
   and a nonzero `result_total`, newest first, through `TaskJobRepository::scheduleRuns()`.
2. Leave out a backlog run, one whose changed files exceed
   `SCHEDULE_AUTOMATIC_BACKLOG_CHANGED_PERCENT`, 20 percent, of its total.
3. Keep up to `SCHEDULE_AUTOMATIC_HISTORY_RUNS`, 5. With fewer than
   `SCHEDULE_AUTOMATIC_MIN_RUNS`, 3, use the file-count tier.
4. Otherwise take the median run time and divide by
   `SCHEDULE_AUTOMATIC_RUN_SHARE_PERCENT`, 10 percent, of a day, rounding up.
5. Clamp to the schedule's floor and ceiling.

| Schedule | Floor | Ceiling | Under 50,000 files | 50,000 to 250,000 | Over 250,000 |
|---|---|---|---|---|---|
| `scan-and-update` | 1 day | 7 days | 1 day | 3 days | 7 days |
| `deep-scan-and-update` | 7 days | 30 days | 14 days | 30 days | 30 days |

With no library files the resolver answers the ceiling. The file count is the live files in
libraries, without work folders. `SettingsRegistry::SCHEDULE_AUTOMATIC_INTERVALS` holds the
table.

Three layers keep a long first scan out of the figure. Only this schedule's runs count, so
a scan from the Scan button, the API, or a new library never does. A backlog run is left
out. The median of at least three runs ignores one long outlier. The ceiling bounds what
slips through, and the next fire derives the interval again.

The interval is derived again at every fire and every save, in the same statement that moves
`next_due_at`, and a skip derives it too. A resolver failure keeps the stored cadence, so a
schedule never stops firing because its history could not be read. A settings bundle carries
the mode rather than the number, so a bundle from a large server derives again on a small one.

## Scan skips

`ScanScheduleSkips` keeps scheduled scans from doing the same work twice. The three scheduled
scan levels conflict with each other, so a scheduled scan launched while one runs would queue
behind it and read again what it read.

- A scan schedule with no library at all, as on a new install, passes at debug and leaves no
  row on the Events page, because nothing is wrong. A schedule whose libraries have lost every
  path warns once each time it comes due, with the schedule's name, because a person has
  something to fix. The refusal the scheduler logs after it is at debug, so the fault is one row.
- A scheduled scan leaves out every library path whose first scan has not started, and starts
  no run when no path is left. That is `FirstScanHold`'s rule and not this class's, because the
  launch applies it to the folders the schedule resolved, as LIBRARY_SCAN_CONTRACT.md "Before a
  library's first scan has started" describes.
- No scheduled scan runs while a library's first scan is under way, whatever its level or
  folders. The first scan is an active or queued scan of any of the three levels whose folders
  hold a library path with no `first_scanned_at` stamp, read from the database alone, from
  every active and queued job.
- A scheduled scan skips while a scan at its level or higher is active or queued over all of
  its folders, in either interval mode. The levels are Library Scan, Scan & Update, and Deep
  Scan & Update, in that order, read from the job's `scan_gates`, so Get Latest from Plex or Re-read
  MediaInfo under Library Scan's task key is no level. A scan covers the schedule when each of
  the schedule's folders is one of the scan's folders or lies under one. A scan with no folders
  reads the live paths of the libraries its `library_ids` option names, as the scan task does,
  and every library when it names none. A schedule with no folders is every live library path.
  A manual Library Scan of every library that runs past 02:00 therefore skips the daily Library
  Scan, and the skip line names the job, as in "Skipped while Library Scan job #2 covers its
  folders." A narrower scan, such as a watch scan or the `recent-changes` scan of one title
  folder, holds nothing back, and the scheduled run queues behind it through the conflict.
- [Scan & Update](../site/content/manual/system-tasks/scan-update.md) also skips when the enabled [Deep Scan & Update](../site/content/manual/system-tasks/deep-scan-update.md) schedule is due
  within `SCHEDULE_DEEP_SUPERSEDES_WINDOW_HOURS`, 24, because the deep run does the same work
  with more force. This holds in both modes. A disabled deep schedule never causes a skip. An
  active Deep Scan & Update holds Scan & Update back only through the rule above, when its
  folders cover all of the schedule's, so a Deep Scan & Update of one library or one title
  folder lets the day's Scan & Update queue behind it.
- An automatic schedule follows the same two rules as a fixed one. A first scan that runs past
  03:00 holds back the automatic Scan & Update, and a watch scan of one folder or a Library
  Scan does not, so the scheduled run queues behind it through the conflict.

A skip writes no job and logs one line naming its reason.

## Optimize Databases

`optimize-databases` runs `VACUUM` on every SQLite file the app maintains, from the
weekly `database-optimize` schedule and the button on the Database settings page only. It is never
chained off adding or removing a library, a scan, a purge, or a large ingest, which are the
moments an exclusive lock on the whole file hurts most. `DatabaseOptimizeLaunchSitesTest`
keeps the launch sites to those two.

A run the schedule started vacuums a file only where that gives back
`OPTIMIZE_COMPACT_MIN_FREE_SHARE` of it, a tenth, or more, because a vacuum writes the whole file
again, and its result names each file it left. A run a person started vacuums every file.

It conflicts with every other task, built-in or script, through
`TaskRegistry::conflictingTaskKeys()`, because no other process may write a database while the
vacuum holds it. A task that started during a vacuum on 2026-11-27 never moved again, and the
scans behind it waited. A conflicting job that is starting or running holds the other in the
queue, and its card names the job it waits for, and the worker that finishes it drains
the waiting job. A conflicting job that is only queued does not block, so two queued jobs
never wait on each other. An optimize can therefore start late, after a long scan. While it
vacuums the main database, no run can even be queued, so
[DATABASE.md "While a database is compacted"](DATABASE.md#while-a-database-is-compacted) says what
the runner, the schedules, a launch, and the calls of other apps do meanwhile.

Back Up Database declares Optimize Databases in `conflictsWith`, so neither starts while the
other runs, and a backup due at 01:00 while the 00:30 Optimize Databases still rewrites a large
library's file waits in the queue for it and then runs.

`DatabaseOptimizeExpediter` moves the schedule to the next time its own time of day comes round
after an upgrade that left free space inside the database file, which is 00:30 on the first
night after the upgrade as seeded, rather than the next Monday. It never enables a disabled
row, never runs a task, and never pushes a schedule later, and the run after it is on the
schedule's own days again. An empty due time, which schema step 250 leaves on a moved row,
counts as later than any time, so an upgrade through that step still brings it forward.

## When a run is not at the time the Schedules page shows

The Next Run column names the weekday, the date, and the time of the stored `next_due_at` in
the zone of `general.timezone`. A row that is off, a row whose task writes files while Tabularr may only read
them, and a row whose options or tag sync the scheduler skips show a dash instead, with the
row's note saying why, because the scheduler starts no run at that time. These are every reason a run starts at another time, and
`ScheduleRunNotes` writes a sentence beside the row for the first three:

| Reason | What happens |
|---|---|
| A missed run | A run due while Tabularr was not running is made up once, `SCHEDULE_MISSED_CATCHUP_DELAY_SECONDS`, an hour, after the runner starts, or dropped for its next regular run when that is within an hour, or when Run Missed Schedules After Startup is off |
| Optimize Databases after an update | `DatabaseOptimizeExpediter` brings it to the first night after an upgrade that left free space |
| Scan & Update before Deep Scan & Update | It is skipped when Deep Scan & Update is due within the 24 hours after it, which happens on the 1st when that is a Monday |
| A restart just after a due time | A due time within `SCHEDULE_MISSED_GRACE_SECONDS`, 15 minutes, before the first runner of a new launch started is queued on its first pass to start when the startup wait ends, and one that a recycle within the launch passed runs at once |
| A conflicting task | A run waits in the queue for a task it conflicts with, such as a backup for Optimize Databases, or Optimize Databases for a scan |
| The previous run still runs | The occurrence is skipped as an overlap |
| The pass | A pass runs every 30 seconds, so a run starts up to 30 seconds after its time |
| Daylight saving | A time the clocks skip runs an hour later that night |

## The background runner

`bin/background-runner.php` runs `BackgroundRunner`, the app's one always-on background
process. It holds the leader lease, paces the loop, and ticks each `BackgroundDuty` in a fixed
order. The duties share a process because a resident process costs memory whether or not it
has work. An idle runner measured about 28 MB of private memory on Linux on 2026-08-22.

| Duty | Does |
|---|---|
| `SchedulingDuty` | Resumes the queue, offers the web tier its idle memory release, and fires due schedules |
| `StartupWaitDuty` | Moves the start of the runs Tabularr had queued by itself to the end of the startup wait, once as the first runner of a launch starts, and lets the runs that wait alone still holds start once it has ended, as TASK_ENGINE ["The startup wait"](TASK_ENGINE.md#the-startup-wait) describes |
| `ReorderRenameDuty` | Queues the rename a person asked for in Reorder Files when the process was killed before it queued it, on the folder the series is in now, also where the new name of its folder made it another title |
| `NotificationDispatchDuty` | Starts the notification sender when a delivery's retry falls due, and once a day when finished deliveries are old enough to prune |
| `JobDeadlineDuty` | Fails a job past its time limit plus a grace, as TASK_ENGINE "Time limits" describes |
| `TaskStallDuty` | Marks a job waiting on a share that stopped answering |
| `FinishMediaServerReadsDuty` | Launches [Finish Media Server Reads](../site/content/manual/system-tasks/finish-media-server-reads.md) when an owed read is due |
| `OwedScanDuty` | Sends a media server what a stopped run of Move to Trash or Delete Title owed it, one request a pass, as [MEDIA_SERVERS.md](MEDIA_SERVERS.md) describes |
| `ReadNewSubtitlesDuty` | Launches [Read New Subtitles](../site/content/manual/system-tasks/read-new-subtitles.md) once a row of New Subtitles has no alerts kept, never beside a run of it or a library scan, as [SUBTITLE_MANAGER.md](SUBTITLE_MANAGER.md#reading-the-rows-in-the-background) describes |
| `ReadSpeechProfilesDuty` | Launches [Read Audio for Subtitle Checks](../site/content/manual/system-tasks/read-speech-profiles.md) once a subtitle check asked for the audio of a video whose speech profile is not kept yet, never beside a run of it or a library scan, and waits longer each time a run leaves the same videos unread. What a run left, the asks and checks asked before a run of the task was queued, waits a minute from when the run changed them rather than starting a run at once, and a run that found nothing to do is not notable, so it adds no Events page row |
| `SavePostersDuty` | Launches [Save Posters](../site/content/manual/system-tasks/save-posters.md) once a title that a library scan or Get Latest fetched has a poster that can be saved and is not, never beside a run of it or a library scan, as [CACHING.md](CACHING.md#the-artwork-cache) describes |
| `ConnectionMonitoringDuty` | Probes one connection per tick and records availability changes |
| `PlexProviderHostLookupDuty` | Looks up the host names of the Plex connections while the Tabularr Metadata Provider is on, so a request to the provider reads their addresses and never waits for the resolver, as [METADATA_PROVIDERS.md](METADATA_PROVIDERS.md#callers) describes |
| `ThisMachineNamesDuty` | Asks the system's resolver for this computer's fully qualified name every five minutes and writes it to `runtime/this-machine-names.json`, so a request reads it there and never waits for the resolver, as [SECURITY.md](SECURITY.md#host-names) describes |
| `UnfinishedDownloadsDuty` | Deletes what a stopped tool install left in `tools/.downloads/` once its file is no longer pinned or nobody went on with it for two weeks, as it starts and once a day, as [PACKAGING.md](PACKAGING.md#media-tools) describes |
| `RefusedLibraryRecheckDuty` | Probes again each library root the app could not write |
| `RefusedShareScanDuty` | Launches a library scan of each folder a scan passed over while its share was marked as not answering, once the share answers again, as [LIBRARY_SCAN_CONTRACT.md](LIBRARY_SCAN_CONTRACT.md#a-root-on-a-share-already-marked-as-not-answering) describes |
| `HeldFolderDuty` | Queues the library scan that a stopped run that moved files owes the folders that scans left to it, as [LIBRARY_SCAN_CONTRACT.md](LIBRARY_SCAN_CONTRACT.md#a-scan-leaves-a-running-move-alone) describes |
| `WaitingFolderIgnoreDuty` | Writes the empty `.ignore` file into each folder a file waits in that has none, once as the runner starts, so a file an older version staged is kept out of Emby on Windows after an update, as [MEDIA_SERVERS.md](MEDIA_SERVERS.md#what-each-app-reads-in-a-hidden-folder) describes |
| `LibraryRootPresenceDuty` | Asks whether each configured library root exists |
| `HlsOutputDuty` | Stops a video preview that wrote more than it may, as [VIDEO_PREVIEW_PLAYBACK.md](VIDEO_PREVIEW_PLAYBACK.md#how-much-a-preview-may-write) describes |
| `HealthNotificationDuty` | Raises a `health.alert` notification for each health issue it has not announced, once a minute |
| `WatchDuty` | Turns filesystem events into targeted scans, as [FILESYSTEM_WATCHING.md](FILESYSTEM_WATCHING.md) describes |
| `RunnerMemoryReleaseDuty` | Gives the runner's own cached memory back once it has been idle for the idle window, and when a person presses Release Cached Memory, as [PROCESS_LIFECYCLE.md](PROCESS_LIFECYCLE.md#the-background-runners-own-release) describes |

Scheduling comes first, so a due schedule is never held behind a watch pass blocked on its
inotify pipe. Most duties read a few rows per tick and hand work to a task worker, or to the
notification sender, which sends so the runner never waits on a receiver. A duty that does its
work in the runner, such as `MediaInfoDerivationDuty`, keeps each tick short and holds little
memory in it, because a tick that raises what the runner holds past its memory cap starts a new
runner after every pass, and each duty waits its first look again in the new one. A duty with nothing to do goes dormant and keeps the process alive, because
exiting would take its neighbors down with it. A duty is wrapped against `Throwable`, which
becomes a logged failure, and the loop continues.

The runner is always there and keeps the code of every class it loaded, so it makes a duty's
services only when the duty has work for them:

- `BackgroundDuties` lists the duties, and `DeferredDuty` makes each one at its first tick, which is
  in the runner's first pass. A duty is due at that pass and then names its own next tick, so it
  runs as often as it asks to.
- A service that a duty needs only for its work is `deferred()` in the duty's own definition. The duty
  holds a stand-in, and the first use makes the service. The duty first asks what has work with
  a service that costs little, such as a repository, so `FinishMediaServerReadsDuty` asks whether any
  file waits before it plans a read with the whole media server sync.
- A duty that changes something before it uses a deferred service calls `DeferredService::make()`
  first, so a service that cannot be made never leaves its work done in part.
- A duty or a deferred service that cannot be made fails alone. The failure is logged once, the duty
  lets go of what it holds, and it is made anew a minute later, while the others go on.

`BackgroundDutiesTest` holds the whole list to this: the wait of every duty, that every deferred
service can be made, and how many classes a runner with nothing to do loads. A duty that is added
names its wait there.

- One lease. `ProcessLeaseRepository` holds the `background` role, claimed atomically. A
  process that cannot claim it exits, so at most one runner fires anything.
- Renewal. The runner renews the lease before a duty once 30 seconds have passed, and exits
  when another runner holds it, so a runner held past `BACKGROUND_STALE_SECONDS`, 90, finds
  out before it fires anything. It counts the 30 seconds by the steady clock and by the wall
  clock, whichever moved further, because the steady clock leaves out a machine's sleep and a
  paused virtual machine's, while the supervisor judges the heartbeat by the wall clock. A
  wall clock set back renews at once.
- Recycle. At about 24 hours of uptime or 128 MB of PHP heap, the runner spawns its successor
  and exits, so no leak survives a generation. The memory cap is held to three quarters of
  PHP's `memory_limit`, which makes it 96 MB under PHP's default limit of 128 MB, because PHP
  stops a process at its limit before the pass ends, and a cap at the limit never fired. The
  runner also recycles when nobody has used the app for Idle Timeout, it has no work at that
  look, and it holds noticeably more memory than when it started, which `RunnerMemoryReleaseDuty` asks for through
  `DutyThatRecyclesTheRunner`, as
  [PROCESS_LIFECYCLE.md "The background runner's own release"](PROCESS_LIFECYCLE.md#the-background-runners-own-release)
  describes. Every recycle ends the pass first, so a due schedule is fired by the successor's
  first pass, and a queued job waits in the queue for the successor.
- Each pass calls `VersionedCache::beginRequest()` and `ReplaceableDatabase::reopenIfReplaced()`,
  so a settings save and a database restore reach the running loop. While the database cannot be
  reopened, or `runtime.db` cannot be attached, the duties wait and events stay buffered. They
  also wait while a restored database is behind the schema, which
  `PendingSchemaMigration::isPending()` answers after a reopen, because the migration runner is
  rebuilding the tables they read. A pass that ran no duty is followed by a pause of a second.

`BackgroundSupervisor` starts no runner on a data root that opens another data root's shared
database copy, which `OtherRootsCopy` tells from the `shared-copy.json` markers, so only the copy's
own data root runs its schedules, see [RUNNING_LOCALLY.md](RUNNING_LOCALLY.md). Otherwise it
starts a runner when the lease heartbeat is stale, its holder died,
the server its holder belongs to has ended, or the runner it started last ended while it started, as
[PROCESS_LIFECYCLE.md "A runner that ends while it starts"](PROCESS_LIFECYCLE.md#a-runner-that-ends-while-it-starts)
describes. A stale heartbeat whose holder still runs on this
host, for a server that has not ended, is waited out for up to
`BACKGROUND_UNRESPONSIVE_SECONDS`, 1,800, because a runner cannot renew its lease while
another process holds the database. While Optimize Databases vacuums it, which took six minutes on
a library of more than 500,000 files, and while a Linux package replaces the program, the supervisor
starts no runner at all. The supervisor logs that wait once per holder, and past that limit it starts a
new runner, which the old one finds at its next renewal and exits for. A runner exits when the server that launched it
has ended, as
[PROCESS_LIFECYCLE.md "A runner belongs to one server"](PROCESS_LIFECYCLE.md#a-runner-belongs-to-one-server)
describes.
`WebKernel::ensureBackgroundServices()` calls it at worker boot, and a throttled per-request
backstop calls it at most once per `BACKGROUND_MIN_CHECK_INTERVAL_SECONDS` per worker. The
supervisor claims the lease before it spawns, so two web workers cannot launch two runners.
So that a runner that stopped is started again while nobody opens a page, `run-app.sh` and
`run-app.ps1` ask the server for `/api/health` once a minute while it serves, which is a
request, as
[PROCESS_LIFECYCLE.md "Satellite processes"](PROCESS_LIFECYCLE.md#satellite-processes)
describes.
`BackgroundLauncher` spawns the process and writes its output to
`<data root>/runtime/background/background-runner.log`.

### The startup wait

The duties that start a task for the whole library when a start or an update left them work hold
it until five minutes after the runner's first start in the server's launch, which a recycle
keeps, so a person meets a calm app. TASK_ENGINE ["The startup wait"](TASK_ENGINE.md#the-startup-wait)
lists every duty and whether it waits. A schedule due in the 15 minutes before the launch waits
for its end too, and a missed schedule's longer hold is described above. `StartupWaitDuty` keeps the
wait for the runs that are in the queue already when the server restarts.

### Media server follow-up reads

Finish Media Server Reads reads due pending titles through a plain scoped media-server
pass. `FinishMediaServerReadsSystemTask` delegates to `MediaServerOwedReadRunner`, which
reads the due batch and settles it, and it runs no disk discovery, MediaInfo, or Servarr work.
No job exists while a read waits. The due times live on the pending rows, and
`FinishMediaServerReadsDuty` checks them every 15 seconds. It asks first whether a run of
the task is unfinished, and when none is, it launches the task once
`MediaServerOwedReads::nextFollowUp()` reports a due batch. A launch for files alone goes
through `AfterStartupLauncher`, so in the first five minutes after the runner's first start it
waits for the end of [the startup wait](#the-startup-wait), because a restart finds every read
that fell due while Tabularr was down, and a launch that also reads a series of Set Episode Order
starts at once. When a run is unfinished, the duty
wakes it instead through `AfterStartupLauncher::moveStartSooner()`, which moves the run's
`not_before` back to the first series read of `OrderFollowUps` that falls due sooner than
the run would look, and rewrites the run's line with the new time. A run waiting in the queue
for a read 10 minutes away thus reads a series Set Episode Order in Media Servers changed a
minute ago at its 1-minute read rather than at the run's own. A run that is running, has been
asked to cancel, or already looks sooner is left as it is. The plan is read as aggregates
over the rows a timed read may confirm, so the runner holds the batch's title paths and never
its rows. A first scan of a large library leaves a row for each file a media server has not
listed yet, and loading those rows held about a kilobyte each, which stopped the runner at its
memory limit while the rows waited.

`jobs.not_before` holds a delayed launch's planned start, and every delayed queued task shows
that start in the Task Dashboard's history and the monitor, formatted through `DateFormatter`.
Until that start it has no card in Active Now and no count anywhere, as TASK_ENGINE.md "A run
that waits for its start time" says.
`jobs.target_summary` stores the target's explanation apart from its execution options.

## Deploying runner code

The background runner keeps the code it started with until it recycles, up to 24 hours
later or at its first idle restart, so new runner code needs the runner restarted. Restarting the app's service restarts
it when the runner sits in the service's cgroup. `deploy/linux/tabularr.service` sets
`KillMode=control-group`, and a runner the supervisor spawned from a web worker lands in
`tabularr.service`.

A runner the supervisor launched ends with its server wherever it sits, and a server
restarted from a login session therefore starts a runner of current code. A runner started
by hand from a login session belongs to no server and lands in that session's unit, such as
`ssh.service`, and every recycle inherits it, because `BackgroundRunner::recycle()` execs its
successor as its own child. Restarting the app cannot stop it. It keeps renewing its lease,
so the supervisor sees a healthy runner and never launches one from current code. The runner
therefore logs its owning unit, build, and server when it takes the lease, as
`Leader acquired (version=… commit=… token=… pid=… host=… unit=… server=… duties=…)`, and
logs a warning that survives `minimum_log_level = info` when the unit is a login session.

The reliable move is to kill the process, with `pkill -f bin/background-runner.php`, and never
to start one by hand. The supervisor relaunches it from current code within
`BACKGROUND_STALE_SECONDS`, from a web worker, which also repairs the lineage. The next
`Leader acquired` line names the new build. Killing it stops scheduling, watching, and the
other duties together, and the relaunch restores them all.

The web tier picks up new code on a service restart. FrankenPHP restarts its workers on a
source change only when `server.worker_watch` asks for the `watch` directive, which is off by
default. [PROCESS_LIFECYCLE.md "Satellite processes"](PROCESS_LIFECYCLE.md#satellite-processes)
covers how the processes stop and start with the app.
