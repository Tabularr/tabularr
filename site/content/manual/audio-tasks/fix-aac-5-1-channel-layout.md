---
title: Fix AAC 5.1 Channel Layout
description: Fix AAC 5.1 Channel Layout encodes again the 6-channel AAC tracks whose channel layout players map to the wrong speakers, into standard 5.1, and copies the picture as it is.
order: 11
covers:
  - task:44b898bb
  - src/Tasks/User/Audio/FixIncompatibleAac.php
  - src/MediaProcessing/Pipeline/Processors/FfmpegProcessor.php
help:
  - task:44b898bb
---

## When to use it

Reach for it when:

- a file with 6-channel AAC audio plays on a TV or a receiver with the dialogue in the wrong speaker, with no bass, or with no sound at all
- a player stops or shows an error on such a file
- MediaInfo shows its layout as `L R C Cb Lb Rb`

The files that need it were usually encoded by a program built on FFmpeg, such as HandBrake or Tdarr.

## What it does

Standard 5.1 sound has a left, right, and center speaker, two surround speakers, and a bass channel. Some encoders write 6-channel AAC as a hexagonal layout instead, with a back center speaker and no bass channel, which MediaInfo reads as `L R C Cb Lb Rb` and Tabularr shows as *Hexagonal*. Many players map that layout to the wrong speakers, and some refuse the track.

The hexagonal layout comes from the program that encoded the file, not from the source. Programs built on FFmpeg have written it when they converted a 5.1 track to AAC: HandBrake 1.2.0 did, which HandBrake 1.2.1 fixed, and some Tdarr plugins do when they are not told to write 6 channels. FFmpeg finds no channel layout in such a track and guesses one, and MediaInfo shows its channel positions as `Front: L C R, Side: C, Back: L R`, where a 5.1 track shows `Front: L C R, Side: L R, LFE`.

On a 5.1 sound system, the main channels then play from the wrong speakers. The dialogue, which belongs in the center, comes from the left or from behind, and the bass channel is lost. Some players stop on the track or show an error, among them:

- some versions of VLC
- ExoPlayer on a Chromecast with Google TV
- the newer Plex app on Android

The task encodes each such track again with 6 channels in the standard 5.1 layout, in AAC, AC-3, or E-AC-3. The video, the other audio tracks, and the subtitles are copied as they are.

## How it works

<!-- task:summary 44b898bb -->

1. It reads the file's audio tracks from MediaInfo, from the library or from the file itself.
2. It picks each AAC track with 6 channels whose layout is in *Channel Layouts to Fix*. A file with none is left as it was.
3. FFmpeg writes a new file in the same container. Each picked track is encoded again in *Output Audio Codec* with 6 channels, at *Output Audio Bitrate*, else at the track's own bitrate, else at *Fallback Audio Bitrate*. The video, the other audio tracks, the subtitles, the data tracks, and the attachments such as fonts are copied as they are. If the file cannot be read to the end, as on a share that drops or a failing disk, it stays as it was.
4. It checks that the new file has a 6-channel track in the output codec and no AAC track left in a listed layout. If the check fails, the new file is deleted and the original stays.
5. Unless *Finished Output* is *Always Wait*, the new file takes the old one's place and the old one goes to the trash.

The task monitor reports "Re-encoded 1 audio track to AAC", with a tag for each track, such as "Track 2, L R C Cb Lb Rb".

### Undo

With *Finished Output* at *Always Wait*, the new file waits in [Staged Files](/manual/tasks/staged-files), and *Reject* moves it to the trash.

Once installed, the old file is in [the trash](/manual/tasks/trash) with its original audio. Its [File History](/manual/tasks/file-history) shows the change, and *Restore* on the old version puts it back.

## What it needs

<!-- task:needs 44b898bb -->

A run on a library or a folder looks in the library database for files the scan found with a 6-channel AAC track in one of *Channel Layouts to Fix*. A video copied in since the last scan is found only by a run that reads the disk: one that names the file, one a trigger or an API call starts, or one with *File List Source* set to *Disk*.

## Options

<!-- task:options 44b898bb -->

### Channel Layouts to Fix

A layout must match what MediaInfo writes letter for letter, capitals included. The list suggests the layouts MediaInfo reports, and the default holds only the hexagonal one. Add any other 6-channel layout your players get wrong.

### Output Audio Codec

AAC keeps the file's codec, so a player that played the file before still plays it. AC-3 is the one most TVs and receivers pass on to a sound system. E-AC-3 is smaller than AC-3 at the same quality, and fewer older devices play it.

### Output Audio Bitrate

0 keeps each track's own bitrate, which MediaInfo reports. A number of kbps, such as 448, applies to every track the task encodes.

## What it skips

<!-- task:skips 44b898bb -->

## What overrides it

<!-- task:overrides 44b898bb -->

Turn on *Ask Connections to Rescan* for the run, so Sonarr, Radarr, and the media servers read the new audio.

## Pitfalls and quirks

### The fixed track loses a little quality

The track is decoded and encoded again with a lossy codec. At the track's own bitrate the loss is hard to hear, and a higher *Output Audio Bitrate* makes it smaller.

### A 6-channel music file is left alone

The task reads only videos, so a run on a folder passes over a 6-channel `.m4a` beside the episodes. To fix such a file, set *Required Extensions* to `m4a` for the run.

## Examples

An episode whose English track is hexagonal AAC, at the defaults. The tag names a track by its number in the file, where the video is track 1, while the list below numbers the audio tracks on their own, so Audio 1 is Track 2 in the tag.

```text title="Before"
Audio 1  English  AAC  6 channels  L R C Cb Lb Rb  384 kb/s
```

```text title="After"
Re-encoded 1 audio track to AAC
Re-encoded: Track 2, L R C Cb Lb Rb

Audio 1  English  AAC  6 channels  C L R Ls Rs LFE  384 kb/s
```

An anime episode whose ASS subtitles carry their font as an attachment keeps it, also at the defaults.

```text title="Before"
Audio 1  Japanese  AAC  6 channels  L R C Cb Lb Rb
Text  1  English   ASS
Attachment  DejaVuSans-Bold.ttf
```

```text title="After"
Re-encoded 1 audio track to AAC

Audio 1  Japanese  AAC  6 channels  C L R Ls Rs LFE
Text  1  English   ASS
Attachment  DejaVuSans-Bold.ttf
```
