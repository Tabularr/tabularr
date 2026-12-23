---
title: Schedules
description: Schedules lists your own timed tasks, with when each runs next and last ran. Tabularr's own timed work is on System Schedules.
order: 13
where:
  - Settings → Schedules
covers:
  - page:Settings.Schedules
  - src/Web/Views/pages/settings/schedules.php
  - src/Web/Views/partials/settings/schedules
  - web/assets/js/app/settings-schedules.js
help:
  - page:Settings.Schedules
---

Come here to run a task at a set time without starting it yourself, or to pause, change, or delete a schedule you made. [Schedules](../../guides/tasks/schedules.md) explains how a schedule runs. Tabularr's own scans, cleanups, and backups are on {page:Settings.SystemSchedules}, and the two rules every schedule follows are in the *Scheduler* section of {page:Settings.Tasks}.

## Your Schedules

Each schedule runs one task with the preset and paths you saved. *Add Schedule* asks for the task, then for the rest, which [Add a schedule](../../guides/tasks/schedules.md#add-a-schedule) describes field by field. It offers only the tasks that are safe to run again and again with nobody watching, and that guide says which those are. A line above the list says whether the scheduler is running, beside *Scheduler Settings*, which opens those rules on {page:Settings.Tasks}.

| Column | Shows |
|---|---|
| *Task* | The schedule's name, with a note when its next run is not at its usual time, such as a run missed while Tabularr was not running |
| *Cycle* | How often it runs and at what time, such as every day at 04:00 or every Monday at 00:30. |
| *Next Run* | The weekday, the date, and the time it runs next, or a dash when it will not run, because it is off or paused or its row says why it is skipped |
| *Last Run* | When its latest run started |
| *State* | *On*, *Paused*, or *Off* for a schedule whose task can no longer run on a schedule or is no longer a task in Tabularr |

The menu at the end of a row edits the schedule, pauses or resumes it, runs it now, or deletes it. For a schedule that is *Off*, it only edits or deletes it. *Refresh* reloads the list.

The list keeps up by itself as tasks start and end. Only what changed is redrawn, such as a *Last Run* time, so a menu you opened stays open while a task runs.

A right click on a schedule's row opens the menu at the end of the row at the mouse, with the same items. The Menu key or Shift+F10 on a control of the row opens it under the row, and Escape closes it and returns to the control.

## Pitfalls

### A schedule did not run

One of these happened, and the row says which:

- Its last run was still going.
- {setting:library_read_only} stopped a task that writes files from starting.
- Its preset turns on an option a schedule cannot run with.
- Tabularr wasn't running at the time. [When a run does not happen](../../guides/tasks/schedules.md#when-a-run-does-not-happen) covers each case.

### A schedule is Off and cannot be turned on
<!-- earlier name: A schedule of Add Release Group Tags is paused after an update -->

Its task can no longer run on a schedule, for one of these reasons:

- The task needs a dialog or a judgment.
- Each run would redo the last run's work.
- An update of Tabularr retired its task, and the row names the task it was.

Tabularr turned the schedule off and kept it, and its row says why. Edit it to run another task, or delete it, and start the task yourself with *Run Task* when you need it.
