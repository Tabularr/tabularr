---
title: Add SRT Tracks from Image-Based Subtitles
description: Add SRT Tracks from Image-Based Subtitles reads the PGS, VobSub, and DVB subtitle tracks inside an MKV or MP4 as text and adds each as an SRT track beside it, keeping the image-based track, and the video waits in Staged Files for you to check the new tracks.
order: 26
covers:
  - task:2cb5ac23
  - src/Tasks/User/Subtitles/AddSrtTrackFromImageBasedSubtitles.php
  - src/Tasks/User/Subtitles/ImageBasedTrackReader.php
moved_from:
  - /manual/subtitle-tasks/add-srt-track-from-image-based-subtitles
help:
  - task:2cb5ac23
---

## When to use it

Reach for it when a video's only subtitles are image-based, the PGS tracks a Blu-ray carries, the VobSub tracks a DVD carries, or the DVB tracks a TV recording carries, and you want a text subtitle inside the video: one a TV plays without making the server transcode the video, and that travels with the video wherever it goes. The image-based track stays in the video beside it. {task:fe2ebb3f} puts each SRT track in the place of its image-based track instead, and {task:38fe7369} writes an SRT file beside the video.

## What it does

A PGS, VobSub, or DVB track holds each line of a subtitle as an image, and a player draws the image over the video. Tabularr reads the text in each image with Tesseract, exactly as {task:38fe7369} does, with the same models and the same repairs, and adds what it read as an SRT track right after the image-based track.

Tesseract misreads some cues, so the new video always waits in [Staged Files](/manual/tasks/staged-files) for you to check its SRT tracks before it takes the original's place, whatever *Finished Output* says. {task:38fe7369} gives what was measured of the misreadings in each language.

<!-- fold What is a staged copy? -->
The task writes a new copy of the video with the SRT tracks added and leaves the original as it is. The copy waits in a hidden `.tmp` folder beside the video, under a name that starts with a dot and ends in `.tabularr-part`, so that no library and no media server lists it, until you accept it, when it takes the original's place and the original goes to the trash, or reject it, when it goes to the trash itself.
<!-- /fold -->

## How it works

<!-- task:summary 2cb5ac23 -->

1. It looks in the library database for videos with a PGS, VobSub, or DVB track.
2. It reads the video's subtitle tracks, a Matroska file with mkvmerge and an MP4 from FFprobe's subtitle streams, and keeps each PGS, VobSub, and DVB track in a language of *Track Languages to Convert*.
3. It leaves a track it cannot read with a line that says why, as {task:38fe7369} does: a track tagged undetermined, a language Tabularr has no model of, or a language whose model is not installed. It also leaves a track whose SRT track is already in the video, which it knows by the language and the title it would give the new track.
4. It extracts each track it reads and reads every cue with Tesseract and the model of the track's language, as {task:38fe7369} does.
5. It writes a new copy of the video in one pass with every track of the original, and each SRT track right after the track it was read from, and checks the copy before it goes further.
6. It holds the copy in *Staged Files*, and the original stays in place and in use.

Each new track takes the language and the flags of the track it was read from, and a title that says so, such as "English (Converted from PGS)" beside a track titled English, or "Converted from VobSub" beside a track with no title. It is not the *Default* track, so a player shows what it showed before.

The task monitor's line says "Added 1 SRT track read from an image-based subtitle". A track with a cue Tesseract read no text in, and left out, gets a line such as "Track 4 [EN]: 1 cue left out, Tesseract read no text in it.", and the *Cues* column of *Outputs* on the *Staged Files* row counts the cues of each new track.

### Undo

Every new video waits in [Staged Files](/manual/tasks/staged-files), and nothing in the library changes until you accept it. *Edit*, beside a new track in the row's *Outputs*, opens [Edit Subtitles](/manual/media-table/edit-subtitles) on the waiting copy at its *Edit* step, so you can correct a misread cue before you accept the copy, and {task:c0729c4a} writes your cues into it. *Check Spelling* beside *Edit* shows each line of the text under the image it was read from, which makes a misread word easy to see. *Reject* moves the waiting copy to [the trash](/manual/tasks/trash), or deletes it when the trash can't take it. After you accept it, the original is in the trash, and *Restore* in its [File History](/manual/tasks/file-history) puts it back.

## What it needs

<!-- task:needs 2cb5ac23 -->

It needs Tesseract and the model of each language it reads, which {page:Settings.Tools} installs, as {task:38fe7369} does. It also needs mkvmerge and mkvextract for a Matroska file, FFmpeg for the MP4 family, and both FFmpeg and mkvextract for a VobSub track of a file other than Matroska.

While the English model is not installed, the task's row in *Run Task* says so, with where to install it. A run in which every video waits for a model that is not installed stops before its first video and names the model, and a run in which only some videos wait for it reads the others.

The copy that waits takes the video's disk space a second time until you accept or reject it, because it is the whole video with one more track. A 1080p episode of 217 MB waits as a copy of 217 MB, so a season of such episodes needs as much free space again on the disk that holds it.

## Options

<!-- task:options 2cb5ac23 -->

### Track Languages to Convert

Only image-based subtitle tracks in these languages get an SRT track, English by default, as {task:38fe7369} reads them. A track in another language is named in the task monitor with the reason. Clear the field to read every language Tabularr has a model of.

## What it skips

<!-- task:skips 2cb5ac23 -->

A MOV video with a track in a language that QuickTime's own list of languages does not hold, such as Filipino, is skipped with that reason in a dry run and in a real run, because the rewritten video would lose the language. Run {task:4c0462e8} on it first.

## What overrides it

<!-- task:overrides 2cb5ac23 -->

*Finished Output* does not change what this task does: every new video waits in *Staged Files*, because a reading nobody checked would sit in the video with mistakes in it.

## Pitfalls and quirks

### The text has no italics

Tesseract reports no italics, so a line the image shows in italics is plain text in the SRT track.

### A cue at the top and one at the bottom become one cue

An image that shows two lines in two places, such as a sign at the top and dialogue at the bottom, is read as one cue whose lines follow each other from top to bottom, and the SRT track keeps no position.

### An SRT track in an MP4 is timed text

An MP4 holds a text subtitle as timed text, which every MP4 player reads, so the new track of an MP4 is a timed text track with the same cues.

## Examples

An English Blu-ray film with one PGS track, at the defaults.

```text title="Before"
Subtitle 1  English  PGS  English  Default
```

```text title="After, waiting in Staged Files"
Added 1 SRT track read from an image-based subtitle

Subtitle 1  English  PGS  English                         Default
Subtitle 2  English  SRT  English (Converted from PGS)
```
