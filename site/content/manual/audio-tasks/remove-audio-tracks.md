---
title: Remove Audio Tracks
description: Remove Audio Tracks takes audio tracks out of MKV, MP4, M4V, and MOV files by language, codec, channel count, role, or position, and never leaves a file without audio.
order: 5
covers:
  - task:57ce6efd
  - src/Tasks/User/Audio/RemoveAudioTracks.php
  - src/Tasks/TrackRemoval/AbstractTrackRemovalTask.php
  - src/Tasks/TrackRemoval/AudioTrackRemovalSelector.php
  - src/Tasks/TrackRemoval/TrackRemovalLanguages.php
  - src/Tasks/TrackRemoval/TrackRemovalReport.php
  - src/MediaProcessing/Pipeline/Services/TrackRemovalWriter.php
help:
  - task:57ce6efd
---

## When to use it

Reach for it when files carry audio you never play: dubs in languages nobody in the house speaks, commentary, audio description, or a second copy of the main track in a lesser codec. Removing them saves space and stops a player from picking the wrong track.

## What it does

A Blu-ray remux can hold six or more audio tracks, and a player that ignores your language choice starts the first one. Each extra track also costs space, a lossless one often several gigabytes.

The task takes out the tracks your options name, keeps the rest in their order with their flags, and rewrites the file in its own container. {task:3bb18fdb} does the common case, every language but yours, with two options.

## How it works

<!-- task:summary 57ce6efd -->

1. It reads the file's audio tracks from MediaInfo, from the library or from the file itself.
2. It checks each track against the rules below, in order, and the first rule that matches removes it.

   | Order | Rule | The track's line reads |
   |---|---|---|
   | 1 | Its language is in *Audio Languages to Remove* | In Audio Languages to Remove |
   | 2 | Its codec is in *Audio Codecs to Remove* | In Audio Codecs to Remove |
   | 3 | It has a language that is not in *Audio Languages to Keep* | Not in Audio Languages to Keep |
   | 4 | Its codec is not in *Audio Codecs to Keep* | Not in Audio Codecs to Keep |
   | 5 | It has fewer channels than *Minimum Channels to Keep* | Fewer than 2 channels |
   | 6 | It has more channels than *Maximum Channels to Keep* | More than 6 channels |
   | 7 | It is a commentary, and *Remove Commentary Tracks* is on | Commentary |
   | 8 | It is audio description, and *Remove Audio Description Tracks* is on | Audio description |
   | 9 | It has no language, and *Remove Undetermined Audio* is on | Undetermined |

3. With *Audio Positions to Remove* set, only the tracks at those positions can go. With no other rule, every track at those positions goes.
4. When every audio track would go, it leaves the file as it was. A file always keeps one audio track.
5. It rewrites the file without those tracks: an MKV with mkvmerge, an MP4, M4V, or MOV with FFmpeg, each in its own container. Unless *Finished Output* is *Always Wait*, the new file takes the old one's place and the old one goes to the trash.

The task monitor reports:

- "Removed 2 audio tracks"
- a tag for each track that went, named by its language
- one line per audio track, saying why it went or stayed

### Undo

With *Finished Output* at *Always Wait*, the new file waits in [Staged Files](/manual/tasks/staged-files), and *Reject* moves it to the trash.

*Keep Tracks*, in the *Outputs* of the file's row in [Staged Files](/manual/tasks/staged-files#adjust-a-tasks-output), lists each track the task removed with the reason. Check a track to keep it, and *Apply* runs the task again on the original keeping it. *Keep This Track*, beside each removed track in the row's *Changes*, opens the same list with that track checked.

Once installed, the old file is in [the trash](/manual/tasks/trash) with every track it had. Its [File History](/manual/tasks/file-history) shows "Removed 2 audio tracks" between the two versions, and *Restore* on the old version puts it back.

## What it needs

<!-- task:needs 57ce6efd -->

An MKV needs {setting:tools.mkvmerge_path}, and an MP4, M4V, or MOV needs {setting:tools.ffmpeg_path}. The track titles of an MP4, M4V, or MOV are read with {setting:tools.mediainfo_path}, so the new file keeps them. *original* in a language list needs the title's original language, which a sync from Sonarr, Radarr, or a media server stores.

## Options

<!-- task:options 57ce6efd -->

### Languages to keep and to remove

A language list matches by family: `en` covers every English track, and `en-US` only American English. Some releases tag English tracks `enm`, the code for Middle English, which `en` does not cover, so list `enm` on its own to keep them. `no` covers Norwegian Bokmål and Nynorsk as well, and `pt-BR` covers a track tagged `pob`, as `zh-TW` covers one tagged `zhtw`. *original* stands for the title's original language, so `original, en` keeps the original and English on every title. When Tabularr has no original language for a title, it cannot tell which track is the original. If *Audio Languages to Keep* names *original*, such a file is skipped with "Audio Languages to Keep names original, and the title has no original language", and every track stays, listed under *Kept*. In *Audio Languages to Remove*, *original* matches nothing on such a title, and each of its files says "The title has no original language".

*Audio Languages to Keep* never removes a track with no language. Turn on *Remove Undetermined Audio* to remove those.

### Codecs

A codec picked from the list covers its family, so DTS covers DTS-HD MA and DTS:X. A full name typed in, such as `DTS-HD MA`, covers only that kind.

### Positions

*Audio Positions to Remove* counts the file's audio tracks from 1, and `last` is the final one. Alone it removes the tracks at those positions. With another rule, it narrows that rule to those positions, so *Remove Commentary Tracks* with position `2` removes the second track only when it is a commentary.

A schedule and a trigger refuse a preset whose only rule is *Audio Positions to Remove*, because each later run of the same video would remove the track that moved into that position. [A trigger whose preset would change the video again at each call](/manual/settings/triggers#a-trigger-whose-preset-would-change-the-video-again-at-each-call) says what a trigger does with one.

## What it skips

<!-- task:skips 57ce6efd -->

Each file's report lists every audio track with the reason it went or stayed, so a file left unchanged says why each track stayed.

## What overrides it

<!-- task:overrides 57ce6efd -->

A run needs at least one removal option, and a run with none is refused before it starts.

## Pitfalls and quirks

### A language rule keeps undetermined tracks

A track tagged `und`, or with no language, is outside every language list, so *Audio Languages to Keep* keeps it. Many older releases tag the main track `und`. Turn on *Remove Undetermined Audio* only when you are sure such a track is not the one you play.

### A role comes from flags and titles

Commentary is a track flagged as commentary or titled with the word "Commentary". Audio description is a track flagged as for the visually impaired, and its title is not read. A track titled "Director's Notes" with no flag stays.

### A file can wait for its Detailed MediaInfo

A codec rule and a role rule read a track's codec and its commentary or audio description mark. A library scan that finds more than 100 new files reads them with a fast MediaInfo read, which can give DTS for a DTS-HD Master Audio track and leave out the mark of a Dolby Digital track, so while such a rule is set, this task leaves out a file whose stored values a detailed read could change until {task:344efb6d} has read it, and a run that a trigger started reads such a file in detail itself. A rule by language or by channels never makes a file wait, and neither does a file with only AAC, Opus, or FLAC audio. The page of {task:344efb6d} has the whole rule and the button that reads the files left out and runs the task again.

### An AVI or WebM is skipped

Only MKV, MP4, M4V, and MOV files are rewritten. Convert other files with {task:4c0462e8} first.

### Sonarr and Radarr see the change only when asked

Turn on *Ask Connections to Rescan* for the run, so Sonarr and Radarr read the new audio languages.

## Examples

A Blu-ray remux, with *Audio Languages to Keep* set to `en` and *Remove Commentary Tracks* on.

```text title="Before"
Audio 1  English  TrueHD Atmos  8 channels
Audio 2  English  AC-3          6 channels
Audio 3  English  AC-3          2 channels  Commentary with the Director
Audio 4  French   AC-3          6 channels
```

```text title="After"
Removed 2 audio tracks
Removed: English, French
Tabularr did not pick audio 1 (English, TrueHD Atmos), because its language, English, is in Audio Languages to Keep.
Tabularr did not pick audio 2 (English, AC3), because its language, English, is in Audio Languages to Keep.
Tabularr picked audio 3 (English, AC3) to remove, because it is a commentary track, which Remove Commentary Tracks removes.
Tabularr picked audio 4 (French, AC3) to remove, because its language, French, is not in Audio Languages to Keep.
```

The same file with *Audio Languages to Keep* set to `ja`. Every track is English or French, so none would remain, and the task keeps them all, because a file always keeps at least one audio track.

```text title="After, with ja"
Every audio track is kept, because each one is outside Audio Languages to Keep and a file always keeps at least one audio track
Kept: English, English, English, French
Tabularr would remove audio 1 (English, TrueHD Atmos), because its language, English, is not in Audio Languages to Keep.
Tabularr would remove audio 2 (English, AC3), because its language, English, is not in Audio Languages to Keep.
Tabularr would remove audio 3 (English, AC3), because its language, English, is not in Audio Languages to Keep.
Tabularr would remove audio 4 (French, AC3), because its language, French, is not in Audio Languages to Keep.
```
