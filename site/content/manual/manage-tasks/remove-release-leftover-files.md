---
title: Remove Release Leftover Files
description: Remove Release Leftover Files moves the files a release brought that no player or media manager reads, such as .txt, .url, and .exe files and sample videos, to the trash.
order: 18
covers:
  - task:c68ca265
  - src/Tasks/User/Manage/RemoveReleaseLeftoverFiles.php
  - src/Library/Files/SampleVideoFacts.php
help:
  - task:c68ca265
---

## When to use it

Use it when your library holds the extra files a release came with, such as a `Downloaded from…` link, a `.txt` note, a program, a checksum file, or a sample video, and you want them gone. Your download client, Sonarr, and Radarr decide which files come into your library, so with them set up well there is little for this task to find. Run it yourself, after a dry run.

## What it does

A release often brings more than its video: notes, links to the site it came from, `.exe` and `.lnk` files that are never safe to open, `.sfv`, `.md5`, and `.par2` files that check or repair a download, and a short sample of the video. Nothing that plays your library reads them. The task moves them to the trash, where they wait until the trash is emptied and can be restored.

It never moves a file that Plex, Jellyfin, Emby, Kodi, Sonarr, Radarr, Lidarr, or Bazarr reads: an NFO file, a subtitle, a picture, an audio file such as a theme song, a disc image, a playlist, a cue sheet, or a `.plexmatch`, `.plexignore`, or `.ignore` file. It leaves a file named after a video or an audio file beside it too, because Plex and Jellyfin read a track's lyrics from a `.txt` of the track's name.

<!-- fold What is a sample? -->
A sample is a minute or two cut from a release's video, so you can check its picture before you download the whole thing. Its name usually ends with the word `sample`, or it sits in a folder named `Sample`. Sonarr and Radarr do not import it, and Plex and Jellyfin do not show it, so once the release is in your library it is only taking space.
<!-- /fold -->

## How it works

<!-- task:summary c68ca265 -->

1. It looks at the files of the kinds *Required Extensions* names, which are the text, link, program, download, checksum, and repair files above, and every video.
2. A video counts only when it is a sample: its name starts or ends with the word sample, such as `sample-movie.mkv` or `Movie.2020.1080p-GROUP.sample.mkv`, or it sits in a `Sample` or `Samples` folder inside its title folder. Every other video is left out before the run counts its files.
3. A sample goes only when the library holds its length from MediaInfo, the length is no longer than *Longest Sample*, and no Sonarr, Radarr, Lidarr, Plex, Jellyfin, or Emby lists the file as one of its own.
4. Every other file goes unless it is a kind a player or media manager reads, or is named after a video or an audio file beside it.
5. It moves each file to the trash and records the move in the file's history, and removes a `Sample` folder it emptied. It asks no connection to rescan, because none of them lists what it moves.

A dry run lists every file it would move, with a check box beside each. Uncheck a file you want to keep, and *Run for Real* leaves it where it is.

### Undo

*Restore* on {page:Settings.Trash}, or on the file's version in its [File History](../tasks/file-history.md), brings the file back from [the trash](../tasks/trash.md) to its old path.

## What it needs

<!-- task:needs c68ca265 -->

It needs a trash for the library: the library's own `.trash` folder, or the folder {setting:trash_dir} names. A sample needs its MediaInfo, which a library scan reads.

## Options

<!-- task:options c68ca265 -->

### Longest Sample

A sample runs a minute or two. A video named or filed as a sample that runs longer is left, so an episode titled "The Sample" stays even in a series no Sonarr manages.

### The kinds of file it moves

*Required Extensions*, under the run options, names them. Take a kind out of the list to keep those files, or add one, such as `html` for the web pages some releases bring. A kind a player or a media manager reads stays whatever the list says, and so does a video that is not a sample.

## What it skips

<!-- task:skips c68ca265 -->

## What overrides it

<!-- task:overrides c68ca265 -->

*Skip Processed Files* starts off. A kind of file that {page:Settings.Scanning} keeps out of the library is found only when *File List Source* walks the folders. {setting:library_read_only} refuses the run while the library is read only, and a [safety policy](../settings/title-tags.md#safety-policies) keeps the files of the titles it protects.

## Pitfalls and quirks

### It never runs on a schedule

A schedule and a trigger cannot start it, because it moves files by their names alone, and a person looks at what a dry run finds before they go. Start it from *Run Task*.

### A sample stays with the reason "The video's length is not read yet"

The library has no MediaInfo for the video, as when *Read MediaInfo in Library Scans* is off. Run {task:a3596770} on its folder, then run this task again.

### A `.txt` file stays

A text file named after a video or a song beside it stays, because a player may read it as lyrics. Move it to the trash from the *Media Table* if you do not want it.

## Examples

A run on the movie folder `/movies/Heat (1995)`, with every option at its default.

| File | What happens |
|---|---|
| `Heat (1995) Bluray-1080p.mkv` | Stays, because it is not a sample |
| `Heat (1995).nfo` | Stays, because Kodi, Jellyfin, and Radarr read NFO files |
| `poster.jpg` | Stays, because media servers read pictures |
| `Heat (1995) Bluray-1080p.en.srt` | Stays, because players read subtitles |
| `Sample/heat.1995.1080p.bluray-group-sample.mkv`, 58 seconds long | Moved to the trash |
| `Downloaded From example.url` | Moved to the trash |
| `RARBG.txt` | Moved to the trash |
| `heat.1995.1080p.bluray-group.sfv` | Moved to the trash |
