---
title: Run Task
description: Run Task starts a task on the files or folders you choose, with its options set for this run. Every task you can run by hand starts here.
order: 1
where:
  - Run Task
covers:
  - src/Web/Views/partials/task-picker-modal.php
  - src/Web/Views/partials/task-picker-preset-bar.php
  - web/assets/js/app/task-picker.js
  - web/assets/js/app/task-picker-fields.js
  - web/assets/js/app/task-picker-outside.js
  - web/assets/js/app/task-picker-pin-order.js
  - web/assets/js/app/task-run-summary.js
  - web/assets/js/app/task-pins.js
  - src/Web/Controllers/TaskPinsController.php
  - src/Tasks/Execution/Models/MasterOptions.php
  - src/Tasks/Execution/Models/TaskDefinition.php
  - src/Tasks/Execution/Models/TaskEffect.php
  - src/Web/Presenters/TaskLabels.php
  - src/Tasks/Execution/TaskHandler.php
  - src/Tasks/Execution/QueuedJobGate.php
  - src/Config/Cli/FinishedOutput.php
  - src/Tasks/Batch/Processors/MovedFileFollower.php
  - src/Tasks/Execution/Support/StaleTargetResolver.php
  - setting:library_read_only
  - setting:tasks_outside_libraries
  - setting:tasks.max_parallel_workers
  - page:Tasks
  - page:Settings.General
  - page:Settings.Libraries
  - page:Settings.Tasks
  - route:/jobs
help:
  - dialog:run-task
---

## Open it

Where you open *Run Task* decides what the task runs on.

| Open it from | It runs on |
|---|---|
| A row's right-click menu | That row, or the whole selection when the row is part of it |
| The selection panel | The files and folders selected |
| The *Media Table*'s toolbar | The folders you choose after the task |
| The {page:Tasks} | The folders you choose after the task |
| *Edit Options…* in a dry run's task monitor | The dry run's files and folders, with its task and options already chosen |
| *Run Again with Other Options* on [Staged Files](staged-files.md#run-a-task-again) | The originals of the staged files, with the task and the options of the run that staged them already chosen. The dialog names the run it was filled from |

While a filter or a search narrows the *Media Table*, a folder you select or right-click only covers the files in it that the table shows, the ones the selection band counts, and the task runs on those files alone. The dialog counts those files, so a folder with one matching file is counted as one file. A folder with none of them starts nothing. Without a filter, a folder covers every file in it, and the dialog counts the folder.

In a file's or a folder's right-click menu, *Run Task* opens a submenu, and *Choose Task* there opens the dialog. The selection panel beside the *Media Table* appears while two or more files or a folder are selected, and has its own *Choose Task*. The toolbar above the *Media Table* and the {page:Tasks} each have a *Run Task* button.

The right-click menu's *Run Task* also lists your pinned tasks, so a task you run often starts without opening the dialog. On a file it also offers *Scan Folder* and *Scan & Update Folder*, which run {task:bb3ab062} and {task:df67aee3} on the folder the file is in.

A few tasks need something this dialog can't ask for, such as a destination folder, so they have dialogs of their own: *Move to Folder*, *Copy to Folder*, and *Rename Selected Files* in the right-click menu.

## Choose the task

The first step lists every task you can run by hand, grouped into categories in the side list, such as Audio, Convert, Export, Find, and Subtitles. *All* shows every category at once, starting with *Recently Used*, the last six tasks you ran from this browser. The search box above the tiles looks in each task's name, description, and category, and in words a task is often searched by that its name does not hold, such as OCR for the tasks that read image-based subtitles or demux for the Extract tasks. While it holds a word *Recently Used* is hidden, so each task that matches shows once, in its category.

![Run Task listing every task by category](shot:task-picker "Every task by category, with the tasks you used last at the top.")

Each tile shows the task's name, its labels, and what it does. Choose a tile to set the task's options. While {setting:library_read_only} is *Read Only*, the tasks that change files stay in the list but are dimmed, and the tooltip says why they can't run. A line above the tiles says so too, with a link to the setting.

A task that works through Sonarr, Radarr, Lidarr, or a media server is dimmed until one it can use is connected. Its tile says what is missing, such as "No Radarr or Sonarr is connected", with a link to {page:Settings.Connections}. If the connection is there and only its API key is missing, the tile says that instead.

While {setting:library.allow_nfo_writing} is off, {task:7587aec0} is dimmed too, and its tile says that the setting is off in the *NFO Files* section of {page:Settings.Scanning}, with a link to the setting.

### Labels

The first label beside a task's name says what it does to your files. Every task in *Run Task* has one. Point at a label to read what it means. The options step shows the same labels.

| Label | Means |
|---|---|
| Report only | Reads files and reports on them without changing anything |
| Adds files | Writes new files, such as extracted subtitles, and doesn't touch the files it reads |
| Removes files | Deletes files that Tabularr wrote, such as its `.plexmatch` files, and leaves your videos as they are |
| Connected apps | Changes something in Sonarr, Radarr, Lidarr, or a media server, not your files |
| Library data | Updates what Tabularr knows of your library, from your files or your connected apps, and changes none of your files |
| Tabularr's files | Works on Tabularr's own files, such as its backups, its saves of watch history, and its exports, and changes none of your media files |
| Renames | Changes file or folder names, not what is in the files |
| Modifies | Changes the files it is given, and keeps a way back: the original in the [trash](trash.md), an undo, or a restore in [File History](file-history.md) |
| Irreversible | Changes each file in place, keeps no copy of the original, and has no undo |

Irreversible is red, and so are the labels that can follow the first one, because they name the riskiest things a run does.

| Label | Means |
|---|---|
| Removes Tracks | A run can leave a video without some of the tracks it had, such as an audio or a subtitle track, and keeps the original video in the trash |
| Replaces Tracks | A run takes subtitle tracks out of the video and puts SRT tracks or SRT files in their place, as the Convert tasks that make SRT do, and keeps the original video in the trash |
| Removes Files | A run can take files or folders out of the library, such as the parts of a video that a join replaces with one file. The label's tooltip says what goes, what takes its place, and whether the original goes to the trash |

A task whose first label is *Removes files* deletes only files that Tabularr wrote, so it never shows the red *Removes Files*.

A few tasks have another label after these.

| Label | Means |
|---|---|
| Lossy | Re-encodes audio or video, which can lower its quality |
| Experimental | The task is new or unproven, and the label's tooltip says why |
| Deprecated | The task still runs, but you should not start using it, and the label's tooltip says why |
| Script | A task added as a PHP file in the tasks folder |
| Detailed MediaInfo | The task can hold a file back until Tabularr has read the file in detail, because a fast read can leave a value the task needs empty or wrong, and the label's tooltip says when it waits |

A task that works through Sonarr, Radarr, Lidarr, or a media server also shows the name of each one it can use, such as *Sonarr* or *Plex*, with a dot in that app's color. The tools a task runs, such as ffmpeg, MKVToolNix, and MediaInfo, get no label, so the *Detailed MediaInfo* label is about what a task reads from a file, not about the MediaInfo tool.

<!-- fold How do I get a file back after Modifies? -->
A task that replaces a file moves the original to the trash first, and [File History](file-history.md) puts it back for as long as the trash keeps it. *File History* also writes back a track edit made in place. A run that renamed files offers *Undo Rename* on its row of the {page:Tasks}.
<!-- /fold -->

### Pinned tasks

The pin on a tile adds the task to *Pinned*, at the top of the side list. A pinned task also appears under *Run Task* in every right-click menu and in the selection panel, one click away. Pins that don't fit there go behind *+N*.

A pinned task with options opens *Run Task* on that task, and one with nothing to set starts at once. A pinned task that cannot run, because a connection it needs is missing or a setting keeps it from running, is dimmed in the right-click menu, where pointing at it shows why, and in the selection panel, where pressing it says why without opening anything. *Pinned* is in alphabetical order until you drag a task by its handle, and *Sort Alphabetically* puts it back. Pins are saved in Tabularr, so every browser shows the same ones.

## Choose the folders

Opened from the toolbar or the {page:Tasks}, *Run Task* asks for the folders after you pick the task. The step opens on *Library Paths*, the list of every folder your libraries hold, each time you reach it, even when you went to *Libraries* or into one library the last time, and it reads the list again, so a folder that a run renamed shows its new name. The list has two columns, *Folder* and *Library*, so each folder names the library it belongs to, such as Kids Shows, and a folder in two libraries names both. Check one or more and choose *Continue*, which opens the task's options. A task that works on one folder at a time lets you check only one. *Back* returns to the tasks and keeps the folders checked, and *Change* on the options step comes back here and keeps the options you set.

The switch beside the path above the list goes between *Library Paths* and *Libraries*, which lists your libraries in the order {page:Settings.Libraries} shows them. Checking a library checks every one of its folders, and a library with only some of its folders checked shows a bar in its box. A checked folder covers every folder inside it, so checking it clears the checks you made inside it, and the folders inside it show as checked with a box you can't clear on its own. A folder whose own box is clear but which holds a checked folder deeper down shows a bar in its box too. The arrow at the end of a library's row opens a list of that library's folders alone, and *Libraries* in the path above it goes back. A folder checked on one list shows as checked on the others. The first row of every list is its header, and the box in it checks every row the list shows, shows a bar when only some of them are checked, and clears them all when every one is. The line under the list says what is checked, such as “The Movies library and 1 other folder are selected.”, and *Clear* beside it removes every check. However you check them, the run gets the folders, each once, so a run on a library is a run on each of its folders.

When the folders you check are two or more and every folder inside one parent folder, as the header row's box checks them, and the parent holds no file of its own, the run covers the parent folder instead. Tabularr's own trash folder and output folder and the folders a NAS keeps for itself, such as `@eaDir` or `#recycle`, don't count, because no run reads them. Files you select stay files, even when they are every file of their folder, so a run on them never becomes a run on the folder. It finds the same files in one walk of the parent rather than one for each folder, and the {page:Tasks} shows the parent as the run's folder. A parent that is a library's own folder stands in this way too, except for a task that deletes the files you give it, such as {task:cb0081ea}, which never runs on a whole library.

A task that works on what the *Media Table* shows has no folder step. [Export Table View as CSV](../export-tasks/export-table-view-as-csv.md) is one. Its options show *This view*, with the number of files and the filter, sort, and columns the file will have. Selecting rows doesn't narrow it. The {page:Tasks} has no table, so it doesn't offer these tasks.

A task that always covers the same things has no folder step either, and its options name what it covers in place of the files. {task:ee46c31f} covers every trash folder, {task:05b7ea32} every library, {task:e6bac94b} every music library, {task:ea85805a} every title, {task:a37d48ec} the files of each media server turned on or off, {task:15411cb5} every tag mapping, and {task:eaed39c0} the media servers. The rows you selected don't change what they do.

With {setting:tasks_outside_libraries} set to *Allowed* on {page:Settings.General}, a switch of *Libraries* and *Outside Libraries* appears above the list. *Outside Libraries* takes the path of a folder outside every library. Each folder directly inside it counts as one title, so give the folder that holds the releases. The folder button beside it opens *Choose a Folder*, which [Choose a folder](../settings/general.md#choose-a-folder) describes. Tabularr remembers the path as a work folder, and {page:Settings.Libraries} lists your work folders and lets you remove them.

## Set the options

The last step shows what the run works on, and the task's options below it. The help button in the dialog's title opens the task's page in the manual.

The first row says how many files and folders the run works on. *Show Paths* lists them, and *Change* goes back to the folders. A note under it gives any rule the task always follows, such as never leaving a file without audio.

Everything inside the frame below, and the *Live* and *Dry Run* switch in the footer, is what a preset saves.

| Part of the dialog | Holds |
|---|---|
| *Preset* | The task's presets, and *Save as Preset* to save the frame and the switch under a name. [Task presets](../../guides/tasks/task-presets.md) covers them. |
| *Task Options* | The options that belong to this task |
| *Run Options* | The options every task shares, with their defaults on {page:Settings.Tasks} |
| *Live* and *Dry Run*, in the footer left of *Cancel* | Whether the run changes files or only reports, chosen beside the buttons that run. [Dry runs](../../guides/tasks/dry-runs.md) covers the difference. |

*Task Options* and *Run Options* are tabs, and each shows how many of its options differ from the task's defaults. *Advanced* at the end of a tab holds the options most runs leave alone. An option that only works while a switch above it is on, such as *Rename in Media Managers* under *Ask Connections to Rescan*, is hidden while that switch is off and appears when you turn it on. An option under two such switches, such as *Merge Duplicates Only* under *Merge Duplicate Cues* under *Merge and Split Cues*, shows only while both are on, and a heading or an *Advanced* fold whose options are all hidden hides with them. Two of them: *Remove Temporary Tracks*, on by default, deletes the tracks a task extracted to work on, and only shows on such a task. *Write to Log File*, on by default, writes the run to its own file in the logs folder. A run with it off writes no line to any log file, and its warnings and errors still show in the task monitor and on {page:Settings.Events}. A task with no options of its own still shows the *Task Options* tab first, which says that the task has none and that *Run Options* holds the options every task shares, and the tab of {task:c89a360c} says that its changes come from the presets chosen in *Presets* above it. A task with only options of its own shows no tabs. An option that holds libraries or connections takes them by name, picked from its menu or typed. One you have since removed shows as *Removed Library* or *Removed Connection*.

*File Filters* on the *Run Options* tab narrow down the files by extension, filename, path, or title tag, each required or excluded. Add one with *Add Filter*. A filename or path filter matches its text anywhere in the name or path, and the capitals must match. Text between slashes, such as `/sample/i`, is a regular expression. With no filter, every selected file is processed.

Each task shows only the run options that apply to it. *Update Filename Version Tag*, for example, shows only on a task that can rewrite a file. These are the ones most runs use.

| Run option | Does |
|---|---|
| *Skip Processed Files* | Skips a file this task already handled |
| *Skip Files in Use* | Skips a file another program is writing, encoding, or playing |
| *Finished Output* | What happens to a new file once it passes verification. *Install* puts it in place of the original at once. *Always Wait* keeps it in [Staged Files](staged-files.md) until you accept or reject it, and *Wait When Unsure* keeps only a new file the task is unsure of, as [Staged Files](staged-files.md#hold-a-tasks-output) explains. It starts at the choice made in {setting:tasks.default_finished_output} on {page:Settings.General}, or at the task's own value when that is stricter, and what you choose here wins for this run. Only a task that writes a new file over the original shows it. |
| *Delay Between Files* | Pauses between files, so a long run leaves the computer responsive |
| *Time Limit Per File* and *Time Limit Per Run* | Stop a file, or the whole run, that takes longer. 0 means no limit, which the field, the summary under the options, and the *Task Monitor* show as *No Limit*. |
| *Ask Connections to Rescan* | Asks the connections that cover the changed files, such as Sonarr and Plex, to rescan their titles |
| *File List Source* | Where the run looks for the files in its folders, as [Where a run finds its files](#where-a-run-finds-its-files) describes |

![Run Task set up for Remove Audio in Other Languages](shot:run-task-options "One task's options, with the run options every task shares on their own tab."){.narrow}

### Where a run finds its files

Most tasks are fast, because they work from what Tabularr already holds in its database, such as the files and tracks a scan has read, instead of reading every file again. A check that has to read the picture or the sound itself, such as {task:0c099b81}, still reads each file, and takes longer.

*File List Source*, under *Advanced* on the *Run Options* tab, decides where the run looks for the files in its folders. A single file you picked is always read from the disk.

| Choice | The run |
|---|---|
| *Automatic* | Lets the task choose when you, a schedule, or the command line start the run. A task whose page says it finds its files in the library database reads them there, and every other task walks the folders. A work folder outside every library, and a library whose first scan has not finished, are walked whatever the task, because the library database does not hold their files yet. A run started by a {page:Settings.Triggers} trigger or another app always walks the folders. |
| *Disk* | Walks the folders on the disk, so it finds files no scan has read yet. On a large library it is slower. |
| *Library Database* | Uses the files a scan has read, which is fast, but misses files copied in since the last scan |

*Run Again*, the *Retry* buttons, and the two buttons that run a dry run for real look for the files where the run they repeat did. A run that a trigger or another app started on *Automatic* walked the folders, so its retry walks them too, with *File List Source* set to *Disk*, even though you started the retry. A run that had its own *File List Source* set keeps it. The retry's task log says so, as in `File List Source: Disk (kept from run #120, which this run retries)`, and a run for real names its dry run, as in `File List Source: Disk (kept from dry run #118, which this run runs for real)`. A retry an app asks for through the API counts as that app's run, not yours.

<!-- fold What is the library database? -->
The library database is Tabularr's record of every file a scan has found and read. Reading it takes a second, while walking a folder opens every subfolder on the disk, which takes minutes on a large library and longer over a network share. A file that arrived after the last scan is on the disk but not in the record yet, so only a walk finds it. The task log's first lines name the source the run used and why, as in `File List Source: Disk (Automatic, because a trigger or another app started the run)`.
<!-- /fold -->

The dialog fills in a task's options from your last run of it in this browser, and says *Filled from your last run*. *Reset All*, at the top right of the frame, puts every option on both tabs back to the task's default.

## Start the run

The line above the footer says what will run: the task and its files, the options you changed, what the run skips, and what follows it. The footer starts it.

| Control | Does |
|---|---|
| *Run* | Queues the run and closes the dialog. The run appears on the {page:Tasks}. |
| *Run & Monitor* | Queues the run and opens [the task monitor](task-monitor.md) on it, which shows the run from the start, so no message says that it was queued |
| *Cancel* | Closes the dialog and runs nothing |
| *Back* | At the bottom left, returns to the step before |

A run starts at once unless something else has to finish first. It waits in the queue while:

- another run is changing the same files, a folder they are in, or something inside a folder you chose. A dry run changes nothing, so it waits only for a run on the very same file or folder. A run on a whole library waits for the runs inside that library, and they wait for it, only when its task renames, moves, or deletes files. A conversion of a whole library runs beside them.
- another run of the same task is going
- {setting:tasks.max_parallel_workers} runs are already working. {task:344efb6d} is not counted, because it runs beside every other task. On a server with little memory, such as 1 GB, it waits for your task instead.
- an update of Tabularr is being installed on Linux. The new version starts the run.

A run that waits for another one keeps its place, so a run you start after it on the same files waits behind it. When the run that holds it back has worked for 10 minutes, such as a long conversion, the later runs go ahead, so a new import does not wait for hours. {task:4c0462e8} and {task:e40c0c9c} are the exception: a conversion never goes ahead of a run that waits for the same files, because one conversion after another would keep that run waiting until the last of them is done. The waiting run starts as soon as no run that is working holds its files.

A waiting run starts by itself when the way is clear. Starting the same task on the same files with the same options again, while the first run is still waiting, doesn't add a second run. A run that Tabularr queued by itself to start at a later time, which the {page:Tasks} shows with the time it starts, is the exception: the run you start is a run of its own and is not held until that time.

### A file that moves while the run works

A run lists its files when it starts, and another task, Sonarr, or Radarr can rename a file or its title folder before the run gets to it. When Tabularr knows where the file is now, the run works on it there, and [the task monitor](task-monitor.md) shows it once, at its new place. Tabularr goes by its own record of the file, never by a similar file name.

The run skips a file that is no longer one of its files, and the result says why and where the file is now. That is a file that is in the trash, that left the folders you chose, that is in a library that is read only, or that became a kind of file the task does not take. A file you chose by itself is followed wherever it went. A file that was deleted is skipped as "File not found".

### Before a library's first scan

A task can show notes of its own above its options, such as what a run can't undo. {task:3b3ffe32} also says there how many of the chosen series it skips because Sonarr names their files.

A run on a library whose first scan hasn't finished asks first. The notice says the run has to read each file before working on it, so it is slower, and that it won't find any Sonarr, Radarr, Lidarr, or media server IDs, because the scan hasn't read them yet. *Run Anyway* starts the run, and *Cancel* starts nothing. A pinned task asks the same way.

A scheduled run on such a library is skipped, and {page:Settings.Events} shows a warning naming the task and the library. The schedule tries again at its next time, and runs once the scan has finished. *Run Now* on {page:Settings.Schedules} starts it anyway, and so does the command line, which prints the same warning first.

## When a run is refused

*Run Task* refuses to start a run, and says why, when:

- the task changes files and {setting:library_read_only} is *Read Only* on {page:Settings.General}
- a folder lies outside every library and {setting:tasks_outside_libraries} is not *Allowed*
- a folder is in a library that is read only, or that Tabularr found it can't write to
- a tool the task needs for every file, such as MKVToolNix for *Join Video Parts*, is not installed
- the task works through Sonarr, Radarr, Lidarr, or a media server, and none that serves it is connected
- a [safety policy](../settings/title-tags.md#safety-policies) protects a file you chose, or a folder you chose is the folder of a title it protects or is inside one

A run on a bigger folder, such as a whole library, starts anyway and skips the files a safety policy protects. A task that needs a tool or a model for some files only names it on its row in *Run Task*, with where to install it, and starts without it. Each file that needs it is skipped with a reason that names it, and a run in which every file needs it stops before its first file and says so.

A task that needs an option set says so when you choose *Run*, and opens the tab that holds the option.

---

## From a script

[Launch a job](/api/jobs/launch-job) starts a task with the same folders, files, and options, and [List tasks](/api/tasks/list-tasks) gives every task's key.
