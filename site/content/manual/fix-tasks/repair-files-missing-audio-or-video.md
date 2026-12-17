---
title: Repair Files Missing Audio or Video
description: Repair Files Missing Audio or Video finds files in which MediaInfo sees no audio or no video track, reports them, and with its option on tries to rebuild their container.
order: 15
covers:
  - task:0714303e
  - src/Tasks/User/Fix/RepairUnreadableContainers.php
help:
  - task:0714303e
---

## When to use it

Reach for it when the library shows a video with no audio or no picture, or a player refuses a file that looks whole, and you want a list of every such file in a folder.

## What it does

A container whose headers are damaged can hide its tracks: MediaInfo sees no video track, or no audio track, though the data is there. A media server then lists the file with no streams, and a player may refuse it.

The task lists every file in which MediaInfo sees no audio track or no video track. With *Rebuild Unreadable Containers* on, it remuxes each one in its own container, which writes new headers around the same data. A remux cannot bring back data that is not there, so a file that was cut short stays cut short.

## How it works

<!-- task:summary 0714303e -->

1. It reads the file's tracks from the MediaInfo the library stored, so the file must have been scanned.
2. A file with a general section, at least one video track, and at least one audio track is left as it was.
3. With *Rebuild Unreadable Containers* off, the default, it reports the file and leaves it as it was.
4. With the option on, it remuxes the file in its own container: an MKV with mkvmerge, any other with FFmpeg. It reads the new file's tracks, which must now include audio and video, or the original stays.
5. Unless *Finished Output* is *Always Wait*, the new file takes the old one's place and the old one goes to the trash.

The task monitor reports "Rebuilt the container", with the tracks before and after, such as "Before: 0 video tracks, 1 audio track" and "After: 1 video track, 1 audio track". A repair keeps what could be read. When a part could not, as on a failing disk, the line ends with "part of the source could not be read", and its details say what is missing where the tool says it, such as "The output has 2,853 of the 2,880 video frames".

### Undo

With the option off, the task changes nothing.

With it on and *Finished Output* at *Always Wait*, the new file waits in [Staged Files](/manual/tasks/staged-files), and *Reject* moves it to the trash. Once installed, the old file is in [the trash](/manual/tasks/trash). Its [File History](/manual/tasks/file-history) shows the rebuild, and *Restore* on the old version puts it back.

## What it needs

<!-- task:needs 0714303e -->

A run on a library or a folder looks in the library database for files whose MediaInfo has no audio track or no video track. A video copied in since the last scan is not found until a scan reads it. A run that reads the disk, such as one a trigger starts or one with *File List Source* set to *Disk*, fails such a file with "Could not read the MediaInfo", and so does a run that names it. A rebuild of an MKV needs {setting:tools.mkvmerge_path}, and of any other file {setting:tools.ffmpeg_path}.

## Options

<!-- task:options 0714303e -->

### Rebuild Unreadable Containers

When the option is off, the run is a report: the files it lists read "The file is missing an audio or video track. Rebuild Unreadable Containers is off". Run it off first and look at what it lists. Then run it again with the option on for the files worth a rebuild. A report run counts no file as processed, so *Skip Processed Files* passes over none of them.

## What it skips

<!-- task:skips 0714303e -->

## What overrides it

<!-- task:overrides 0714303e -->

*Skip Processed Files* starts on for this task, so a file a rebuild run has checked or rebuilt is passed over on the next run until you turn it off. A run with the option off counts no file, so it never hides one from a rebuild.

Turn on *Ask Connections to Rescan* for a run with the option on, so Sonarr, Radarr, and the media servers read the rebuilt file.

## Pitfalls and quirks

### Silent video is listed

A clip with no sound has no audio track, so it reads as missing one. With the option on, it is remuxed and then fails with "The rebuilt file still lacks an audio or video track, so the original is kept". Leave the option off for a folder of silent clips.

## Examples

A run on a folder of episodes with the option off, in which one file's video track is hidden by a damaged header.

```text title="After"
Episode 1.mkv   The file has audio and video tracks
Episode 2.mkv   The file is missing an audio or video track. Rebuild Unreadable Containers is off
Episode 3.mkv   The file has audio and video tracks
```

A recording whose program table was lost, so MediaInfo finds no track in it, with the option on.

```text title="Before"
Broken Recording.ts    MPEG-TS, 0 video tracks, 0 audio tracks
```

```text title="After"
Rebuilt the container
Before: 0 video tracks, 0 audio tracks
After: 1 video track, 1 audio track

Broken Recording.ts    MPEG-TS, AVC video, AAC audio
Trash:  Broken Recording.ts
```
