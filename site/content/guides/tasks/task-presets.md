---
title: Task presets
description: A task preset saves a task's options under a name, so a run, a schedule, or a trigger starts the task the same way every time.
order: 2
where:
  - Run Task
  - Settings → Task Presets
covers:
  - src/Web/Views/partials/track-preset-builder/builder.php
  - src/Web/Services/StarterPresetSeeder.php
  - page:Settings.TaskPresets
  - page:Settings.Tasks
  - page:Settings.Schedules
  - page:Settings.Triggers
  - src/Web/Views/pages/settings/task-presets.php
  - src/Web/Views/partials/settings/task-presets
  - src/Web/Views/partials/task-picker-preset-bar.php
  - web/assets/js/app/task-options-editor.js
  - web/assets/js/app/task-preset-dialog.js
  - web/assets/js/app/task-preset-name-dialog.js
  - web/assets/js/app/settings-task-presets.js
  - src/Tasks/Execution/TaskPresetRepository.php
  - src/Tasks/Execution/TaskPresetBuiltInSync.php
  - src/Tasks/Execution/TaskPresetTransfer.php
  - src/Tasks/Execution/TaskHandler.php
  - src/Tasks/User/Subtitles/FixBuiltInPresets.php
  - task:dca621c0
  - task:2b024fe0
  - task:47b73511
  - task:c89a360c
  - route:/task-presets
  - route:/jobs
help:
  - dialog:task-preset
  - dialog:task-preset-new#manage-them-in-one-place
  - dialog:task-preset-save#save-one-from-run-task
  - dialog:task-preset-import#move-a-preset-to-another-install
---

## Save one from Run Task

Open *Run Task*, choose the task, and set its options the way you want them every time. *Save as Preset* beside the *Preset* menu asks for a name and a description, lists what the preset keeps, and saves it.

A preset keeps everything inside the frame, the *Task Options* tab and the *Run Options* tab, and the *Live* and *Dry Run* switch in the footer, left of *Cancel*. The files and folders are outside the frame, because you choose them for each run.

On a later run, choose the preset from the *Preset* menu and its options fill the dialog. The row says *Keeps both tabs* while the options match the preset. Once you change one, it names the tab that holds the change, and *Save* writes the change into the preset. A change you run without saving applies to that run only.

*Save as Preset* keeps every option the dialog shows, the ones you left at their defaults too. When an update changes the default of an option, a preset that holds the old default keeps it, unless the task's page says that the new default takes its place, as {task:dca621c0} says of *Required Extensions*. *Finished Output* is kept only when you chose another value than the one it started at, so a preset follows {setting:tasks.default_finished_output} until you choose otherwise.

The *Live* and *Dry Run* switch is saved with the options, and choosing a preset sets it in the footer. A preset saved on *Dry Run* makes every run of it a [dry run](dry-runs.md), which suits a schedule that reports what it would change.

## Manage them in one place

{page:Settings.TaskPresets} lists every preset under its task, with its description under its name. A task with a page in the manual shows *Learn More* beside its name, which opens the page. *Used By* names the schedules and triggers that run it, or says that nothing can use it when its task cannot start with a preset, and *Changed* says when it was last saved.

![Settings → Task Presets with the presets of several tasks](shot:task-presets "Every preset under its task, with the schedules and triggers that use it.")

*New Preset* asks for the task, and offers a task only when *Run Task*, a schedule, or a trigger can start that task with a preset. It then opens the preset editor, which holds these:

- A *Preset Name*.
- A *Description*, which every preset menu shows under the name.
- The same *Task Options* and *Run Options* tabs as *Run Task*, with the run mode switch beside them.

Where *Run Task* shows its files, the editor says they are chosen when the task runs, because a preset holds options and never files.

| In a preset's menu | Does |
|---|---|
| *Edit* | Opens the preset editor |
| *Rename* | Changes the name and keeps the options |
| *Duplicate* | Saves a copy, with (Copy) after its name |
| *Copy JSON* | Puts the preset on the clipboard as text |
| *Delete* | Deletes it, unless a schedule or a trigger runs it |

No two presets of one task share a name, whatever the capitals, though two tasks can each have a preset of the same name. A preset always belongs to its task, so to save the same choices for another task, start a new preset there.

> [!NOTE]
> **A preset in use is not deleted.** Delete names every schedule and trigger that runs the preset. Point each of them at another preset first, or delete it.

## Presets that come with Tabularr

{task:dca621c0}, {task:2b024fe0}, and {task:47b73511} ship presets of their own. They come first in every preset menu, under *Built-in* and with a lock.

A built-in preset is read only. *View* opens it, with both tabs to read, and *Duplicate* makes a copy that you can change. An upgrade may improve a built-in preset's options, and your copy stays as you saved it. An upgrade may also put one built-in preset in the place of another, and then every schedule and trigger that ran the old one runs the new one.

A new install also starts with four presets of {task:c89a360c}: Anime Dual Audio, English First, Flags from Titles, and Original Language First. They are your own, to change or delete, and none of them removes a track. An install you upgrade gets none by itself. *Templates…* in the *Tracks Preset Builder* has them too.

## Presets of Edit Tracks

{task:c89a360c} runs several presets at once, in the order you set, and an earlier preset wins where two change the same track. Its presets are recipes, made and changed in the *Tracks Preset Builder*, which *Edit Presets* in *Run Task* opens, and whose *Back* button returns to *Run Task*. A schedule of {task:c89a360c} lists its presets in order the same way. Every other task runs one preset at most.

The task's page in the manual describes [the Tracks Preset Builder](/manual/edit-tasks/edit-tracks#the-tracks-preset-builder), with every setting it offers, how each one treats a track, and how *Result* shows a preset on one of your files before you save it.

A preset can also hold [Convert Unsupported Videos to MKV](/manual/edit-tasks/edit-tracks#convert-unsupported-videos-to-mkv), under *Advanced* below the settings of every track type, so that a schedule or a trigger edits an AVI or a WebM by converting it, and a MOV whose edit needs a language or a flag a MOV cannot hold, or an MP4, an M4V, or a MOV whose edit turns on the *Original* flag, which none of them holds. The option is for the whole run: when a run uses several presets and one of them has it on, every video of the run that needs it is converted. A preset you copy or download with *Export* leaves this option out, because it belongs to the run and not to the track settings.

### Templates of track presets

*Templates…* in the builder's menu lists ready-made presets in five groups: Anime, Audio, Language, Names, and Subtitles. Choose one to read its settings in words, with *Result* showing what it does to your file. *Import Template* saves it as a preset, *Select Multiple* saves several, and *Customize* opens it to change before you save it.

![The templates of the Tracks Preset Builder, with Anime Dual Audio chosen](shot:track-templates "Anime Dual Audio, with its settings in words and Import Template to save it as a preset.")

*Export* in the builder's menu shows the preset as a file to copy or download, and *Import* opens such a file as a new preset, which is saved only when you press *Save*. A preset file is at most 2 MB, and a larger file or pasted text is refused with its size before Tabularr reads it.

The templates are written for English. *Language* swaps it for another language, in the names, the descriptions, and the settings, so a viewer who wants German finds a German First and an Anime German Dub. A template that names no English stays as it is.

| Template | Does |
|---|---|
| Anime Dual Audio | Japanese audio first, then English, and full English subtitles as the default |
| Anime English Dub | English audio first, then Japanese, and full English subtitles as the default |
| Anime: Japanese & English Only | Removes audio and subtitles in other languages |
| Original Language First | The title's original audio first |
| English First | English audio and subtitles first |
| Original & English Only | Removes audio and subtitles in other languages |
| Fill Missing Languages | Names a language for tracks that have none |
| Best Audio First | More channels, then better formats, within the original language |
| Compatible Audio First | AC-3, E-AC-3, and AAC first, which more players can play |
| Stereo First | The audio with the fewest channels first |
| Remove Commentary | Removes the commentary audio |
| Flags from Titles | Sets the forced and SDH flags where a title says so |
| SDH Subtitles First | The subtitles for viewers who cannot hear well first, after the forced ones |
| English Subtitles Only | Removes subtitles in other languages |
| Clean Track Names | Names tracks by language, codec, and channels |
| Clear Video Titles | Removes the titles of video tracks |

A file none of whose tracks match, or whose only match is commentary, keeps them all. A template that orders tracks puts commentary and audio description last. A template that orders subtitles puts forced subtitles, such as the Signs and Songs tracks of an anime, before every other subtitle, however many a file holds and whatever their language, and a full subtitle becomes the default, because a forced subtitle never does. Running a template again changes nothing more.

A preset you imported from a template is yours. When an update changes a template, a preset you imported from it and never changed takes the template's new settings and description, and its new name too while the preset still has the template's name and no other preset of the task has the new one. A preset you changed in any way, its name included, stays as you made it, even when you set it back by hand.

### Presets that remove tracks

A preset or a template whose settings can remove a track carries a *Removes Tracks* badge wherever it is listed, your own presets too. A preset without the badge never removes one.

*Apply Edits* in the track editor asks before it removes tracks. A run with no editor, from *Run Task*, a schedule, or a trigger, asks nobody, so a note under its presets says that one of them can remove tracks, and the run's log counts them when it starts. The old file goes to [the trash](/manual/tasks/trash), and *Restore* there brings its tracks back until the file is deleted from it.

## Move a preset to another install

*Copy JSON* puts the preset on the clipboard. On the other install, *Import Preset* on {page:Settings.TaskPresets} takes the text and shows the preset it would save, and *Import* saves it as a new preset.

- A name already taken there gets a number after it, such as (2).
- A name that Tabularr gave the preset after its task takes the task's name on the other install, when the task has a new name there.
- Options the other install does not have are listed and left out.
- A library, a connection, or a rename preset travels by its name. The import is refused when none of what an option names is there, and when two have the name. When only some is there, the preview lists what is left out. The preview shows each by its name.
- A preset of a task the other install does not have is refused.
- A built-in preset is never replaced, because the import always saves a new preset.

## What a preset decides

A run takes each option from the first of these that sets it:

1. A change made in *Run Task* for this run
2. The preset
3. The task's own default
4. The default for every task on {page:Settings.Tasks}

A run waiting in the queue keeps the options it started with, so editing or deleting a preset changes no run that already waits.

---

## From a script

[Create a task preset](/api/task-presets/create-task-preset) saves a preset, and [Launch a job](/api/jobs/launch-job) runs one through `presetUids`. A preset's ID there never changes, even when the preset is renamed.
