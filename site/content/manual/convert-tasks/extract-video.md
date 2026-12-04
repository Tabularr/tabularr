---
title: Extract Video
description: Extract Video copies the picture of a video file into a file of its own, with no audio or subtitles, and leaves the video as it is.
order: 9
covers:
  - task:f3dfaf96
  - src/Tasks/User/Convert/ExtractVideo.php
  - src/MediaProcessing/Extraction/ExtractionArguments.php
help:
  - task:f3dfaf96
---

## When to use it

Reach for it when you want the picture alone: to test an encode, to cut a clip without the sound, or to pair the video with other audio in another program. The source itself is never changed.

## What it does

A video file holds its picture, its sound, and its subtitles together. The task copies every video track into a new Matroska file with no audio, no subtitles, and no attachments, and with no encoding, so the picture is exactly the source's.

{task:180b9ff0} does the same for audio. It explains the checks and the names both tasks share, and this page covers what differs.

## How it works

<!-- task:summary f3dfaf96 -->

1. Before the first file, it checks *Destination Folder*. A blank folder needs {setting:skip_hidden} on, and a folder must exist, be writable, and lie outside every library, or the run does not start.
2. It reads the file's video tracks from the MediaInfo a library scan stored, and leaves out still images such as a cover picture.
3. It reads the tracks again with mkvmerge and checks they are the ones the scan stored.
4. It names the output after the video with `.video.mkv`, such as `Movie (2010).video.mkv`. Beside the video, the name always starts with a dot. If a file with that name already exists, the video is skipped, unless *Replace Existing Output Files* is on. Then the old file goes to the trash, wherever it sits. Outside every library and work folder, the trash is the trash directory set in {page:Settings.Trash}, or a hidden `.trash` folder in the folder that held the file. The task monitor lists it under *Replaced*.
5. mkvmerge copies every video track into one temp file, with the chapters while *Keep Chapters* is on. The task checks the copy and moves it to its name.

The task monitor reports "Extracted video", with the new file under *Outputs* named by its tracks, such as "Track 0 · HEVC · 2160p".

### Where the file goes

| *Destination Folder* | The file goes | The library |
|---|---|---|
| Blank | Beside the video, named with a leading dot | Leaves it out, because {setting:skip_hidden} is on |
| A folder | In that folder, with no dot | Lists it only when the folder is a work folder |

Plex, Sonarr, Radarr, and the {page:MediaTable} would each take a visible video file beside its source for a second copy of the title. So the task writes it hidden, and refuses a blank folder while the scan reads hidden files.

### Undo

The task never changes the source, so there is nothing to put back there, and it holds nothing in [Staged Files](/manual/tasks/staged-files). The video file is new. A file it replaced under *Replace Existing Output Files* is in [the trash](/manual/tasks/trash), and *Restore* in {page:Settings.Trash} puts it back. To take a run back, delete the file it lists under *Outputs*. A file the library lists has a [File History](/manual/tasks/file-history) of its own, starting at the extraction.

## What it needs

<!-- task:needs f3dfaf96 -->

The file needs a library scan first, because the tracks are read from the MediaInfo the scan stored.

## Options

<!-- task:options f3dfaf96 -->

### Keep Chapters

When the option is on, the new file keeps the source's chapter marks, so a player can still jump between them. When it is off, the new file has no chapter marks. Chapter names come along with the marks.

## What it skips

<!-- task:skips f3dfaf96 -->

A file with no video track other than still images is not skipped. It reads "The file has no video track".

## What overrides it

<!-- task:overrides f3dfaf96 -->

An existing file with the output's name is replaced only with *Replace Existing Output Files* on. If that file cannot go to the trash, the video fails before anything is extracted.

## Pitfalls and quirks

### A blank folder needs the scan to skip hidden files

With {setting:skip_hidden} off, the run with a blank *Destination Folder* is refused with "The library scan reads hidden files, so a video beside its source would be indexed. Choose a destination folder." Choose a folder outside every library, or turn the setting on.

### Every video track goes into one file

A file with two video tracks, such as a 3D release or a second angle, gives one `.video.mkv` holding both. The task has no option to pick one.

### Global tags stay behind

The new file carries the tracks' own names and languages, but not the source's global tags.

## Examples

A 4K film with a cover picture attached as a video track, with *Destination Folder* set to a work folder.

```text title="Before"
Movie (2010).mkv
Track 0  Video  HEVC  2160p
Track 1  Video  JPEG  Still image
Track 2  Audio  English  TrueHD
Track 3  Text   English  SRT
```

```text title="After"
Extracted video
Outputs: Track 0 · HEVC · 2160p

Movie (2010).video.mkv
Track 0  Video  HEVC  2160p
```
