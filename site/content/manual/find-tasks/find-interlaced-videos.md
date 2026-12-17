---
title: Find Interlaced Videos
description: Find Interlaced Videos reads each video's stored media information and lists the videos that MediaInfo reads as interlaced, or as mixed.
order: 20
covers:
  - task:f75a07c5
  - src/Tasks/User/Find/FindInterlacedVideos.php
help:
  - task:f75a07c5
---

## When to use it

Use it when a video shows thin horizontal lines, called combing, on the edges of anything that moves. That happens when an interlaced video plays on a player or a screen that does not deinterlace it. Recordings from television and many DVDs are interlaced.

## What it does

The task lists the videos whose picture MediaInfo reads as interlaced, so you can find the ones to deinterlace or replace.

<!-- fold What is an interlaced video? -->

A progressive video stores each frame as one whole picture. An interlaced video stores each frame as two half pictures, called fields: one with the odd lines and one with the even lines, taken a moment apart. A television of the old kind drew the two fields one after the other. A computer, a phone, or a modern television draws whole frames, so it has to join the fields again, which is called deinterlacing. A player that does it poorly, or not at all, shows combing.

<!-- /fold -->

## How it works

<!-- task:summary f75a07c5 -->

1. It asks the library for the videos with a video track whose scan type is interlaced, MBAFF, PAFF, or mixed while *Include Mixed Videos* is on. A video no scan has read yet is missed, unless the run reads the disk: a run a trigger starts, or one with *File List Source* set to *Disk*. A run that names files checks those files instead.
2. It reads the file's media information from the library, or with MediaInfo when the library has none, and takes the main video stream, the picture you watch. A cover image stored as a video track is never the main stream.
3. A video MediaInfo reads as interlaced, MBAFF, or PAFF is listed as *Interlaced*, and so is a video read as mixed while *Include Mixed Videos* is on. MBAFF and PAFF are the two ways H.264 stores interlaced fields. The report names the scan type and, when MediaInfo gives it, the order of the fields.
4. A video read as progressive is listed as *Progressive*.

The results add the columns *Scan Type* and *Field Order*.

### Undo

It changes no file, so there is nothing to undo.

## What it needs

<!-- task:needs f75a07c5 -->

The scan type comes from the media information a library scan reads, and {task:3dd385ff} reads it again. A file the library holds none for is read with MediaInfo during the run.

## Options

<!-- task:options f75a07c5 -->

### Include Mixed Videos

A mixed video is partly interlaced and partly progressive, as a television recording often is when a film and the advertisements around it were made differently. It is on by default, because a player has to deinterlace the interlaced parts of a mixed video too. Turn it off to list only the videos that are interlaced throughout.

## What it skips

<!-- task:skips f75a07c5 -->

## What overrides it

<!-- task:overrides f75a07c5 -->

## Pitfalls and quirks

### A video with no scan type

MediaInfo does not give every codec a scan type. AV1, VP9, and VP8 have no interlaced form, so a video in one of them is listed as *Progressive*. MediaInfo gives no HEVC video a scan type, an HEVC coded as interlaced fields included, and FFmpeg's FFprobe cannot tell either. A run that names an HEVC file skips it as "MediaInfo gives the video no scan type", and the task monitor lists it under *Blocked*, because nobody knows whether it is interlaced. A run over a library cannot find HEVC videos, because the library holds no scan type to find them by, so its closing line on the {page:Tasks} says how many it did not check, such as "3 HEVC videos were not checked, because MediaInfo does not say whether an HEVC video is interlaced."

## Examples

| File | Video | Result | Its line in the task monitor |
|---|---|---|---|
| `Show - S01E01.ts` | 1080i H.264, top field first | *Interlaced* | MediaInfo reads the video as interlaced |
| `Show - S01E02.mkv` | 1080p H.264 | *Progressive* | MediaInfo reads the video as progressive |
| `News (2009).mpg` | 480i MPEG-2, partly progressive | *Interlaced* | MediaInfo reads the video as mixed, partly interlaced and partly progressive |
