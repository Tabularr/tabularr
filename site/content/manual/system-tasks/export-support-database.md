---
title: Export Support Database
description: Export Support Database writes a copy of the database with every credential removed, for sending with a support request.
order: 54
covers:
  - task:a7825133
  - src/Tasks/System/CreateSupportExportSystemTask.php
  - src/Backup/SupportExport/SupportExportService.php
help:
  - task:a7825133
---

## When to use it

Use it when someone helping you needs to see your library's data. Start it with *Create Export* under *Support Export* on {page:Settings.Logs}. It writes two files.

## What it does

Some problems only show up with your library's data, but a plain backup also holds your API keys and password. This task makes a copy of the database with those taken out, ready to send.

## How it works

<!-- task:summary a7825133 -->

1. It copies the database without touching the live one.
2. It removes:
   - connection API keys and public addresses, and a password written into a connection's address
   - Tabularr's API tokens
   - notification addresses and secrets
   - the sign-in password
   - the settings copies stored with each backup
   - the sign-in attempts
   - the addresses triggers accepted calls from
   - the public addresses of refused calls and failed sign-ins
   - metadata provider sign-in tokens
3. It replaces each of these wherever the copy still holds one in its text, such as a task log, an event, or an error message:
   - every connection key, notification secret, and API token that Tabularr stores
   - the live updates keys and the other secrets in Tabularr's settings file
   - the key of the *Tabularr Metadata Provider* for Plex
   - a claim code that still waits
   - the sign-in tokens TVDB gave Tabularr

   A program's answer can repeat a key without anything around it that says it is a key, so the key is looked for by its value, also where a log line shortened it with "..." after its first characters.
4. It compresses the copy, and writes the task logs to a second file beside it.
5. It replaces any earlier support export.

### Undo

It changes no media file. It does replace the previous support export.

## What it needs

<!-- task:needs a7825133 -->

It needs free space in the data folder's `support` folder. Once it has run, the *Support* section of the [Logs](../settings/logs.md#support) settings page has a *Download Library* button and a *Download Task Logs and Events* button, and each saves its file on the computer you are using.

The closing line also says where the files are. To copy them out of the `support` folder yourself, find the folder in Tabularr's data folder, which depends on how you installed Tabularr:

| Install | The `support` folder | How to copy the files out |
|---|---|---|
| Debian, Ubuntu, Fedora, Rocky, RHEL, openSUSE, and Arch | `/var/lib/tabularr/support` | Open a terminal and run `sudo cp /var/lib/tabularr/support/* ~/`, which asks for your password and copies the files to your home folder, then `sudo chown $USER ~/support-*` so the copies are yours |
| Windows | `C:\ProgramData\Tabularr\support` | Paste the path into the address bar of File Explorer, and copy the files from there |
| The Mac app, and Homebrew on a Mac | `~/Library/Application Support/Tabularr/support` | In Finder, press Shift-Command-G, paste the path, press Return, and copy the files from there |
| Docker | `/data/support`, inside the container | Run `docker cp tabularr:/data/support .` on the computer that runs the container, with your container's name in place of `tabularr` if you gave it another, which copies the folder to the folder you are in |

## Options

<!-- task:options a7825133 -->

Its one option is the time limit.

## What it skips

<!-- task:skips a7825133 -->

Credentials are taken out of the copy. File paths, titles, task history, the account name, and private network addresses stay in it, so check what you share.

## What overrides it

<!-- task:overrides a7825133 -->

It has no schedule.

## Pitfalls and quirks

### Send both files

The task logs in the second file are usually what answers the question, so the closing line says to send both.

### A stand-in is one address

A refused public address reads as `[address 1]` in the copy. The same address gets the same stand-in in both files, so a pattern still shows, and the next export numbers them afresh. Your *Events* page and the log on disk keep the real address.

### What is not looked for

A stored secret shorter than 8 characters, such as a short notification secret, is cleared from its own settings, but it is not looked for in the rest of the copy, because a value that short also turns up in ordinary text, such as a file name. Give a notification a longer secret if you share exports.

A key you replaced is not looked for either, because Tabularr no longer keeps it. A task log or an event from before the change can still hold the old key, unless something around it says that it is a key. After you replace a key, read the files before you send them.

### A large library takes longer

Looking for every stored key in every text value of the copy makes an export take about a fifth longer.

### A half export is a failure

If anything goes wrong, the task fails rather than leave a file that may still hold something it should have taken out. The *Support* section of the [Logs](../settings/logs.md#support) settings page then says what failed in a sentence, such as a full disk or a folder Tabularr could not use, and the run's *Run Info* panel on the [Task Dashboard](../tasks/task-dashboard.md) names the folder and gives the reason the system reported.

## Examples

The folder and the time stamp are shortened here.

```text title="Closing line"
Support export written to /data/support/support-export_v0.1.0-beta.db.gz (40.82 KB), with task logs in support-export_v0.1.0-beta_runtime.db.gz (23.94 KB) beside it. Send both. Removed: connection API keys and public addresses, Tabularr's API tokens, notification addresses and secrets, the sign-in password, the settings copies stored with each backup, the sign-in attempts, the addresses triggers accepted calls from, the public addresses of refused calls and failed sign-ins, and metadata provider sign-in tokens. File paths and names stay.
```
