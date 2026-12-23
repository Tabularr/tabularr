---
title: Schedules
description: A schedule runs a task with its preset on a timer. Tabularr's own scans, cleanup, and backups are schedules too, and each of them can be retimed or paused.
order: 3
where:
  - Settings → Schedules
  - Settings → System Schedules
covers:
  - page:Settings.Schedules
  - page:Settings.SystemSchedules
  - page:Settings.General
  - page:Settings.Backups
  - page:Settings.Desktop
  - page:Tasks
  - setting:schedules.minimum_interval_minutes
  - setting:schedules.run_missed_on_startup
  - setting:general.timezone
  - setting:library_read_only
  - setting:tasks.trash.retention_days
  - src/Web/Views/pages/settings/schedules.php
  - src/Web/Views/partials/settings/schedules
  - src/Web/Views/pages/settings/system-schedules.php
  - src/Web/Views/partials/settings/system-schedules
  - src/Web/Setup/SetupSchedules.php
  - web/assets/js/app/settings-schedules.js
  - src/Web/Controllers/ScheduleController.php
  - src/Scheduling
  - task:bb3ab062
  - task:df67aee3
  - task:46b98506
  - task:aa11a5b7
  - task:748b6b6d
  - task:a5f0a296
  - task:8edff3d9
  - task:67c2f357
  - task:dca621c0
  - task:c89a360c
help:
  - dialog:schedule#add-a-schedule
---

## Add a schedule

On {page:Settings.Schedules}, *Add Schedule* asks for the task, then for the rest of the schedule. *Save* starts it, and it runs at its next time.

A schedule runs its task with nobody watching, again and again, so *Add Schedule* offers only the tasks that are safe to run that way. Those are two kinds of tasks:

- The tasks that only report, such as the finders and the checks.
- The tasks that change only the files that still need it, such as {task:0add3a7e}, which leaves a file it fixed alone on the next run.

These are not offered, and you start them yourself instead, with *Run Task* or the task's own dialog:

- A task that needs its own dialog, such as {task:61183c70}.
- A task that needs a judgment about each file, such as retiming subtitles.
- A task that does the same work on every file at each run, such as {task:48523bc2}.

A few tasks are safe only with some of their options, so a preset that turns one of those options on cannot be saved with a schedule, and the dialog names the option. {task:8ee24614} with a preset that only removes the tracks at certain positions is one, because each run would remove the track that moved into that position.

![The Add Schedule dialog for a weekly run of Fix Subtitle Files](shot:schedule-dialog "A weekly run of Fix Subtitle Files with its Standard Fix preset, every 7 days at 03:00."){.narrow}

| Field | Holds |
|---|---|
| *Schedule Name* | The name in the list, which starts as the task's name |
| *Task Preset* | The options the task runs with. *Task Defaults* runs it with its defaults, and *New Preset* and *Edit Preset* make or change a preset without leaving the dialog. |
| *Target Paths* | The folders or files to run on, one per line. Blank covers every library for a scan. A task that works on files needs a path, or its run fails. |
| *Run Interval* | A number of *Minutes*, *Hours*, or *Days* between runs, or *Weekly* or *Monthly* |
| *Weekdays* | For *Weekly*, each weekday the schedule runs on. Check one or more. |
| *Day of the Month* | For *Monthly*, the day it runs on, from the 1st to the 28th, which every month has, or *Last Day*, which follows the length of each month |
| *Start Date* | For *Days*, the first day it runs on. It then runs each time the number of days has passed, so a schedule every 3 days from a Monday runs on that Monday, the Thursday after it, and so on, and its days never move. A new schedule starts today. |
| *Reference Time* | When runs fall. A daily, weekly, or monthly schedule runs at that time of day, and an hourly or minute schedule on that minute past the hour, so every 15 minutes at 03:00 runs at :00, :15, :30 and :45. |
| *Schedule Enabled* | Off saves the schedule paused |

A [task preset](task-presets.md) is how a schedule carries options, so set the options once in the preset and every run takes them. {task:c89a360c} takes several presets in order, and every other task takes one.

Times follow the {setting:general.timezone} setting on {page:Settings.General}, so a run at 02:00 stays at 02:00 when daylight saving time begins or ends. On the night the clocks spring forward, a time they skip, such as 02:30, runs an hour later that night. When you change that setting, each schedule's next run is worked out again in the new zone, as if you had saved the schedule, and it stays on its own days.

A schedule's days never move. A run made up after Tabularr was stopped, *Run Now*, a restart, or a new time zone leaves a Monday schedule on Mondays and a schedule every 3 days on the days counted from its *Start Date*. The *Next Run* column names the weekday and the date of each schedule's next run, and shows a dash for a schedule that will not run, such as a paused one or one whose row says why it is skipped. The page accepts no interval shorter than {setting:schedules.minimum_interval_minutes}, 15 minutes unless you change it in the *Scheduler* section of {page:Settings.Tasks}.

## Run, pause, and change one

The menu at the end of each row holds *Edit*, *Disable* or *Enable*, *Run Now*, and *Delete* for a schedule of your own. A paused schedule shows *Paused* and keeps everything it holds. *Enable* picks up at its next regular time rather than running at once for the time it was off.

*Run Now* starts the task at once, and the next regular run keeps its time and its day. Every run of a schedule is an ordinary run on the {page:Tasks}, with its log and its task monitor, and *Last Run* shows when the latest one started.

## Tabularr's own schedules

{page:Settings.SystemSchedules} holds the work Tabularr does by itself, grouped into *Scans & Syncs*, *Maintenance*, and *Backups & Updates*.

| Schedule | Does | Every |
|---|---|---|
| *Library Scan* | Runs {task:bb3ab062} over every library | Day at 02:00 |
| *Scan & Update* | Runs {task:df67aee3}, which reads every title from your media managers and media servers again | Monday at 03:00 |
| *Deep Scan & Update* | Runs {task:46b98506}, which checks everything Tabularr holds against every source again, except MediaInfo, and corrects only what is out of date | 1st of the month at 05:00 |
| *Clean Up Tabularr Data* | Runs {task:aa11a5b7}, which clears expired sessions, cached artwork, and leftover temp folders, and applies {setting:tasks.trash.retention_days} | Day at 03:30 |
| *Prune History and Logs* | Runs {task:748b6b6d}, which prunes old task history and *MediaInfo History* and compresses and expires logs | Day at 04:00 |
| *Sync Title Tags* | Applies the *Auto Tagging* rules to every title again | Day at 04:00 |
| *Optimize Databases* | Runs {task:a5f0a296}, which checks every database for damage, then compacts each one that has a tenth of its file or more to give back | Monday at 00:30 |
| *Back Up Database* | Runs {task:8edff3d9} | 3 days at 01:00, counted from January 1, 2026 |
| *Check for Updates* | Runs {task:67c2f357}, which downloads and installs nothing | Day at 06:00 |
| *Get Recent Changes from Metadata Providers* | Runs {task:dd26fdf5}, which fetches again the titles TMDB and TVDB changed, and does nothing while neither connection is enabled | Day at 06:30 |
| *Get Recent Changes from Managers and Servers* | Runs {task:8f33f57a}, which asks your media managers and media servers what changed since its last run and reads or scans those titles | 15 minutes, at 5, 20, 35, and 50 past the hour |
| *Read Detailed MediaInfo* | Runs {task:344efb6d}, which reads in detail the files a fast scan read, several at once, and starts nothing while no file waits, while a library scan runs, while every file that waits is on a network share that stopped answering and has not answered since, while {setting:scan.detailed_mediainfo} is *Fast Scan Only*, or while another task runs on a server with little memory, such as 1 GB | 15 minutes, at 10, 25, 40, and 55 past the hour |

Every installation runs these on the same days, whatever day it was installed on.

You can retime, pause, and run a system schedule, but not delete it or change its name, task, or paths. Each is named after its task. *Back Up Database* can be retimed on {page:Settings.Backups} too, and both pages show the same schedule.

{page:Setup}'s *Automation* step holds four of them as one row each: *Library Scan* daily or off and its time, *Get Recent Changes from Managers and Servers* and *Back Up Database* with a choice of intervals, and *Check for Updates* on or off. Its *Watch Library Folders* switch turns *Monitor for Changes* on or off for every library folder at once, and its line counts the libraries on a network share, which does not report every change. A change there saves only with the step, and shows here at once.

*Scan & Update* and *Deep Scan & Update* have an *Interval Mode*. *Automatic* sets the number of days from how long their recent runs took and how large the library is, from 1 to 7 days for *Scan & Update* and 7 to 30 for *Deep Scan & Update*, and keeps the *Reference Time* and the *Start Date*. *Fixed*, which both start with, keeps the interval and the days you set. [Scan and update](../your-library/scan-and-update.md) says how the three scans differ.

## When a run does not happen

| Why | What the schedule does |
|---|---|
| Its last run is still running | Skips this time and runs at the next |
| Its task needs a connection that is not there, such as *Get Recent Changes from Managers and Servers* with no media manager or media server | Stays on and runs nothing, its row says what it needs, such as “Needs a media manager or media server”, and its menu offers no *Run Now*. It runs by itself at its next time once you add one, and the row shows that time as soon as you do, in every open tab |
| {setting:library_read_only} is *Read Only* and the task writes files | Stays enabled, says on its row that it will not run, and runs again once the setting is *Read and Write* |
| *Deep Scan & Update* is due within a day | *Scan & Update* skips, because the deeper scan does the same work. With the built-in times that is the Monday that falls on the 1st, and its row says so. A *Deep Scan & Update* that runs holds it back only by the last row, so one of a single library lets it run after |
| *Optimize Databases* is still running | *Back Up Database* waits for it to finish and then runs, so the two never work on the database at once |
| A scan of a whole library runs | *Get Recent Changes from Managers and Servers* skips, because the scan reads the same changes, and its next run reads them all |
| A library's first scan is running or waiting | Every scheduled scan skips, because the first scan reads the whole library |
| A library's first scan has not started | A scheduled scan leaves that library out, reads the others, and names it in its task log. When no library has started, it skips this time. Press *Start First Scan* in the {page:MediaTable} to start the library |
| A scan of all the schedule's folders at the same level or deeper is running or waiting | The scheduled scan skips, because it would only read again what that scan reads. A scan of fewer folders lets it run after |
| Tabularr was not running at its time | Runs once to catch up, as below |
| Its task can no longer run on a schedule, or an update of Tabularr retired its task | Is turned off and stays in the list, with a line on its row that says why. Its menu holds only *Edit* and *Delete*, so you can pick another task or delete it |
| Its preset turns on an option that makes each run redo the last | Skips each time, and its row names the option. Changing the preset lets it run again |

A schedule whose time came in the 15 minutes before Tabularr started is not missed. It runs once the first five minutes after the start have passed, so the pages you open first are not slowed by it, and {page:Tasks} shows when it starts. A schedule whose time passed earlier while Tabularr was stopped says so on its row, with the day it was missed. With {setting:schedules.run_missed_on_startup} on, it runs once about an hour after Tabularr starts, or at its next regular time when that comes within the hour. A week away gives one catch-up run, not seven, and the schedule then goes on on its own days. With the setting off, it waits for its next regular time. Only a time the schedule had counts, so a Monday schedule added on a Tuesday has nothing to make up until the Monday after, and neither has one brought in by a settings import or a restored backup.

After an update that left free space inside the database, *Optimize Databases* runs on the first night after the update at its time, and its row says so. The runs after that one are on Mondays again.

If the computer's clock ran ahead and was then set right, a schedule's next time can lie far in the future. Tabularr moves it back to its next regular time within a minute, without running it.

On the Windows desktop install, schedules run only while you are signed in to Windows and Tabularr's server is running. {page:Settings.Desktop} decides whether the server starts when you sign in.

---

## A schedule that only reports

Point a schedule at a preset saved on *Dry Run*, and each run lists what the task would change and changes nothing. Open the run from the {page:Tasks}, and *Run for Real* makes the change when you agree with it. [Dry runs](dry-runs.md) covers the rest.
