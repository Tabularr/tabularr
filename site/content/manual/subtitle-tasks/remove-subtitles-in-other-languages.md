---
title: Remove Subtitles in Other Languages
description: Remove Subtitles in Other Languages takes every subtitle track outside the languages you keep out of MKV, MP4, M4V, and MOV files, which are English, Middle English, multiple languages, and untagged by default, and keeps each file's container.
order: 15
covers:
  - task:5cf91dee
  - src/Tasks/User/Subtitles/RemoveNonEnglishSubtitles.php
help:
  - task:5cf91dee
---

## When to use it

Reach for it when your videos carry subtitles in languages nobody in the house reads, and you want one rule for the whole library: keep these languages, remove the rest. {task:8ee24614} takes rules by format, type, and position as well.

## What it does

A release for many countries carries a subtitle track for each. A player's menu then lists twenty languages, and a player that picks a subtitle by default can pick the wrong one. Removing the tracks in other languages leaves a short menu with the ones you read.

## How it works

<!-- task:summary 5cf91dee -->

1. It reads the video's subtitle tracks from the library's media information, or from the file when the scan has none.
2. It keeps a track with no language tag, or tagged `und`, while *Remove Undetermined Subtitles* is off, its default. It keeps a forced track in any language while *Keep Forced Subtitles* is on.
3. It removes every other track whose language is outside *Subtitle Languages to Keep*, which holds English, Middle English, and multiple languages by default. A language keeps every way it is written, so `no` keeps Norwegian Bokmål and Nynorsk as well.
4. A file it would remove nothing from is left with "Every subtitle track is in English, Middle English, or Multiple languages" at the defaults, which names the languages it keeps. When the options kept a track in another language, the line ends "or is kept for the reason listed below", and the details name those tracks. A file with no subtitle track reads "The file has no subtitle tracks".
5. It writes a new file without the removed tracks, with mkvmerge for an MKV and FFmpeg for the MP4 family and MOV, so each file keeps its container. Every other track is copied as it is.
6. It keeps the original file and installs the new one in its place, or holds it in *Staged Files*.

The task monitor's line says "Removed 2 subtitle tracks", with a *Removed* tag for each track, named by its language.

### Undo

With *Finished Output* at *Always Wait*, the new file waits in [Staged Files](/manual/tasks/staged-files), and the original stays in place and in use. *Accept* installs it, and *Reject* moves it to the trash.

*Keep Tracks*, in the *Outputs* of the file's row in [Staged Files](/manual/tasks/staged-files#adjust-a-tasks-output), lists each track the task removed with the reason. Check a track to keep it, and *Apply* runs the task again on the original keeping it. *Keep This Track*, beside each removed track in the row's *Changes*, opens the same list with that track checked.

Unless *Finished Output* is *Always Wait*, the original moves to [the trash](/manual/tasks/trash) and the new file takes its path. [File History](/manual/tasks/file-history) records the new file as the next version, and *Restore* there, or *Restore Original* in the run's task monitor, puts the original back with every track while the trash keeps it.

## What it needs

<!-- task:needs 5cf91dee -->

It needs mkvmerge for an MKV and FFmpeg for the MP4 family and MOV.

A run on a library or a folder looks in the library database for files with a subtitle track the options would remove. A video copied in since the last scan is found only by a run that reads the disk: one that names the file, one a trigger or an API call starts, or one with *File List Source* set to *Disk*.

## Options

<!-- task:options 5cf91dee -->

### Subtitle Languages to Keep

`en` covers every English track, `en-US` only US English, and `mul` a track tagged as several languages. Some releases tag English tracks `enm`, the code for Middle English, which `en` does not cover, so the default lists `enm` on its own. A track tagged `und`, or with no tag at all, is decided by *Remove Undetermined Subtitles* before this list is read, so `und` in the list changes nothing.

### Keep Forced Subtitles

The option is off by default, so a forced track in another language is removed like any other. Turn it on to keep the forced tracks that translate the foreign lines of a film's audio, whatever their language tag.

## What it skips

<!-- task:skips 5cf91dee -->

A file left with a reason keeps every track as it was.

## What overrides it

<!-- task:overrides 5cf91dee -->

## Pitfalls and quirks

### A file can be left with no subtitles

A video whose every subtitle track is in another language loses them all. The run panel warns of it.

### A track is judged by its language tag

The task reads each track's tag, never its text. An English subtitle tagged French is removed, and a French one tagged English stays. {task:1a61c5be} reads the text of each track and compares the language it finds with the tag.

### The reason leaves undetermined out

A file with nothing to remove is left with "Every subtitle track is in English, Middle English, or Multiple languages" at the defaults. The reason names only the languages of the list, and a track tagged `und`, or with no tag, is still kept while *Remove Undetermined Subtitles* is off, which the line then says with "or is kept for the reason listed below".

### The whole file is written again

Removing a track means writing the whole file: the task needs room for a second copy, and the original then takes the same room in the trash.

## Examples

### A release with five subtitle languages

`Show - S01E01.mkv` holds subtitle tracks in English, French, German, Spanish, and one with no language tag. With the defaults, the French, German, and Spanish tracks are removed, and the English and untagged tracks stay. The task monitor's line says "Removed 3 subtitle tracks".
