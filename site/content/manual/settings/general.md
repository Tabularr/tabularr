---
title: General
description: General decides whether Tabularr may change your files at all, whether the new versions tasks make wait for you, how every page looks, and the address that notifications link back to.
order: 15
where:
  - Settings → General
covers:
  - page:Settings.General
  - src/Web/Views/pages/settings/general.php
  - src/Web/Views/partials/settings/general
  - src/Web/Views/partials/settings/_advanced.php
  - web/assets/js/app/settings-defaults.js
  - web/assets/js/app/settings-advanced.js
  - web/assets/js/app/settings-directory-picker.js
  - src/Web/Services/ServerFilesystemRoots.php
  - src/Web/Help/HelpTip.php
  - web/assets/js/app/help-tips.js
  - setting:library_read_only
  - setting:tasks_outside_libraries
  - setting:tasks.default_finished_output
  - setting:general.theme
  - setting:ui.title_tag_style
  - setting:ui.thin_scrollbars
  - setting:ui.illustrations
  - setting:general.date_format
  - setting:general.timezone
  - setting:ui.mediainfo_friendly_labels
  - setting:server.app_address
  - setting:updates.channel
  - setting:general.memory_breakdown
  - setting:memory.auto_release_enabled
  - setting:memory.auto_release_idle_minutes
  - setting:server.worker_count
  - setting:server.php_threads
  - src/Config/Deployment/WebServerSize.php
help:
  - page:Settings.General
  - dialog:directory-picker#choose-a-folder
  - subject:date-and-time#date-and-time
---

Come here first on a new install. {setting:library_read_only} decides whether Tabularr only reads your library or whether its tasks can rewrite, rename, and move files. A new install starts read only.

## Save and reset

Every settings page with fields works the same way. A change isn't kept until you choose *Save*, and leaving with unsaved changes asks first. Pointing at *Reset Defaults* shows the defaults, and clicking it asks before filling them into the fields. They take effect once you save.

*Show Advanced* in the page header shows the settings and sections marked *Advanced*. It is one switch for every settings page that has any, and it only changes what you see. The search box at the top of the settings menu finds a setting, a section, or a button such as *Empty Trash* on any page. It knows each by its name, its description, and the words other apps use for it, so *recycling bin* finds *Trash Folder* and *api key* finds *API Tokens*. A result in an advanced section opens that section even while *Show Advanced* is off.

## Choose a folder

The folder button beside a folder setting opens *Choose a Folder*. It is beside {setting:transcode_dir} on {page:Settings.MediaTable}, {setting:temp_dir} on {page:Settings.Tasks}, {setting:db_backup_dir} on {page:Settings.Backups}, {setting:trash_dir} on {page:Settings.Trash}, and *Path* in *Add Library Path* on {page:Settings.Libraries}. [Run Task](../tasks/run-task.md) offers it too, beside *Outside Libraries* and beside a task's folder option, such as the destination of {task:180b9ff0}.

For a folder setting it doesn't list the whole disk. Its top level shows the data folder, each library path and the folder above it, and every folder the four settings above already use. For *Path* in *Add Library Path* it starts at the top of the disk instead, `/` on Linux and macOS or each drive on Windows, because a new library is a folder no setting knows yet. It only lists folders the server can open, so a share the server hasn't mounted isn't there. It opens at the folder in the field, or at the default the field shows. For a task's folder option it leaves out every library path, because the task writes to that folder and it has to be outside your libraries. For *Outside Libraries* it does list them, and choosing a library folder there runs the task in that library, as the line under the field says.

Click a folder to open it, and the arrow goes back up a level. *Choose This Folder* puts the open folder into the field and closes the picker, and nothing is saved until you save the page or the dialog behind it. You can still type a folder the picker doesn't list into the field. In the desktop app, the system's own folder chooser opens instead, except for a task's folder option.

## Safety

Safety is at the top of the page, in a card with a teal edge. Its three settings decide what Tabularr may do to your files, and each is a row of large buttons. The line under the buttons says what the current choice does, such as "Nothing can change files in your libraries.", and it changes as soon as you pick another one. Saving applies it.

| Setting | What it does |
|---|---|
| {setting:library_read_only} | *Read Only* stops every task and action that creates, changes, moves, or deletes a file, and a refused task names this setting before it starts. Scans, metadata, playback, tags, and media server updates keep working. *Read and Write* lets tasks change files. |
| {setting:tasks_outside_libraries} | *Allowed* lets a task run on a folder outside every library, which then appears as a work folder on {page:Settings.Libraries}. Drive roots, system folders, the trash, and Tabularr's own folders are still refused. *Refused* keeps every task inside your libraries and the work folders you already have. |
| {setting:tasks.default_finished_output} | What happens to the new version of a file that a task makes. *Automatic*, the default, puts it in the original's place at once, except from the few tasks that make it wait. *Wait When Unsure* keeps it in [Staged Files](../tasks/staged-files.md) only when the task is unsure of it, by the measure [its page](../tasks/staged-files.md#hold-a-tasks-output) gives. *Always Wait* keeps every new version there until you accept or reject it. |

The list under {setting:tasks.default_finished_output} names every task that can wait, with the value it runs with. A few tasks have a value of their own. {task:0dd0c39e}, {task:5819ec84}, {task:38fe7369}, {task:2cb5ac23}, {task:e3d29fdc}, and {task:fe2ebb3f} start at *Always Wait* whatever you choose here, and {task:0add3a7e}, {task:56e572fc}, and {task:8b800b18} start at *Wait When Unsure*. The stricter of the two values holds, so with *Always Wait* every task on the list waits. A value you choose for one run or in a preset wins over the setting. In [Run Task](../tasks/run-task.md) and in a preset, *Automatic* is named *Install*, because there it means that the files of that run take the originals' place.

Three things happen right away whatever you choose here:

- Edits that change only the titles, languages, or flags of an MKV are written into the file right away. *File History* can restore the old ones.
- Renames, moves, and deletions, which make no new version.
- NFO files, and the files a task takes out of a video, such as an extracted subtitle.

*Always Wait* has a price. A new version that waits takes its disk space a second time, a scheduled run installs nothing until you come back, and until you decide, every other task that changes files skips the original.

*Read Only* also protects the trash, so nothing a task trashed is deleted while it is on. [The trash](../tasks/trash.md#read-only-stops-the-deleting) explains it.

*Read Only* also stops the write check. Tabularr writes no test file into a library folder, and {page:Settings.Status} doesn't warn that a library can't be written to. A missing library folder is still reported. Saving *Read and Write* writes a test file into each library path Tabularr may write to and deletes it again, so *Status* is up to date from that moment. A program that watches those folders, such as Plex Autoscan, may scan them when it sees the file.

Wherever *Read Only* turns something off, Tabularr says so right there and links back to this switch. *Run Task*, the right-click menus, the task dashboard, the task monitor, the schedules, the trash, file history, *Edit Title*, *Edit Subtitles*, *Bulk Rename*, and uploads all show the note, and a refused launch offers *Open Library Access* in its message.

## Appearance

| Setting | What it does |
|---|---|
| {setting:general.theme} | The color scheme of every page. *Auto* follows the light or dark setting of the device you browse from. A new install opens light. The pages Tabularr shows while it cannot read its database, such as *Updating the Database* after an update, use the theme that this browser last showed on another page of Tabularr, and in a browser that has not shown one they follow the light or dark setting of the device. |
| {setting:ui.title_tag_style} | *Simple* keeps tag chips neutral and shows each tag's color on its icon or a dot. *Colorful* fills each chip with its tag's color. |
| {setting:ui.thin_scrollbars} | Draws slim scrollbars in the theme's color everywhere except the *Media Table*, which has its own switch on {page:Settings.MediaTable}. On unless you turn it off. |
| {setting:ui.illustrations} | Shows the robot drawings in warning and danger dialogs, in {page:Setup}, and on empty screens, such as the *Media Table* with no results. When this setting is off, those dialogs are plain, with a colored line across the top and a Warning or Danger label, and the empty screens show only their text. |
| {setting:ui.mediainfo_friendly_labels} | Shows common format names, such as SRT for UTF-8 subtitles. Filters and styles match a track by its stored name or its common name, whichever this shows, and tasks match the stored names. On unless you turn it off. |

*Show All Translations* under *Friendly Format Labels* lists every name it changes.

### Hidden Tips

A tip is a note in a dialog or on a page that explains how to use it, such as the note in *Edit Tracks* that says how the chips select tracks. The X at the end of a tip hides it for good, in every browser you use, and a tip that is rewritten in a later version of Tabularr shows up again. *Show Hidden Tips Again*, at the end of the *Appearance* section, brings back every tip you hid. A note that warns you, reports an error, or says something about the title or the file in front of you has no X, because it matters every time it shows.

## Date and Time

The two settings in this section decide how every time in Tabularr reads and which clock the absolute times and the schedules follow. Choose *Relative* when you want to see at a glance how long ago something happened, and *Absolute* or *Local Format* when you compare times or read them out to someone. Leave {setting:general.timezone} on *Automatic* while the server keeps your own timezone, and choose your zone when it keeps another one, such as a server or a container that runs on UTC, because the schedules run at the times of the zone this setting names.

| Setting | What it does |
|---|---|
| {setting:general.date_format} | *Relative* shows "3 hours ago", *Absolute* shows the date and time, and *Local Format* writes them in your browser's language, or the server's if Tabularr doesn't know the browser's. Log files, task logs, and notifications always use a fixed format. Most times have a tooltip, showing the absolute time under *Relative* and the relative time under the others, and *Absolute* looks the same in every browser. |
| {setting:general.timezone} | The timezone for every absolute time, in the pages, the task history, and the log files, and for the times [schedules](schedules.md) run at. Saving a different timezone recalculates each schedule's next run. *Automatic* uses the server's timezone, so everyone sees the same time. Stored times stay in UTC. |

## This Install

| Setting | What it does |
|---|---|
| {setting:server.app_address} | The address a chat or push notification links to, including `http://` or `https://`. Tabularr also accepts its host name. If blank, notifications have no link. |
| {setting:updates.channel} | The release channel that the *Updates* card on {page:Settings.Status} follows, such as Beta. *Automatic* follows the channel this build of Tabularr came from. Until version 1.0 the list offers *Automatic* and Beta alone, because Beta is the one channel that publishes releases, and a Stable channel comes with 1.0. The row only shows when this installation has an update feed. |
| {setting:install.data_dir} | Where the config file is kept, along with the databases, logs, and backups that no setting puts elsewhere. You can't change it here, because it is set with the `TABULARR_DATA_DIR` environment variable before Tabularr starts. |

[Notifications](../../guides/monitoring/notifications.md) shows where the link appears.

## Memory

Every setting here is advanced.

| Setting | What it does |
|---|---|
| {setting:general.memory_breakdown} | The memory panel in the top bar lists how much memory each part of Tabularr uses. It asks the server each time the panel opens, so it starts off. Off until you turn it on. |
| {setting:memory.auto_release_enabled} | Once nobody has loaded a page or taken an action in Tabularr for the time below, each web worker restarts, and the background runner, as soon as no task runs, lets go of the library data it cached and restarts too when it holds much more memory than when it started, which gives that memory back to the system. A page that loads during a restart is answered, a task that waits in the queue still runs once, and nothing you set is lost. The first page after that is slower while the caches fill again. A tab you leave open does not count as use while it refreshes itself, such as the task activity during a running task, so it does not keep the memory. Only what you do in it counts, such as opening a page, a click, typing, or a video or audio that plays in it. Each release writes a line that begins with "Idle release" to the log at the info level, which {page:Settings.Logs} shows. On unless you turn it off. |
| {setting:memory.auto_release_idle_minutes} | How long Tabularr waits with no page loads or actions before the web workers restart and the background runner gives its memory back, from 5 to 480 minutes. The background runner also waits until no task runs. |

## Web Server

Every setting here is advanced, and a change takes effect when Tabularr restarts.

| Setting | What it does |
|---|---|
| {setting:server.worker_count} | How many pages and actions Tabularr handles at once, from 1 to 32. The rest wait for a free worker. More workers help when many pages load at once and the processor has cores to spare, and slow every page down when it doesn't. A new worker uses little memory until it answers pages, and up to about 100 MB once it has answered pages of a large library, and most of that goes back to the system when {setting:memory.auto_release_enabled} restarts the worker after Tabularr sits idle. The environment variable `TABULARR_WEB_WORKERS` overrides it. |
| {setting:server.php_threads} | The PHP threads besides the web workers, from 2 to 64. They don't serve pages unless worker mode is off in `config.json`, so adding more doesn't make anything faster. The environment variable `TABULARR_PHP_THREADS` overrides it. |

A setting set by an environment variable can't be changed here, and names the variable. [More web workers](../../guides/getting-started/more-web-workers.md) says when a higher number helps, what it costs, and where to set it.

## Pitfalls

### Read Only refused a task

The refused task names {setting:library_read_only}. Switch it to *Read and Write*, save, and start the task again. A task that was refused doesn't retry by itself.

### Times look an hour off

{setting:general.timezone} is set to a fixed zone, or the server's own zone differs from yours. *Automatic* uses the server's, so if the server is somewhere else, set your own zone.
