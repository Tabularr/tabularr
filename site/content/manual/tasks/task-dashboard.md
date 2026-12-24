---
title: The Task Dashboard
description: The Task Dashboard shows the tasks at work now and every run before them, and is where you stop a run, find out why one failed, and run it again.
order: 2
where:
  - Task Dashboard
covers:
  - src/Web/Views/pages/tasks
  - src/Web/Views/partials/task-dashboard-content.php
  - src/Web/Views/partials/task-dashboard-panel.php
  - src/Web/Controllers/TasksController.php
  - src/Web/Presenters/TaskDashboardRowPresenter.php
  - src/Web/Presenters/ActiveNowCards.php
  - src/Web/Models/TaskRunGroup.php
  - src/Web/Models/TaskDashboardDateRange.php
  - src/Tasks/Jobs/TaskDashboardKind.php
  - web/assets/js/app/task-dashboard-bulk.js
  - web/assets/js/app/task-dashboard-choices.js
  - web/assets/js/app/task-activity-refresh.js
  - src/Tasks/Housekeeping/TaskHistoryPruner.php
  - page:Tasks
  - page:Settings.Tasks
  - page:Settings.Status
  - setting:tasks.alert_on_failure
  - setting:tasks.prune.enabled
  - setting:tasks.prune.age_days
  - setting:tasks.prune.noop_age_days
  - setting:jobs.prune.age_days
  - setting:jobs.prune.enabled
  - setting:library_read_only
help:
  - page:Tasks
---

## What a run is

A task is one kind of work on your files, such as {task:4c0462e8}. A run is one time the task worked, on the folders or files it was given. *Tasks* in the top bar opens the {page:Tasks}, which shows the runs at work now and lists every run before them. The number on that button counts the runs that are working or waiting for their turn. A run set to start at a later time, such as a scheduled task that says it starts at 12:55 AM, is counted once that time comes.

Runs come from you, through [Run Task](run-task.md), and from Tabularr itself, such as a scan on a [schedule](../../guides/tasks/schedules.md). A run doesn't need this page open. It keeps going while you use the rest of Tabularr, and after you close the browser.

<!-- fold Why are there runs I did not start? -->
Tabularr looks after the library by itself: it scans for new files, asks your apps for changes, and clears old records. Each of those is a task too, called a system task, so you can see when it ran and what it found. The *User Tasks* button at the right end of the *History* row hides them.
<!-- /fold -->

## Start a task

*Run Task* at the top right opens [Run Task](run-task.md), which asks for the task, then the folders, then its options. From here you pick folders. To run a task on single files, select them on the {page:MediaTable} and choose *Run Task* in their right-click menu.

A [dry run](../../guides/tasks/dry-runs.md) lists what a task would change without changing anything, which makes it a safe way to try a task out. While {setting:library_read_only} is *Read Only*, a task that changes files can't be started either way.

## Watch what runs now

*Active Now* at the top has a card of its own for every run that is working or waiting for its turn, once the run has existed for 2 seconds. A run that waits for a start time set on it, such as a scheduled task that says it starts at 12:55 AM, is not supposed to run yet, so it has no card and is not counted until that time comes, and its card then shows by itself. A waiting run whose start moves later, as when Bazarr reports more subtitles for the same folder, loses its card at once. A run that ends sooner never shows a card, so a burst of short runs, such as a few library statistics updates in a row, leaves *Active Now* and the list under it where they are. A run whose card showed keeps it for 3 seconds after it ends, with the state it ended in and the time it took, so you can see how it ended, and then the card goes. The cards go in the order the runs were queued, oldest first, so the run that has been going longest has the first card on the left, a new run's card is added at the end, and when a card goes, the cards after it move left to close the gap. *Active Now* disappears when no card is left. The count beside its heading counts the runs still active.

Every run has its row in the list at once, whatever *Active Now* shows, and the row of a run that waits for its start time says when it starts, so you can find the run there and cancel it. The *Task Activity* list in the sidebar, the task chips at the bottom of the {page:MediaTable}, and the count beside *Tasks* in the top bar also show every run from the moment it is queued until it ends, and a run that waits for its start time only once that time has come. The *Active* filter lists every run that has not ended, including the runs that wait for their start time. Each time the page's live updates connect, also after the connection drops and comes back, the page reads *Active Now* and *History* again, so a run that ended while they were not connected does not keep its card longer than the 3 seconds.

The *Active Now* switch at the top right, beside *Run Task*, turns the cards off, and the list then starts at the top of the page. Your browser remembers the switch, so the page opens the same way the next time, and every run still has its row in the list, where *Monitor* and *View Log* open it.

| On the card | What it tells you |
|---|---|
| The state at the top right | *Queued* is waiting for its turn, and *Running* is working. A run you canceled says so until it has stopped. For the 3 seconds a card stays after its run ends, it says how the run ended, such as *Completed* or *Failed*. |
| The percent and the bar | How much of the run is done, with the time it has taken so far, which counts up every second while the run works and stops when it ends. A waiting scan that a running scan takes in says so instead, as in "Joins Library Scan #12". A run that has ended says how long it took, as in "Took 38s". |
| The counts | How many files it has looked at, changed, skipped, and failed so far, or how many seasons or titles for a task that [works on whole ones](task-monitor.md#seasons-and-titles) |
| *Target* and *Path* | What it is working on |
| *Log* | The last line the run wrote, which changes as it works. A step that reads many items counts them as it goes, as in "Reading titles again from Sonarr: 1,500 of 3,494." A waiting run that another run holds back names that run, as in "Waiting for Rebuild File Added Dates #6000 to finish.", because the two cannot run at the same time. The row is always four lines tall, so the cards side by side line up and the rest of a card stays where it is while the line changes. A longer line shows its last four lines, so the count at its end stays in view, and resting the pointer on it shows the whole line. |
| *Sources* | On a scan that waits, who asked for it and how many times, as in "Sonarr asked for this scan 41 times and the file watcher 12 times." A scan that has to wait takes in the folders of every later scan of the same kind, so a burst of imports leaves one waiting scan. |
| *Changes* | On a running scan, the folders of the waiting scans it walks before it finishes. Each of those waiting scans keeps its own card, which says that it joins the running scan, and it ends without running once the running scan has walked its folders. |
| *Note* | Shows when the *Log* line has not changed for two minutes, and says whether the run is still working, as in "This run is still working, although its line last changed 5 minutes ago." Tabularr knows that from the run's worker program, which keeps writing to its log while it works, even when the line on the card stays the same. |
| *Monitor* | Opens [the task monitor](task-monitor.md), which lists the files one by one, or the seasons or titles of a task that works on whole ones |
| *Cancel* | Stops the run, after asking. Files it already changed stay changed. A run that has ended has no *Cancel* button. |

<!-- fold Is a run that says nothing for minutes stuck? -->
Usually not. A single large file can take an hour to convert, and a scan of a network share can wait on one slow folder, and the card's *Note* row then says that the run is still working. The row says that the run may be stuck only when its worker program has ended or is stopped, or has written nothing at all for 15 minutes. A working run, even a long database vacuum, writes something well within that time, so a run that is only slow does not reach it. A run that may be stuck can be ended with the *Cancel* button on its card, and a run whose program has ended is marked failed by Tabularr itself, which moves its card from *Active Now* to *History* within a few seconds, also when Tabularr has started again a moment ago.
<!-- /fold -->

## Read the list

Below the cards, *History* lists the runs, the newest first.

| Column | Holds |
|---|---|
| The state | *Completed* did everything it set out to. *Completed with errors* finished, but some of its files failed, or a connection did not answer or answered only with errors. *Failed* stopped partway, and *Canceled* was stopped by someone, or by its *Time Limit Per Run* in a task whose next run goes on from where it stopped, which its line says. *Nothing done* found every file in use by another program. A run of {task:eb7dd9e5} is never *Nothing done*, because it waits for the files in use and looks again by itself. |
| *Task* | The task and the run's number, then what it worked on. A run that failed gives its reason in at most two lines, with a button that copies it. Point at the reason to read all of it. Only a reason longer than 600 characters, such as the output of a tool, is cut, and the button still copies all of it. A run that skipped files because an output was waiting for them says so and names the task that made it, such as "Skipped 3 files, because outputs of Convert to MKV were waiting in Staged Files". A finished run shows its closing line under the task in gray, in at most two lines, when that line says more than its state, its reason, and its *Results* already do. A system task's line says only what its *Results* do not, such as which titles a media server had left to read or why a connection was not read, and none is shown when the *Results* say all there is. Point at it to read the whole line, which the run's task monitor also shows. A scan of some folders shows its closing line first and its folders under it, so a scan that the *Bulk Delete Guard* stopped or that skipped a folder says so in the list. A canceled run of a task that works on files says what it did before it stopped, such as "Canceled before any file was renamed." or "Canceled after going through 40 files, and 3 files were renamed.", in the task's own words, and a dry run says how many files it found that would change. It counts the files the run went through, the files it skipped too, so a run that skipped every file says so, as in "Canceled after going through 12,603 files, before any file was checked." A finder counts the files it checked. |
| *Results* | How many files it changed, left alone, skipped, could not work on, and failed, as in "11 files processed" with "3 blocked". A task that says what it did with the files it could not work on uses its own words there, as in "4 not rescanned", and one that works on series, movies, or title folders counts them, as in "961 series and movies not locked" or "1,100 title folders blocked". A system task counts what it did in the same words, as in "1 of 12 titles changed", "32 posters saved", or "No changes needed", and while it runs toward a number it knows, as in "3 of 12 checked". A system task that has nothing to count, such as a backup, shows its state there. A run that holds new files for you to check links to them in [Staged Files](staged-files.md). |
| *When* | When it ran, and how long it took |
| *Actions* | The buttons below |

When one task fails several times in a row for the same reason, the runs fold into one row with a count, such as ×5. The line under it opens the earlier ones.

Some runs carry a badge. *Dry run* changed no file, *Catch-up* is a scheduled run that was missed while Tabularr was off, and *Reviewed* is a failure you have dealt with. A run started again from another one links to it, as in "Run again from #41" for a run that *Run Again* started and "Retry of #41" for a run that retried some of its files, and the earlier run links back to the newest of them, as in "Ran again as #42" or "Retried as #42".

| Button | Shows on | Does |
|---|---|---|
| *Run Again* | A failed or canceled run, or a run of a system task that completed with errors, such as {task:6e993606}, which works on series rather than files, until a later run retries it | Runs the whole task again, on the same folders and files with the same options |
| *Retry failed files* | Any other run that completed with errors | Runs the task again on the files that failed |
| The retry of blocked files, whose tooltip counts them, as in "Retry 1,328 blocked files" | A canceled or finished run with files the task could not work on, such as files that wait for a model that was not installed, until a later run retries it | Runs the task again on those files alone. When what they wait for is still missing, the new run says so before its first file. |
| *Retry deferred files* | A finished run that passed over files another program had open, except a run of {task:eb7dd9e5}, which waits for those files and looks again by itself | Runs the task again on those files |
| *Read Detailed MediaInfo and Run Again* | A finished run that left files out because their *Detailed MediaInfo* was not read yet | Runs the task again on those files, and the new run reads the *Detailed MediaInfo* of each file right before it works on it |
| *Undo Rename* | A run that renamed files | Gives every file its previous name back, after asking |
| *Undo Move* | A run of {task:1cd7fc9a}, {task:61183c70}, or {task:70f261a3} that moved its files | Moves every file back to the folder it came from, after asking |
| *Undo Lock* | A run of {task:20c92dd9} | Unlocks what that run locked, after asking |
| *Mark Reviewed* | A run with errors, while the list shows *Failed* or *With errors* | Takes the run off the review list. Choosing it again puts the run back. |
| The monitor button | Every run | Opens [the task monitor](task-monitor.md), with the result for each file, or for each season or title of a task that works on whole ones |
| *View Log* | Every run | Opens the run's log. It is dimmed when the run wrote nothing. |

While {setting:library_read_only} is *Read Only*, *Run Again*, the three retry buttons, *Undo Rename*, and *Undo Move* are dimmed on the runs of tasks that change files, and a line above the list says so.

### The right-click menu

A right click on a run, or on a card in *Active Now*, opens the same actions in a menu at the mouse:

- *Open Task Monitor* and *View Log*
- *Run Again* and whichever other buttons the run shows
- *Cancel Task*, on a run that is still going

A button that is off is off in the menu too, with the same reason. The menu ends with *Copy Full Path*, which copies each file and folder the run was given, and *Copy Folder Path*, which copies the folder of each file and each folder itself, one a line. When *Client Path Translation* names client mounts, both follow again under a heading that names your computer, and copy the paths as your computer reaches them, as [the Media Table's menu](../media-table/views.md#the-right-click-menu) describes. A run with no paths, such as a system task, has neither.

The Menu key or Shift+F10 on a button of the row opens the menu under the row, the arrow keys move through it, and Escape closes it and returns to the button. A right click on a link, a field, or text you selected, or with Shift held, opens the browser's own menu.

## Narrow the list

| Control | Keeps |
|---|---|
| *Day*, *Week*, *Month*, *Year*, and *All* | The runs of the last 24 hours, 7, 30, or 365 days, or every run |
| *Active*, *Completed*, *With errors*, *Failed*, and *Canceled* | The runs in that state, each with its count |
| The search box | The runs whose task, number, path, error, schedule, or state contains what you type |
| *All Tasks*, *User Tasks*, and *System Tasks*, the buttons at the right end of the *History* row | The runs of every task, of the tasks you run by hand, or of Tabularr's own tasks |

The list shows 25 runs a page. The page size at its foot goes from 10 up to 500, and Tabularr keeps that choice for every browser.

The page opens with the range and the kind of task you last picked in this browser. Each browser remembers its own choice. The state and the search start over on each visit. A link that points at particular runs, such as the one on a task alert or in a notification, shows every range and kind, and leaves your saved choice alone. The *Tasks* button on *Setup*'s *First Scan* line opens the scan that line is about, or the whole list when there is no scan yet.

## Deal with a run that failed

1. Choose *Failed* or *With errors*. Each shows the runs nobody has reviewed yet.
2. Read the reason on the row, or open the monitor, which groups the failed files by cause.
3. Fix the cause, such as a folder that is not mounted or a file another program holds, and retry. Starting a retry marks the old run reviewed.
4. Choose *Mark Reviewed* at the end of the row once there is nothing left to do about it. *Review All* marks every run in the list, after asking.

While {setting:tasks.alert_on_failure} is on, a run that fails or ends with errors raises a warning in the top bar and on {page:Settings.Status}, except a run whose only problem is a connection that the page already shows as unavailable, which is in the two lists here alone. *Mark Reviewed* clears it, and [Dismiss a task alert](task-monitor.md#dismiss-a-task-alert) covers the choices the warning itself offers. A reviewed run drops off the two error lists, which then say how many reviewed runs they hide, and it stays under *All*. When a later run of the same task succeeded, the failed row says so, as in "A later run succeeded".

## Act on many runs at once

Check rows, and a bar at the bottom offers what you can do with them. *Select All* in it takes every run the list matches, on every page.

| Button | Does |
|---|---|
| *Mark Reviewed* and *Mark Unreviewed* | Moves runs with errors off the review lists, or back onto them |
| *Mark Completed*, *Mark Failed*, and *Mark Canceled* | Sets the state of an unfinished run whose program is gone. They show only while such a run is checked, and leave alone a run whose program may still be working. |
| *Delete* | Removes the runs' records and file lists, after asking, and the CSV file an [Export Table View as CSV](../export-tasks/export-table-view-as-csv.md) run saved. It never touches a media file. |

*Delete* skips a run that is still queued or working, and a run whose staged files are waiting for your decision.

---

## How long a run stays

A finished run is cleared in steps, which [Task History](../settings/tasks.md#task-history) on {page:Settings.Tasks} sets. Two switches there turn the steps on: {setting:tasks.prune.enabled} for the run's file list and log, and {setting:jobs.prune.enabled} for the run's row. Both start on.

| After | Unless you change it | What goes | Switch |
|---|---|---|---|
| {setting:tasks.prune.noop_age_days} | 30 days | The files the run skipped or left unchanged | {setting:tasks.prune.enabled} |
| {setting:tasks.prune.age_days} | 30 days | The whole file list and the log, and *Undo Rename* with them | {setting:tasks.prune.enabled} |
| {setting:jobs.prune.age_days} | 90 days | The run's row on the {page:Tasks} | {setting:jobs.prune.enabled} |

{setting:jobs.prune.age_days} cannot be shorter than {setting:tasks.prune.age_days}. A run whose output waits in [Staged Files](staged-files.md), or can return there from the trash, keeps its row until that output is decided.

A cleared run keeps its counts, and its monitor says the list was cleared. A dry run whose list was cleared can no longer [run for real on the files it found](../../guides/tasks/dry-runs.md#run-it-for-real), and the button says so, while *Run for Real* still works. [File History](file-history.md) keeps every change for good, with the task's one-line note about it.
