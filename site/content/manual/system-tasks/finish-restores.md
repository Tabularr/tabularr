---
title: Finish Restores
description: Finish Restores tells the media managers and media servers a restored file is back, and restores the monitoring its trash removed.
order: 23
covers:
  - task:8e1ef84d
  - src/Tasks/System/FinishRestoresSystemTask.php
  - src/Tasks/System/FinishRestoresLauncher.php
help:
  - task:8e1ef84d
---

## When to use it

Tabularr starts it after every restore, so a slow connected app never holds up the restore itself.

## What it does

Sonarr, Radarr, Lidarr, and the media servers do not know yet that Tabularr moved a file back. And if trashing the file turned off monitoring in a media manager, it stays off until something turns it back on. This task tells them both.

## How it works

<!-- task:summary 8e1ef84d -->

1. It checks that the file is still at its restored path.
2. It asks the media managers and media servers to scan the path.
3. It turns monitoring back on where the trash recorded turning it off.

### Undo

It changes no file, so there is nothing to undo.

## What it needs

<!-- task:needs 8e1ef84d -->

*Run Task* does not offer it, and you never need to start it. It uses the connections you have, and the restore is already finished by the time it runs.

## Options

<!-- task:options 8e1ef84d -->

### Restored File

The file the updates are about, which the restore fills in.

## What it skips

<!-- task:skips 8e1ef84d -->

A file no longer at its restored path is left alone, and the run still completes. A dry run sends nothing.

## What overrides it

<!-- task:overrides 8e1ef84d -->

Nothing overrides it.

## Pitfalls and quirks

### A failed update does not undo the restore

The file is already back when this runs. A connected app that cannot be reached simply does not know about it until its own next rescan.

### An episode, movie, or album that stays unmonitored

Before it turns monitoring back on, the task asks Sonarr, Radarr, or Lidarr which folder the recorded episode, movie, or album is in now. When that is not the folder of the restored file, as it can be after the media manager's database was restored from a backup, the task leaves it unmonitored and its log names the folder. Monitor the right one by hand in the media manager.

## Examples

After a restore on an installation with no connection, the task ends with this line.

```text title="Closing line"
Restore updates finished.
```
