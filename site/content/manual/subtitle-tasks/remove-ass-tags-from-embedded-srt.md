---
title: Remove ASS Tags from Embedded SRT
description: Remove ASS Tags from Embedded SRT strips the ASS override tags a player shows as text from the SRT tracks inside an MKV, keeping italics, bold, and underline, and puts each track back where it was.
order: 9
covers:
  - task:f57a4307
  - src/Tasks/User/Subtitles/RemoveAssTagsFromEmbeddedSrt.php
help:
  - task:f57a4307
---

## When to use it

Reach for it when the SRT subtitles inside a video show `{\an8}` or `{\fnArial}` on screen. It removes the tags as {task:49f1f2b8} does with *Keep Position Tags* off, whose page explains the conversion, so it removes the position tags too, and it writes the tracks back into the video in one pass.

## What it does

The same tags {task:49f1f2b8} removes from a file reach the SRT tracks inside a video, most often when a release muxed an ASS-to-SRT conversion as it came. A player that shows the tags as text shows them from the track too. The task takes each SRT track out, removes its tags, and puts it back in its own position with its own name, language, and flags.

## How it works

<!-- task:summary f57a4307 -->

1. It looks in the library database for MKV files with an SRT track. A run whose file types include MP4 also takes an MP4's timed text track, and [What overrides it](#what-overrides-it) says why the file types start at MKV alone.
2. It reads the video's subtitle tracks and keeps the ones the *Tracks* options select. A Matroska file is read with mkvmerge. An MP4 is read from FFprobe's subtitle streams, with the track names from the stored media information.
3. It extracts each selected SRT track and converts its tags. A track that holds no tag stays as it is.
4. It writes every changed track back in one pass and checks the new video before it goes further. When no track changes, the video is not rewritten, and it is left with "No ASS tags".
5. It keeps the original video and installs the new one in its place, or holds it in *Staged Files*.

The task monitor's line says "Removed ASS tags", with rows that count each kind of tag.

### Undo

With *Finished Output* at *Always Wait*, the new video waits in [Staged Files](/manual/tasks/staged-files), and the original stays in place and in use. *Accept* installs it, and *Reject* moves it to the trash, so nothing has changed.

Unless *Finished Output* is *Always Wait*, the original video moves to [the trash](/manual/tasks/trash) and the new one takes its path. [File History](/manual/tasks/file-history) records the new video as the next version, and *Restore* there, or *Restore Original* in the run's task monitor, puts the original back while the trash keeps it.

## What it needs

<!-- task:needs f57a4307 -->

It needs mkvmerge and mkvextract for a Matroska file. A run that reads the library database needs the media information a library scan reads.

## Options

<!-- task:options f57a4307 -->

The *Tracks* options choose which SRT tracks of a video are read. Left blank, every SRT track is. The run panel warns that lines placed on screen move to the bottom.

## What it skips

<!-- task:skips f57a4307 -->

A video left with a reason keeps every track as it was.

## What overrides it

<!-- task:overrides f57a4307 -->

The run's file types start at MKV alone, because writing an MP4's text track consumes the ASS tags in a way the task does not control. *Skip Files in Use* starts on, because the task rewrites the whole video.

## Pitfalls and quirks

### Media information older than the file skips an MP4

An MP4's tracks are numbered from FFprobe's subtitle streams and named from the stored media information. When the file changed after that information was read, as a share can show for a minute after a write, the video is skipped with "The stored media information is older than the file", because the stored tracks may not be the file's. A later run reads it again.

### The pitfalls of the file task apply here

A line at the top moves to the bottom, and cues that showed together become one, as [Remove ASS Tags from SRT Files](/manual/subtitle-tasks/remove-ass-tags-from-srt-files#pitfalls-and-quirks) explains.

### The whole video is written again

Changing one track means writing the whole video: the task needs room for a second copy, and the original then takes the same room in the trash. Every other track is copied as it is.

## Examples

### A track with tags

`Show - S01E01.mkv` holds an English SRT track with the three cues of [the example of Remove ASS Tags from SRT Files](/manual/subtitle-tasks/remove-ass-tags-from-srt-files#tags-a-player-shows-as-text), and a PGS track. The SRT track comes out as shown there, in the same position, and the PGS track is copied as it is. The task monitor's line says "Removed ASS tags".

### A video with ASS tracks only

A video whose subtitles are an ASS track and a PGS track has no SRT track to read. It is left with "No SRT subtitle track", and the video is not rewritten.
