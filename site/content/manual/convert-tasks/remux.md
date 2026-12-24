---
title: Remux
description: Remux rewrites a video in its own container without encoding anything again, which rebuilds a damaged or badly written container and keeps an MP4 an MP4.
order: 3
covers:
  - task:48523bc2
  - src/Tasks/User/Convert/Remux.php
  - src/Tasks/User/Convert/ConversionReport.php
  - src/MediaProcessing/Pipeline/Utils/RemuxProcessorResolver.php
help:
  - task:48523bc2
---

## When to use it

Reach for it when a file plays badly for reasons in its container rather than its picture or sound: seeking jumps, the duration reads wrong, or a player refuses a file another plays. A fresh container from a current tool often settles it, and every track stays as it was.

## What it does

A container written by an old or buggy muxer can carry a broken index, wrong durations, or stray headers. The streams inside are fine, and copying them into a new container of the same kind repairs what the old one got wrong.

The task copies every track of each file into a new file in the same container, checks that nothing went missing, and installs it in place of the old one.

## How it works

<!-- task:summary 48523bc2 -->

1. It copies the file's tracks into a new file in the `.tmp` folder beside it. An MKV goes through mkvmerge. Any other container goes through FFmpeg, which writes the same container, so an MP4 stays an MP4 and an AVI an AVI. The index of an MP4, M4V, or MOV goes to the start of the new file, so a player can start before it has read the whole file. The timecode a camera wrote into a MOV or an MP4 reads the same in the new file. A file that cannot be read whole, as from a share that drops or a failing disk, stays as it was.
2. It compares the sizes. When the new file is larger or smaller than the old one by more than *Output Size Tolerance* of the larger of the two, the new file is refused.
3. It compares the durations, read with mkvmerge or, for a file mkvmerge gives none for, with MediaInfo. When they differ by more than *Output Duration Tolerance*, the new file is refused.
4. Unless *Finished Output* is *Always Wait*, the new file takes the old one's place, and the old one goes to the trash. At *Always Wait*, the new file waits in *Staged Files*.

The task monitor reports each file as "Remuxed MKV", with the sizes before and after. A row in *Staged Files* shows both sizes itself, so the report there leaves out that sentence.

A dry run checks nothing. It reports "Would remux MKV" and the file's size for every file it would reach.

### Undo

With *Finished Output* at *Always Wait*, nothing in the library changes until you accept. The new file waits in [Staged Files](/manual/tasks/staged-files), and *Reject* moves it to the trash.

Once the new file is installed, the old one is in [the trash](/manual/tasks/trash). Its [File History](/manual/tasks/file-history) shows the change, and *Restore* on the old version puts it back and moves the remuxed file to the trash.

## What it needs

<!-- task:needs 48523bc2 -->

An MKV needs {setting:tools.mkvmerge_path}, and every other container needs {setting:tools.ffmpeg_path}. The durations are read with mkvmerge and, when it gives none, with {setting:tools.mediainfo_path}.

## Options

<!-- task:options 48523bc2 -->

### Output Size Tolerance

A remux copies the streams, so the new file is nearly the size of the old one. A file 10% smaller usually lost a track or the end of a stream. A container that carried a lot of padding or a broken index can shrink honestly by more, and a higher value lets such a file through.

## What it skips

<!-- task:skips 48523bc2 -->

The task has no reason of its own to leave a file alone. It remuxes every file a run reaches, whether or not its container needed it. With *Skip Processed Files* on, a run does not reach a file an earlier run remuxed, or the new file that remux made, and reports it as "Already processed by this task". That holds for a new file that took the old one's place at once, because *Finished Output* was not *Always Wait*, and for one that you accepted later in [Staged Files](/manual/tasks/staged-files).

## What overrides it

<!-- task:overrides 48523bc2 -->

*Skip Processed Files* follows {setting:tasks.default_skip_processed}, which is on unless you turned it off, so a second run over the same folder remuxes only the files the first run did not finish. To remux a file again on purpose, turn *Skip Processed Files* off for that run.

Turn on *Ask Connections to Rescan* for the run, so Sonarr, Radarr, and the media servers read the new file. With {setting:tasks.version_tag.enabled} on, the remuxed file takes a new name, and Sonarr and Radarr list the old name as missing until that rescan. The file keeps the details Sonarr or Radarr had for it under its old name.

## Pitfalls and quirks

### An AVI or a TS stays in its old container

FFmpeg writes the container the file already has, with its old limits. To move a file to a container with fewer limits, use {task:4c0462e8} or {task:e40c0c9c}.

## Examples

A run on an MKV that an old muxer wrote, where the size check passes.

```text title="Before"
Show (2008) - S02E05 - Fifth.mkv    350 MB    Written by mkvmerge v7.8.0
```

```text title="After"
Remuxed MKV
350 MB to 349 MB, about the same size

Show (2008) - S02E05 - Fifth.mkv    Written by the installed mkvmerge
Trash:  Show (2008) - S02E05 - Fifth.mkv
```

A run whose new file came out much smaller, which the size check refuses.

```text title="After, refused"
Failed   The remuxed file's size differs by more than the limit
         Original: 350 MB, output: 290 MB, limit: 10%
```
