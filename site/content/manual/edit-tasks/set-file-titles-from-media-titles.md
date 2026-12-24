---
title: Set File Titles from Media Titles
description: Set File Titles from Media Titles sets the title stored inside each video file to the episode or movie title Tabularr holds, or clears it, so a player that shows the stored title shows the right one.
order: 19
covers:
  - task:49e33208
  - src/Tasks/User/Convert/SetFileTitlesFromMediaTitles.php
  - src/Tasks/TrackEdit/TrackPropertyRecorder.php
help:
  - task:49e33208
---

## When to use it

Reach for it when a player shows a release name, such as "Movie.2020.1080p.BluRay.x264-GRP", where the film's or the episode's title belongs. A video file can store a title of its own, and some players, such as VLC and Kodi, show it in place of the title your library holds. The task sets that stored title to the episode or movie title Tabularr holds, or clears it, as you choose.

## What it does

The title stored in a file is a line of text in its header, which a release group often fills with its release name. The task replaces it with the title from the library: an episode's title, such as "Pilot", or a movie's title, such as "Heat". A file of two episodes takes both titles, joined as Sonarr joins them, such as "Part One + Part Two". With *File Title* set to *No Title*, it removes the stored title instead, so a player shows the file name or a title of its own.

## How it works

<!-- task:summary 49e33208 -->

1. It reads the episode or movie title of each file from the library. A file no library holds, a file of a music library, and an episode no scan matched keep their title, and their rows say so.
2. A film's extra, such as a trailer, and a disc's own files keep their title, because the film's title is not theirs.
3. A title whose only match is one that TMDB or TVDB found by searching its name keeps its stored title until you confirm the match in the *Metadata Matches* dialog, because the title may be a wrong guess.
4. It reads the title the file stores from its media information. A file that already has the title is left with "The file already has this title".
5. For an MKV, it writes the title into the file's header with mkvpropedit, where the file stands, or deletes it for *No Title*.
6. For an MP4, an M4V, or a MOV, it writes a new file with FFmpeg that copies every track and carries the new title, and installs it in the original's place, unless *Finished Output* is *Always Wait*.

The task monitor's line says "Set the file title to Pilot", with a *Replaced* tag that shows the title it had.

### Undo

An MKV is edited where it stands, right away and whatever *Finished Output* says, so [the trash](/manual/tasks/trash) keeps no copy of it. The run stores the title it changed, and *Restore* on the old version in [File History](/manual/tasks/file-history) writes it back with mkvpropedit.

With *Finished Output* at *Always Wait*, a new MP4, M4V, or MOV waits in [Staged Files](/manual/tasks/staged-files), and the original stays in place and in use until you accept it. *Reject* moves the new file to the trash.

Once the new file is installed, the original is in the trash and the new file has its path, and *Restore* in *File History* puts the original back while the trash keeps it.

## What it needs

<!-- task:needs 49e33208 -->

It needs a library scan to have matched each file to its episode or movie.

## Options

<!-- task:options 49e33208 -->

### File Title

*Episode or Movie Title* writes the title the library holds. *No Title* removes the stored title from every file of the run, episodes and movies alike.

### Episode Title Form

*Episode Title* writes the episode's title alone, such as "Pilot". *Series, Number, and Episode Title* writes "Breaking Bad - S01E01 - Pilot", which reads well in a player that shows the stored title with no series name around it. It sits in the *Advanced* section. For a file of several episodes the number names each of them, such as S01E01-E02 for two in a row and "S01E04, E06" for two that are not.

### Add Movie Years

The option is off by default and sits in the *Advanced* section. Turned on, a movie title is written as "Heat (1995)".

## What it skips

<!-- task:skips 49e33208 -->

A file skipped with a reason keeps its stored title.

## What overrides it

<!-- task:overrides 49e33208 -->

## Pitfalls and quirks

### A media server shows its own title

A media server usually shows the title its own metadata holds, so the stored title matters most in a player that opens the file itself, such as VLC.

Turn on *Ask Connections to Rescan* for the run, so Plex, Jellyfin, and Emby read the file again without waiting for their own scan.

### A title with characters a file name cannot hold

The stored title keeps characters a file name cannot, such as a colon or a question mark, so "Star Trek: Picard" stays as it is.

## Examples

### Episodes with release names

| File | Stored title before | After, with the defaults |
|---|---|---|
| `Breaking Bad - S01E01 - Pilot.mkv` | `Breaking.Bad.S01E01.720p.BluRay.x264-GRP` | `Pilot` |
| `Breaking Bad - S01E02 - Cat's in the Bag.mp4` | no title | `Cat's in the Bag...` |
| `Breaking Bad - S01E03.mkv`, matched to no episode | `S01E03` | Keeps its title, with "Tabularr holds no episode or movie title for this file" |
