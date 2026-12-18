---
title: Events
description: Events is Tabularr's history in sentences, from finished tasks and lost connections to settings changes and every warning, kept for as long as you choose.
order: 25
where:
  - Settings → Events
covers:
  - page:Settings.Events
  - src/Web/Views/pages/settings/events.php
  - src/Web/Views/partials/settings/events
  - src/Web/Views/partials/events-table.php
  - src/Core/Events
  - setting:events.retention_days
help:
  - page:Settings.Events
---

Come here to find out what went wrong and when, such as a task that failed, a trigger that refused a request, or a connection that stopped answering. The page is shorter than the [log files](logs.md), and each row is written to be read by a person.

## Event History

The newest event comes first. A row shows its time, level, area, and message, and a repeated event folds into one row with a count. Each task run has its own rows, so a warning that comes back in the next run starts a new row for that run. The button at the end of a row shows the whole message, the kind of event, the process that recorded it, and, for a warning or an error, its *Origin*, the part of Tabularr that logged it. The message itself says what happened and leaves the names of that code to *Origin*. A task run that failed and one that finished with errors are both of the kind *Task failed or finished with errors*, and the message says which of the two it was, as in "'Get Recent Changes from Managers and Servers' finished with errors."

| Control | What it does |
|---|---|
| The level list | *All*, *Warnings and Errors*, or *Errors* |
| The area list | *Tasks*, *Triggers*, *Connections*, *Tabularr*, *Configuration*, *Security*, or *Health*, or *All* |
| The search box | Shows only the events whose text contains what you type |
| *Refresh* | Reloads the list with the same filters |

The lists, the search box, and the column headings stay pinned under the page's title and *Save* while you scroll down the history, so you can change the filters from anywhere in the list.

Every warning and error Tabularr logs becomes an event, whatever {setting:minimum_log_level} on {page:Settings.Logs} is set to. A warning that the log file writes on several lines, or with its cause after it, reads as whole sentences here, one after the other, and says each fact once. When several parts of Tabularr report one fault in turn, each adding what it was doing, such as a file *Fix IsStreamable* cannot read, the fault is one row in the words of the last part, while the log file keeps a line from each. The request Tabularr sent and the service's own words about it stay in the log file. A file that could not be moved, copied, or written says what the drive did, such as "The trash folder /srv/trash2 is read-only.", while the log file keeps the system's own message. Saving a settings page records which page changed and how many values, under *Configuration*.

A task you start shows up here at once, and its warnings appear within a second of being logged while it runs. When you stop a task, the stop is recorded along with the start, even when stopping it ended its process. A task you stop while it is still queued only records the stop, because it never started. When a task's process ends without reporting back, because it crashed, was killed, or Tabularr stopped, how it ended is recorded once Tabularr notices.

## Retention

| Setting | What it does |
|---|---|
| {setting:events.retention_days} | Events older than this are removed by {task:748b6b6d}, which runs daily. From 1 to 365 days, and 30 on a new install. |

Events are kept in the runtime database, so restoring a database backup on {page:Settings.Backups} doesn't change them.

## Pitfalls

### The list says the events could not be read

This means Tabularr could not read the runtime database, which holds the events, so the list does not show what your filters would find, and "No events match these filters." appears only when the search did read and found nothing. The sentence says what to do. When SQLite reported damage in the runtime database alone, restart Tabularr: the start sets the damaged file aside and starts a new one, which begins with an empty *Events* page. When the damage may also be in the main database, which shares its connection, run {task:a5f0a296} on {page:Settings.Database} first, which checks each file by itself and names the damaged one. When it found damage in both files, the sentence says so, and says to restore a recent backup on {page:Settings.Backups} for the main database and to restart Tabularr for the runtime database.

### A warning repeats every few minutes

A row that keeps coming back means the problem is still there, such as a library folder that doesn't exist. {page:Settings.Status} lists the problems Tabularr knows how to check for, with a link to the fix.
