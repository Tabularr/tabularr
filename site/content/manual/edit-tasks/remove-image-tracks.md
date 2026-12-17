---
title: Remove Image Tracks
description: Remove Image Tracks takes cover pictures and other still images stored as video tracks out of MKV, MP4, M4V, and MOV files, and can take image attachments out of an MKV.
order: 7
covers:
  - task:c4b90b07
  - src/Tasks/User/Convert/RemoveImageTracks.php
  - src/Tasks/TrackRemoval/ImageTrackRemovalSelection.php
  - src/Tasks/TrackRemoval/ImageTrackRemovalPlan.php
  - src/MediaInfo/StillImageFormat.php
  - src/MediaProcessing/Pipeline/Services/TrackRemovalWriter.php
help:
  - task:c4b90b07
---

## When to use it

Reach for it when a player or a media server treats a file's cover picture as a second video track, shows it in place of the film, or counts the file as having two videos.

## What it does

Some releases store a poster or a thumbnail as a video track of one frame, often a JPEG or PNG. A player may start on it, a TV may refuse the file, and MediaInfo lists a second video track that is not a video.

The task removes those tracks, and with *Remove Image Attachments* on, the image attachments of an MKV, and rewrites the file in its own container. Fonts and other attachments stay.

## How it works

<!-- task:summary c4b90b07 -->

1. It skips a file that is not an MKV, MP4, M4V, or MOV.
2. It looks in the library's MediaInfo, or reads the file when the scan has none, for a sign of an image: a video track in a still image format, a cover, or, with the option on, an attachment.
3. It reads the file's current tracks: an MKV with mkvmerge, which also lists its attachments, and any other file with FFprobe. A video track counts as an image when its format is a still image format, such as JPEG, PNG, or BMP, or when FFprobe marks it as an attached picture.
4. It skips the file when no real video track would remain.
5. It rewrites the file without those tracks and attachments: an MKV with mkvmerge, any other with FFmpeg, each in its own container. Unless *Finished Output* is *Always Wait*, the new file takes the old one's place and the old one goes to the trash.

The task monitor reports "Removed 1 image track and 1 image attachment", with a tag for each.

### Undo

With *Finished Output* at *Always Wait*, the new file waits in [Staged Files](/manual/tasks/staged-files), and *Reject* moves it to the trash.

Once installed, the old file is in [the trash](/manual/tasks/trash) with its images. Its [File History](/manual/tasks/file-history) shows the change, and *Restore* on the old version puts it back.

## What it needs

<!-- task:needs c4b90b07 -->

An MKV needs {setting:tools.mkvmerge_path}. An MP4, M4V, or MOV needs {setting:tools.ffprobe_path} to find the images and {setting:tools.ffmpeg_path} to remove them. Its track titles are read with {setting:tools.mediainfo_path}, so the new file keeps them.

A run on a library or a folder looks in the library database for MKV, MP4, M4V, and MOV files whose MediaInfo shows a sign of an image, as in step 2. A video copied in since the last scan is found only by a run that reads the disk: one that names the file, one a trigger or an API call starts, or one with *File List Source* set to *Disk*.

## Options

<!-- task:options c4b90b07 -->

### Remove Image Attachments

An MKV can carry files as attachments, such as a cover picture, and the fonts its ASS subtitles use. When the option is on, every attachment whose type is an image goes. Fonts and any attachment of another type stay, so the subtitles still look as they did. An MP4 has no attachments, so the option changes nothing there.

## What it skips

<!-- task:skips c4b90b07 -->

*Remove Image Attachments* applies to MKV files only, so an MP4 with no image track reads as having none to remove, whatever the option says.

## What overrides it

<!-- task:overrides c4b90b07 -->

## Pitfalls and quirks

### A music video or an audio file with a cover is skipped

A file whose only video track is its cover holds no real video, so removing the cover would leave none, and the task skips it with "No real video track would remain". An MP3 or FLAC is not listed at all, because the task's *Required Extensions* name only video files.

### Motion JPEG video counts as an image

A video in Motion JPEG, as old cameras record, has the same format name as a still JPEG, so the task reads it as an image. When it is the file's only video, the file is skipped as having no real video.

### The media server may keep showing the old poster

Removing the cover from the file does not change the artwork a media server already stored. Refresh the item's metadata in the media server, or turn on *Ask Connections to Rescan* for the run.

## Examples

An MKV with a poster stored as a second video track and a cover image attachment, with *Remove Image Attachments* on.

```text title="Before"
Track 0  Video       HEVC    1920x1080
Track 1  Video       MJPEG   Still image
Track 2  Audio       AAC     English
Attachment 1         cover.jpg    image/jpeg
Attachment 2         Arial.ttf    font/ttf
```

```text title="After"
Removed 1 image track and 1 image attachment
Removed: Track 1, MJPEG, cover.jpg

Track 0  Video       HEVC    1920x1080
Track 1  Audio       AAC     English
Attachment 1         Arial.ttf    font/ttf
```
