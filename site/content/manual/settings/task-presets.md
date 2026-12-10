---
title: Task Presets
description: Task Presets lists every saved set of options under the task it runs, with the schedules and triggers that use it, and makes, edits, copies, and imports them.
order: 10
where:
  - Settings → Task Presets
covers:
  - page:Settings.TaskPresets
  - src/Web/Views/pages/settings/task-presets.php
  - src/Web/Views/partials/settings/task-presets
  - web/assets/js/app/settings-task-presets.js
help:
  - page:Settings.TaskPresets
---

Come here to see every preset in one place, to find out what uses a preset before you change it, or to bring in a preset from another install. A preset saves a task's options under a name, so a run, a schedule, or a trigger starts the task the same way each time. [Task presets](../../guides/tasks/task-presets.md) explains them in full.

## Presets

The list groups the presets by task, and a task with a page in the manual shows *Learn More* beside its name. *Refresh* reads the list again, and only what changed is redrawn, so a menu you opened stays open.

| Column | Shows |
|---|---|
| *Preset* | The name, with its description below. A built-in preset has a lock, and a preset that can remove tracks has a *Removes Tracks* badge. |
| *Used By* | The schedules and triggers that run it, or a sentence that nothing can use it, because *Run Task*, a schedule, and a trigger cannot start its task with a preset |
| *Changed* | When it was last saved |

A preset's menu has *Edit*, *Rename*, *Duplicate*, *Copy JSON*, and *Delete*. A built-in preset can't be changed, so it only offers *View* and *Duplicate*. [Manage them in one place](../../guides/tasks/task-presets.md#manage-them-in-one-place) says what each one does.

A right click on a preset's row opens the menu at the end of the row at the mouse, with the same items. The Menu key or Shift+F10 on a control of the row opens it under the row, and Escape closes it and returns to the control.

## New Preset and Import Preset

*New Preset* asks for the task, then opens the preset editor with the task's options. It offers a task only when *Run Task*, a schedule, or a trigger can start that task with a preset, so a task such as {task:a7e6fd3d} or {task:a41edb3f} is not offered. *Import Preset* takes a preset copied with *Copy JSON*, shows what it would save, and saves it as a new preset. [Move a preset to another install](../../guides/tasks/task-presets.md#move-a-preset-to-another-install) covers what an import keeps.

The presets of {task:c89a360c} are made in the *Tracks Preset Builder*, which [the page of Edit Tracks](../edit-tasks/edit-tracks.md#the-tracks-preset-builder) describes.

## Pitfalls

### Delete refuses a preset

A schedule or a trigger still uses it, and *Delete* names each one. Switch them to another preset on {page:Settings.Schedules} or {page:Settings.Triggers} first.
