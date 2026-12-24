---
title: Clean Up After Media Manager Upgrades
description: Clean Up After Media Manager Upgrades moves a task-renamed file to the trash when a media manager upgrade replaces its previous name.
order: 39
covers:
  - task:82dce7a0
  - src/Tasks/System/CleanUpAfterUpgradesSystemTask.php
  - src/Tasks/System/CleanUpAfterUpgradesLauncher.php
  - src/Tasks/Execution/Support/WebhookUpgradeCleanup.php
help:
  - task:82dce7a0
---

## When to use it

Sonarr or Radarr starts it through their webhook when they import an upgrade. You never need to start it.

## What it does

When a task renamed a file, the media manager still knows it by the old name. An upgrade then tries to delete the old name, finds nothing there, and the renamed file stays beside the new one as a duplicate. This task cleans that up.

## How it works

<!-- task:summary 82dce7a0 -->

1. The webhook names the files the upgrade replaced and the file it imported.
2. For a replaced file that is gone from its old path, it finds the file a task renamed it to.
3. It checks that this file still matches what the library recorded, and that the media manager no longer lists it.
4. It moves that file to the trash, and the run's file list says so. A file protected by a [safety policy](../settings/title-tags.md#safety-policies) stays, and the list names the policy.

### Undo

[The trash](../tasks/trash.md) holds the moved file, and its [File History](../tasks/file-history.md) offers *Restore*.

## What it needs

<!-- task:needs 82dce7a0 -->

*Run Task* does not offer it, and you never need to start it. It needs the webhook that [Triggers from other apps](/guides/connections/triggers-from-sonarr-and-radarr) sets up. A start without upgrade records is refused.

## Options

<!-- task:options 82dce7a0 -->

### Upgrade Records

The files the upgrade replaced, which the webhook fills in.

## What it skips

<!-- task:skips 82dce7a0 -->

A replaced file still at its old path leaves nothing to clean up, and neither does one with no renamed file in the library. A dry run moves nothing.

## What overrides it

<!-- task:overrides 82dce7a0 -->

Nothing overrides it.

## Pitfalls and quirks

### The results count only what moved
<!-- earlier name: the-closing-line-counts-only-what-moved -->

They read "No changes needed" when every file was left in place. The run's file list gives the reason for each.

## Examples

Each run is queued the way the webhook queues it, after {task:e40c0c9c} has replaced a film's MKV with an MP4 and a newer MKV has arrived beside it.

| Run | Closing line |
|---|---|
| The MP4 still in the folder | *Clean Up After Media Manager Upgrades* moved 1 replaced file to the trash. |
| The same record again | *Clean Up After Media Manager Upgrades* moved 0 replaced files to the trash. |
| A launch with no upgrade records | Nothing was cleaned up, because the run names no upgrade. Sonarr or Radarr names the replaced files and the new file when it upgrades one. |
