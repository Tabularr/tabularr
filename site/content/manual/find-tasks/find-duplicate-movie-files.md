---
title: Find Duplicate Movie Files
description: Find Duplicate Movie Files lists the movie files whose film another video file holds too, in the same edition, resolution, and dynamic range, and tells editions and versions kept on purpose apart from duplicates.
order: 22
covers:
  - task:b54ea11e
  - src/Tasks/User/Find/FindDuplicateMovieFiles.php
help:
  - task:b54ea11e
---

## When to use it

Use it to find the copies of a film that take disk space for nothing, such as the old file an upgrade left behind under another name in the film's folder.

## What it does

The task lists every movie file whose film another video file in the film's folder holds too, in the same edition, at the same resolution, and in the same dynamic range. A director's cut beside the theatrical cut is another edition, and a 4K copy beside a 1080p one is a version, so neither is listed.

<!-- fold What tells an edition, a version, and a duplicate apart? -->

An edition is another cut of the film, such as a director's cut or an extended edition, which is a different film to watch. A version is the same cut in another picture, such as 4K HDR for the television and 1080p for a phone. Plex, Jellyfin, and Emby can show both as choices of one film. A duplicate is a copy nobody needs: the same cut in the same picture twice.

<!-- /fold -->

## How it works

<!-- task:summary b54ea11e -->

1. It asks the library for the video files of a film that another live video file of the same film holds too, at the same part. A film's extras, such as trailers and featurettes, are never compared. A run that names files checks those files instead.
2. A file in a library that is not a movie library is left alone, and a film's extra is skipped.
3. A release's sample is never a copy of the film. A video counts as a sample by the rule {task:c68ca265} uses: its name starts or ends with the word sample, or it is in a `Sample` folder, it runs no longer than five minutes, and no Sonarr, Radarr, Lidarr, Plex, Jellyfin, or Emby lists it. A sample is listed under *Samples*, and a run of the sample itself says it is a release's sample.
4. While *Compare Across Editions* is off, another file of another edition is set apart under *Other editions*. The edition comes from the file name, such as `{edition-Director's Cut}` or `Extended Edition`, from Radarr, or from a media server.
5. It reads the picture of the file and of each other file from the library's media information, or with MediaInfo when the library has none: the resolution, such as 1080p, and the dynamic range, such as SDR or HDR10.
6. Another file at another resolution is a version while *Compare Across Resolutions* is off, and another file in another dynamic range is a version while *Compare Across Dynamic Ranges* is off. Any other file is a duplicate.
7. A file with a duplicate is listed as *Duplicate*, with the duplicates under *Duplicates*. A file whose other files are all other editions or versions is listed as *No duplicate*.

Each file of a pair is listed, so you can choose which of the two to keep. The results add the columns *Duplicate Files* and *Picture*.

### Undo

It changes no file, so there is nothing to undo.

## What it needs

<!-- task:needs b54ea11e -->

The films come from the library scan, and the pictures from the media information it reads, which {task:3dd385ff} reads again.

## Options

<!-- task:options b54ea11e -->

All three options are off by default, so a run lists only the copies of the same cut in the same picture. Turn *Compare Across Editions* on when the edition names in your file names are not to be trusted, as when a release named itself Remastered.

## What it skips

<!-- task:skips b54ea11e -->

## What overrides it

<!-- task:overrides b54ea11e -->

## Pitfalls and quirks

### An extra the library does not know as one

The library knows a film's extras by the names Plex reads, such as a `-trailer` ending or a `Featurettes` folder. A bonus video in the film's folder under another name counts as a file of the film, so the task compares it with the film. Its picture is often smaller, which makes it a version, but one at the film's resolution is listed as a duplicate. Rename it as Plex names extras, and the next library scan knows it as one.

### The parts of one film

A film stored as two parts, such as `cd1` and `cd2`, is one film in two pieces, so the parts are never duplicates of each other. Each part is compared only with the other files of the same part.

### A file whose picture cannot be read

A file with no video stream that MediaInfo can read cannot be compared. When no other file of the film is a duplicate, the file is skipped as "Another file of this film could not be compared", and the task monitor lists it under *Blocked*.

## Examples

At the default options.

| Files in `Film (2010)` | Result for the first file | Its line in the task monitor |
|---|---|---|
| `Film (2010).mkv` 1080p SDR, `Film (2010).mp4` 1080p SDR | *Duplicate* | 1 other file also holds this film at 1080p SDR |
| `Film (2010).mkv`, `Film (2010) {edition-Director's Cut}.mkv`, both 1080p SDR | *No duplicate* | Every other file of this film is another edition or a version |
