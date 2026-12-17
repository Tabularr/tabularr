---
title: Write ReplayGain Tags
description: Write ReplayGain Tags measures how loud each song and each album is, and writes the track and album gains in the music files, so a player plays them all at the same loudness.
order: 20
covers:
  - task:278169b7
  - src/Tasks/User/Metadata/WriteReplayGainTags.php
  - src/Tasks/User/Metadata/AbstractMusicTagTask.php
  - src/MediaProcessing/Loudness
  - src/MediaProcessing/MusicTags
help:
  - task:278169b7
---

## When to use it

Use it when songs from different albums play at different volumes, so you reach for the volume knob each time the album changes, or when a shuffle of your library jumps from quiet to loud.

## What it does

Albums are mastered at very different loudness, so an album from 1985 can sound half as loud as one from 2015. ReplayGain fixes that without changing the audio: a tag in each file says how many decibels a player should turn the song up or down to reach one common loudness. A player that reads ReplayGain, such as foobar2000, Plexamp, Jellyfin, Navidrome, mpv, or Kodi, applies it as it plays.

<!-- fold What are track gain and album gain? -->
The track gain brings every song to the same loudness, which suits a shuffle of many albums. The album gain brings every album to the same loudness but keeps the songs of one album as loud or as quiet as they were mastered against each other, which suits listening to an album from start to end. Most players let you choose which one they use.
<!-- /fold -->

The task measures each file with FFmpeg, as ReplayGain 2.0 measures it, and writes:

| Tag | Holds | Example |
|---|---|---|
| `REPLAYGAIN_TRACK_GAIN` | The song's gain | `-6.20 dB` |
| `REPLAYGAIN_TRACK_PEAK` | The song's loudest sample, where 1 is full scale | `0.988556` |
| `REPLAYGAIN_ALBUM_GAIN` | The album's gain | `-5.10 dB` |
| `REPLAYGAIN_ALBUM_PEAK` | The album's loudest sample | `0.999969` |

An Opus file takes `R128_TRACK_GAIN` and `R128_ALBUM_GAIN` instead, the tags the Opus standard names, unless *Opus Gain Tags* says otherwise.

## How it works

<!-- task:summary 278169b7 -->

1. It works one album at a time, where an album is every audio file of the title in the library, whichever of them you chose to run on.
2. It reads the tags of each file. With *Existing ReplayGain Tags* at *Skip*, a file that already has a track gain, and an album gain when *Write Album Gain* is on, is passed over without being measured.
3. FFmpeg decodes the file and measures its loudness in steps of 0.4 seconds, leaving out silence, as the ITU-R BS.1770 standard that ReplayGain 2.0 uses asks. The gain is the difference between that loudness and *Target Loudness*, which is -18 LUFS.
4. With *Write Album Gain* on, it measures every audio file of the album once and pools them, so the album gain is the loudness of the whole album, not an average of its songs.
5. It writes a copy of the file with the new tags in the tags each format keeps: Vorbis comments in FLAC, Ogg, and Opus, ID3v2 frames in MP3, WAV, and AIFF, iTunes items in M4A, APEv2 items in WavPack, Monkey's Audio, Musepack, and TAK, and attributes in WMA. The audio is copied byte for byte, and every other tag stays as it was. An MP3 file's APEv2 tag, where mp3gain wrote its gains, loses its old ReplayGain values, so a player that reads it first finds the new ones.
6. It reads the copy back to check every tag is there, and the copy takes the file's place.

### Undo

With *Finished Output* at *Always Wait*, each tagged file waits in [Staged Files](/manual/tasks/staged-files) until you accept or reject it. Once a tagged file takes the original's place, the original is in [the trash](/manual/tasks/trash) under the run, and [File History](/manual/tasks/file-history) lists the change, so you can put the original back from either.

## What it needs

<!-- task:needs 278169b7 -->

A file that already has ReplayGain tags is not measured under *Skip*, so it needs nothing else.

## Options

<!-- task:options 278169b7 -->

### Target Loudness

ReplayGain 2.0 brings music to -18 LUFS, and players expect that. A higher number, such as -14 LUFS, makes every gain larger, so music plays louder but clips more often on loud songs. Leave it at -18 LUFS unless your players apply no gain of their own above full scale.

### Opus Gain Tags

The Opus standard keeps the gains in `R128_TRACK_GAIN` and `R128_ALBUM_GAIN`, measured from -23 LUFS, and players that follow it add 5 dB to reach the ReplayGain loudness. Some players read only the `REPLAYGAIN` tags, even in Opus files. The task writes one kind and takes the other out, so a player never applies both.

## What it skips

<!-- task:skips 278169b7 -->

A file FFmpeg cannot decode fails with FFmpeg's reason, and the rest of the album is still written, with an album gain that leaves that file out.

## What overrides it

<!-- task:overrides 278169b7 -->

*Skip Processed Files* is off, because the tags in each file say whether it is done, and *Existing ReplayGain Tags* decides what happens to it.

With *Finished Output* at *Wait When Unsure*, a file waits in *Staged Files* when FFmpeg reported errors while it decoded the file, so its loudness may be off, or when its album gain leaves out another file of the album that could not be measured. The reason shows on the *Staged Files* page.

## Pitfalls and quirks

### The peak can be larger than 1

A song in MP3, AAC, Vorbis, or Opus is decoded to floating point, and its loudest sample can pass full scale, such as `1.137928`. The task writes the peak as measured, as foobar2000 does, so a player that prevents clipping knows how far the song goes over. rsgain writes `1.000000` for such a song.

### An album gain changes when the album does

The album gain is measured over the files the album has when the task runs. After you add or replace a song, run the task again with *Existing ReplayGain Tags* at *Replace*, so every song of the album takes the new album gain.

### A Musepack, Speex, TAK, OptimFROG, or M4B file is not in the library

The library takes a file by its extension, and `.mpc`, `.spx`, `.tak`, `.ofr`, and `.m4b` are not in the `audio` group, so a scan passes those files over and the task never sees them. Add the extensions to the `audio` group in [Extension Groups](/manual/settings/scanning#extension-groups) on {page:Settings.Scanning}, scan the library again, and run the task.

### Opus keeps a gain in its header too

An Opus file has an output gain in its header, which every player applies. The task measures the file with that gain already applied and leaves the header as it is, so the R128 tags add to it, as the standard says.

## Examples

*Write ReplayGain Tags* with its defaults on an album of four FLAC files. The tags of `03 - AI Girlfriend.flac` after the run:

```text title="After"
REPLAYGAIN_TRACK_GAIN=-9.01 dB
REPLAYGAIN_TRACK_PEAK=0.988556
REPLAYGAIN_ALBUM_GAIN=-11.50 dB
REPLAYGAIN_ALBUM_PEAK=0.988556
```

An Opus song whose track gain is -9.00 dB on an album whose gain is -9.84 dB, with *Opus Gain Tags* at *R128 Tags*, takes the gains 5 dB lower, in 256ths of a dB:

```text title="After"
R128_TRACK_GAIN=-3584
R128_ALBUM_GAIN=-3799
```
