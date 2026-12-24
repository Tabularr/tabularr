---
title: Convert Image-Based Subtitles to SRT Files
description: Convert Image-Based Subtitles to SRT Files reads the PGS, VobSub, and DVB subtitle tracks inside an MKV or MP4 as text, writes them as SRT files beside the video, and removes the image-based tracks from the video once you accept the SRT files in Staged Files.
order: 29
covers:
  - task:e3d29fdc
  - src/Tasks/User/Subtitles/ConvertImageBasedSubtitlesToSrtFiles.php
help:
  - task:e3d29fdc
---

## When to use it

Reach for it when a video's only subtitles are image-based, the PGS tracks a Blu-ray carries, the VobSub tracks a DVD carries, or the DVB tracks a TV recording carries, and you want SRT files beside the video in their place, with no image-based track left in the video. {task:38fe7369} writes the same SRT files and keeps the image-based tracks, and {task:fe2ebb3f} puts the text inside the video as SRT tracks instead.

## What it does

The task reads each image-based track with Tesseract and writes its SRT file exactly as {task:38fe7369} does, with the same models, the same repairs, and the same names, such as `Movie (2020).en.srt`. It also writes a copy of the video without the tracks it read. The SRT files and the copy wait together in [Staged Files](/manual/tasks/staged-files) on one row, whatever *Finished Output* says, so you check the text before anything changes. {task:38fe7369} gives what was measured of the misreadings in each language.

When you accept the row, the SRT files go beside the video, and then the copy takes the video's place, with the video in [the trash](/manual/tasks/trash). If the copy cannot take its place, the SRT files stay beside the video, which keeps its image-based tracks, and accepting the row again puts the copy in place. When you reject it, the video stays as it was and the SRT files and the copy go to the trash.

<!-- fold What is a staged copy? -->
The task writes a new copy of the video without the image-based tracks and leaves the original as it is. The copy waits in a hidden `.tmp` folder beside the video, under a name that starts with a dot and ends in `.tabularr-part`, so that no library and no media server lists it, until you accept it, when it takes the original's place and the original goes to the trash, or reject it, when it goes to the trash itself.
<!-- /fold -->

## How it works

<!-- task:summary e3d29fdc -->

1. It looks in the library database for videos with a PGS, VobSub, or DVB track, in MKV, MP4, M4V, and MOV files.
2. It reads each track in a language of *Track Languages to Convert* as {task:38fe7369} does, and leaves a track it cannot read with a line that says why.
3. It writes each SRT file and holds it in *Staged Files*.
4. It writes a copy of the video without the tracks it read, with mkvmerge for a Matroska file and FFmpeg for the MP4 family, and holds the copy on the same row. A track it did not read stays in the copy.

The task monitor's line says "Read 1 image-based subtitle track as text". A track with a cue Tesseract read no text in, and left out, gets a line such as "Track 4 [EN]: 1 cue left out, Tesseract read no text in it.", and the *Cues* column of *Outputs* on the *Staged Files* row counts the cues of each SRT file.

### Undo

Nothing changes until you accept the row in [Staged Files](/manual/tasks/staged-files). *Edit Cues*, in the row of an SRT file under *Outputs*, opens the file in the *Edit* step of [Edit Subtitles](/manual/media-table/edit-subtitles), where you correct a misread cue before you accept it. *Check Spelling* beside it shows each line of the text under the image it was read from, which makes a misread word easy to see. *Reject* moves the SRT files and the copy to [the trash](/manual/tasks/trash), or deletes them when the trash can't take them. After you accept the row, the video with its image-based tracks is in the trash, and *Restore* in its [File History](/manual/tasks/file-history) puts it back.

## What it needs

<!-- task:needs e3d29fdc -->

It needs Tesseract and the model of each language it reads, which {page:Settings.Tools} installs, as {task:38fe7369} does. It also needs mkvmerge and mkvextract for a Matroska file, FFmpeg for the MP4 family, and both FFmpeg and mkvextract for a VobSub track of a file other than Matroska.

While the English model is not installed, the task's row in *Run Task* says so, with where to install it. A run in which every video waits for a model that is not installed stops before its first video and names the model, and a run in which only some videos wait for it reads the others.

The copy that waits takes the video's disk space a second time until you accept or reject it, because it is the whole video less the image-based tracks.

## Options

<!-- task:options e3d29fdc -->

### Track Languages to Convert

Only image-based subtitle tracks in these languages are read and removed, English by default, as {task:38fe7369} reads them. A track in another language stays in the video and is named in the task monitor with the reason. Clear the field to read every language Tabularr has a model of.

## What it skips

<!-- task:skips e3d29fdc -->

## What overrides it

<!-- task:overrides e3d29fdc -->

*Finished Output* does not change what this task does: the SRT files and the copy always wait in *Staged Files*, because a reading nobody checked would take the place of the image-based tracks with mistakes in it.

## Pitfalls and quirks

### A track that was not read stays

The copy keeps every track the run did not read as text, such as a track tagged undetermined or a track in a language left out of *Track Languages to Convert*, so a video can keep some image-based tracks after you accept it.

### Only MKV, MP4, M4V, and MOV files

Tabularr removes tracks only from these containers, so a transport stream or a VOB file is left with its reason. {task:4c0462e8} makes such a video an MKV file first, and keeps the subtitles of a VOB file only when the IFO file of its DVD is beside it.

## Examples

`Heat (1995).mkv` holds two English PGS tracks, the full subtitles and the forced ones. With the defaults, the run writes `Heat (1995).en.srt` and `Heat (1995).en.forced.srt` and a copy of the video without both PGS tracks, which wait together in *Staged Files*. After you accept the row, the video has no PGS track and the two SRT files are beside it.
