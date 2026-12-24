---
title: Set Languages of Undetermined Subtitle Tracks
description: Set Languages of Undetermined Subtitle Tracks reads the text of each subtitle track inside a video that is tagged undetermined, and tags it with the language the text reads as.
order: 23
covers:
  - task:de89cee9
  - src/Tasks/User/Subtitles/SetLanguagesOfUndeterminedSubtitleTracks.php
  - src/MediaProcessing/Pipeline/Processors/FfmpegProcessor.php
  - src/MediaProcessing/Subtitles/Analysis/Language/LanguageEvidence.php
  - src/MediaProcessing/Subtitles/Ocr/PictureSubtitleOcr.php
help:
  - task:de89cee9
---

## When to use it

Reach for it when a player lists a subtitle track inside a video as an unknown or undetermined language, because the track carries no language tag. The task reads the track's text, and when the text reads clearly as one language it tags the track with that language. A PGS, VobSub, or DVB image-based subtitle is read too once Tesseract and its models are installed on {page:Settings.Tools}. A track Tabularr is not sure of keeps its tag and is listed, so you choose its language yourself in *Edit Tracks*.

## What it does

A player and a media server read a subtitle track's language from its tag. A track tagged `und`, or with no tag, shows as an unknown language, and a player that picks subtitles by language never picks it. The task reads the language from the track's own words, the way [Check Actual Subtitle Language](/manual/check-tasks/check-actual-subtitle-language) does, and writes it into the track's tag.

## How it works

<!-- task:summary de89cee9 -->

1. It looks in the library database for videos whose media information lists a subtitle track with no language. A video the scan has not read yet is missed, unless the run reads the disk: a run a trigger or an API call starts, or one with *File List Source* set to *Disk*.
2. It reads an MKV's subtitle tracks with mkvmerge, and an MP4's, an M4V's, or a MOV's with FFprobe beside its stored media information, and takes each one tagged `und` or with no tag. An MP4, an M4V, or a MOV whose stored media information is older than the file is left until a scan reads it again, because its tracks may not be the file's.
3. A PGS, VobSub, or DVB image-based subtitle is read with Tesseract when Tesseract runs and at least one of its models is installed, and otherwise keeps its tag with a row that says what reads it. A VobSub track of an MP4 or an M4V is first copied alone into an MKV file in the temp folder, and a DVB track is copied out as a transport stream there, and each copy is deleted once the track is read. Tesseract reads pictures of the cues that Tabularr draws into a folder of the temp folder. When the temp folder's disk has no room for the copy or the pictures, the video fails with a line that names the folder, its free space, and the space they need. *Stop* deletes the copy and the pictures of a run at once, and *Clean Up Tabularr Data* deletes what a run ended some other way left behind once it is a day old.
4. It copies each text track out of the video and reads which language it reads as. Of an image-based track, Tesseract reads 60 cues spread over the track with every installed model at once, and their text is read the same way. Fewer cues left more tracks unsure, and no number of cues set a wrong language.
5. A track Tabularr is not sure of keeps its tag, and the row says why: too little text, two languages in its lines, another language in more than a third of its cues, two close languages that read alike, or few words of a language Tabularr knows. The row names the language it reads most like. A track of one language with a few cues of another, such as a song, is still set.
6. When *Languages to Set* lists languages and a track reads as another one, the track keeps its tag.
7. For an MKV, it writes each language into the file's header with mkvpropedit, where the file stands.
8. For an MP4, an M4V, or a MOV, it writes a new file with FFmpeg that copies every track and carries the new languages, and installs it in the original's place, unless *Finished Output* is *Always Wait*. A MOV keeps only the languages of QuickTime's own list, so a MOV whose subtitle reads as a language not on it, such as Zulu, is skipped with "A MOV file cannot hold the language Zulu. Convert this video to MKV first".

The task monitor's line says "Set the language of 2 subtitle tracks", with a tag for each track, such as "Subtitle 1: English", and a line for each track it left.

### Undo

An MKV is edited where it stands, right away and whatever *Finished Output* says, so [the trash](/manual/tasks/trash) keeps no copy of it. The run stores the track properties it changed, and *Restore* on the old version in [File History](/manual/tasks/file-history) writes them back with mkvpropedit. An edit that is cut short, such as by a full disk or a power cut, is undone, as [Edit Tracks](/manual/edit-tasks/edit-tracks#undo) describes.

With *Finished Output* at *Always Wait*, a new MP4, M4V, or MOV waits in [Staged Files](/manual/tasks/staged-files), and the original stays in place and in use until you accept it. *Reject* moves the new file to the trash.

Once the new file is installed, the original is in the trash and the new file has its path, and *Restore* in *File History* puts the original back while the trash keeps it.

## What it needs

<!-- task:needs de89cee9 -->

A run that reads the library database finds a video by the media information a library scan reads.

While Tesseract's English model is not installed, the task's row in *Run Task* says so, with where to install it, and the task still sets the language of text tracks. A run in which every video's undetermined tracks are pictures that wait for the model stops before its first video and names the model.

## Options

<!-- task:options de89cee9 -->

### Languages to Set

The list starts blank, so a run writes whichever language a track's text reads as. Name languages, such as `en` and `es`, to tag only the tracks that read as one of them, and a track that reads as another language keeps its tag.

## What it skips

<!-- task:skips de89cee9 -->

A video skipped with a reason keeps every tag. To choose the language of a track the task left, select the video in the *Media Table* and open *Edit Tracks*.

## What overrides it

<!-- task:overrides de89cee9 -->

## Pitfalls and quirks

### An image-based subtitle is read only with Tesseract

A PGS, VobSub, or DVB track is a series of pictures. Tabularr reads its text with Tesseract, which {page:Settings.Tools} says how to install, and the language models *Install* there downloads. A track whose language has no installed model is read with the models that are installed, so its text may read as no language Tabularr is sure of, and *Install* on the *Other Subtitle Languages* line lets it read. An image-based track keeps its `und` tag while Tesseract or every model is missing, and is named in the row, so you can set it in *Edit Tracks*.

### A track in two languages keeps its tag

A dual subtitle, which shows two languages in every cue, and a track whose cues take turns in two languages keep their tag, because either language alone would be half the truth. The row says why and names the language it reads most like.

### A forced track is often too short

Tabularr is sure of most languages from about 20 lines of dialogue on. Indonesian, Malay, and Serbian in Latin letters need about 60 lines, and Croatian up to 200. Bosnian may stay undetermined in a long track too, because its words are those of Croatian and Serbian. A forced track of fewer lines often holds too little text to tell its language, so the task leaves it and says so.

### A language Tabularr does not read stays undetermined

[The languages Tabularr reads](/manual/check-tasks/check-actual-subtitle-language#some-languages-are-never-compared) are listed with the task that checks subtitle languages. A track in another language keeps its tag, because the task does not take it for the closest one in the list.

### A dialect is written as its language

The text tells a language, not a region, so a track in Brazilian Portuguese is tagged `pt`, not `pt-BR`. Set the region in *Edit Tracks* when it matters to you.

### A media server reads the language at its next scan

Turn on *Ask Connections to Rescan* for the run, so Plex, Jellyfin, and Emby read the new languages without waiting for their own scan.

## Examples

### A video with three undetermined tracks

`Movie (2020).mkv` holds these subtitle tracks, all tagged `und`:

| Track | What it holds | After the run |
|---|---|---|
| Subtitle 1, SRT | English dialogue | Tagged English |
| Subtitle 2, SRT | 8 lines of French signs | Keeps `und`, with "Subtitle 2: Tabularr is not sure which language the text is in, because there is too little text to tell. It reads most like French." |
| Subtitle 3, PGS | English pictures | Tagged English, when Tesseract and its English model are installed. Without them it keeps `und`. When the file's only undetermined tracks are pictures, its reason names what is missing, such as "Tesseract's English model is not installed", with "Subtitle 3 is an image-based subtitle (PGS), whose language Tabularr reads once Tesseract and its English model are installed, so it stays undetermined." and the step that installs it below. |

The task monitor's line says "Set the language of 2 subtitle tracks", or "Set the language of 1 subtitle track" without Tesseract.
