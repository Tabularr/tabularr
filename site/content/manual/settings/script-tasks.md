---
title: Script Tasks
description: Script Tasks says whether script tasks are on and how to turn them on. Once they are, it lists every PHP file in the tasks folder with what its check found, and switches each one on so it runs like a built-in task.
order: 11
where:
  - Settings → Script Tasks
covers:
  - page:Settings.ScriptTasks
  - src/Web/Views/pages/settings/script-tasks.php
  - src/Web/Views/partials/settings/script-tasks
  - web/assets/js/app/settings-script-tasks.js
  - src/Tasks/Scripts/ScriptTaskMasterSwitch.php
  - src/Web/Presenters/ScriptTaskInstall.php
help:
  - page:Settings.ScriptTasks
  - subject:script-tasks-off#turn-on-script-tasks
  - subject:script-task-states#script-tasks
---

Come here to add a script of your own as a task, switch one on or off, or see why one cannot run. A script task that is switched on appears in [Run Task](../tasks/run-task.md) with a *Script* badge, and can run from a preset, a schedule, a trigger, or the API like any other task. [Write a script task](../../guides/scripts/writing-a-script-task.md) walks through one.

> [!CAUTION]
> **A script task runs as Tabularr's own account.** It can read, change, or delete anything Tabularr can. Add only files you trust.

## Turn on script tasks

Script tasks are off on a new install, because a script task is PHP code that runs inside Tabularr as its own account. A file put in the tasks folder could then read, change, or delete anything Tabularr can reach, your media, Tabularr's settings, and the keys of your connections included, so only someone who can already change files on the server can turn them on. Turning them on lets Tabularr check each PHP file in the tasks folder and list it on this page, and a script you then switch on runs like a built-in task, from *Run Task*, a preset, a schedule, a trigger, or the API.

While they are off, this page only says so and how to turn them on, Tabularr doesn't read the tasks folder, and no script file is checked, loaded, listed, or run. Nothing inside Tabularr can turn them on, including this page, a settings bundle, a backup, or the API. [Upload Files](/manual/manage-tasks/upload-files) also refuses a program, such as a `.exe`, `.cmd`, `.ps1`, or `.sh` file, while they are off.

The page gives the three steps for your install: open `config.json` on the server, set `script_tasks_enabled` to `true` in `global_config` and save it, and restart Tabularr. Each command and line has a copy button. For Docker it asks whether `/data` is a folder or a volume, because the steps differ and Tabularr can't tell.

*Restart* is the same as the one in the system menu, with the same confirmation. The step says what a restart from this button does to running tasks: on Linux and macOS it keeps them going, while a restart with `systemctl`, a package upgrade, or an applied update ends them, and on Windows every restart interrupts them. It isn't offered where nothing would start Tabularr again, or where the steps restart the container.

[Turn on script tasks](../../guides/scripts/writing-a-script-task.md#turn-on-script-tasks) gives the commands for every install.

Each script still needs its own switch below. To turn script tasks off, set the value back to `false` and restart. Each script then keeps its state for when they are turned back on, and isn't available in *Run Task*, a schedule, a trigger, or the API in the meantime.

## The tasks folder

The warning at the top of the page shows the folder's full path, `tasks` inside the data folder, with a copy button. In a container the path is the one inside the container, and the line below says where the folder is outside it. Tabularr checks a new or changed file in a separate process, and notices one within a minute even with the page closed.

| Button | What it does |
|---|---|
| *Check Again* | Checks every file again, changed or not |
| *New Task Key* | Shows a key no task on this install uses yet, to put in a new script's `#[Task]` attribute, with a copy button |

## Script Tasks

The list shows each PHP file in the folder, with:

- its task's name and description
- its file name, in a wide window
- its task key
- the result of its check

| State | Means |
|---|---|
| *Checking* | The check is running |
| *New* | The check passed, and the task is waiting for you to switch it on |
| *On* | The task runs |
| *Off* | You switched it off |
| *Changed* | The file changed after you switched it on, so Tabularr switched it off |
| *Failed* | The check refused it, and the row says why: a PHP error with its line, a file Tabularr can't read, or a key or name another task already uses |
| *Missing* | The file is gone from the folder, and the row can be removed |

The switch on a row turns the task on. Tabularr asks once for each version of a file, because switching it on is what lets its code run. After editing a file, check the new version and switch it on again.

*Remove* on a *Missing* row deletes its record for good, so Tabularr asks in red. If the file comes back later, it is *New* and waits for you to switch it on again.

## Pitfalls

### Every script stopped running

Script tasks are off, and this page says so. A run that was waiting failed with that reason. A script's presets and schedules stay as you saved them, and launching one is refused until script tasks are on again.

### A switched-on script stopped running

The file changed, so Tabularr switched it off, and {page:Settings.Status} names it. A run that was waiting fails with that reason. Turn the switch back on once you have checked the change.

### An update made my script fail

A built-in task now uses the script's key or name, and the built-in task wins. Give the script a key from *New Task Key* and a different name.
