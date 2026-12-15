---
title: Install Update
description: Install Update downloads the newest release of Tabularr for Windows, checks that it is genuine, and runs its installer, after which Tabularr restarts on the new version.
order: 56
covers:
  - task:a41edb3f
  - src/Tasks/System/InstallUpdateSystemTask.php
help:
  - task:a41edb3f
---

## When to use it

It is the task behind the *Update to* button on {page:Settings.Status}, which shows the new version's number and appears when {task:67c2f357} finds a new release. It runs only on Windows. The Mac app, Docker, and the Linux packages are updated their own way, and {page:Settings.Status} says how, as [What it needs](#what-it-needs) describes.

## What it does

Updating on Windows means downloading an installer and running it. This task does both, and refuses whenever that would be unsafe.

## How it works

<!-- task:summary a41edb3f -->

1. It reads the release feed again and checks its signature, so the installer's checksum comes from a fresh, signed answer. If the feed is refused, the task ends before anything is downloaded.
2. It refuses a release that is not newer than the one you run. It also refuses while other work is running, unless it only downloads the installer for you to run, as [What it needs](#what-it-needs) describes.
3. It downloads the installer and checks its checksum.
4. It starts the installer, which checks this PC first. If the installer refuses, the task fails with its reason, Tabularr keeps running, and {page:Settings.Status} shows the reason. The installer refuses when it holds an older version than the one installed, because an update never installs an older version.
5. The installer then stops the service this task runs in, and Tabularr starts again on the new version.

### Undo

It changes Tabularr, not your media files. To go back, install the older release.

## What it needs

<!-- task:needs a41edb3f -->

It needs Windows. On any other system it refuses to start, and the message says how to update there. On a Mac, quit Tabularr from its menu bar icon, download the new disk image from tabularr.com, open it, and drag Tabularr onto Applications. An install running in a user session, or as a service under an account that is not an administrator, cannot run the installer, so its button reads *Download* and the new version's number instead, and the task stops after the check and names the checked installer file for you to run. Such an install downloads even while another task runs, because nothing changes until you run the installer, and it names that task. The installer stops Tabularr before it installs anything, which ends every running task, so run it once the {page:Tasks} page shows no running task.

## Options

<!-- task:options a41edb3f -->

Its one option is the time limit.

## What it skips

<!-- task:skips a41edb3f -->

A release that is not newer is not installed, and a release with no Windows installer ends the task as failed.

## What overrides it

<!-- task:overrides a41edb3f -->

It has no schedule, and never runs on its own.

## Pitfalls and quirks

### It cannot report the restart

The installer stops this process, so the run's last line only says the installer started, the last thing the task knows. Check the version on {page:Settings.Status} afterwards.

## Examples

On Debian, where it refuses to run.

```text title="The refusal on Debian"
Tabularr installs its own updates only on Windows. Download the new .deb package from https://tabularr.com/download and install it the way this one was installed.
```
