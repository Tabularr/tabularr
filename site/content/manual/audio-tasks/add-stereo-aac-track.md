---
title: Add Stereo AAC Track
description: Add Stereo AAC Track adds a stereo AAC track made from a video's main audio track beside it, for TVs, phones, and browsers that cannot play the main track, and keeps every other track as it is.
order: 12
covers:
  - task:ee4009d0
  - src/Tasks/User/Audio/AddStereoAacTrack.php
  - src/Tasks/AudioTracks/AbstractAddAudioTrackTask.php
  - src/MediaProcessing/Pipeline/Models/AddedAudioTrack.php
help:
  - task:ee4009d0
---

## When to use it

Reach for it when:

- a TV app, a phone, or a web browser plays a video with no sound, or a media server converts the audio every time it plays
- the main audio track is DTS, TrueHD, AC-3, E-AC-3, FLAC, or PCM, or has more than 2 channels, and the device that plays it takes only stereo AAC
- you want one track in every file that any player can play without converting it

## What it does

Most videos carry one main audio track in the format and with the channels of the release, such as 5.1 DTS-HD Master Audio. A home theater plays it, but a browser, a phone, and many TV apps cannot, and a media server such as Plex or Jellyfin then converts the sound every time the video plays.

<!-- fold What is a stereo AAC track? -->
AAC is the audio format nearly every device plays, from browsers to phones to smart TVs. Stereo means 2 channels, left and right, which every pair of speakers and headphones takes. A track with more channels, such as 5.1 sound with its center and surround speakers, is mixed into the 2 channels, so nothing the track holds goes missing.
<!-- /fold -->

The task encodes the main audio track again as stereo AAC and adds the result as a new track after the file's own audio tracks. The main track, the video, the subtitles, and every other track stay in the file as they were, so a home theater keeps playing the main track, and a phone plays the new one.

## How it works

<!-- task:summary ee4009d0 -->

1. It reads the file's audio tracks from MediaInfo, from the library or from the file itself.
2. It finds the main audio track: the one the file marks as *Default*, or else the first, leaving out commentaries and audio descriptions.
3. It leaves the file as it was when the main track is already AAC with 2 channels or fewer, or when another track in the main track's language is.
4. FFmpeg writes a new file in the same container with every stream copied as it is and the new track added after the file's own audio tracks. The new track takes the main track's language, the title in *Track Title*, and is not the *Default* track unless *Use as Default Track* is on.
5. It checks that the new file holds every track of the old one, that the new track is AAC with 2 channels, and that it runs as long as the main track, within a second. If a check fails, the new file is deleted and the old one stays.
6. Unless *Finished Output* is *Always Wait*, the new file takes the old one's place and the old one goes to the trash.

The task monitor reports "Added 1 stereo AAC track", with a tag for its language that names the track it was made from.

### Undo

With *Finished Output* at *Always Wait*, the new file waits in [Staged Files](/manual/tasks/staged-files). *Reject* moves it to the trash, and *Choose New Tracks* runs the task again with other source tracks checked, such as the French track in place of the English one.

With *Finished Output* at *Wait When Unsure*, the new file waits when no audio track of the file is marked *Default* and the file has more than one track the task could have used, because the first track is then only a guess. Every other new file takes the old one's place.

Once installed, the old file is in [the trash](/manual/tasks/trash), and *Restore* in its [File History](/manual/tasks/file-history) puts it back.

## What it needs

<!-- task:needs ee4009d0 -->

## Options

<!-- task:options ee4009d0 -->

### Bitrate

192 kbps sounds as the source does on a TV, a phone, or in a browser. A higher bitrate makes the file a little larger for a difference few people hear.

### Downmix

*Standard* mixes every channel into 2 as FFmpeg does by default. *Louder Dialogue* then lifts what the two channels share, which is where a film puts the voices, so speech stays clear over music and effects at a low volume.

### Add for Every Language

A file with an English and a French track gets one stereo AAC track for each language. With it off, only the main track gets one.

## What it skips

<!-- task:skips ee4009d0 -->

## What overrides it

<!-- task:overrides ee4009d0 -->

Turn on *Ask Connections to Rescan* for the run, so Sonarr, Radarr, and the media servers read the new track.

## Pitfalls and quirks

### The file grows a little

A stereo AAC track at 192 kbps adds about 85 MB to a two-hour film and about 30 MB to a 45-minute episode.

### A player may keep playing the main track

A player picks the *Default* track or the one in your language, so a player that cannot play the main track may still try it first. Choose the new track in the player, or turn on *Use as Default Track*, which makes the new track the one a player picks.

## Examples

A film with one 5.1 DTS-HD Master Audio track, at the defaults.

```text title="Before"
Audio 1  English  DTS-HD MA  6 channels  Default
```

```text title="After"
Added 1 stereo AAC track
Added: English

Audio 1  English  DTS-HD MA  6 channels  Default
Audio 2  English  AAC        2 channels
```

An episode whose main track is already stereo AAC is left as it was.

```text title="Result"
The main audio track is already a stereo AAC track
```
