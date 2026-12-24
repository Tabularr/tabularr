---
title: Fix Audio Sync Delay
description: Fix Audio Sync Delay finds audio tracks that start later than the video and puts the gap into the track itself, so every player starts the sound at the right moment.
order: 10
covers:
  - task:0add3a7e
  - src/Tasks/User/Audio/FixAudioDelay.php
  - src/MediaProcessing/Audio/Processors/AudioProcessor.php
  - src/MediaProcessing/Audio
  - src/MediaProcessing/Pipeline/Services/MkvSourceTracks.php
help:
  - task:0add3a7e
---

## When to use it

Reach for it when the sound of a file is out of step with the picture on one player and right on another, when the Plex web player in a browser keeps loading a file that the Plex dashboard shows as playing, or when MediaInfo shows an audio track with a delay relative to the video.

## What it does

A container can say that an audio track starts some time after the video, such as half a second. A player that honors the delay plays the file in sync. A player or a TV that ignores it starts the sound too early, and every line is spoken before the lips move. Because each player handles the delay its own way, the same file can be in sync on one player and out of sync on another.

Each tool names the delay its own way. mkvmerge shows it as the audio track's `minimum_timestamp`, MediaInfo as `Delay relative to video`, and FFprobe as the track's `start_time`.

Some players do not start such a file at all. The Plex web player in a browser, and some other players, show their loading circle for as long as you wait, while the Plex dashboard shows the file as playing and nothing looks wrong. The same file plays when Plex transcodes it, because Plex then converts the file into another format as it plays.

The task removes the delay from the container. It puts that much near-silent sound at the start of the track, so the sound starts at zero and still lines up with the picture on every player.

## How it works

<!-- task:summary 0add3a7e -->

1. It looks in the library database for videos with an audio track that starts at least *Minimum Delay to Fix* late, or one whose delay the scan did not record. A video the scan has not read yet is missed, unless the run reads the disk: a run a trigger or an API call starts, or one with *File List Source* set to *Disk*.
2. It skips a file that is not an MKV, unless *Convert Video to MKV* is on. With it on, FFprobe measures how late each audio track of an MP4, MOV, AVI, or transport stream starts. If one starts later than *Minimum Delay to Fix*, mkvmerge first copies the file into an MKV in the `.tmp` folder, keeping every title, language, flag, the cover, and the chapters, and the steps below work on that copy. A file with no delay is left alone.
3. It reads each audio track's delay twice: from mkvmerge, as the track's first timestamp, and from MediaInfo. A track counts as delayed when either is over *Minimum Delay to Fix*. For a file that a library scan read with a fast MediaInfo read, which can leave a delay empty, it reads the file's *Detailed MediaInfo* itself at this step when mkvmerge found a delay to fix or could not tell when a track starts.
4. It fails the file when the two disagree, when a delay is over *Maximum Delay to Fix*, or when a delay is negative.
5. It leaves the file as it was when any audio track, delayed or not, uses an encoder in *Audio Encoders to Skip*.
6. It copies every audio track out of the file with mkvextract.
7. For each delayed track, FFmpeg puts faint noise of the delay's length before the sound and encodes the track again in its own codec, at its own bitrate or at *Fallback Audio Bitrate*. A copy of each fixed track goes to the trash, unless the trash's drive has no room for it, when the fix goes on without the copy. A track whose delay is not over *Minimum Delay to Fix* is not encoded again and keeps its delay.
8. mkvmerge builds a new MKV from the source's video and subtitles and every audio track, the fixed ones in place of the old. Every track keeps its place, and each audio track keeps its language, title, and flags, commentary and audio description included.
9. It checks that:
   - the new file has no audio delay left but the ones it kept, by mkvmerge and by MediaInfo
   - each padded track grew by about its delay
   - the file's length is within *Output Duration Tolerance* plus the delay of the original

   A file that fails the check goes to the trash for you to look at, with `FAILED` in its name, and the original stays. {page:Settings.Trash} lists it as *Failed output*, and it expires with the rest of the trash.
10. With *Convert Video to MKV*, a file that lost a track mkvmerge cannot read, such as the QuickTime text of a MOV file, waits in *Staged Files* whatever *Finished Output* says, and its row says "mkvmerge left out 1 subtitle track".
11. Unless *Finished Output* is *Always Wait*, the new file takes the old one's place and the old one goes to the trash. At *Wait When Unsure*, where *Finished Output* starts for this task unless {setting:tasks.default_finished_output} is *Always Wait*, a file with a delay that only one of mkvmerge and MediaInfo reads waits in *Staged Files* instead, and its row names the track and the reader.

The task monitor reports "Removed a 0.5 s audio delay". With *Convert Video to MKV*, it reports "Fixed the audio delay and converted to MKV".

### Undo

With *Finished Output* at *Always Wait*, the new file waits in [Staged Files](/manual/tasks/staged-files), and *Reject* moves it to the trash.

Once installed, the old file is in [the trash](/manual/tasks/trash) with its delay and its original audio. Its [File History](/manual/tasks/file-history) shows the change, and *Restore* on the old version puts it back.

## What it needs

<!-- task:needs 0add3a7e -->

A run that reads the library database needs the media information a library scan reads.

## Options

<!-- task:options 0add3a7e -->

### Minimum Delay to Fix

A delay under a tenth of a second is too short to hear, and fixing it would encode the track again for nothing. Lower it only when a file you can hear is out of step reads under the threshold.

### Maximum Delay to Fix

A delay of minutes is almost always a broken timestamp rather than a real gap, and padding it would put a long silence at the start. The file fails with "The audio delay is over the limit", and the delay and the limit under it.

### Audio Encoders to Skip

The names are FFmpeg encoder names: `dca` for DTS, `truehd` for TrueHD, `ac3` for Dolby Digital, `eac3` for Dolby Digital Plus, `aac`, and `flac`. DTS and TrueHD are on the list because FFmpeg encodes them with poor quality.

## What it skips

<!-- task:skips 0add3a7e -->

## What overrides it

<!-- task:overrides 0add3a7e -->

Turn on *Ask Connections to Rescan* for the run, so Sonarr, Radarr, and the media servers read the new file.

## Pitfalls and quirks

### The fixed track is encoded again

The delayed track is decoded and encoded again in its own codec. A lossless track such as FLAC stays lossless, but AC-3, E-AC-3, and AAC lose a little quality each time. Only the delayed tracks are encoded, and the rest are copied as they are.

### One DTS track leaves the whole file alone

The encoder check reads every audio track, not only the delayed ones. A film whose delayed English AC-3 track sits beside an undelayed DTS track reads "Track 2 is DTS-HD Master Audio, and Audio Encoders to Skip lists its encoder dca". Take `dca` off the list for such a run when the DTS track is not delayed, since only the delayed tracks are encoded again.

### One track FFmpeg cannot pad fails the file

When FFmpeg fails on any delayed track, the file fails with "Could not fix the audio delay", and the original stays with every delay it had. The check after the build fails a file the same way when a padded track did not grow by its delay, with "The output lost an audio track's delay".

### A small delay on another track stays

A track whose delay is under *Minimum Delay to Fix* is not padded. mkvmerge writes its delay back into the new file, so a player that ignores delays still starts that track a little early, by less than you can hear at the default.

### The padding is faint noise

The added start is pink noise at a level far below hearing, not digital silence.

### What each container gives the MKV

A track of the MKV has what the source's container can say about it, as the table of [Convert to MKV](/manual/convert-tasks/convert-to-mkv) lists. A WMV file fails, because mkvmerge cannot read it. mkvmerge drops the delay of an OGM file, so that file is left as it is. While a file is converted, the folder needs free space for two copies of it. An MP4, M4V, or MOV whose MKV would not hold the whole video fails and stays as it was, as step 5 of [Convert to MKV](/manual/convert-tasks/convert-to-mkv#how-it-works) describes.

### A run finds only scanned videos

The default search reads the library, so a video copied into a folder since its last scan is not found. Scan the folder first, name the file when you start the run, or set *File List Source* to *Disk* under *Advanced* on the *Run Options* tab. A run a trigger starts reads the disk already.

### A delayed track in an unknown codec fails the file

The task knows the FFmpeg encoder of the common codecs, from AAC and AC-3 to FLAC, Opus, DTS, and TrueHD. A delayed track in any other codec fails the file with "FFmpeg has no encoder for a delayed track". An undelayed track in such a codec is copied as it is.

### A file a fast scan read is fixed in the same run

A library scan that finds more than 100 new files reads them with a fast MediaInfo read, which can leave the delay of an audio track empty. This task does not wait for {task:344efb6d}, whatever *Detailed MediaInfo* is set to on the {page:Settings.Scanning} page: its search finds a video whose stored delay is empty as well as one whose delay is late, and it measures each file itself. For an MKV, mkvmerge tells it when each audio track starts, and when a track starts late, or mkvmerge cannot tell, the task reads the file's *Detailed MediaInfo* for this run alone. A file in another format, with *Convert Video to MKV* on, is measured by FFprobe. The task stores nothing it reads, so the *Media Table* shows the fast read until {task:344efb6d} or the next scan reads the file.

## Examples

An episode whose English track starts half a second after the video.

```text title="Before"
Audio 1  English  AC-3  6 channels  Delay relative to video: 500 ms
Text  1  English  SRT
```

```text title="After"
Removed a 0.5 s audio delay

Audio 1  English  AC-3  6 channels  Delay relative to video: 0 ms
Text  1  English  SRT
```

A film whose delayed commentary sits before the subtitles, with an audio description track after them.

```text title="Before"
Audio 1  English  AAC   Commentary          Delay: 700 ms
Text  1  English  SRT
Audio 2  English  AC-3  Audio description   Visually impaired
```

```text title="After"
Removed a 0.7 s audio delay

Audio 1  English  AAC   Commentary          Delay: 0 ms
Text  1  English  SRT
Audio 2  English  AC-3  Audio description   Visually impaired
```

A file with a DTS track beside the delayed one, at the defaults.

```text title="After, with a DTS track"
Track 2 is DTS-HD Master Audio, and Audio Encoders to Skip lists its encoder dca
```
