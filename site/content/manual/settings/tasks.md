---
title: Tasks
description: Tasks sets how every task runs unless it chooses otherwise, how it knows a file is still being written or played, where it writes a file before it replaces the original, when a failure raises a warning, the rules every schedule follows, and how long task results are kept.
order: 9
where:
  - Settings → Tasks
covers:
  - page:Settings.Tasks
  - src/Web/Views/pages/settings/tasks.php
  - src/Web/Views/partials/settings/tasks
  - setting:tasks.default_check_file_use
  - setting:tasks.default_skip_processed
  - setting:tasks.default_rename_in_media_manager
  - setting:tasks.default_finished_output
  - setting:tasks.default_delay_seconds
  - setting:tasks.default_file_time_limit_seconds
  - setting:tasks.default_run_time_limit_seconds
  - setting:tasks.hard_link_policy
  - setting:tasks.file_use.mtime_enabled
  - setting:tasks.file_use.completeness_enabled
  - setting:tasks.file_use.encoder_sibling_enabled
  - setting:tasks.file_use.encoder_sibling_prefix
  - setting:tasks.file_use.processing_scope
  - setting:tasks.file_use.playback_enabled
  - setting:tasks.alert_on_failure
  - setting:tasks.health_dismiss_review
  - setting:tasks.staged.size_warning_gb
  - setting:tasks.max_parallel_workers
  - setting:tasks.file_lock_timeout_seconds
  - setting:task_log_level
  - setting:tasks.prune.enabled
  - setting:tasks.prune.age_days
  - setting:tasks.prune.noop_age_days
  - setting:jobs.prune.enabled
  - setting:jobs.prune.age_days
  - setting:history.mediainfo_retention_days
  - setting:temp_placement
  - setting:temp_dir
  - setting:transfer.verify_full_hash
  - setting:schedules.minimum_interval_minutes
  - setting:schedules.run_missed_on_startup
  - src/Core/Files/OutputTempPathProvider.php
help:
  - page:Settings.Tasks
  - subject:file-use-checks#file-use-checks
---

Come here to change how every task runs at once: which files it skips, where it writes while it works, how many tasks run together, and how long their history stays. A task's own options in [Run Task](../tasks/run-task.md), a preset, or a schedule still override these settings.

## Default Run Options

These are the defaults a run starts with. A task with its own default keeps it whatever the setting says, and every other task follows the setting. The list under {setting:tasks.default_check_file_use}, {setting:tasks.default_skip_processed}, and {setting:tasks.default_finished_output} shows every task that has the option, the value it runs with, and whether the setting or the task sets it, and the line above the list says how many tasks follow the setting and what the setting is set to.

| Setting | What it does |
|---|---|
| {setting:tasks.default_check_file_use} | A file still being written, encoded, or played is skipped and picked up by a later run, using the checks under *File Use Checks*. On unless you turn it off. |
| {setting:tasks.default_skip_processed} | A file the task already processed is skipped. A file that failed, or whose new version you rejected, is tried again. On unless you turn it off. |
| {setting:tasks.default_rename_in_media_manager} | After the rescan, the files a task changed are renamed to the names Sonarr or Radarr choose. The renaming happens only when *Ask Connections to Rescan* is on for the run. |
| {setting:tasks.default_finished_output} | What happens to a verified new file. *Install*, the default, puts it in place of the original at once. *Always Wait* keeps it in [Staged Files](../tasks/staged-files.md) until you accept or reject it, and *Wait When Unsure* keeps only a new file the task is unsure of. *Install* is the default because a new file that waits takes its disk space a second time, and a scheduled run whose files wait installs nothing until you come back. {task:0dd0c39e}, {task:5819ec84}, {task:38fe7369}, {task:2cb5ac23}, {task:e3d29fdc}, and {task:fe2ebb3f} start at *Always Wait* whatever this setting says, and {task:0add3a7e} starts at *Wait When Unsure*. |
| {setting:tasks.default_delay_seconds} | A pause between files, to spare a busy machine. The default is 0 seconds, and the field takes 0 to 3,600. Advanced. |
| {setting:tasks.default_file_time_limit_seconds} | Work on a file still going after this long is stopped, and the run moves on to the next file. 0 means no limit, and the field then reads *No Limit*. The default is 3,600 seconds, and the field takes 0 to 604,800. Advanced. |
| {setting:tasks.default_run_time_limit_seconds} | A run still going after this long stops, and the files it didn't reach wait for the next run. 0, the default, means no limit, and the field then reads *No Limit*. Advanced. |
| {setting:tasks.hard_link_policy} | What a task does with a file that has other names on the same disk, such as the copy a download client seeds. *Edit a Copy* gives the file its own copy first, so the other names keep the original. *Skip* leaves it alone, and *Edit in Place* changes every name at once. |

Every task that writes, moves, or deletes a file follows {setting:tasks.default_check_file_use} or skips files in use by itself, unless it has a reason not to, such as {task:7587aec0}, which writes only NFO files. A task that writes no file, such as a *Find* task, reads a file in use without harm, so it has its own *Off*.

A task that only reports also has *Off* for {setting:tasks.default_skip_processed}, so each run lists every file that matches. {task:0c099b81} is the one exception, because decoding a whole file takes about as long as playing it.

## File Use Checks

These decide how {setting:tasks.default_check_file_use} tells that a file is in use. The quickest checks run first, and the first one that finds the file in use decides.

| Setting | What it does |
|---|---|
| {setting:tasks.file_use.mtime_enabled} | A recently modified file is skipped, unless Tabularr can tell the write has already finished. On unless you turn it off. |
| {setting:tasks.file_use.completeness_enabled} | FFmpeg reads the last second of a recently modified video or audio file to tell a copy still in progress from a finished file, and any other file stays skipped while it is recent. It needs {setting:tasks.file_use.mtime_enabled}. On unless you turn it off. |
| {setting:tasks.file_use.encoder_sibling_enabled} | A file is skipped while an encoder's output, named after it with a character in front, is next to it. It is off by default. |
| {setting:tasks.file_use.encoder_sibling_prefix} | The character the encoder puts in front of the name, such as a dot. |
| {setting:tasks.file_use.processing_scope} | Files your Tdarr, Unmanic, or FileFlows connection is working on are skipped, and with *In Progress and Queued*, so are the files in its queue. *Off* doesn't ask any encoder. A queued file is safe to change, because the encoder will work on the changed file later. |
| {setting:tasks.file_use.playback_enabled} | A file playing in Plex, Jellyfin, or Emby, even paused, is skipped until playback ends. A server that doesn't answer counts as playing nothing. On unless you turn it off. |

## Working Folder
<!-- earlier name: working-directory -->

| Setting | What it does |
|---|---|
| {setting:temp_placement} | Where a task writes its output before it replaces the original. *Beside the File* writes it into a `.tmp` folder next to the file, so the finished file is renamed into place without copying. *Custom Folder* writes it to a `.tmp` folder in the folder below, which is only as fast when that folder is on the same drive as the library. A warning says when a finished file will be copied across drives. In that case the finished file is copied next to the original before it takes its place, so the library's drive needs room for it too, and a task checks for that room before it starts. |
| {setting:temp_dir} | The folder *Custom Folder* writes to. A folder set here is also used for Tabularr's own working files, such as the tracks it extracts to read, whatever the placement. If blank, those go in `temp` in the data folder, which the hint shows. *Custom Folder* with this blank can't be saved, and neither can a library's own folder or one that contains a library. {task:aa11a5b7} only deletes what Tabularr created there. |
| {setting:transfer.verify_full_hash} | A file copied to another drive is read back in full and compared with the original. When this setting is off, Tabularr compares the length and eight sampled pieces of the copy, which already catches a short or damaged copy. Advanced. |

## Health Alerts

[Deal with a run that failed](../tasks/task-dashboard.md#deal-with-a-run-that-failed) says what to do about the runs these warn of.

| Setting | What it does |
|---|---|
| {setting:tasks.alert_on_failure} | A task that fails or finishes with errors raises a warning in the top bar and on {page:Settings.Status}. A run you marked reviewed doesn't, and neither does one whose only problem is a connection that the page already shows as unavailable. A dismissed warning stays away until another task fails. On unless you turn it off. |
| {setting:tasks.health_dismiss_review} | What dismissing that warning does: *Mark Reviewed* marks the runs it counts as reviewed, *Dismiss Only* leaves them as they are, and *Ask* offers both each time. |
| {setting:tasks.staged.size_warning_gb} | A warning shows on {page:Settings.Status} and in the top bar once the files waiting in [Staged Files](../tasks/staged-files.md) pass this size. 0, the default, turns it off. |

## Scheduler

The rules every schedule follows, the built-in ones on {page:Settings.SystemSchedules} and your own on {page:Settings.Schedules}. Like every setting on this page, a change here waits for *Save*.

| Setting | What it does |
|---|---|
| {setting:schedules.minimum_interval_minutes} | A schedule with a shorter interval than this can't be saved. A run that comes due while the last one is still going is skipped. A schedule already below it keeps its interval until someone edits it. 15 minutes on a new install. |
| {setting:schedules.run_missed_on_startup} | A schedule whose time passed while Tabularr was stopped runs once, about 60 minutes after Tabularr starts. If its next regular run is less than an hour away, it waits for that instead. When this setting is off, a missed schedule waits for its next regular time. |

## Workers

Every setting here is advanced.

| Setting | What it does |
|---|---|
| {setting:tasks.max_parallel_workers} | How many tasks of any kind can run at once. A task over the limit waits in the queue. *Automatic* runs one per CPU core, from 2 up to 4, and fewer on a machine short of memory, so a 2-core NAS runs two at once. |
| {setting:tasks.file_lock_timeout_seconds} | How long a task that changes files waits for another task to finish with a file before it records the file as failed. A task that renames a title folder waits as long for a file in the folder, and then leaves the folder as it is for *Retry Deferred*. The default is 900 seconds, and the field takes 30 to 86,400. |

## Task History

The [Task Dashboard](../tasks/task-dashboard.md#how-long-a-run-stays) lists the runs, and says what is left of a run after these settings clear it. {task:748b6b6d} does the clearing on its daily run.

| Setting | What it does |
|---|---|
| {setting:task_log_level} | The lowest level kept in a task's saved log. It is separate from the log files' level on {page:Settings.Logs}. Advanced. |
| {setting:tasks.prune.enabled} | Clears old task results on a schedule. Your files are never touched. On unless you turn it off. |
| {setting:tasks.prune.age_days} | A finished task's results, log, and file list are cleared after this many days. The default is 30 days, and the field takes 1 to 365. |
| {setting:tasks.prune.noop_age_days} | A finished task's list of the files it skipped or left unchanged is cleared after this many days. The default is 30 days, and the field takes 1 to 365. |
| {setting:jobs.prune.enabled} | Removes the record of a task that finished long ago. A running task is never touched. On unless you turn it off. |
| {setting:jobs.prune.age_days} | A task record that finished more than this many days ago is removed, unless its output is waiting in *Staged Files* or can still return there. It can't be shorter than the result retention above. The default is 90 days, and the field takes 1 to 3,650. |
| {setting:history.mediainfo_retention_days} | How many days a replaced version keeps its tracks and key fields, so the two versions can still be compared once the original has left the trash. 90 by default. 0 keeps none, unlike {setting:tasks.trash.retention_days}, where 0 keeps forever. {task:748b6b6d} deletes the older ones, and {page:Settings.Database} shows what they take. |

## Pitfalls

### A task changed every name of a hard-linked file

{setting:tasks.hard_link_policy} was *Edit in Place*, or the file is on a Samba share read from a Windows host, which can't see hard links and so edits in place whatever the setting says.

### A file is skipped as in use and never picked up

Its modification time keeps changing, or a media server reports it as paused. The task log names the check that skipped it, and the run summary counts skips by cause.

### MediaInfo History keeps only what was replaced

A version's MediaInfo is kept when:

- a task replaced it
- a scan found the file changed at the same path, such as after a Sonarr or Radarr upgrade
- a scan found the file gone and another video of the same movie or episode in its place, such as after an upgrade under another name
- a Sonarr or Radarr upgrade replaced a file a task had renamed
- an upload overwrote it
- a restore put an older version back over it

A file found missing with no other video in its place, a duplicate record, and a library path you removed keep nothing, because no later version replaced them. A version replaced while the setting was 0 keeps nothing either, and raising the setting later doesn't bring it back.
