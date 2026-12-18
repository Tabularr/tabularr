---
title: System Schedules
description: System Schedules lists Tabularr's own timed work, such as scans, cleanups, and backups, with when each runs next.
order: 23
where:
  - Settings → System Schedules
covers:
  - page:Settings.SystemSchedules
  - src/Web/Views/pages/settings/system-schedules.php
  - src/Web/Views/partials/settings/system-schedules
  - src/Scheduling/ScheduleSeeder.php
help:
  - page:Settings.SystemSchedules
---

Come here to move Tabularr's own scans and backups to a quieter time or to pause one. Your own schedules are on {page:Settings.Schedules}, and the rules every schedule follows, the shortest interval and what happens to a run missed while Tabularr was stopped, are in the *Scheduler* section of {page:Settings.Tasks}.

## Built-in Tasks

The work Tabularr does on its own, grouped into *Scans & Syncs*, *Maintenance*, and *Backups & Updates*. A line above the list says whether the scheduler is running.

| Column | Shows |
|---|---|
| *Task* | The schedule's name, with a note when its next run is not at its usual time, such as a run missed while Tabularr was not running |
| *Cycle* | How often it runs and at what time, such as every day at 04:00 or every Monday at 00:30. *Automatic* marks a scan whose interval Tabularr sets from how long its runs take. |
| *Next Run* | The weekday, the date, and the time it runs next |
| *Last Run* | When its latest run started |
| *State* | *Paused*, or a note when it won't run |

The menu at the end of a row changes its time, pauses or resumes it, or runs it now. A system schedule's name, task, and paths can't be changed, and it can't be deleted. The list keeps up by itself as tasks start and end, and redraws only what changed, so a menu you opened stays open. [Tabularr's own schedules](../../guides/tasks/schedules.md#tabularrs-own-schedules) lists each one with its time on a new install.

Each is named after the task it runs, and takes the task's new name when an update of Tabularr renames the task. {task:8edff3d9} is the same schedule as the one on {page:Settings.Backups}, so a change on either page shows on both.

Times follow {setting:general.timezone} on {page:Settings.General}. Changing it recalculates each schedule's next run in the new zone, as if you had saved the schedule.

## Pitfalls

### Library Scan skipped its turn

A scan covering the same folders was running or waiting, such as a {task:bb3ab062} you started by hand, or a library's first scan was under way. The log line names the run it waited for. The next scheduled time runs as usual.

### A scheduled scan left a library out

The first scan of that library has not started, for example because you chose *Later* on the First Scan step of {page:Setup}. A scheduled scan reads a library only after its first scan has started, so it reads the other libraries and its task log names the one it left out. When no library has started, the schedule starts no run and {page:Settings.Events} has a warning that names the libraries. Press *Start First Scan* in the notice in the {page:MediaTable} or on {page:Settings.Libraries}.

### Scan & Update skipped its turn

{task:46b98506} ran, or was due within a day, and it does the same work and more.
