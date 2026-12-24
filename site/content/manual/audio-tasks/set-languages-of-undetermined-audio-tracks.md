---
title: Set Languages of Undetermined Audio Tracks
description: Set Languages of Undetermined Audio Tracks gives an audio track tagged undetermined the title's original language when a media manager confirms it, or the language the speech language model hears in it, and lists every other undetermined track with why it was left.
order: 15
covers:
  - task:cf3a9da4
  - src/Tasks/User/Audio/SetUndeterminedAudioLanguages.php
  - src/Tasks/TrackEdit/UndeterminedLanguageFinder.php
  - src/Tasks/TrackEdit/UndeterminedLanguage.php
  - src/Tasks/TrackEdit/TrackPropertyEdit.php
  - src/MediaProcessing/SpokenLanguage
help:
  - task:cf3a9da4
---

## When to use it

Reach for it when:

- a media server or a player shows an audio track as *Unknown* or *Undetermined*
- a player picks the wrong track, or none, because one track names no language
- Sonarr or Radarr flags a file's language as unknown, or a filter for a language misses a file you know is in it

## What it does

Each audio track of a video carries a language tag, such as `eng` or `jpn`. Some releases leave it as `und`, undetermined, or leave it out, and a player then cannot pick the track by your language.

Without the speech language model, Tabularr cannot hear which language a track speaks, so the only language it can give a track is the title's original language, which TMDB, TVDB, Sonarr, or Radarr names. That language is right for the film's own track and wrong for a dub, a track spoken in another language, and the two look the same in a file.

The task therefore sets the original language only where it is confirmed: the track is the file's only audio track besides commentaries and audio descriptions, Sonarr or Radarr lists the file in the original language, which they read from the release's name when they imported it, and nothing names another language. Every other undetermined track is left, and the task monitor lists it with the language Tabularr found, if any, and why it left the track.

With the [speech language model](#hear-the-language-with-the-speech-language-model) installed, the task also listens to each undetermined track, and a language it hears confirms the track, whether it is the original language or another one, such as a dub's.

<!-- fold Why can a file's only track be a dub? -->
Many releases outside the United States carry only a dubbed track, such as a German release of an American film. Its single track is in German, while the film's original language is English. Sonarr and Radarr read the language from the release's name, such as GERMAN in it, so their listing tells such a file apart, while the file itself does not.
<!-- /fold -->

## How it works

<!-- task:summary cf3a9da4 -->

1. It reads the file's audio tracks from MediaInfo, from the library or from the file itself, and picks each one tagged `und` or with no language.
2. It reads the title's original language from the library, and the languages Sonarr or Radarr lists for the file.
3. With the speech language model installed, it listens to each undetermined track, as [Hear the language with the speech language model](#hear-the-language-with-the-speech-language-model) says.
4. For each undetermined track it finds the language and whether it is confirmed, as [What it decides](#what-it-decides) says.
5. It sets each confirmed language, and with *Allow Unconfirmed Languages* on, each one nothing confirms and nothing contradicts. An MKV is edited where it stands with mkvpropedit, and an MP4, an M4V, or a MOV is written again by FFmpeg with every stream copied as it is. That new file takes the old one's place, unless *Finished Output* is *Always Wait*. A MOV keeps only the languages of QuickTime's own list, so a MOV whose language is not on it, such as Zulu, is skipped with "A MOV file cannot hold the language Zulu. Convert this video to MKV first".

The task monitor reports "Set the language of 1 audio track to Japanese", with a line for each track it left.

### What it decides

| The track | What the task does |
|---|---|
| A commentary or an audio description | Leaves it, because such a track is often in another language than the film |
| One of several undetermined tracks | Leaves it, because it cannot tell which one is in the original language |
| A track beside another one already in the original language | Leaves it, because it is in another language |
| A track whose title, file name, or media manager names another language, or a dub | Leaves it and says what names the other language |
| The only track, which Sonarr or Radarr lists in the original language | Sets the original language |
| The only track of a file no media manager lists, or a track beside tracks in other languages | Leaves it and says it may be in the original language, unless *Allow Unconfirmed Languages* is on |

With the speech language model installed, what it hears decides first:

| What the model hears | What the task does |
|---|---|
| A language, and nothing names another one | Sets that language, the original one or another, a commentary's and an audio description's included |
| A language, and the media manager, the file name, or the track's title names a different one | Leaves the track and names both, such as "Tabularr heard German in it, but the media manager lists the file in Japanese" |
| The original language, in a file whose name says DUBBED or MULTI | Leaves the track, because a dub would not speak the original language |
| No clear language, because the track holds too little speech or its stretches sound like different languages | Decides from the library alone, as the table above says, and says why it heard nothing |

### Hear the language with the speech language model

The speech language model is an optional download on {page:Settings.Tools}: sherpa-onnx's programs, with Silero VAD, which finds the speech in a stretch of audio, and OpenAI's Whisper, which names the language of that speech. Tabularr installs it only when you press its *Install* button, on Windows, Linux, and macOS. It takes about 200 MB of disk space.

<!-- fold How does Tabularr listen to a track? -->
FFmpeg cuts 30-second stretches of the track at 30, 50, and 70 percent of its length, never its start, because a film opens with music and credits. Silero VAD keeps only the speech of each stretch, and a stretch with less than 5 seconds of speech is passed over, so music and effects decide nothing. Whisper then names the language of each stretch's speech. The track takes a language when at least two stretches name it and no stretch names another one. Where too few stretches hold speech, Tabularr listens at 20, 40, 60, and 80 percent too. The stretches are written to Tabularr's own runtime folder and deleted after, never beside the video.
<!-- /fold -->

Without the model, a run says once in its log that installing it lets the task confirm more tracks.

### Undo

An MKV's languages are written into the file right away, whatever *Finished Output* says. They are recorded before the edit, and *Restore* in its [File History](/manual/tasks/file-history) writes them back.

With *Finished Output* at *Always Wait*, a new MP4, M4V, or MOV waits in [Staged Files](/manual/tasks/staged-files), and the original stays in place and in use until you accept it. Once installed, an MP4's old copy is in [the trash](/manual/tasks/trash), and *Restore* puts it back.

## What it needs

<!-- task:needs cf3a9da4 -->

A run on a library or a folder looks in the library database for files with an undetermined audio track. A video copied in since the last scan is found only by a run that reads the disk: one that names the file, one a trigger or an API call starts, or one with *File List Source* set to *Disk*.

While the speech language model is not installed, the task's row in *Run Task* says so, with where to install it, and the task still runs with the languages a media manager confirms.

## Options

<!-- task:options cf3a9da4 -->

### Allow Unconfirmed Languages

With this on, a track also takes the original language when nothing confirms it and nothing names another language, such as the only audio track of a file that no media manager lists. A dub then takes the original language too.

Run it as a dry run first. The task monitor lists each file it would change, and clearing the check box beside a file whose track is a dub leaves that file out when you press *Run for Real*.

## What it skips

<!-- task:skips cf3a9da4 -->

## What overrides it

<!-- task:overrides cf3a9da4 -->

## Pitfalls and quirks

### Most undetermined tracks are left at the defaults

A track is confirmed only when Sonarr or Radarr lists its file. A library without them gets its languages set only with *Allow Unconfirmed Languages* on, after a dry run.

A file whose undetermined tracks were all left counts as blocked. The task monitor lists it under *Blocked* with the reason, and *Retry Blocked* runs the task again on those files alone, such as after you installed the speech language model. A file whose audio tracks all name their language needed nothing and is listed under *Unchanged*.

### A media server reads the language at its next scan

Turn on *Ask Connections to Rescan* for the run, so Sonarr, Radarr, and the media servers read the new languages without waiting for their own scan.

## Examples

A Japanese film whose one audio track is undetermined, which Radarr lists in Japanese, at the defaults.

```text title="Before"
Audio 1  Undetermined  AAC  2 channels
```

```text title="After"
Set the language of 1 audio track to Japanese
Set: Japanese

Audio 1  Japanese  AAC  2 channels
```

An American film whose one undetermined track Radarr lists in German, because the release was a German dub.

```text title="Result"
A media manager names another language than the title's original language
Left Audio 1, AC-3 undetermined. The title's original language is English, but the media manager lists the file in German.
```
