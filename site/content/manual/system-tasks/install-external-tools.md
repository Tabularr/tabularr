---
title: Install External Tools
description: Install External Tools downloads FFmpeg, MediaInfo, or MKVToolNix into Tabularr's data folder on Windows, and dovi_tool, the speech language model, and Tesseract's language models on every system, at the version Tabularr was tested with.
order: 57
covers:
  - task:34c8eda0
  - src/Tasks/System/InstallExternalToolsSystemTask.php
  - src/Web/Controllers/SettingsToolsController.php
  - src/Tools/Provisioning/ToolDownloadCatalog.php
help:
  - task:34c8eda0
---

## When to use it

It is the task behind a tool's *Install* button and *Install Everything Missing* on {page:Settings.Tools}. It installs FFmpeg, MediaInfo, and MKVToolNix only on Windows, because on Linux and in Docker the package manager provides them. It installs dovi_tool and the speech language model on every system, because no package manager carries them, and only {task:56e572fc} needs dovi_tool, and only {task:cf3a9da4} uses the speech language model. It downloads Tesseract's language models on every system, and never Tesseract's program, which your system installs.

## What it does

Most tasks refuse to start without FFmpeg, MediaInfo, or MKVToolNix, and finding the right Windows builds by hand is a chore. This task downloads and installs them for you, and dovi_tool and the speech language model on Windows, Linux on x86_64 and arm64, and macOS.

## How it works

<!-- task:summary 34c8eda0 -->

1. It takes the named package, or every package when none is named.
2. It downloads the version Tabularr is built for, from the tool's official source, or goes on with a download that stopped earlier, and checks the whole file against the hash Tabularr knows.
3. It unpacks it into Tabularr's data folder, with the bundled 7-Zip on Windows and the system's `tar` on Linux and macOS, and makes it the copy Tabularr uses. The speech language model keeps the two programs it runs from sherpa-onnx's archive, which holds many more, and downloads its two models beside them.
4. It tells the rest of Tabularr, so tasks can use the tool straight away.

### Undo

It changes no media file, so there is nothing to undo.

## What it needs

<!-- task:needs 34c8eda0 -->

It needs a network connection to the download, and a system the package installs on, which *Tool Package* below gives. On any other system it refuses to start.

## Options

<!-- task:options 34c8eda0 -->

### Tool Package

`ffmpeg`, `mediainfo`, `mkvtoolnix`, `dovi_tool`, `speech_language_model`, `tesseract`, or `tesseract-languages`. The first three install on Windows only, and `dovi_tool` and `speech_language_model` on Windows, on Linux on an x86_64 or arm64 processor, and on macOS. `tesseract` downloads Tesseract's English model and `tesseract-languages` the models of the other subtitle languages, on every system. Any other name refuses the run. Left empty, it covers FFmpeg, MediaInfo, and MKVToolNix and skips what is already there, as the next section says. dovi_tool, the speech language model, and the Tesseract models install only by their names, because only one or two tasks need each.

## What it skips

<!-- task:skips 34c8eda0 -->

With no package named, a tool your system already provides is skipped, so Tabularr does not replace your own copy. A copy of the right version that Tabularr installed earlier counts as up to date while all of its programs are still in place. If one of them is gone or empty, for example because an antivirus program removed it, {page:Settings.Tools} shows the tool as *Not available* with an *Install* button, {page:Settings.Status} says that it cannot run, and the task installs the copy again. Naming a package installs Tabularr's own copy even when your system has one.

## What overrides it

<!-- task:overrides 34c8eda0 -->

It has no schedule.

## Pitfalls and quirks

### Empty does not always mean all three

With no package named, a tool already on your system is left as it is, so the run may install fewer than three. dovi_tool and the speech language model are never part of it.

### A download that stops is not lost

When the connection drops, you stop the run, or Tabularr or the computer restarts, what was downloaded stays. The tool's line on {page:Settings.Tools} says how much that is, and the next *Install* goes on from there. A slow download is never stopped for being slow, because the task has no time limit of its own, and one that stands still for a minute ends the run. When a download server cannot go on with a file, the file is downloaded from its start. Tabularr deletes a download that nobody goes on with after two weeks.

### The speech language model needs bzip2 on Linux

sherpa-onnx publishes its programs as a `.tar.bz2` archive, which the system's `tar` unpacks with the `bzip2` program. The `.deb` and the `.rpm` recommend bzip2, so a normal install brings it, and the report the install prints names it with its command when it did not arrive, as on a system that installs no recommended packages. The Arch package lists it among its optional dependencies, which Arch's own base system already includes. Without it, the install of the speech language model says so. Install it with the package manager, such as `sudo apt install bzip2` on Debian and Ubuntu, and press *Install* again. macOS's `tar` and the bundled 7-Zip on Windows need nothing more.

## Examples

On Debian, where it refuses FFmpeg and installs dovi_tool.

```text title="The refusal on Debian"
Tabularr installs FFmpeg, MediaInfo, and MKVToolNix only on Windows. Install them with your package manager instead.
```

```text title="dovi_tool on Debian"
dovi_tool 2.3.4 is new. 1 tool installed.
```

```text title="The other subtitle languages on Debian"
Tool install completed: installed the Tesseract models of other subtitle languages.
```
