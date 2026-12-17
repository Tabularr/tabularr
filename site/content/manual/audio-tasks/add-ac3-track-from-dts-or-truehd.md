---
title: Add AC3 Track from DTS or TrueHD
description: Add AC3 Track from DTS or TrueHD adds an AC3 track made from a video's main DTS or TrueHD track beside it, for TVs and soundbars that cannot pass DTS or TrueHD to the speakers, and keeps every other track as it is.
order: 13
covers:
  - task:a0c5135a
  - src/Tasks/User/Audio/AddAc3TrackFromDtsOrTrueHd.php
  - src/Tasks/AudioTracks/AbstractAddAudioTrackTask.php
  - src/MediaProcessing/Pipeline/Models/AddedAudioTrack.php
help:
  - task:a0c5135a
---

## When to use it

Reach for it when:

- a TV or a soundbar plays a film with no sound, or with sound from the TV's own speakers only, and the film's main audio track is DTS or TrueHD
- a media server converts the audio of such films every time they play on one device
- you want surround sound on a device that takes Dolby Digital and nothing better

## What it does

Blu-ray films carry their main audio in DTS, DTS-HD Master Audio, or Dolby TrueHD, often with Atmos. Many TVs cannot pass those formats on to a soundbar or a receiver, and many soundbars cannot play them, while nearly all of them play AC3, which is also called Dolby Digital.

<!-- fold What are AC3, DTS, and TrueHD? -->
They are audio formats for surround sound. AC3, Dolby Digital, is the oldest and is on every DVD, so nearly every TV, soundbar, and receiver plays it. DTS, DTS-HD Master Audio, and Dolby TrueHD hold more detail and are on Blu-rays, but a device must support each one by name to play it, and many TVs pass only AC3 on through HDMI ARC to a soundbar.
<!-- /fold -->

The task encodes the main DTS or TrueHD track again as AC3, 5.1 at most, and adds the result as a new track after the file's own audio tracks. The main track, the video, the subtitles, and every other track stay in the file as they were, so a receiver that plays DTS keeps playing it, and a TV that does not plays the new track.

## How it works

<!-- task:summary a0c5135a -->

1. It reads the file's audio tracks from MediaInfo, from the library or from the file itself.
2. It finds the main audio track: the one the file marks as *Default*, or else the first, leaving out commentaries and audio descriptions.
3. It leaves the file as it was when the main track is not DTS or TrueHD, when it is already AC3, or when another track in its language is AC3. An E-AC-3 track does not count, because some devices that play AC3 do not play E-AC-3.
4. FFmpeg writes a new file in the same container with every stream copied as it is and the new track added after the file's own audio tracks. A track of 7 or 8 channels is mixed into 5.1, which is the most AC3 holds, and a track faster than 48 kHz is written at 48 kHz. The new track takes the main track's language, the title in *Track Title*, and is not the *Default* track unless *Use as Default Track* is on.
5. It checks that the new file holds every track of the old one, that the new track is AC3 with the channels it asked for, and that it runs as long as the main track, within a second. If a check fails, the new file is deleted and the old one stays.
6. Unless *Finished Output* is *Always Wait*, the new file takes the old one's place and the old one goes to the trash.

The task monitor reports "Added 1 AC3 track", with a tag for its language that names the track it was made from.

### Undo

With *Finished Output* at *Always Wait*, the new file waits in [Staged Files](/manual/tasks/staged-files). *Reject* moves it to the trash, and *Choose New Tracks* runs the task again with other source tracks checked.

With *Finished Output* at *Wait When Unsure*, the new file waits when no audio track of the file is marked *Default* and the file has more than one DTS or TrueHD track the task could have used, because the first track is then only a guess. Every other new file takes the old one's place.

Once installed, the old file is in [the trash](/manual/tasks/trash), and *Restore* in its [File History](/manual/tasks/file-history) puts it back.

## What it needs

<!-- task:needs a0c5135a -->

## Options

<!-- task:options a0c5135a -->

### Bitrate

640 kbps is the most AC3 holds, and what a Blu-ray's own AC3 track uses for 5.1. 448 kbps is what a DVD uses, and saves about 40 MB an hour.

### Add for Every Language

A film with an English and a German DTS track gets one AC3 track for each language. With it off, only the main track gets one.

## What it skips

<!-- task:skips a0c5135a -->

## What overrides it

<!-- task:overrides a0c5135a -->

Turn on *Ask Connections to Rescan* for the run, so Sonarr, Radarr, and the media servers read the new track.

## Pitfalls and quirks

### The file grows

An AC3 track at 640 kbps adds about 290 MB an hour of video.

### Atmos stays in the main track

AC3 holds no Atmos, so the new track carries the 5.1 mix alone. A receiver that plays Atmos keeps playing the main track.

### A player may keep playing the main track

A player picks the *Default* track or the one in your language, so it may still choose the DTS or TrueHD track first. Choose the AC3 track in the player, or turn on *Use as Default Track*.

## Examples

A film whose main track is 7.1 TrueHD with Atmos, at the defaults.

```text title="Before"
Audio 1  English  TrueHD Atmos  8 channels  Default
Audio 2  English  AC-3          2 channels  Commentary
```

```text title="After"
Added 1 AC3 track
Added: English

Audio 1  English  TrueHD Atmos  8 channels  Default
Audio 2  English  AC-3          2 channels  Commentary
Audio 3  English  AC-3          6 channels
```

A film whose main track is AAC is left as it was.

```text title="Result"
The main audio track is AAC, which this task does not add a track for
```
