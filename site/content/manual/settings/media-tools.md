---
title: Media Tools
description: Media Tools shows whether FFmpeg, MediaInfo, MKVToolNix, dovi_tool, the speech language model, and Tesseract run, and installs Tabularr's own copies and Tesseract's language models.
order: 20
where:
  - Settings → Media Tools
covers:
  - page:Settings.Tools
  - src/Web/Views/pages/settings/tools.php
  - src/Web/Views/partials/settings/tools
  - web/assets/js/app/settings-tools.js
  - setting:tools.ffmpeg_path
  - setting:tools.ffprobe_path
  - setting:tools.mediainfo_path
  - setting:tools.mkvmerge_path
  - setting:tools.mkvextract_path
  - setting:tools.mkvpropedit_path
  - setting:tools.dovi_tool_path
  - setting:tools.sherpa_onnx_vad_path
  - setting:tools.sherpa_onnx_language_id_path
  - setting:tools.tesseract_path
  - src/Tools/Provisioning/OcrModelCatalog.php
  - src/Web/Views/partials/settings-managed-tools.php
  - src/Core/Process/ToolPathTrust.php
  - task:34c8eda0
help:
  - page:Settings.Tools
---

Come here when a task cannot start, stops before its first file, or skips files with a reason that names a tool or a model that is not installed. Every task that reads or changes media runs one of these tools, and a scan reads every file with MediaInfo.

## Tool Status

Each tool shows whether the copy Tabularr found works, and whether it is the system's copy or Tabularr's own. Beside a copy Tabularr installed, the right-hand side gives the tool's version, as in "Version 2.0.4, up to date.", or the version above the button when a newer one waits. A copy whose version Tabularr does not read says "Up to date." alone.

| Tool | What Tabularr does with it |
|---|---|
| FFmpeg | Converts, remuxes, encodes, plays files the browser can't, and burns in subtitles. FFprobe, which comes with it, reads streams and keyframes. |
| MediaInfo | Reads every codec, track, and duration the table shows. |
| MKVToolNix | Edits MKV tracks, flags, titles, and languages, and extracts tracks without re-encoding. |
| dovi_tool | Rewrites Dolby Vision profile 7 as profile 8.1 for {task:56e572fc}. Nothing else needs it, so its line says *Not installed* rather than warning while it is missing. |
| Speech Language Model | Hears which language an undetermined audio track speaks, for {task:cf3a9da4}. It is sherpa-onnx's voice activity detector and spoken language identification, with the Silero VAD and Whisper models, about 200 MB in all. Nothing else uses it, so its line says *Not installed* rather than warning while it is missing. |
| Tesseract | Reads image-based subtitles, such as a Blu-ray's PGS tracks, as text for {task:38fe7369}, {task:2cb5ac23}, {task:e3d29fdc}, and {task:fe2ebb3f}, and the language of an undetermined PGS, VobSub, or DVB track for {task:de89cee9}. Nothing else needs it, so its line says *Not installed* rather than warning while it is missing. |

On Windows, *Install Own Copy* runs {task:34c8eda0}, which downloads the exact version Tabularr is built for and uses it instead of the system's copy. A link beside it opens the tool's website. Each tool's line names the copy that actually runs, so a custom path shows *Ready, your own copy* even when Tabularr's own copy is installed too. When a Tabularr update calls for a newer version, {page:Settings.Status} says so and the tool's button here says *Update*. Nothing is downloaded until you press it. On Linux and in Docker the package manager provides the tools. On a Mac, Homebrew provides them for the Mac app and for Homebrew's own Tabularr, and [Install the media tools](../../guides/getting-started/mac-app.md#install-the-media-tools) gives the command.

dovi_tool and the speech language model are the exceptions: no package manager carries them, so their lines offer *Install* on every system, Linux and macOS included. The container image already holds dovi_tool, and the speech language model is installed only when you press its *Install*. *Install Everything Missing* leaves both out, because one task needs each.

A download that stops partway keeps what it has. The tool's line then says how much that is, and the next install goes on from there.

### Tesseract and its language models

Tesseract's program comes from your system: the Linux package recommends it, the container image holds it, Homebrew installs it on a Mac, and on Windows its own installer does, which its line names as a `winget` command, because Tesseract publishes no build that Tabularr can unpack. Tabularr finds it on the system's PATH, in `C:\Program Files\Tesseract-OCR` on Windows, or at {setting:tools.tesseract_path}. It finds a program you install while it runs within a few seconds, so reload the page once the command is done.

Tesseract reads with a language model of each language, and Tabularr downloads the models itself into its data folder, at the version Tabularr was measured with, so every system reads the same way. *Install* on the *Tesseract* line downloads the English model, 14.7 MB, and *Install* on the *Other Subtitle Languages* line downloads the models of Spanish, French, German, Italian, Portuguese, Dutch, Swedish, Polish, Russian, Greek, and Korean, 109.8 MB. Each model is checked against the hash Tabularr knows before it is kept. When a download stops partway, the line says how many of the models are installed, such as "5 of 11 installed", the tasks read with the ones that are there, and *Install* downloads the rest. A model of your system's own Tesseract is never read.

## Custom Executable Paths

Every setting here is advanced. Each one takes the full path of one program, for a tool Tabularr doesn't find by itself, or a build of your own. When blank, Tabularr finds the tool itself: its own copy first, then the system's.

| Setting | Program |
|---|---|
| {setting:tools.ffmpeg_path} | `ffmpeg` |
| {setting:tools.ffprobe_path} | `ffprobe`. Without it, seeking in the player jumps in fixed steps instead of to keyframes. |
| {setting:tools.mediainfo_path} | `mediainfo` |
| {setting:tools.mkvmerge_path} | `mkvmerge` |
| {setting:tools.mkvextract_path} | `mkvextract` |
| {setting:tools.mkvpropedit_path} | `mkvpropedit` |
| {setting:tools.dovi_tool_path} | `dovi_tool` |
| {setting:tools.sherpa_onnx_vad_path} | `sherpa-onnx-vad`. The speech language model's models stay in Tabularr's own copy, so a program named here reads them from there. |
| {setting:tools.sherpa_onnx_language_id_path} | `sherpa-onnx-offline-language-identification` |
| {setting:tools.tesseract_path} | `tesseract` |

Tabularr only starts a program named here when it can tell an administrator chose it, because anyone who can reach this page can type a path, and a task can put a file in a library. The file must have the tool's name, such as `ffmpeg`, `ffmpeg-7.1`, or `ffmpeg.exe`, and be in one of these places.

| Install | Where a custom tool works |
|---|---|
| Linux package and Docker | A folder Tabularr's account cannot change, such as one owned by root, or a Docker volume mounted read only |
| Windows | `C:\Program Files`, `C:\Program Files (x86)`, or Chocolatey's folder |
| Any | Directly in a folder on the system's PATH |

For anywhere else, or a program with a different name, add its folder to `config.json` on the server as shown below, with your folder instead of `D:/Tools`, and restart Tabularr. [If you are locked out](../../guides/getting-started/sign-in-and-secure-it.md#if-you-are-locked-out) gives the file's place and the way to restart Tabularr for each install. Any program in a listed folder can run, whatever its name, so keep the folder out of your libraries. A script that starts the tool is treated as the tool, so it must pass on every argument it gets. Tabularr refuses a library that contains a listed folder.

```json
"global_config": { "tools.trusted_folders": ["[[D:/Tools]]"] }
```

## Pitfalls

### A tool says its program is an empty file

An antivirus program sometimes leaves an empty file where it removed a program, and an empty file cannot run. On Windows, *Install* puts Tabularr's own copy back. On Linux, the note under *Tool Status* gives the command that installs the package again, such as `sudo apt install --reinstall mediainfo`, to run in a terminal on the server. Tell the antivirus program to leave the file alone first, or it removes it again.

### An install says the certificate of the download server could not be checked

Tabularr checks the certificate of every server it downloads a tool or a model from against the list of certificate authorities the computer trusts, and stops the download when the list cannot confirm it. That list is out of date or missing on the computer, or a program that inspects connections, such as an antivirus program or a company network, replaces the server's certificate with one the list does not hold. On Windows, run Windows Update, which renews the list. On Linux, install the updates of the `ca-certificates` package, such as with `sudo apt update && sudo apt install ca-certificates` on Debian or Ubuntu. Then press *Install* again.

### The field says Tabularr will not start a file

The file is there, but nothing shows an administrator chose it, so Tabularr hasn't run it. Move it to one of the places above, or list its folder in `config.json`.

### A task says a command failed with code 127

The tool it needs isn't where Tabularr looked. *Tool Status* names the one that doesn't work, and {page:Settings.Status} lists it too.
