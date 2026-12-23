---
title: The Task Monitor
description: The task monitor follows one run from the queue to its end and says what happened to each file. Every run on the Task Dashboard opens one, finished runs included.
order: 3
where:
  - Task Dashboard
covers:
  - src/Web/Views/partials/task-log-modal.php
  - web/assets/js/app/settings-health.js
  - src/Web/Views/partials/settings/status/health.php
  - src/Web/Views/partials/task-monitor-modal.php
  - src/Web/Views/partials/task-monitor-progress.php
  - src/Web/Views/partials/task-monitor-state.php
  - src/Web/Views/partials/task-monitor-tabs.php
  - src/Web/Views/partials/task-monitor-files.php
  - src/Web/Views/partials/task-monitor-row.php
  - src/Web/Views/partials/task-monitor-failures.php
  - src/Web/Views/partials/task-monitor-footer.php
  - src/Web/Views/partials/task-monitor-side-panel.php
  - src/Web/Views/partials/task-monitor-side-run.php
  - src/Web/Views/partials/task-monitor-side-stages.php
  - src/Web/Views/partials/task-monitor-stages.php
  - src/Web/Views/partials/task-monitor-undo.php
  - web/assets/js/app/task-monitor.js
  - web/assets/js/app/task-monitor-actions.js
  - src/Web/Controllers/TaskPartialsController.php
  - src/Web/Models/TaskJobActions.php
  - src/Web/Presenters/TaskResultPresenter.php
  - src/Web/Presenters/TaskMonitorSidePanel.php
  - src/Web/Presenters/RenameUndoButton.php
  - src/Tasks/Execution/History/TaskMonitorTab.php
  - src/Tasks/Execution/History/JobFileState.php
  - src/Tasks/Execution/Models/JobLifecycle.php
  - page:Tasks
  - page:Settings.Tasks
  - setting:tasks.alert_on_failure
  - setting:library_read_only
  - task:ee3206ea
  - route:/jobs/{id}
  - route:/jobs/{id}/files
  - route:/jobs/{id}/cancel
  - route:/jobs/{id}/retry
help:
  - dialog:task-monitor
  - dialog:task-log#the-task-log
  - dialog:dismiss-task-alert#dismiss-a-task-alert
  - dialog:written-file#a-files-own-controls
---

## Open it

*Run & Monitor* in [Run Task](run-task.md) starts a run and opens its monitor. On the [Task Dashboard](task-dashboard.md), the monitor button at the end of a run's row opens that run's monitor, whether the run is waiting, working, or finished long ago.

![The Task Dashboard with the runs of the last month](shot:tasks "The Task Dashboard. The monitor button at the end of a row opens the monitor of that run.")

The monitor updates as the run works. Closing it, with the close button at the top right or Esc, doesn't stop the run. The heading shows the task and the run's number, with a copy button beside the number. A dry run has a *Dry run* badge and a line saying no file will change. A finished run shows the whole sentence it ended with above the list, under *Finished* or *Finished with errors*, because the row on the [Task Dashboard](task-dashboard.md) shows at most two lines of it. A task you added as a PHP file has a *Script* badge here, in *Run Task*, and in the task history. {page:Settings.ScriptTasks} lists those files.

## Files or stages

A run that works file by file lists its files. A run that works in steps, such as a library scan, lists its steps instead. Each step's row shows its name, its state, its count, and how long it took. The state is one of *waiting*, *running*, *done*, *done with errors*, *nothing to do*, *stopped*, or *failed*. A run that was canceled before it reached every file leaves its *Process files* step *stopped*, never *done*, and a run that its time limit stopped leaves it *failed*, as the run is. A step that is *done with errors* finished and left part of its work undone, such as a server with one account *Save Watch History* could not read, or a *Process files* step of a run in which files failed, and shows a warning sign rather than a check mark, with its count saying how much of its work held. The count holds only the step's own numbers, such as the titles the merge step has merged of the titles it has to merge, and stays empty until the step starts. A run that went back to the queue to wait, such as a rescan that waits for a file still being copied, shows every step it has not finished as *waiting* until it starts again, and a finished step stays *done*. When a step waits for another, or has more to say about what it did, a sentence in a lighter color under its name says so, as in "TVDB waits for Sonarr to answer first." A run that could not do some of its work lists each piece under its counts, with why, as {task:56b77da5} lists the marks the server did not keep.

While a scan reads a library of Plex, Jellyfin, or Emby, the count of that step says how far the read has come, as in "149,000 of 296,000 tracks", and the sentence under the step's name says which pass and which library it reads. When the step ends, the count says what it read in all.

A task that is a single step, such as a database backup, has no list. Its monitor shows what it is doing, and when it ends, what it did. When such a run is canceled, its monitor keeps saying how far it got, such as how many files a purge removed, or how many marks a restore wrote. A step that reads many items says how far it has come and updates as it goes, as in "Reading 3,494 titles again from Jellyfin (Movies: 1,000 of 3,347 movies)."

The steps are known before the run starts, so they all show from the first second. A file list grows as the run reaches each file.

A run that works file by file first finds its files, and until it has found them all, its monitor says *Finding files* where the list goes. A run canceled before it found them all lists no file, and its monitor says that the task was canceled while it was finding files, so it has no file results. A run that went back to the queue and is canceled while it finds its files again keeps the files it worked on before, and lists them.

A waiting run that another run holds back says which, as in "Waiting for Rebuild Title Metadata #6006 to finish.", and the line follows the queue, so it names the next run it waits for once that one ends.

When *Monitor for Changes* queues a library scan while another scan of the same folders is running, the running scan takes those folders on and walks them before it finishes. Its monitor says so, as in "3 folders changed during the running scan. Task #41 walks them before it finishes, and this run then ends.", and the {page:Tasks} shows that line on the running scan's card rather than a second card. [Library Scan](../system-tasks/library-scan.md#a-change-made-during-a-long-scan-is-scanned-by-it) covers when a folder is left to the queued scan.

## Read the file list

The tabs above the list sort the files by what happened to them, with a count on each.

| Tab | Lists |
|---|---|
| *All* | Every file of the run, in the order the run found them, which is show, then season, then episode |
| The task's own word, such as Edited | The files the run changed. A dry run calls the tab *Would Change*, and a finder names it after what it looks for. |
| *Unchanged* | The files the task looked at and left alone. A finder names the tab after what it passed, such as *Intact*. |
| The finder's word for a related file, such as *Changed* or *Season peer* | The files a finder lists beside what it found without finding them, such as a file {task:874df7b5} did not read because its size or modified time changed, or the other episodes of a season with an abnormal episode, when the run has any |
| *Staged* | The new files waiting in [Staged Files](staged-files.md), when the run held any |
| *Skipped* | The files set aside, with the reason, such as one your options leave out |
| *Deferred* | The files the run put off for a later run, because another program had them open or was still writing them, when the run has any. *Retry Deferred* runs them again. |
| *Blocked* | The files the task would have worked on and could not, with the reason, such as a file whose new name is taken, when the run has any |
| *Failed* | The files the task could not finish, with the cause |

![The task monitor of a finished run of Check Browser Stream Skips](shot:monitor-check "A check that only reads: 2 of 6 episodes would skip in Plex Web, each skip with its time.")

Under each file's name, a result line says what the task did, or why it left the file alone. The icon before the name says the same at a glance:

| Icon | The file |
|---|---|
| A checkmark in a circle | The task changed it, or it passed a check |
| A flask | A dry run would change it. Once the dry run has finished, a check box takes the flask's place until the dry run runs for real, and unchecking it leaves the file out of the real run. [Leave a file out](../../guides/tasks/dry-runs.md#leave-a-file-out) covers it. |
| A magnifying glass | A finder found it |
| A warning sign | A check flagged it |
| An open box | Its new version waits in [Staged Files](staged-files.md) |
| A gray checkmark | It needed nothing |
| A forward arrow | It was set aside, such as a file your options leave out |
| An hourglass | It was put off for a later run, because another program had it open or was still writing it |
| An orange barrier | It was blocked |
| A crossed circle | The task could not finish it |
| A curved arrow | Its original was put back |

A good result is in the accent color, a warning in orange, a failure in red, and a neutral result, such as a file that needed nothing, in a stronger text color. A task that works on a whole series or album, such as {task:7587aec0} writing a series' `tvshow.nfo`, names that file's row after the series or album, and *Full paths* shows its folder. *Details* shows what lies behind that line, such as the tracks removed or what a tool said. A long name is cut at the row's edge, except where the name itself is the result, such as a name [Shorten Long Paths for Windows](../rename-tasks/shorten-long-paths-for-windows.md) shortened, which is shown whole and wraps, with the words it cut struck through and the lines under it shown without *Details*. *Full paths* shows each file's folders, and *Times* when each file finished. Right-click a path, or press the *Row Menu* key while the path has the focus, to open a menu with *Copy Full Path* and *Copy Folder Path*. While the run works, *Following Live* keeps the file in progress in view. Choosing it again, scrolling away, or opening another page stops following, and the files in view still update as the run reaches them. When the run finishes files faster than anyone can read them, more than four a second, the list stops following by itself and says *Too fast to follow*. Choose *Follow Live* to follow the run anyway. Only the files whose state changed are redrawn, so text you have selected stays selected, and the list waits until you finish selecting before it updates again.

The list shows 25 files a page. The page size at its foot goes up to 500 for that run, until you leave the page.

### Seasons and titles

A task that works on whole seasons or titles lists one row for each of them instead of one for each file. The five Find Mixed tasks list each season, and [Rename Title Folders to Match Media Manager](../rename-tasks/rename-title-folders-to-match-media-manager.md), {task:cdcdeb71}, {task:eb7dd9e5}, {task:b03d51b3}, {task:20c92dd9}, {task:f716a4f8}, {task:1708a5da}, {task:7338df0c}, and {task:bb911f39} list each series or movie. A file that sits in no title folder is a row of its own, named by its file name.

A row is named after the title folder, or the title folder and its season, such as "Berlin (2023): Season 01". When two rows of a run would have one name, as for a series whose folders of one name sit in two libraries, each names its library after the title, such as "Berlin (2023) in TV Shows HD: Season 01", or the library's folder when one library holds both, such as "Berlin (2023) in the TV-HD folder of TV Shows: Season 01". When a name is longer than its row, the title folder's part ends in an ellipsis and the library and the season stay whole, such as "The Remarkably Long Chron…: Season 01", and the name's tooltip shows it whole. A folder that the run renames, or would rename, shows its new name beside the old one, which is struck through. The row's line says what the task did with the season or title, and the line under it counts its files, such as "20 files: 19 renamed, 1 failed". The row takes the result of its worst file, in this order: failed, blocked, put off, staged, changed, unchanged, and set aside. Choose the row's name to open it, and it lists its files, each with its own result line. The row stays open while the run goes on, and it is closed again when you open the run another time.

The tabs, the progress line, the pages, and the search count seasons or titles, and the search finds a season or a title by its own name or by the name of one of its files. A canceled run says how many seasons or titles it never reached, and their rows say so too. A season or title the run was working on when it was canceled says "Canceled while the run was working on it", and the line under the count names it apart. *Retry* on a failed or blocked season or title runs the task again on every file of it, and so do *Retry Failed*, *Retry Blocked*, and *Retry Deferred* at the foot of the list.

![The task monitor of a finished run of Shorten Long Paths for Windows](shot:monitor-run "A finished run, with its result for each file and the Run Info panel beside the list.")

A tab with no rows is hidden, except *All* and the tab you are viewing. In a narrow window the failure causes start folded.

A run with failed files groups them by cause above the list, the most common first, with the folder they share when they share one. Choose a cause to open the *Failed* tab.

### A file's own controls

| Control | Shows on | Does |
|---|---|---|
| *Files* | A file the run wrote or kept a copy of | Lists *Files from this run*: the original in the trash, the current file, the new version or the parts waiting in {page:Staged}, each file the run made from it, such as an extracted audio track, under *Added*, and any track the task took out first, named by its track. Each one plays or previews. When the file changed after the run, such as one a later scan read again, *Files* lists the file now at its path, marked *Changed after this run*. |
| *Restore Original* | Inside *Files*, when the task replaced the file | The menu closes, the row reads *Restoring the original* while it works and then *Original restored*, and the row stays dimmed. It puts the original back, moves the version that replaced it to the trash, and tells your media managers and media servers, after asking. An {task:c89a360c} run that changed an MKV in place writes the old languages, titles, and flags back instead. A run that kept no copy reads *No copy was kept* in its place. For a video that {task:0dd0c39e} split, the dialog says that its parts and the subtitle files, NFO files, and thumbnails named for them move to the trash, and its own subtitle files, NFO file, and thumbnail come back. [File History](file-history.md) covers restoring. |
| The compare button, and *Compare Before and After* in *Files* | A file the run replaced, while the original can still be read: a subtitle's copy in the trash, or a video or audio file's copy or the MediaInfo kept when it was replaced. A subtitle file that waits in {page:Staged} has it too | Opens what changed between the original and the current file. For a subtitle file that waits, it opens the comparison *Changes* shows on its row in {page:Staged}, between the file in your library and the one that waits. A split opens its parts. [File History](file-history.md#compare-two-versions) explains the comparison. A dry run of {task:7587aec0} offers *Compare NFO File* on each file it would write, and on one somebody else wrote. |
| *View*, *Compare with Original Track*, and *Edit in Edit Subtitles* under each subtitle track in *Files* | A video into which the run wrote a subtitle track, as every task that writes subtitle tracks into a video does, such as {task:b8e4abd5}, {task:2cb5ac23}, and {task:d306d14d} | *View* opens the text of the track as the run wrote it, read out of the video waiting in {page:Staged} or, once it is accepted, out of the video in your library. *Compare with Original Track* opens the track beside the text it was made from, and a track Tesseract read from an image-based subtitle has none, so it has no *Compare with Original Track*. *Edit in Edit Subtitles* opens [Edit Subtitles](../media-table/edit-subtitles.md) on the video once it is in your library. While the video waits, it opens *Edit Subtitles* at its *Edit* step on the track in the waiting video, and saving writes your cues into that video and not into the one in your library. |
| The view button, and *Written* followed by the file's name in *Files* | A file beside which the run wrote a `.plexmatch` or NFO file, and the row of a series' `tvshow.nfo` or an album's `album.nfo` that the run wrote | Opens the text of that file as it is now, read only, and says so when the file changed after the run wrote it. It opens only the file at the place the run wrote it, so it says so when the file is gone or is now a link. |
| The file button of an NFO file that went to the trash with its video | A run of {task:cb0081ea} or {task:b03d51b3} | Does nothing when chosen. Its tooltip says which video the file went to the trash with, and that *Restore Original* on the video's row brings both back. |
| The log button | A file with a log of its own | Opens that file's part of the task log |
| *Retry* | A failed or blocked file | Runs the task again on that file. The row then reads "Retried in task #31", with a button such as "Open Task #31" in place of *Retry*, which opens the new run. |
| *Allow Again* | A file whose staged output you rejected with *Skip on Later Runs*: in the run that staged it, while the task still passes over the file, and in a later run that passed over it | Lets the task process the file on its next run. The row of the run that staged the file says "Rejected in Staged Files, and skipped on later runs" while the task passes over the file, and "Rejected in Staged Files" once you allow it again or bring it back with *Return to Staged Files*, on every open page |
| *Choose Where to Cut* | A file {task:0dd0c39e} skipped because it found no break between the episodes | Opens a timeline of the file, where you set the cuts and split it, as [Choose where to cut a skipped file](../manage-tasks/split-multi-episode-files.md#choose-where-to-cut-a-skipped-file) describes |

When *Restore Original* can't work, it stays in place, dimmed, and its tooltip says why, such as the original no longer being in the trash. For an in-place track edit it runs the same check as [File History](file-history.md), so a file changed since the edit reads the same reason in both places.

## Run Info

*Run Info* opens a panel beside the list. Choose it again to hide it. In a narrow window the panel slides over the list, and Esc or a click beside it hides it again. Each number shows its unit.

| Part | Holds |
|---|---|
| *Stages* | The steps of the run, such as finding the files, processing them, and asking Sonarr, Radarr, and the media servers to rescan. The line under the step in progress moves on with the file list, also when the page gets no live updates and reloads the list every few seconds instead. |
| *Run* | When the run was queued, started, and finished, its *Origin*, the *Sources* of a waiting scan that later scans joined, which say who asked for it and how many times, as in "Check Files on Disk asked for this scan 32 times.", the run it retried or that retried it, as in "Retried as #42", or "Ran again as #42" when *Run Again* started the newer run, and, for a run started by *Run for Real*, the dry run it came from under *Real run of*. The origin says how the run started and from where, such as *Started manually by Scan Libraries* or *Started on schedule*. A run another app started through the API shows *Started automatically by the API* with the label the calling app sent after it in parentheses. *Target* says what the run works on, and for a run that waits for a later start, such as a run Tabularr queued in the first minutes after it started, when it starts. *Task page* opens the task's page in the manual, once the task has one. |
| *Settings* | The options the run used, with those *Changed for this run* first, and the preset it ran with. An advanced option sits under *More Options* while it holds its default, and shows with the others once the run or its preset changed it. Libraries and connections show by name, and so do the series, titles, and files an option holds, such as each series of a {task:79e7bc1a} run with the order it was to follow, as in "Dragon Ball Super: The Movie Database (Sagas)". A backup copy to restore shows by its file name, a calibration run to grade again as "Run #12", or as *Removed Record* once that run is gone, and an option that holds a list, such as the upgrades a cleanup after an upgrade covers or the rows chosen on the *Trash* page, as how many it holds, as in "2 replaced files". |
| *Scope* | The folders and files the run covered. Past the first five, the button under them continues the list with the rest, up to 100 in all, and a count names any beyond that. A run started by the *Run for Real* button that counts what the dry run found shows no *Scope*, because its *Target* names the files the dry run found, as in "5 files that dry run #32 found". |

## The footer

The status bar on the left shows the run's state and how long it has been running or took. The buttons on the right depend on the run, and the run's next step, such as *View Results* or *Run for Real*, is the colored one.

| Button | Shows | Does |
|---|---|---|
| *Cancel Task* | While the run waits or works | Stops it after asking. Files it already changed stay changed, files the run did not reach are listed as skipped, its progress stays at the percent it reached, and its log keeps every line written until then. The count at the top then counts only the files the run finished, and a line under it says how many files were not reached before the run was canceled. A file the run was working on when it was canceled says "Canceled while the run was working on it" on its row, and another line names it, such as "1 file was canceled while the run was working on it". When a task that works on a file in several steps had already changed that file, its row says "Changed, but not finished before the run was canceled" instead, and the file counts with the changed ones. |
| *Retry Failed* | After a run with failed files | Starts a new run of the task on the failed files, offers to open it, and marks this run reviewed |
| *Retry Blocked* | After a canceled or finished run with blocked files, with their count, as in "Retry Blocked 1,328" | Starts a new run of the task on the blocked files alone, and marks this run reviewed. When what they wait for, such as a model, is still missing, the new run says so before its first file. |
| *Retry Deferred* | After a finished run that skipped files another program had open, except a run of {task:eb7dd9e5}, which waits for those files and looks again by itself | Starts a new run on those files, and marks this run reviewed |
| *Read Detailed MediaInfo and Run Again* | After a finished run that left files out because their *Detailed MediaInfo* was not read yet | Starts a new run on those files that reads the *Detailed MediaInfo* of each file right before it works on it, and marks this run reviewed |
| *Run Again* | After a canceled or failed run, such as one that stopped before its first file because a model was not installed | Starts the whole task again, on the same folders and files with the same options |
| The button that opens a retry, such as "Open Task #31" | After a later run retried this one, in place of every retry button | Opens the newest retry, where any file still left can be retried again |
| *Edit Options…* | On a dry run of a task that *Run Task* or a dialog of its own starts, while it waits or works and after it ended, unless it is being stopped | Opens *Run Task* on the dry run's task, with its options, files, and folders and *Dry Run* on, so you change an option and start a new dry run. A task that its own dialog starts, such as {task:79e7bc1a} or {task:cb0081ea}, opens that dialog on the dry run's choices instead. The first dry run stays as it was. [Change an option and try again](../../guides/tasks/dry-runs.md#change-an-option-and-try-again) covers it. |
| The button that runs a dry run for real on the files it found, such as "Run for Real on 5 Files" | After a dry run finished that found files to change, or files it could not judge, until it has run for real once. It is the colored one. | Starts the task with the dry run off on the files the dry run would change, failed on, or put off, and the ones still checked, after asking, and reads no other file. A task that works on whole seasons or title folders counts those instead, and a task whose rows are folders, such as {task:cc2632c1}, counts folders. Once the task history cleared the dry run's list, it is dimmed and says why. [Dry runs](../../guides/tasks/dry-runs.md#run-it-for-real) covers it. |
| *Run for Real* | While a dry run waits or works, and after it finished, until it has run for real once | Starts the same task with the dry run off, after asking, on everything the dry run ran on, and checks it all again. While the dry run still waits or works, the question says that the dry run stops first and that the real run takes everything the dry run runs on, including what it has not reached yet. When another tab ran the dry run for real first, the press is refused with a message that says so, and the footer then offers the button that opens that real run. |
| The button that opens the real run, such as "Open Task #32" | After a real run stopped this dry run, or after this finished dry run ran for real, in place of the two buttons above | Opens the real run, because a dry run runs for real once, whichever button started it |
| *View Staged Files* | After a run that staged files | Opens {page:Staged} on this run's files |
| *View Results* | After a run of a finder, or of a task that adds its results as columns | Opens the *Media Table* on the files the run found |
| *Download CSV* | After an [Export Table View as CSV](../export-tasks/export-table-view-as-csv.md) run finished, while its file is there | Saves the file the run wrote to your computer. If you have been signed out, it opens the sign-in page, and the download starts once you sign in. If the file has been deleted, a page says so. |
| The log button | Always | Opens the run's log |

A run on named files, such as one these buttons start, lists a file that was deleted since as *File not found*, under *Blocked*, and counts it, so the run says what became of every file it was given.

While {setting:library_read_only} is *Read Only*, *Retry Failed*, *Retry Blocked*, *Retry Deferred*, and *Run Again* are dimmed for a task that changes files, and the two buttons that run the dry run for real say why they cannot start and leave the dry run as it is. *Run Info* says why, with a link to the setting. A run that did nothing because every file was busy ends as *Nothing done*.

A run of {task:3b3ffe32} has a line above each series' files that says what the run does with the series, or why it skips it. *Compare Episodes* on that line opens the list of the series' files, where you choose the order the run renamed to and see the matches it went by. A card for Plex in the *Run Info* panel says how many episodes get another place there.

A dry run of a rename highlights what changes in each name, as a real run does.

A run that renamed files offers *Undo Rename* in its *Run Info* panel and on its row of the {page:Tasks}, also when the run was canceled or failed. It starts a {task:ee3206ea} run that gives each file its previous name back. A run of {task:1cd7fc9a}, {task:61183c70}, or {task:70f261a3} that moved its files offers *Undo Move* instead, which moves each file back to the folder it came from, and the undo of {task:61183c70} and {task:70f261a3} is a {task:61183c70} run, because it can take a file back to another title folder or another library, also from a folder outside every library. Either stays available as long as the run's file list is kept.

A run that locked titles or summaries in Plex, Jellyfin, or Emby offers *Undo Lock* in the same places, which unlocks what that run locked. {task:20c92dd9} says what it leaves.

## The task log

The log button opens the run's log: when it was queued, started, and finished, its last line, and then everything the task wrote. While the run works, the top of the log says how long ago the run was last active, which counts every line the run wrote, debug lines included, and every change to its line on the [Task Dashboard](task-dashboard.md), so a run that writes only debug lines does not look stuck. *Copy Log* copies the whole log. *Back to Monitor*, at the bottom left, takes you back to the run when you came from its monitor. A run that wrote nothing says so.

## Dismiss a task alert

Dismissing the warning on {page:Settings.Status} asks what to do with the runs it counts, while {setting:tasks.health_dismiss_review} is *Ask*.

| Choice | What it does |
|---|---|
| *Mark Reviewed* | Clears the warning and hides those runs from the error filters on the {page:Tasks} |
| *Dismiss Only* | Clears the warning and leaves the runs unreviewed |

*Remember This Choice* stores your choice in that setting, so the dialog stops asking.

---

[How long a run's list stays](task-dashboard.md#how-long-a-run-stays) says when a finished run's list and log are cleared. From a script, [Get a job](/api/jobs/get-job) and [List job files](/api/jobs/list-job-files) read the same run and its files.
