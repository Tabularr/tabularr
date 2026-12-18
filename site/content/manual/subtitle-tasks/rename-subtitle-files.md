---
title: Rename Subtitle Files
description: Rename Subtitle Files gives subtitle files the names and languages chosen in the Label step of Edit Subtitles, and tells the media manager and media servers about the new names.
order: 18
covers:
  - task:007417ad
  - src/Tasks/User/Subtitles/RenameSubtitles.php
help:
  - task:007417ad
---

## When to use it

*Edit Subtitles* runs this task when you apply its *Label* step to subtitle files beside a video. You choose a language, and forced or SDH, for each file there, and the task renames the files to match, such as `Show - S01E01.srt` to `Show - S01E01.en.sdh.srt`. It never appears in *Run Task*, because it needs the names the *Label* step chose.

## What it does

A player and a media server read a subtitle file's language and type from its name. A file named without them shows as an unknown language, and an SDH file named like the plain one shows as a second copy of it. Renaming the file is the whole fix, and the *Label* step works out each name from your choices.

## How it works

<!-- task:summary 007417ad -->

A run you start on a library or a folder looks in the library database for its files, so a file copied in since the last scan is found only by a run that reads the disk: one that names the file, one that a trigger or an API call starts, or one with *File List Source* set to *Disk*. A folder outside every library, and a library whose first scan has not finished, is read from the disk.

1. It takes the files the *Label* step lists, each with its new name and what to do when another file already has that name. A file that changed since the preview is skipped.
2. A file already named as planned is counted as done.
3. When another file holds the new name, the choice decides:
   - *Skip* leaves the file as it is.
   - *Keep Both* adds the first free number before the language, as `Show - S01E01.1.en.srt`.
   - *Replace* moves the other file to the trash first.
4. It renames the file in its own folder. A file the library records keeps its history under the new name, and one it does not record is added under it.
5. After the run, it tells the media manager and the media servers about the new names when the run's options say so.

The task monitor's line says "Renamed to Show - S01E01.en.sdh.srt", with a *Replaced* tag when another file gave up the name.

### Undo

The task never holds its output in *Staged Files*. The run's row on the {page:Tasks} and its *Run Info* panel in [the task monitor](/manual/tasks/task-monitor) offer *Undo Rename*, which gives every subtitle its previous name back. [File History](/manual/tasks/file-history) records each rename as *Renamed*, and offers no *Restore* for it, because the file is the same. A file that *Replace* moved aside waits in [the trash](/manual/tasks/trash) for as long as it keeps it, and *Restore* on its version in *File History* puts it back under the name it had.

## What it needs

<!-- task:needs 007417ad -->

It needs no outside tool. It needs a plan from the *Label* step of *Edit Subtitles*, so it runs only from there.

## Options

<!-- task:options 007417ad -->

The task takes no options of its own, because the *Label* step decides every name. It takes *Skip Files in Use* and *Ask Connections to Rescan* from the launch.

## What it skips

<!-- task:skips 007417ad -->

A file skipped with a reason keeps its name.

## What overrides it

<!-- task:overrides 007417ad -->

The options every other task shares are hidden, because a rename has nothing for them to change. A new name past the limit of {setting:library.long_names} is refused rather than cut, since a cut name would no longer pair with its video, and the file is skipped with "The new name is too long".

## Pitfalls and quirks

### Replace removes a file you may want

*Replace* moves the file holding the name to the trash, whatever it holds. A [safety policy](/manual/settings/title-tags#safety-policies) keeps a file it protects, and the run skips that subtitle. Two subtitles with the same language and type beside one video cannot both keep the plain name, so pick *Keep Both* when both are worth keeping.

## Examples

### Labeling three files

Beside `Show - S01E01.mkv`, the *Label* step sets these languages and types:

| File | Label | New name |
|---|---|---|
| `Show - S01E01.srt` | English | `Show - S01E01.en.srt` |
| `Show - S01E01.1.srt` | English, SDH | `Show - S01E01.en.sdh.srt` |
| `Show - S01E01.fre.srt` | French | `Show - S01E01.fr.srt` |

Each file is renamed in place, and the task monitor lists each under its new name.
