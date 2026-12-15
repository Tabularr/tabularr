---
title: Install External Tools
description: Install External Tools downloads FFmpeg, MediaInfo, or MKVToolNix into Tabularr's data folder on Windows, at the version Tabularr was tested with.
order: 57
covers:
  - task:34c8eda0
  - src/Tasks/System/InstallExternalToolsSystemTask.php
  - src/Web/Controllers/SettingsToolsController.php
help:
  - task:34c8eda0
---

## When to use it

It is the task behind a tool's *Install* button and *Install Everything Missing* on {page:Settings.Tools}, and it runs only on Windows. On Linux and in Docker, the package manager provides these tools.

## What it does

Most tasks refuse to start without FFmpeg, MediaInfo, or MKVToolNix, and finding the right Windows builds by hand is a chore. This task downloads and installs them for you.

## How it works

<!-- task:summary 34c8eda0 -->

1. It takes the named package, or every package when none is named.
2. It downloads the version Tabularr is built for, from the tool's official source.
3. It unpacks it into Tabularr's data folder and makes it the copy Tabularr uses.
4. It tells the rest of Tabularr, so tasks can use the tool straight away.

### Undo

It changes no media file, so there is nothing to undo.

## What it needs

<!-- task:needs 34c8eda0 -->

It needs Windows and a network connection to the download. On any other system it refuses to start.

## Options

<!-- task:options 34c8eda0 -->

### Tool Package

`ffmpeg`, `mediainfo`, or `mkvtoolnix`. Any other name refuses the run. Left empty, it covers every package and skips what is already there, as the next section says.

## What it skips

<!-- task:skips 34c8eda0 -->

With no package named, a tool your system already provides is skipped, so Tabularr does not replace your own copy. A copy of the right version that Tabularr installed earlier counts as up to date while all of its programs are still in place. If one of them is gone or empty, for example because an antivirus program removed it, {page:Settings.Tools} shows the tool as *Not available* with an *Install* button, {page:Settings.Status} says that it cannot run, and the task installs the copy again. Naming a package installs Tabularr's own copy even when your system has one.

## What overrides it

<!-- task:overrides 34c8eda0 -->

It has no schedule.

## Pitfalls and quirks

### Empty does not always mean all three

With no package named, a tool already on your system is left as it is, so the run may install fewer than three.

## Examples

On Debian, where it refuses to run.

```text title="The refusal on Debian"
Tabularr only installs external tools on Windows. Install them with your package manager instead.
```
