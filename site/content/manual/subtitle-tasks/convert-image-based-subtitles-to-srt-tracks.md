---
title: Convert Image-Based Subtitles to SRT Tracks
description: Convert Image-Based Subtitles to SRT Tracks reads the PGS, VobSub, and DVB subtitle tracks inside an MKV or MP4 as text and puts an SRT track in the place of each, and the video waits in Staged Files for you to check the new tracks.
order: 30
covers:
  - task:fe2ebb3f
  - src/Tasks/User/Subtitles/ConvertImageBasedSubtitlesToSrtTracks.php
help:
  - task:fe2ebb3f
---

## When to use it

Reach for it when a video's only subtitles are image-based, the PGS tracks a Blu-ray carries, the VobSub tracks a DVD carries, or the DVB tracks a TV recording carries, and you want text subtitles inside the video in their place, with no image-based track left. {task:2cb5ac23} adds the same SRT tracks and keeps the image-based tracks, and {task:e3d29fdc} writes SRT files beside the video instead.

## What it does

The task reads each image-based track with Tesseract exactly as {task:2cb5ac23} does, with the same models and the same repairs, and writes a new copy of the video in which an SRT track holds the text in the place of each track it read, as {task:5ae46524} replaces an ASS track. Each SRT track keeps the position, the language, the title, and the flags of the track it was read from.

Tesseract misreads some cues, so the new video always waits in [Staged Files](/manual/tasks/staged-files) for you to check its SRT tracks before it takes the original's place, whatever *Finished Output* says. {task:38fe7369} gives what was measured of the misreadings in each language.

<!-- fold What is a staged copy? -->
The task writes a new copy of the video with the SRT tracks and leaves the original as it is. The copy waits in a hidden `.tmp` folder beside the video, under a name that starts with a dot and ends in `.tabularr-part`, so that no library and no media server lists it, until you accept it, when it takes the original's place and the original goes to the trash, or reject it, when it goes to the trash itself.
<!-- /fold -->

## How it works

<!-- task:summary fe2ebb3f -->

1. It looks in the library database for videos with a PGS, VobSub, or DVB track, in MKV, MP4, M4V, and MOV files.
2. It reads each track in a language of *Track Languages to Convert* as {task:2cb5ac23} does, and leaves a track it cannot read with a line that says why.
3. It writes a new copy of the video in one pass, with each SRT track in the place of the track it was read from and every other track as it was, and checks the copy before it goes further.
4. It holds the copy in *Staged Files*, and the original stays in place and in use.

The task monitor's line says "Converted 1 image-based subtitle track to SRT". A track with a cue Tesseract read no text in, and left out, gets a line such as "Track 4 [EN]: 1 cue left out, Tesseract read no text in it.", and the *Cues* column of *Outputs* on the *Staged Files* row counts the cues of each new track.

### Undo

Every new video waits in [Staged Files](/manual/tasks/staged-files), and nothing in the library changes until you accept it. *Edit*, beside a new track in the row's *Outputs*, opens [Edit Subtitles](/manual/media-table/edit-subtitles) on the waiting copy at its *Edit* step, so you can correct a misread cue before you accept the copy, and {task:c0729c4a} writes your cues into it. *Check Spelling* beside *Edit* shows each line of the text under the image it was read from, which makes a misread word easy to see. *Reject* moves the waiting copy to [the trash](/manual/tasks/trash), or deletes it when the trash can't take it. After you accept it, the original is in the trash, and *Restore* in its [File History](/manual/tasks/file-history) puts it back.

## What it needs

<!-- task:needs fe2ebb3f -->

It needs Tesseract and the model of each language it reads, which {page:Settings.Tools} installs, as {task:38fe7369} does. It also needs mkvmerge and mkvextract for a Matroska file, FFmpeg for the MP4 family, and both FFmpeg and mkvextract for a VobSub track of a file other than Matroska.

While the English model is not installed, the task's row in *Run Task* says so, with where to install it. A run in which every video waits for a model that is not installed stops before its first video and names the model, and a run in which only some videos wait for it reads the others.

The copy that waits takes the video's disk space a second time until you accept or reject it.

## Options

<!-- task:options fe2ebb3f -->

### Track Languages to Convert

Only image-based subtitle tracks in these languages become SRT tracks, English by default, as {task:38fe7369} reads them. A track in another language stays as it is and is named in the task monitor with the reason. Clear the field to read every language Tabularr has a model of.

## What it skips

<!-- task:skips fe2ebb3f -->

A MOV video with a track in a language that QuickTime's own list of languages does not hold, such as Filipino, is skipped with that reason in a dry run and in a real run, because the rewritten video would lose the language. Run {task:4c0462e8} on it first.

## What overrides it

<!-- task:overrides fe2ebb3f -->

*Finished Output* does not change what this task does: every new video waits in *Staged Files*, because a reading nobody checked would take the place of the image-based tracks with mistakes in it.

## Pitfalls and quirks

### The text has no italics

Tesseract reports no italics, so a line the image shows in italics is plain text in the SRT track.

### An SRT track in an MP4 is timed text

An MP4 holds a text subtitle as timed text, which every MP4 player reads, so the new track of an MP4 is a timed text track with the same cues.

## Examples

An English Blu-ray film with one PGS track, at the defaults.

```text title="Before"
Subtitle 1  English  PGS  English  Default
```

```text title="After, waiting in Staged Files"
Converted 1 image-based subtitle track to SRT

Subtitle 1  English  SRT  English  Default
```
