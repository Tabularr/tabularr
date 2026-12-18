---
title: Rebuild Track Size Metadata
description: Rebuild Track Size Metadata finds files whose track sizes do not add up to the file's size, and writes the sizes again, in place with mkvpropedit or by rebuilding the container.
order: 17
covers:
  - task:aaaae92c
  - src/Tasks/User/Fix/RebuildTrackSizeMetadata.php
  - src/MediaProcessing/Metadata/Analyzers/MediaInfoAnalyzer.php
help:
  - task:aaaae92c
---

## When to use it

Reach for it when MediaInfo shows a bitrate or a stream size for a track that cannot be right, such as a 4 GB film whose video track claims 200 MB, or a media server shows a bitrate far from the file's.

## What it does

An MKV records each track's size and bitrate in statistics that mkvmerge writes. A program that edits the file without writing them again, or a muxer that never wrote them, leaves sizes that no longer match the file. MediaInfo then reports wrong sizes and bitrates, and so does anything that reads them.

The task adds up the sizes MediaInfo reports for the file and its tracks and compares the sum with the file's size on disk. When they differ by more than *Stream Size Tolerance*, it writes the statistics again.

## How it works

<!-- task:summary aaaae92c -->

1. It reads the track sizes from MediaInfo, from the library or from the file itself, and the file's size from the disk.
2. A file whose sizes add up to within *Stream Size Tolerance* of the file's size is left as it was. A file with no video size recorded always counts as wrong, and so does an MKV whose statistics tags another program wrote, whatever its sizes add up to, because FFmpeg, HandBrake, Tdarr, and Unmanic keep the tags of the file they made it from. Tabularr reads which program wrote an MKV's tags with ffprobe when it reads the file's MediaInfo, and tags that mkvpropedit or the program that wrote the file wrote are the file's own. FFmpeg keeps the tags mkvpropedit wrote into a file it encodes, the name of mkvpropedit included, so an MKV that a program other than mkvmerge wrote counts as wrong as well when the video bitrate its tags give lies more than a tenth away from the file's overall bitrate less its audio.
3. With *Rebuild File Container* off, the default, it skips a file that is not an MKV. On an MKV, mkvpropedit counts each track and writes its statistics into the file where it stands, and the task reads the sizes again to check them.
4. With *Rebuild File Container* on, it remuxes the file in its own container. An MKV goes through mkvmerge first, and through FFmpeg when mkvmerge's result is still wrong. Any other file goes through FFmpeg. The first result whose sizes add up is installed.
5. Unless *Finished Output* is *Always Wait*, a remuxed file takes the old one's place, and the old one goes to the trash.

The task monitor reports "Rebuilt the track sizes with mkvpropedit" or "Rebuilt the track sizes by remuxing".

### Undo

With *Rebuild File Container* on and *Finished Output* at *Always Wait*, the new file waits in [Staged Files](/manual/tasks/staged-files), and *Reject* moves it to the trash. Once installed, the old file is in [the trash](/manual/tasks/trash). Its [File History](/manual/tasks/file-history) shows the change, and *Restore* on the old version puts it back.

An mkvpropedit repair keeps no copy. It changes the file at once, whatever *Finished Output* says, and nothing goes to *Staged Files* or the trash. The statistics it writes describe the file as it is, so there is nothing to take back. [File History](/manual/tasks/file-history) shows no *Restore* on the version it replaced, and reads *No copy was kept*.

## What it needs

<!-- task:needs aaaae92c -->

An in-place repair needs {setting:tools.mkvpropedit_path}. A rebuild of an MKV needs {setting:tools.mkvmerge_path} and, when mkvmerge's result is still wrong, {setting:tools.ffmpeg_path}. A rebuild of any other file needs FFmpeg. The checks after a repair read the file with the MediaInfo program, so {setting:tools.mediainfo_path} has to work as well.

A run on a library or a folder looks in the library database for files whose track sizes, as the last scan read them, fall outside *Stream Size Tolerance* of the file's size, for MKV files whose statistics tags another program wrote, for MKV files that a program other than mkvmerge wrote whose video bitrate from their tags lies far from the file's, and for files whose video bitrate Tabularr is working out again after an update. A video copied in or changed since the last scan is found only by a run that reads the disk: one that names the file, one a trigger or an API call starts, or one with *File List Source* set to *Disk*.

## Options

<!-- task:options aaaae92c -->

### Stream Size Tolerance

The sizes count as wrong when their sum falls short of the file's size, or goes over it, by more than this share. The sum includes the size MediaInfo gives the container itself, so a file whose statistics are right adds up to almost exactly its size.

### Rebuild File Container

When the option is off, an MKV is repaired in place, which is fast and leaves every byte of the picture and sound where it was. When it is on, the file is rewritten, which takes as long as copying it, and is the only repair for an MP4 or another container.

## What it skips

<!-- task:skips aaaae92c -->

## What overrides it

<!-- task:overrides aaaae92c -->

Turn on *Ask Connections to Rescan* for the run, so Sonarr, Radarr, and the media servers read the new sizes.

{setting:tasks.hard_link_policy} decides what an in-place repair does to a file with other hard links, such as one a download client still seeds. *Edit a Copy*, the default, gives the file a name of its own first, so the other names keep the old statistics.

## Pitfalls and quirks

### An in-place repair does not wait for Accept

mkvpropedit writes into the file where it stands, whatever *Finished Output* says, and keeps no copy in the trash. Run a dry run first to see which files a run would change.

### PGS subtitles count half

The check counts a zlib-compressed PGS subtitle track at half the size MediaInfo reports for it. A file with large PGS tracks can therefore read as wrong, or as right, by the size of those tracks.

## Examples

An MKV whose video track was replaced by a program that kept the old statistics, at the defaults.

```text title="Before"
File size           4.2 GB
Video stream size   1.1 GB
Audio stream size   640 MB
```

```text title="After"
Rebuilt the track sizes with mkvpropedit

File size           4.2 GB
Video stream size   3.5 GB
Audio stream size   640 MB
```
