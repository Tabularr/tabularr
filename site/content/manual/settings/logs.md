---
title: Logs
description: Logs decides how much Tabularr writes to its log files and how long it keeps them, reads any of them in place, and makes the files a support request asks for.
order: 26
where:
  - Settings → Logs
covers:
  - page:Settings.Logs
  - src/Web/Views/pages/settings/logs.php
  - src/Web/Views/partials/settings/logs
  - src/Web/Views/partials/settings/logs/viewer-modal.php
  - web/assets/js/app/settings-logs.js
  - src/Core/Logging/LogOrigin.php
  - setting:minimum_log_level
  - setting:logging.max_log_file_mb
  - setting:logging.retention_days
  - task:a7825133
  - task:d1f1d7e4
help:
  - page:Settings.Logs
  - dialog:log-viewer#log-viewer
  - dialog:support-download#support
---

Come here when something went wrong and the [events](events.md) don't tell you enough. The log files are Tabularr's own detailed record, and {page:Settings.Events} keeps the short version for people to read.

## Log Settings

| Setting | What it does |
|---|---|
| {setting:minimum_log_level} | The lowest level written to the log files. The list runs from *Debug*, which writes the most, through *Verbose*, *Info*, *Notice*, *Warning*, and *Error* to *Silent*, which writes nothing. A change applies from the next line, without a restart. A new install uses *Info*. |
| {setting:logging.max_log_file_mb} | A log file is put aside as an archive and a new one started once it reaches this size, or once its first line is a week old. The archive is compressed to `.gz` two minutes later, after every process writing to it has switched to the new file. The default is 10 MB, and the field takes 1 to 1,024. Advanced. |
| {setting:logging.retention_days} | Archives, and log files nothing is writing to any more, are deleted once they are older than this. 0 keeps them. Files another program put in the folder are never deleted. The default is 30 days, and the field takes 0 to 3,650. Advanced. |
| {setting:logs.directory} | Where the files are written. You can't change it here, because it is set in `config.json` and needs a restart. |

The task history has its own level on {page:Settings.Tasks}, {setting:task_log_level}, so debug lines in the files don't fill up the task history.

## Log Files

The list shows the log files in the folder, grouped by what wrote them:

- *Tabularr*, for Tabularr's own processes and its two error logs
- *System Tasks*, for the built-in tasks
- *User Tasks*, for the rest

It shows the current files first, and the filter above it switches to the *Archived* ones or *All*. The search box narrows the list to names containing its text. Each row can be viewed or downloaded, and *Open Viewer* opens the viewer. The filter, the search box, and the column headings stay pinned under the page's title and *Save* while you scroll down the list.

| File | Holds |
|---|---|
| `app.log` | The lines of every process except task runs, each naming the process that wrote it. A task run only sends its warnings and errors here, because its own log has the rest. A run with *Write to Log File* off sends nothing to any log file. |
| `index.log` | The web server's requests. |
| `background-runner.log` | The process that fires schedules and watches folders. |
| `migrate.log` | Database upgrades. |
| A task's name, such as `library-scan.log` | That task's runs. |
| `database_errors.log`, `command_errors.log` | The detail of each failed database call and each failed outside program. |

## Support

What to send when someone helping you asks for it.

| Row | What it makes |
|---|---|
| *Support Export* | {task:a7825133} writes a copy of the database with every key, token, password, and notification address removed, also wherever a task log or an event repeats one, plus a smaller file of task logs and events. File paths, titles, and the account name are still in it. Send both, and never a backup, when someone asks for your database. The row names the folder they are saved to. |
| *Support Logs* | {task:d1f1d7e4} writes the newest 20 MB of the main log and up to 1 MB of startup errors as one `.log.gz` file. Every stored key, token, and notification secret is replaced wherever a line repeats it. Read it before sending, because logs contain file paths and titles. |

When an export is written, its row shows a button that downloads each file: *Download Library* and *Download Task Logs and Events* under *Support Export*, and *Download Logs* under *Support Logs*. When the newest export of a kind failed, its row says what failed in a sentence and shows no download button until an export of that kind is written again. A file that a newer export replaced, or that was removed from the support folder, can't be downloaded, and the dialog says so and names *Create Export* or *Create Log Export*, which writes a new one. A button opens the *Download Support Export* dialog, whose *Download* saves the file on the computer you are using. While sign-in is on, the dialog asks for your current password first, because the file holds the paths and titles of your library.

## Log Viewer

The viewer shows the log files of {page:Settings.Logs} without leaving the page. It only reads them, so nothing you do in it changes a log.

| Control | What it does |
|---|---|
| The file list | Chooses the log file to read. |
| The level list | Shows lines at this level and above: *Debug*, *Info*, *Warning*, or *Error*. |
| The filter box | Shows only the lines that contain this text. |
| *Pause Updates* | Stops new lines from coming in, so the line you are reading stays put. |
| *Download* | Saves the whole file. |

The level here only narrows what you see. {setting:minimum_log_level} decides what Tabularr writes in the first place. The viewer checks for new lines every two seconds while it is open.

## Pitfalls

### A line you expect is missing

The line is below {setting:minimum_log_level}. Set it to *Debug*, repeat what you did, and set it back, because debug lines make the files grow quickly. {task:d1f1d7e4} under *Support* packs up the main log for a support request.
