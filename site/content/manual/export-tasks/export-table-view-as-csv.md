---
title: Export Table View as CSV
description: Export Table View as CSV saves every row of the media table's current view as a CSV file, with the columns, filter, and sort the table shows, for you to download from the run's task monitor.
order: 2
covers:
  - task:09d9afa7
  - src/Tasks/System/ExportAsCsvSystemTask.php
  - src/Tasks/System/ViewExport
  - src/Web/Services/MediaViewCsvRows.php
  - src/Web/Services/ExportedViewFiles.php
  - web/assets/js/app/task-picker-view.js
help:
  - task:09d9afa7
---

## When to use it

Reach for it when you want the table in a spreadsheet: a list of every film still in HEVC to share, a check of sizes by season, or a record of what a library held before you reorganize it.

## What it does

It saves the rows of the [media table](/manual/media-table/views) as one CSV file, a row per file and a column per visible column, under the names the table heads them with. The file holds every row the view matches, not only the rows on screen, in the order the table sorts them.

Open *Run Task* on the {page:MediaTable} and choose *Export Table View as CSV* under *Export*. Its target reads *This view*, with the number of files and the filter, sort, and columns the file will hold. To change any of them, close *Run Task*, change the table, and open it again. When the run finishes, *Download CSV* in its *Task Monitor* saves the file to your computer. The *Settings* card of the *Task Monitor* shows the filter, sort, and columns under *Table View*, as *Run Task* showed them.

<!-- fold What is a CSV file? -->
CSV stands for comma-separated values. It is plain text with one line per row and a comma between the cells, so Excel, LibreOffice Calc, Numbers, and Google Sheets all open it. Double-click the downloaded file, or open it from the spreadsheet's File menu.
<!-- /fold -->

## How it works

<!-- task:summary 09d9afa7 -->

1. *Run Task* sends the table's view with the run: its libraries and folder, search, filter preset and temporary rules, sort, and column preset.
2. The run lists the view's files once, in the table's order, and then reads their rows 1,000 at a time. A file added during the run is not in the list, and a file that changes or is removed still gets its one row. Each block of 1,000 rows is a short read of the database, so a long export does not hold up Tabularr's other work, and it uses no more memory on a large library than on a small one.
3. It writes each cell as the table shows it, sizes, dates, and names included, and the column labels as the first row. A *Status* reads "In Cinemas" and not the `inCinemas` Tabularr stores.
4. It saves the file as `media-table-RUN.csv` in the `exports` folder of the data folder, where *Download CSV* finds it.

The tree view lists folders rather than files, so a run from it exports the files of the libraries and folder it shows, as the flat view lists them. The folder view's folder rows are left out, and its files keep the folder order.

### Undo

It changes no media file. The file it saves stays in the `exports` folder as long as its run does. It holds nothing in [Staged Files](/manual/tasks/staged-files), moves nothing to [the trash](/manual/tasks/trash), and adds no version to a file's [File History](/manual/tasks/file-history).

## What it needs

<!-- task:needs 09d9afa7 -->

The {page:MediaTable}. The dashboard has no table, so *Run Task* offers it on the {page:MediaTable} alone.

## Options

<!-- task:options 09d9afa7 -->

The view is the whole choice, and *Run Task* fills it from the table. The time limit sits under the folded options.

## What it skips

<!-- task:skips 09d9afa7 -->

Checking rows does not narrow it. The file holds the whole view, whatever rows are checked, because the task exports the view and not a selection.

## What overrides it

<!-- task:overrides 09d9afa7 -->

No schedule is seeded, because a schedule has no table to read.

## Pitfalls and quirks

### What changes during the run

The file holds the files the view held as the run began, each once. The run orders them first and then reads their cells as their turn comes, so a file scanned again halfway through shows its new details if its row was still to be read. A file that a purge deletes from the library during the run has nothing left to show. Its row is left out, and the closing line counts it.

### A cell holds what the table shows

A size reads as `1.35 GB` and a date as the table writes it, such as `2 years ago` under a relative date format. For numbers a spreadsheet can add up, choose an absolute date format under {page:Settings.MediaTable} before the run.

### A cell that starts like a formula

A cell that starts with `=`, `+`, `-`, or `@` gains a leading apostrophe, so a spreadsheet shows the text rather than running it as a formula. The same apostrophe follows a semicolon before one of those signs, because a spreadsheet set to a language that separates cells with semicolons starts a new cell there. A file named `Show;=1+1.mkv` reads `Show;'=1+1.mkv`.

### The files go with their runs

Each run saves a file of its own in the `exports` folder, which is `/var/lib/tabularr/exports` with the Linux packages. The file is deleted when its run is: when you delete the run on the {page:Tasks}, and when [Prune History and Logs](/manual/system-tasks/prune-history-and-logs) deletes old task records, as {setting:jobs.prune.age_days} says. Download a file you want to keep before then. A file of another name that you put in the folder stays.

## Examples

The flat view of a library of 138,000 files, sorted by path, with the four columns of the *Simple* preset.

The *Results* on the {page:Tasks} read "138,000 rows saved", and the closing line under the task's name reads:

```text title="Closing line"
Wrote media-table-215.csv, 12.24 MB. Download it from this run's task monitor.
```
