---
title: Mark Commentary Tracks
description: Mark Commentary Tracks sets the commentary flag on the audio tracks whose title says they are a commentary, so a player never picks one as the main audio, in MKV, MP4, and M4V files.
order: 14
covers:
  - task:1bc47f76
  - src/Tasks/User/Audio/MarkCommentaryTracks.php
  - src/Tasks/TrackEdit/TrackPropertyEdit.php
  - src/Tasks/TrackEdit/TrackLabel.php
help:
  - task:1bc47f76
---

## When to use it

Reach for it when:

- a player starts a film with the director's commentary in place of the film's own sound
- a media server lists a commentary track as just another English track
- you want players to skip commentary tracks unless you choose one

## What it does

A file can carry a commentary track in the same language as the film, and many releases name it only in its title, such as "Director's Commentary". A player that picks a track by its language cannot tell the commentary from the film's own sound, and sometimes plays it first.

<!-- fold What is a track flag? -->
Besides its language and its title, a track in a video file can carry flags that tell a player what it is for, such as *Default* for the track to play first and *Commentary* for a track of people talking about the film. Plex, Jellyfin, Emby, Kodi, and VLC read the commentary flag and leave such a track for a person to choose.
<!-- /fold -->

The task sets the commentary flag on each audio track whose title holds a word of *Words That Name a Commentary*. An MKV holds the flag as FlagCommentary, which the task writes where the file stands, so nothing is copied. An MP4 or an M4V holds it as the commentary role of the track, which FFmpeg writes in a new copy of the file. A MOV holds no commentary flag, so the task skips a MOV whose title names a commentary with "A MOV file cannot hold the Commentary flag. Convert this video to MKV first".

## How it works

<!-- task:summary 1bc47f76 -->

1. It reads the file's tracks from MediaInfo, from the library or from the file itself.
2. It picks each audio track whose title holds a word of the list, in any letter case.
3. It leaves a track the title alone cannot settle, and the task monitor names each one with the reason: the *Default* audio track, the file's only audio track, and a track whose title says it has none, such as "No Commentary".
4. An MKV is edited where it stands with mkvpropedit. An MP4 or an M4V is written again by FFmpeg with every stream copied as it is, and the new file takes the old one's place, unless *Finished Output* is *Always Wait*.

The task monitor reports "Marked 1 audio track as commentary", with a tag for each track that names its place and its title.

### Undo

An MKV's flags are written into the file right away, whatever *Finished Output* says. They are recorded before the edit, and *Restore* in its [File History](/manual/tasks/file-history) writes them back.

With *Finished Output* at *Always Wait*, a new MP4 or M4V waits in [Staged Files](/manual/tasks/staged-files), and the original stays in place and in use until you accept it. Once installed, an MP4's old copy is in [the trash](/manual/tasks/trash), and *Restore* puts it back.

## What it needs

<!-- task:needs 1bc47f76 -->

A run on a library or a folder looks in the library database for files with a track whose title holds a word of the list. A video copied in since the last scan is found only by a run that reads the disk: one that names the file, one a trigger or an API call starts, or one with *File List Source* set to *Disk*.

## Options

<!-- task:options 1bc47f76 -->

### Words That Name a Commentary

The list holds the word for a commentary in English, German, French, Italian, Spanish, Portuguese, Dutch, and Polish. A word matches anywhere in a title, so *Commentary* matches "Director's Commentary" and "Commentary by the Cast". Add the word your releases use if it is not there.

### Include Subtitle Tracks

A subtitle track of a commentary is often named so as well, such as "English (Commentary)". With this on, such subtitle tracks are marked too, so a player does not show the commentary's subtitles in place of the film's. The *Default* subtitle track is left, as the *Default* audio track is.

## What it skips

<!-- task:skips 1bc47f76 -->

## What overrides it

<!-- task:overrides 1bc47f76 -->

## Pitfalls and quirks

### A track the task left

The *Default* track and the only audio track are what a player plays, so the task does not mark either on a title alone. If such a track is a commentary, mark it with [Edit Tracks](/manual/edit-tasks/edit-tracks).

### A media server reads the flag at its next scan

Turn on *Ask Connections to Rescan* for the run, so Plex, Jellyfin, and Emby read the new flags without waiting for their own scan.

## Examples

A film with the film's own track and a director's commentary, at the defaults.

```text title="Before"
Audio 1  English  DTS-HD MA  6 channels  Default
Audio 2  English  AC-3       2 channels  "Director's Commentary"
```

```text title="After"
Marked 1 audio track as commentary
Marked: English

Audio 1  English  DTS-HD MA  6 channels  Default
Audio 2  English  AC-3       2 channels  "Director's Commentary"  Commentary
```

A file whose only audio track is titled "Commentary" is left, and the report says why.

```text title="Result"
The only audio track's title names a commentary
Left English, Audio 1, AAC, Commentary as it is, because it is the only audio track.
Edit Tracks marks a track as a commentary.
```
