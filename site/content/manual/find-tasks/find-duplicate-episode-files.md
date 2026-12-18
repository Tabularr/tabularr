---
title: Find Duplicate Episode Files
description: Find Duplicate Episode Files lists the episode files whose episode another video file holds too, at the same resolution and dynamic range, and tells a version kept on purpose apart from a duplicate.
order: 21
covers:
  - task:b055f6c7
  - src/Tasks/User/Find/FindDuplicateEpisodeFiles.php
  - src/Tasks/User/Find/AbstractDuplicateVideoFinder.php
  - src/Library/Files/VideoCopyRepository.php
help:
  - task:b055f6c7
---

## When to use it

Use it to find the copies of an episode that take disk space for nothing, such as the old file an upgrade left behind under another name, or the same episode downloaded twice into two folders of the series.

## What it does

The task lists every episode file whose episode another video file holds too, at the same resolution and in the same dynamic range. A second file you keep on purpose, such as a 4K copy beside a 1080p one, is a version and is not listed.

<!-- fold What tells a version from a duplicate? -->

Plex, Jellyfin, and Emby can show two files of one episode as two versions of it, and a player then lets you choose. People keep a 4K HDR copy for the television and a 1080p copy for a phone or a slow connection. A duplicate is a copy nobody needs: two files of the same picture, where one is enough. Plex shows any two files of one episode as versions, a forgotten copy included, so what a media server shows cannot tell the two apart. This task tells them apart by their pictures.

<!-- /fold -->

## How it works

<!-- task:summary b055f6c7 -->

1. It asks the library for the video files of an episode that another live video file holds too, at the same part. A file of several episodes, such as `S01E01-E02`, is compared with every file of each of its episodes. A run that names files checks those files instead.
2. A file in a library that is not a series library is left alone, and a file the library placed on no episode is skipped.
3. A release's sample is never a copy of the episode. A video counts as a sample by the rule {task:c68ca265} uses: its name starts or ends with the word sample, or it is in a `Sample` folder, it runs no longer than five minutes, and no Sonarr, Radarr, Lidarr, Plex, Jellyfin, or Emby lists it. A sample is listed under *Samples*, and a run of the sample itself says it is a release's sample.
4. It reads the picture of the file and of each other file from the library's media information, or with MediaInfo when the library has none: the resolution, such as 1080p, and the dynamic range, such as SDR or HDR10.
5. Another file at another resolution is a version while *Compare Across Resolutions* is off, and another file in another dynamic range is a version while *Compare Across Dynamic Ranges* is off. Any other file is a duplicate.
6. A file with a duplicate is listed as *Duplicate*, with the duplicates under *Duplicates* and the versions under *Versions*. A file whose other files are all versions is listed as *No duplicate*.

Each file of a pair is listed, so you can choose which of the two to keep. The results add the columns *Duplicate Files* and *Picture*.

### Undo

It changes no file, so there is nothing to undo.

## What it needs

<!-- task:needs b055f6c7 -->

The episodes come from the library scan, and the pictures from the media information it reads, which {task:3dd385ff} reads again.

## Options

<!-- task:options b055f6c7 -->

Both options are off by default, so a run lists only the copies of the same picture. Turn one on to list the copies at another resolution or in another dynamic range as duplicates too, as when you keep one file of each episode and want to find the rest.

## What it skips

<!-- task:skips b055f6c7 -->

## What overrides it

<!-- task:overrides b055f6c7 -->

## Pitfalls and quirks

### The parts of one episode

An episode stored as two parts, such as `cd1` and `cd2`, is one episode in two pieces, so the parts are never duplicates of each other. Each part is compared only with the other files of the same part.

### A file whose picture cannot be read

A file with no video stream that MediaInfo can read cannot be compared. When no other file of the episode is a duplicate, the file is skipped as "Another file of this episode could not be compared", and the task monitor lists it under *Blocked*, with the file it could not compare under *Not compared*.

### A copy outside the library

The task compares only the files the library holds. A copy in a folder no library covers, or in the trash, is never compared. {task:15b5854f} lists the episode files that Sonarr does not track, which often are the same leftovers.

## Examples

At the default options.

| Files of S01E01 | Result for the first file | Its line in the task monitor |
|---|---|---|
| `Show - S01E01.mkv` 1080p SDR, `Show - S01E01.mp4` 1080p SDR | *Duplicate* | 1 other file also holds this episode at 1080p SDR |
| `Show - S01E01 - 2160p.mkv` 4K HDR10, `Show - S01E01 - 1080p.mkv` 1080p SDR | *No duplicate* | Every other file of this episode is a version at another resolution or dynamic range |
