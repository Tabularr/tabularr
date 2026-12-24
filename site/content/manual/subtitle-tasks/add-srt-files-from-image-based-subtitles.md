---
title: Add SRT Files from Image-Based Subtitles
description: Add SRT Files from Image-Based Subtitles reads the PGS subtitle tracks of a Blu-ray video, the VobSub subtitle tracks of a DVD video, and the DVB subtitle tracks of a TV recording as text and writes them as SRT files beside the video, which wait in Staged Files for you to check.
order: 24
covers:
  - task:38fe7369
  - src/Tasks/User/Subtitles/AddSrtFilesFromImageBasedSubtitles.php
  - src/MediaProcessing/Subtitles/Ocr
moved_from:
  - /manual/subtitle-tasks/convert-embedded-image-based-subtitles-to-srt-files
  - /manual/subtitle-tasks/convert-embedded-picture-subtitles-to-srt-files
help:
  - task:38fe7369
---

## When to use it

Reach for it when a video's only subtitles are pictures of text, the PGS tracks a Blu-ray carries, the VobSub tracks a DVD carries, or the DVB tracks a TV recording carries, and you want a text subtitle: one a TV plays without making the server transcode the video, that you can search and correct, or that {task:4b48ea81} and {task:a5f62764} can work on. The SRT file goes beside the video and the image-based track stays in it. {task:e3d29fdc} writes the same SRT files and removes the image-based tracks from the video once you accept them, and {task:2cb5ac23} puts the text inside the video as an SRT track instead.

## What it does

A PGS, VobSub, or DVB track holds each line of a subtitle as a picture, and a player draws the picture over the video. Tabularr reads the text in each picture with Tesseract, an open source text reader, which reads each language with a model of that language. Tesseract misreads some letters, so the task repairs the mistakes it makes most often, such as a capital I read as `l` or `|`, a music note read as another sign, the word `No` of a dialogue line read as `= \[e}`, a dialogue dash read as `=`, and the star a French broadcaster sets before a line to show who speaks read as `x`. In English, French, Swedish, and Spanish text it makes every repair that *Repair Text Errors* of [Fix Subtitle Files](/manual/subtitle-tasks/fix-subtitle-files#the-ocr-repairs-follow-the-language-of-the-subtitle) makes in that language, such as `yOu` for `you`, `Dont` for `Don't`, and `lci` for `Ici`, and in French text it restores a lost cedilla, as in `Ça va`, and in English text a few more that only text read from a picture gets, such as `1 think` for `I think`. Every SRT file it writes waits in [Staged Files](/manual/tasks/staged-files) for you to read before it takes its place.

Measured on real English Blu-ray subtitles, one to three cues in a hundred still need a correction after the repairs, which is 7 to 18 cues of an episode of 600 cues. Most are a short cue read as other signs, a letter of a name read as another, or a small word read in capitals. In the other languages more cues need a correction: on subtitles drawn for the measurement, 4 to 7 cues in a hundred in Spanish, French, German, Dutch, Swedish, Polish, and Russian, 16 in Korean, and 29 in Greek. *Edit Cues*, in the row of the SRT file under *Outputs* on the *Staged Files* row, opens the file in the *Edit* step of [Edit Subtitles](/manual/media-table/edit-subtitles), where you correct those cues before you accept it. *Check Spelling* beside it shows each line of the text under the image it was read from, which makes a misread word easy to see.

## How it works

<!-- task:summary 38fe7369 -->

1. It looks in the library database for videos with a PGS, VobSub, or DVB track.
2. It reads the video's subtitle tracks, a Matroska file with mkvmerge and any other video, such as an MP4 file or a transport stream, from FFprobe's subtitle streams, and keeps each PGS, VobSub, and DVB track in a language of *Track Languages to Convert*.
3. It leaves a track it cannot read with a line that says why: a VobSub track of an MPG file or of a VOB file without its DVD's IFO file, a track tagged undetermined, a language Tabularr has no model of, a language whose model is not installed, or a track whose SRT file would take the name of a subtitle file already beside the video.
4. It extracts each track it reads and draws every cue of it on black, which is how Tesseract reads subtitles best. A VobSub track of a file other than Matroska is first copied alone into a Matroska file in the temp folder, from which mkvextract writes it, and that temp file is deleted at once. A VobSub track of a VOB file is read from the VOB itself, with the colors in the DVD's IFO file. A DVB track is copied out as a transport stream with FFmpeg, in any container, into the temp folder too. Before either copy, the task checks that the temp folder's disk has room for the track, and when it has none, the video fails with a line that names the folder, its free space, and the space the copy needs. The pictures of the cues are drawn into a folder of the temp folder as well, and the task checks the room for them the same way before it draws them. *Stop* deletes the copy and the pictures of a run at once, and *Clean Up Tabularr Data* deletes what a run ended some other way left behind once it is a day old.
5. It reads every cue with Tesseract and the model of the track's language, repairs the text, and leaves out a cue in which Tesseract read no text, which the task monitor counts. Tesseract reads the cues in batches of a hundred, and reads as many batches at once as {setting:tasks.max_parallel_workers} allows. A cue whose picture shows only dots is kept as `...`, because Tesseract reads no text in it.
6. It writes the cues as an SRT file named after the video, the language, and the track's kind, such as `Movie (2020).en.srt` or `Movie (2020).en.forced.srt`, and holds it in *Staged Files*, whatever *Finished Output* says.

The task monitor's line says "Read 1 image-based subtitle track as text". A track with a cue Tesseract read no text in, and left out, gets a line such as "Track 4 [EN]: 1 cue left out, Tesseract read no text in it.", and a track with none gets no line. The *Cues* column of *Outputs* on the *Staged Files* row counts the cues of each SRT file, with the same note under a file that has cues left out.

### Undo

Every SRT file waits in [Staged Files](/manual/tasks/staged-files), and nothing beside the video changes until you accept it. *Reject* moves the waiting file to [the trash](/manual/tasks/trash), or deletes it when the trash can't take it. After you accept it, the SRT file is a subtitle file of its own, which you delete or move to the trash as any other, and once the library lists it, it has a [File History](/manual/tasks/file-history) of its own.

## What it needs

<!-- task:needs 38fe7369 -->

It needs Tesseract and the model of each language it reads, which {page:Settings.Tools} installs: *Install* on the *Tesseract* line downloads the English model, and *Install* on the *Other Subtitle Languages* line the models of Spanish, French, German, Italian, Portuguese, Dutch, Swedish, Polish, Russian, Greek, and Korean. Tesseract's program comes from your system, and the Tesseract line says how to install it there. It also needs mkvmerge and mkvextract for a Matroska file, FFmpeg for any other container, and both FFmpeg and mkvextract for a VobSub track of a file other than Matroska.

While the English model is not installed, the task's row in *Run Task* says so, with where to install it. A run in which every video waits for a model that is not installed stops before its first video and names the model, and a run in which only some videos wait for it converts the others.

## Options

<!-- task:options 38fe7369 -->

### Track Languages to Convert

Only image-based subtitle tracks in these languages are read, English by default, so a run reads one language rather than every language a video holds, which spends the time of a Tesseract read on each track. Some releases tag English tracks `enm`, Middle English, which `en` does not cover, so `enm` is listed on its own. A track in another language is named in the task monitor with the reason. Clear the field to read every language Tabularr has a model of. A preset, a schedule, or a trigger saved before English became the default, with the field left blank, still reads every language.

## What it skips

<!-- task:skips 38fe7369 -->

A track tagged undetermined is left, because Tabularr does not know which model to read it with. {task:de89cee9} reads the language of a PGS, VobSub, or DVB track of an MKV, MP4, M4V, or MOV file first, and a later run of this task then reads it. A track of any other video is read once {task:4c0462e8} has made it an MKV file, which its line says.

## What overrides it

<!-- task:overrides 38fe7369 -->

*Finished Output* does not change what this task does: every SRT file waits in *Staged Files*, because a reading nobody checked would take the place of a subtitle with mistakes in it.

## Pitfalls and quirks

### The text has no italics

Tesseract reports no italics, so a line the picture shows in italics is written as plain text in the SRT file. *Edit Subtitles* adds italics where you want them.

### Chinese, Japanese, and Arabic are not read

Tabularr has no model of these languages, so a track in one of them is left with its reason.

### A VOB file needs the IFO file beside it
<!-- earlier name: a-vobsub-track-of-a-vob-or-an-mpg-file-is-not-read -->

A DVD keeps the language and the colors of its subtitles in its `.IFO` files and not in the `.VOB` files that hold the video. In a DVD folder copied whole, the two are beside each other: `VTS_01_0.IFO` belongs to `VTS_01_1.VOB`, `VTS_01_2.VOB`, and the other files whose names start with `VTS_01`. Tabularr reads the IFO file, never changes it, and names the SRT file after the VOB file, such as `VTS_01_1.en.srt`. When a DVD spreads one film over several VOB files, each VOB file gets SRT files of its own, whose times count from the start of that VOB file.

When the IFO file is missing, damaged, or from another disc, the VOB file is left with "The VOB file holds neither the language nor the colors of its VobSub subtitles, so Tabularr cannot read them", and the line under it names the IFO file. Copy that file from the DVD into the folder of the VOB file and run the task again. A VOB file that was given another name, such as `Movie.vob`, is left too, because Tabularr finds the IFO file by the name the DVD gave the VOB file. An MPG file has no IFO file, so its VobSub tracks are never read. A VobSub track that another program copied from a VOB file into an MKV file has no colors either, and is left with "Could not read the image-based subtitle, because its index file names no palette."

### A cue at the top and one at the bottom become one cue

A picture that shows two lines in two places, such as a sign at the top and dialogue at the bottom, is read as one cue whose lines follow each other from top to bottom, and the SRT file keeps no position.

## Examples

### An English Blu-ray film

`Heat (1995).mkv` holds two English PGS tracks, the full subtitles and the forced ones. With the defaults, the run writes `Heat (1995).en.srt` and `Heat (1995).en.forced.srt`, and both wait in *Staged Files*, where the tooltip of *Needs a look* says "Tesseract can misread a cue of an image-based subtitle, so the SRT file waits for you to check it in Edit Subtitles."

### A Spanish track without its model

With `es` added to *Track Languages to Convert*, the same film's Spanish PGS track is left with "Subtitle 5 is in Spanish, whose model is not installed." and "Press Install beside Other Subtitle Languages on Settings → Media Tools."
