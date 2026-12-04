---
title: Restore File Version
description: Restore File Version puts an ended version of a file back at its path as the live file, and moves the version that replaced it to the trash.
order: 22
covers:
  - task:397a792f
  - src/Tasks/System/FileRestoreSystemTask.php
  - src/Tasks/System/FileVersionRestorer.php
  - src/Tasks/System/FileRestoreLauncher.php
help:
  - task:397a792f
---

## When to use it

It is the task behind *Restore* in a file's [File History](/manual/tasks/file-history) and on {page:Settings.Trash}. It runs in the background, because restoring from a trash on another disk means copying the whole file.

## What it does

A task replaced a file and you want the old one back. This task brings it back with its record and history, and keeps the newer version in the trash.

## How it works

<!-- task:summary 397a792f -->

1. It refuses a version that is still current or has no path, a name longer than the name limit, and a path where *Library Access* does not let Tabularr make changes.
2. It moves the version that replaced this one to the trash. It finds that version through the file's history, because a conversion or a rename may have given it another name.
3. It also moves anything else at the path to the trash, so no file is overwritten.
4. It moves the old version back with its old date, so the next scan does not read it again.
5. It makes that version the current one, reads its media information again, and queues {task:8e1ef84d}.

A file that {task:0dd0c39e} split into episodes has no one version in its place, so the restore moves each part to the trash with the subtitle files, NFO file, and thumbnail named for it, one that Tabularr has not read yet among them, and then brings back the subtitle files and the other files, such as an NFO file, a thumbnail, and the pictures of a Jellyfin `.trickplay` folder, that went to the trash with the original. A part that Sonarr replaced since with another release of its episode goes to the trash too. Each of those subtitles is listed on {page:NewSubtitles} again as it was before the split: checked, ignored, or waiting. A file whose name another file has taken since stays in the trash, and the task's message names the files that came back and the ones that stayed. A part you restore on its own afterwards brings back the subtitle files that went to the trash with it.

### Undo

A restore can itself be undone. The version it replaced goes to [the trash](/manual/tasks/trash) and stays in the file's [File History](/manual/tasks/file-history), where *Restore* brings it back.

## What it needs

<!-- task:needs 397a792f -->

Start it with *Restore* in a file's *File History* or on {page:Settings.Trash}, which fill in the version. *Run Task* does not offer it. *Library Access* has to allow changes at the path.

## Options

<!-- task:options 397a792f -->

### Version to Restore

The version to bring back, which *Restore* fills in.

## What it skips

<!-- task:skips 397a792f -->

It restores one file and passes over nothing. A refused restore moves and writes nothing.

## What overrides it

<!-- task:overrides 397a792f -->

Long names are not shortened, because a restore puts back the exact old name.

## Pitfalls and quirks

### The newer version leaves too

The version that replaced this one goes to the trash even when it is at a different path, as the MP4 is in the example. That way a file only ever has one current version, and *Restore* in *File History* brings the newer one back.

### A renamed version has no Restore

*File History* offers no *Restore* for a version that was only renamed. Rename the file back instead.

## Examples

A film that {task:e40c0c9c} converted, before and after the restore:

| Moment | In the film's folder | In the trash |
|---|---|---|
| After the conversion | `Film (2001).mp4` | `ConvertToMp4/Film (2001)/Film (2001).mkv.trashed` |
| After the restore | `Film (2001).mkv` | `FileRestoreSystemTask/Film (2001)/Film (2001).mp4.trashed` |

The closing line is "Restored /lib/Movies/Film (2001)/Film (2001).mkv." The names are shortened here.
