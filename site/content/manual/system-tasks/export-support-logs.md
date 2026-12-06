---
title: Export Support Logs
description: Export Support Logs compresses Tabularr's recent log and last-resort boot errors for sharing, and leaves out databases and task logs.
order: 53
covers:
  - task:d1f1d7e4
  - src/Tasks/System/SupportLogsExportSystemTask.php
help:
  - task:d1f1d7e4
---

## When to use it

Use it when someone helping you needs Tabularr's logs but not your library. Start it with *Create Log Export* under *Support Logs* on {page:Settings.Logs}.

## What it does

The log folder holds old rotated logs and process logs that rarely help. This task packs only the recent logs that usually do into one file you can send.

## How it works

<!-- task:summary d1f1d7e4 -->

1. It collects Tabularr's recent log and the last-resort boot errors.
2. It replaces each of these wherever a line repeats one, also where the line shortened it with "..." after its first characters:
   - every connection key, notification secret, and API token that Tabularr stores
   - the live updates keys and the other secrets in Tabularr's settings file
   - the key of the *Tabularr Metadata Provider* for Plex
   - a claim code that still waits
   - the sign-in tokens TVDB gave Tabularr
   - everything else that has the shape of a key, a token, or a password

   A secret shorter than 8 characters, and a key you replaced, which Tabularr no longer keeps, are not looked for.
3. It compresses them into one file in the data folder's `support` folder.

### Undo

It changes no file, so there is nothing to undo.

## What it needs

<!-- task:needs d1f1d7e4 -->

It needs free space in the data folder's `support` folder. Once it has run, the *Support* section of the [Logs](../settings/logs.md#support) page in Settings has a *Download Logs* button, which saves the file on the computer you are using. The closing line also says where the file is, and [Export Support Database](export-support-database.md#what-it-needs) says where that folder is on each kind of install and how to copy a file out of it yourself.

## Options

<!-- task:options d1f1d7e4 -->

Its one option is the time limit.

## What it skips

<!-- task:skips d1f1d7e4 -->

Databases, rotated logs, process logs, and task logs are left out. Use {task:a7825133} for task logs.

## What overrides it

<!-- task:overrides d1f1d7e4 -->

It has no schedule.

## Pitfalls and quirks

### When the stored keys cannot be read

The task reads the stored keys from Tabularr's database. If the database cannot be read, the task still writes the file, because a broken database is when the logs help most, but only keys and passwords with a recognizable shape are taken out. The closing line and the first lines of the file say so, so read the file before you send it.

### Logs name your files

The log holds file paths and titles, so check what you share. A public address that was refused, or that failed to sign in, reads as `[address 1]` in the export, while the log on disk keeps the real address.

## Examples

The folder and the time stamp are shortened here.

```text title="Closing line"
Support logs written to /data/support/support-logs_v0.1.0-beta.log.gz (3.50 KB).
```
