---
title: Name Tracks from MediaInfo
description: Name Tracks from MediaInfo titles the audio and subtitle tracks of a video from what MediaInfo reads of them, such as English 5.1 DTS-HD MA and English SDH, so a player's menus show plain, matching names.
order: 18
covers:
  - task:3294319a
  - src/Tasks/User/Convert/NameTracksFromMediaInfo.php
  - src/Tasks/TrackEdit/TrackPropertyRecorder.php
help:
  - task:3294319a
---

## When to use it

Reach for it when a player's audio or subtitle menu shows titles that say nothing, such as "Track 2", a release group's name, or no title at all, and you want every file to show the same kind of title. The task titles each track from what MediaInfo reads of it, such as "English 5.1 DTS-HD MA" for an audio track and "English SDH" for a subtitle, from a template you can change. An MKV is edited where it stands, so even a large file changes in a moment.

## What it does

A player shows a track's title in its menus, and falls back to the language alone when a track has none. Titles written by hand or by a release group read differently from file to file. The task writes each title from the track itself: its language, its channels, its format, and the words of its flags, such as `SDH`, `Forced`, and `Commentary`. The templates take the same tokens as the title formats of [Edit Tracks](/manual/edit-tasks/edit-tracks), so a template reads alike in both.

## How it works

<!-- task:summary 3294319a -->

1. It reads each video's tracks from the library's media information, or from the file when the scan has none. With an audio template that names the format, a file whose *Detailed MediaInfo* is not read yet waits for it, because a fast read can give DTS for a DTS-HD Master Audio track.
2. For each track whose kind has a template, it fills in the template. A template that leaves nothing keeps the track's title. The words of `{properties}` come from the track's flags, which the task reads from an MKV itself when MediaInfo cannot read them, as MediaInfo before version 26.05 cannot. A commentary, an audio description, an SDH subtitle, or a forced track that only its old title names, such as one titled "(forced)" or "Signs", keeps its word in the new title, although the task sets no flag.
3. With *Tracks to Title* set to *Tracks with No Title*, a track that has a title keeps it.
4. A video whose tracks already have the titles their templates give is left with "Every track already has its title".
5. For an MKV, it writes the new titles into the file's header with mkvpropedit, where the file stands.
6. For an MP4, an M4V, or a MOV, it writes a new file with FFmpeg that copies every track and carries the new titles, and installs it in the original's place, unless *Finished Output* is *Always Wait*.

The task monitor's line says "Titled 3 tracks", with a tag for each track that shows its title before and after, such as "Audio 1: no title → English 5.1 DTS-HD MA".

### Undo

An MKV is edited where it stands, right away and whatever *Finished Output* says, so [the trash](/manual/tasks/trash) keeps no copy of it. The run stores the titles it changed, and *Restore* on the old version in [File History](/manual/tasks/file-history) writes them back with mkvpropedit.

With *Finished Output* at *Always Wait*, a new MP4, M4V, or MOV waits in [Staged Files](/manual/tasks/staged-files), and the original stays in place and in use until you accept it. *Reject* moves the new file to the trash.

Once the new file is installed, the original is in the trash and the new file has its path, and *Restore* in *File History* puts the original back while the trash keeps it.

## What it needs

<!-- task:needs 3294319a -->

It titles tracks from the media information a library scan reads, so a file the scan has not read yet is read first.

## Options

<!-- task:options 3294319a -->

### The three templates

*Audio Track Title*, *Subtitle Track Title*, and *Video Track Title* each title one kind of track. A token in braces is filled in from the track, and the text around it stays. `{a|b}` takes the first of the two that is not empty. A template left blank keeps the titles of its kind of track, and *Video Track Title* starts blank, because a player seldom shows the title of a video track.

| Token | Fills in | Example |
|---|---|---|
| `{language_name}` | The track's language | English |
| `{channels}` | The audio channels | 5.1 |
| `{codec_full}` | The audio format by its commercial name | DTS-HD MA, DD+, TrueHD Atmos |
| `{codec}` | The format | AAC, SRT, PGS, HEVC |
| `{properties}` | The words of the track's flags | SDH, Forced, Commentary |
| `{resolution}` | The video resolution | 1080p |
| `{hdr}` | The HDR format | Dolby Vision |

*Edit Tracks* lists every token it knows, and each works here too.

## What it skips

<!-- task:skips 3294319a -->

A video left with a reason keeps every title as it was.

## What overrides it

<!-- task:overrides 3294319a -->

## Pitfalls and quirks

### A commentary title loses its names

"Commentary with the director" becomes "English 2.0 DD Commentary" with the default template. Set *Tracks to Title* to *Tracks with No Title*, or leave such files out of the run, to keep them.

### A track with no language

A track tagged `und` has no language name, so its title starts with the next token, such as "5.1 AAC". Set its language first with [Set Languages of Undetermined Subtitle Tracks](/manual/subtitle-tasks/set-languages-of-undetermined-subtitle-tracks) or in *Edit Tracks*.

### A media server reads the titles at its next scan

Turn on *Ask Connections to Rescan* for the run, so Plex, Jellyfin, and Emby read the new track titles without waiting for their own scan.

## Examples

### A Blu-ray remux

`Movie (2020).mkv` has these tracks, titled with the default templates:

| Track | Before | After |
|---|---|---|
| Audio 1, DTS-HD MA 5.1, English | `Main Audio` | `English 5.1 DTS-HD MA` |
| Audio 2, AC-3 2.0, English, commentary | no title | `English 2.0 DD Commentary` |
| Subtitle 1, SRT, English, SDH | `English [GRP]` | `English SDH` |
| Subtitle 2, PGS, English, forced | no title | `English Forced` |

The task monitor's line says "Titled 4 tracks".
