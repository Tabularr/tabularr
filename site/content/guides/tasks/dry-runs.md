---
title: Dry runs
description: A dry run lists every file a task would change and changes none of them. When the list looks right, Run for Real starts the same task on the same files.
order: 1
where:
  - Run Task
  - Task Dashboard
covers:
  - src/Web/Views/partials/task-picker-modal.php
  - web/assets/js/app/task-picker.js
  - web/assets/js/app/task-picker-fields.js
  - src/Tasks/Execution/Models/MasterOptions.php
  - src/Web/Views/partials/task-monitor-modal.php
  - src/Web/Views/partials/task-monitor-progress.php
  - src/Web/Views/partials/task-monitor-footer.php
  - src/Tasks/Execution/History/TaskMonitorTab.php
  - src/Tasks/Execution/TaskLifecycleService.php
  - src/Tasks/Execution/TaskHandler.php
  - src/Tasks/Batch/Processors/BatchItemProcessor.php
  - src/Web/Presenters/TaskDashboardRowPresenter.php
  - src/Library/TitleTags/TitleTagPolicyService.php
  - src/Web/Views/partials/settings/tags/modals.php
  - setting:library_read_only
  - page:Settings.General
  - page:Settings.Tags
  - page:Tasks
  - page:Staged
  - task:180674e4
  - route:/jobs
---

## Start one

Open *Run Task* and choose the task. *Run Task* sits above the *Media Table* and on the {page:Tasks}, and a row's right-click menu holds it too, with the row as its target.

Set the switch above the options from *Live* to *Dry Run*. The run buttons change too: the *Run* button becomes the *Dry Run* button, and *Run & Monitor* becomes *Dry Run & Monitor*, which opens the task monitor as the run starts.

The dialog remembers the switch with the task's other options in this browser, so the next run of that task opens on *Dry Run* too. *Reset All* above the options returns every option to the task's defaults, the switch with them.

A system task, such as a scan, changes no file of yours, so it has no switch.

## Read what it would do

The task monitor marks the run *Dry run* and says that files stay unchanged. When the run ends, the *Would Change* tab lists every file the task would change, and *Unchanged*, *Skipped*, and *Failed* list the rest. *Blocked* lists the files the task could not work on, such as one whose new name another file already has. *Deferred* lists the files the run could not have yet, such as one still being copied or played, which a later run takes. *All* lists every file at once. Each file's line says what the task would do to it, or why it leaves the file alone. A flask before a file marks one the task would change. A task that works on whole seasons or titles, such as {task:79c42c09}, lists each season or title on one row instead, which opens to list its files.

![A dry run of Remove Subtitles in Other Languages in the task monitor](shot:monitor-dry "A dry run: 18 of 65 files would lose subtitle tracks, each named, and nothing has changed.")

The run stays on the {page:Tasks} with the same *Dry run* badge, so you can open its list again later.

## Change an option and try again

When the list shows something you did not want, press *Edit Options…* at the foot of the task monitor. It opens *Run Task* on the same task, with the dry run's options, files, and folders, and *Dry Run* on. Change an option and press *Dry Run & Monitor* to see the new list.

The new dry run gets its own row on the {page:Tasks} and its own *Run for Real*. The first dry run stays as it was, so you can compare the two lists.

*Run Task* opens on the page you are on, and closing it without starting a run takes you back to the task monitor. A few things to know:

- A dry run that a schedule, a trigger, or a script started has *Edit Options…* too, and the new run is yours.
- A file or folder that is gone since the dry run is left out, and *Run Task* says how many.
- A file or folder on a drive or network share that does not answer is left out too, and *Run Task* says so. Open *Edit Options…* again once the share is back.
- *Reset All* there returns the options to the task's defaults but keeps *Dry Run* on.
- For {task:c89a360c}, the presets the dry run used are chosen again. When one of them was changed or deleted since, *Run Task* says so and leaves it out.
- While the dry run still waits or works, the new run stops it when it starts, and *Run Task* says so first.

## Run it for real

*Run for Real* at the foot of the task monitor starts the same task over the same files and folders, with the same options and the dry run turned off. It asks once, because this run changes files.

You do not have to wait for the dry run to finish. When the first results already look right, *Run for Real* is there while the dry run waits or works too, beside *Cancel Task*. Its question then says that the dry run stops first, and that the real run takes every file the dry run was given, including the files the dry run has not reached yet. Once you confirm, the dry run stops as *Cancel Task* stops it and ends as *Canceled*, and the real run starts and opens in the task monitor. The dry run's monitor then has a button, such as "Open Task #32", that opens the real run.

The real run decides each file again, so a file that changed after the dry run is judged as it is now. It looks for the files where the dry run did, so the dry run of a trigger's preset, which walks the folders, is followed by a real run that walks them too and finds an episode imported a minute ago. The real run's task log names the dry run it followed, as in `File List Source: Disk (kept from dry run #118, which this run runs for real)`. Its row on the {page:Tasks} reads *Real run of* and the dry run's number, which opens the dry run's monitor. [Where a run finds its files](../../manual/tasks/run-task.md#where-a-run-finds-its-files) explains the choices. *Run for Real* shows on a dry run that waits, works, or finished, with or without failed files, and not on one that was canceled or failed. A dry run runs for real once, so a finished dry run that already ran for real offers a button such as "Open Task #32" in its place, and a press from a second tab that the first tab beat is refused with a message that says so, after which that tab offers the same button. When the task cannot run for real, for example because {setting:library_read_only} is *Read Only* or a title tag has the safety policy *Require Dry Run for Mutations*, *Run for Real* says why, and a dry run that was still working keeps working.

> [!CAUTION]
> **Run for Real changes your files.** A replaced file goes to the trash, and *File History* keeps every version of it.

## What a dry run leaves alone

| A real run | A dry run |
|---|---|
| Writes, renames, moves, or deletes the file | Lists the file under *Would Change* |
| Moves a replaced file to the trash | Leaves the trash as it is |
| Holds output in {page:Staged} when *Finished Output* is *Always Wait* | Stages nothing, so the option is hidden |
| Asks Sonarr, Radarr, and your media servers to rescan | Sends them nothing |
| Remembers the file, so *Skip Processed Files* skips it next time | Remembers nothing, so the next run reads the file again |

## When a dry run is refused

A dry run of a task that writes files is refused while {setting:library_read_only} is *Read Only*, the same as a real run, because the plan it would show could never run. Switch it to *Read and Write* on {page:Settings.General} first. The refusal names the setting.

To keep some titles to dry runs only, give them a title tag and add a policy for it on {page:Settings.Tags}. With its *Effect* set to *Require Dry Run for Mutations*, a real run that names a file of a title with one of its *Protected Tags* is refused, and a real run over a whole library skips those files and goes on with the rest. A dry run goes ahead on all of them. [Safety policies](/manual/settings/title-tags#safety-policies) covers the other effects, which hold in a dry run too.

---

## Dry runs without Run Task

The switch is saved with a task preset, so a schedule or a trigger that runs a preset saved on *Dry Run* reports what it would change and changes nothing. [Task presets](task-presets.md) and [Schedules](schedules.md) cover both. From a script, [Launch a job](/api/jobs/launch-job) takes `"dry_run": true` among its `options`, as `true` or `false` and never as text, which it refuses.
