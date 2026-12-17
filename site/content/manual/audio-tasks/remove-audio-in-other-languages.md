---
title: Remove Audio in Other Languages
description: Remove Audio in Other Languages takes every audio track outside the languages you keep out of MKV, MP4, M4V, and MOV files, which are English, Middle English, and multiple languages by default, and never leaves a file without audio.
order: 6
covers:
  - task:3bb18fdb
  - src/Tasks/User/Audio/RemoveNonEnglishAudio.php
  - src/Tasks/TrackRemoval/TrackRemovalReport.php
  - src/MediaProcessing/Pipeline/Services/TrackRemovalWriter.php
help:
  - task:3bb18fdb
---

## When to use it

Reach for it when you want each file to keep only the audio languages you listen to. To remove tracks by codec, channels, role, or position, use {task:57ce6efd}.

## What it does

A film or an anime release often carries dubs in several languages. They cost space, and a player that ignores your language choice may start one of them.

The task removes every audio track whose language is outside *Audio Languages to Keep*, keeps the rest in their order with their flags, and rewrites the file in its own container.

## How it works

<!-- task:summary 3bb18fdb -->

1. It reads the file's audio tracks from MediaInfo, from the library or from the file itself.
2. It marks a track for removal when its language is not in *Audio Languages to Keep*. A track with no language, or tagged `und`, stays unless *Remove Undetermined Audio* is on.
3. A file with nothing to remove is left as it was. It skips a file that is not an MKV, MP4, M4V, or MOV, and a file that would lose every audio track.
4. It rewrites the file without those tracks: an MKV with mkvmerge, an MP4, M4V, or MOV with FFmpeg, each in its own container. Unless *Finished Output* is *Always Wait*, the new file takes the old one's place and the old one goes to the trash.

The task monitor reports "Removed 1 audio track", with a tag for each track that went, named by its language.

### Undo

With *Finished Output* at *Always Wait*, the new file waits in [Staged Files](/manual/tasks/staged-files), and *Reject* moves it to the trash.

*Keep Tracks*, in the *Outputs* of the file's row in [Staged Files](/manual/tasks/staged-files#adjust-a-tasks-output), lists each track the task removed with the reason. Check a track to keep it, and *Apply* runs the task again on the original keeping it. *Keep This Track*, beside each removed track in the row's *Changes*, opens the same list with that track checked.

Once installed, the old file is in [the trash](/manual/tasks/trash) with every track it had. Its [File History](/manual/tasks/file-history) shows the removal between the two versions, and *Restore* on the old version puts it back.

## What it needs

<!-- task:needs 3bb18fdb -->

An MKV needs {setting:tools.mkvmerge_path}, and an MP4, M4V, or MOV needs {setting:tools.ffmpeg_path}. The track titles of an MP4, M4V, or MOV are read with {setting:tools.mediainfo_path}, so the new file keeps them.

A run on a library or a folder looks in the library database for videos that have both an audio track to remove and one to keep. That leaves out a video that would lose every audio track, and a video copied in since the last scan. A run that reads the disk checks every video it reaches: one that names the file, one a trigger or an API call starts, or one with *File List Source* set to *Disk*.

## Options

<!-- task:options 3bb18fdb -->

### Audio Languages to Keep

The list matches by family: `en` keeps every English track, `en-US` only American English. `no` keeps Norwegian Bokmål and Nynorsk as well. Some releases tag English tracks `enm`, the code for Middle English, which `en` does not cover, so the default lists `enm` on its own. The default also keeps `mul`, the code for a track in several languages. A track tagged `und`, the code for an undetermined language, or with no tag at all, is decided by *Remove Undetermined Audio* before this list is read, so `und` in the list changes nothing. Add the language of a title you watch in its original, such as `ja`, to keep its original audio too.

### Remove Undetermined Audio

When the option is off, a track with no language stays, whatever the list says. Many older releases tag their main track `und`, so removing undetermined tracks can take away the one you listen to. When it is on, such a track goes too, but a file that would lose every track is still left alone.

## What it skips

<!-- task:skips 3bb18fdb -->

A file in another container is checked only when it has a track to remove, so an AVI that is all English reads as unchanged rather than skipped.

## What overrides it

<!-- task:overrides 3bb18fdb -->

Turn on *Ask Connections to Rescan* for the run so Sonarr and Radarr read the new audio languages.

## Pitfalls and quirks

### A file in only one other language is left alone

A Japanese film with only Japanese audio would lose every track. A run on a library or a folder leaves it out, and a run that names the file skips it with "No audio tracks would remain". Add `ja` to the list when you keep such films, so the task removes any other language they carry.

### A music file is left alone

The task reads only videos, so a run on a folder passes over the music beside the episodes. An MP3 or a FLAC could not be rewritten anyway, because only MKV, MP4, M4V, and MOV files are.

### An AVI or WebM is skipped

Only MKV, MP4, M4V, and MOV files are rewritten. Convert other files with {task:4c0462e8} first.

## Examples

An anime episode with Japanese and English audio, at the defaults. The Japanese track goes, and the English one stays where it was.

```text title="Before"
Audio 1  Japanese  AAC  2 channels  Default
Audio 2  English   AAC  2 channels
```

```text title="After"
Removed 1 audio track
Removed: Japanese

Audio 1  English   AAC  2 channels
```

A Japanese film whose only audio is Japanese, at the defaults, in a run that names the file.

```text title="Before, a film in one language"
Audio 1  Japanese  DTS-HD MA  6 channels  Default
```

```text title="After, a film in one language"
Skipped   No audio tracks would remain. Add one of this file's languages to Audio Languages to Keep
```

An episode whose only audio is English, at the defaults.

```text title="After, nothing to remove"
Every audio track is in English, Middle English, or Multiple languages
```

An episode that also has a track with no language tag reads "Every audio track is in English, Middle English, or Multiple languages or has no language tag" while *Remove Undetermined Audio* is off, and a file with no audio reads "The file has no audio tracks".
