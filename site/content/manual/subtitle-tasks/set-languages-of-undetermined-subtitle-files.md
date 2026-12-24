---
title: Set Languages of Undetermined Subtitle Files
description: Set Languages of Undetermined Subtitle Files reads the text of a subtitle file whose name names no language, and renames it with the language the text reads as, so a player and a media server show the right language.
order: 22
covers:
  - task:f9075c79
  - src/Tasks/User/Subtitles/SetLanguagesOfUndeterminedSubtitleFiles.php
  - src/MediaProcessing/Subtitles/Analysis/Language/LanguageEvidence.php
help:
  - task:f9075c79
---

## When to use it

Reach for it when a player or a media server lists a subtitle file as Unknown, because its name carries no language, such as `Show - S01E04.srt`. The task reads the subtitle's text, and when the text reads clearly as one language it adds that language to the name, so the file becomes `Show - S01E04.en.srt`. A file Tabularr is not sure of keeps its name and is listed, so you choose its language yourself.

## What it does

A player and a media server read a subtitle file's language from its name. A file named without one shows as an unknown language, and a player that picks subtitles by language never picks it. The task reads the language from the subtitle's own words, the way [Check Actual Subtitle Language](/manual/check-tasks/check-actual-subtitle-language) does, and writes it into the name the way *Edit Subtitles* names files: the two-letter code after the name and before the tags, so `Show - S01E04.forced.srt` becomes `Show - S01E04.en.forced.srt`.

## How it works

<!-- task:summary f9075c79 -->

A run you start on a library or a folder looks in the library database for its files, so a file copied in since the last scan is found only by a run that reads the disk: one that names the file, one that a trigger or an API call starts, or one with *File List Source* set to *Disk*.

1. It passes over a subtitle file whose name already names a language.
2. It reads the file's text and asks which language it reads as.
3. When the answer is not sure, because the file holds too little text, two languages share its lines, two close languages read alike in it, or few of its words belong to a language Tabularr knows, the file keeps its name and its row says why, with the language it reads most like.
4. When *Languages to Set* lists languages and the text reads as another one, the file keeps its name.
5. When another file in the folder already has the new name, the file keeps its name and its row names the other file.
6. Otherwise it renames the file in its own folder. A file the library records keeps its history under the new name, and one it does not record is added under it.
7. After the run, it tells the media manager and the media servers about the new names when *Ask Connections to Rescan* is on. A media server that takes Tabularr's changes gets a library scan of each title folder, never a metadata refresh.

The task monitor's line says "Renamed to Show - S01E04.en.srt", with "The text reads as English." below it.

### Undo

The task never holds its output in *Staged Files*, because it renames a file where it stands and writes nothing new, and a language it is not sure of is never written. The run's row on the {page:Tasks} and its *Run Info* panel in [the task monitor](/manual/tasks/task-monitor) offer *Undo Rename*, which gives every subtitle its previous name back. [File History](/manual/tasks/file-history) records each rename as *Renamed*, and offers no *Restore* for it, because the file is the same. Nothing goes to [the trash](/manual/tasks/trash).

## What it needs

<!-- task:needs f9075c79 -->

It needs no outside tool. It reads SRT, ASS, SSA, and WebVTT files by default. An image-based subtitle, such as a SUP or a VobSub file, has no text to read.

## Options

<!-- task:options f9075c79 -->

### Languages to Set

The list starts blank, so a run writes whichever language the text reads as. Name languages, such as `en` and `es`, to rename only the files that read as one of them, and a file that reads as another language keeps its name.

## What it skips

<!-- task:skips f9075c79 -->

A file skipped with a reason keeps its name. To choose the language of a file Tabularr is not sure of, select it in the *Media Table* and open *Edit Subtitles*, whose *Label* step renames it.

## What overrides it

<!-- task:overrides f9075c79 -->

## Pitfalls and quirks

### A short subtitle is not read

Tabularr is sure of most languages from about 20 lines of dialogue on, and a few need more. A forced subtitle of fewer lines, or a file of songs and signs, often holds too little text to tell its language, so the task leaves it for you. Its row says so and names the language it reads most like.

### A dialect is written as its language

The text tells a language, not a region, so a subtitle in Brazilian Portuguese is named `pt`, not `pt-BR`. Rename it in *Edit Subtitles* when the region matters to you.

### Close languages may stay undetermined

Languages that share most of their words need more text. Indonesian, Malay, and Serbian in Latin letters need about 60 lines, and Croatian up to 200. Bosnian may stay undetermined in a long subtitle too, because its words are those of Croatian and Serbian. When the task is not sure, it leaves the file for you.

### A language Tabularr does not read stays undetermined

[The languages Tabularr reads](/manual/check-tasks/check-actual-subtitle-language#some-languages-are-never-compared) are listed with the task that checks subtitle languages. A subtitle in another language keeps its name, because the task does not take it for the closest one in the list.

## Examples

### A folder of new subtitles

A folder holds these files, and the run has *Languages to Set* blank:

| File | What its text holds | After the run |
|---|---|---|
| `Show - S01E04.srt` | 600 lines of English dialogue | `Show - S01E04.en.srt` |
| `Show - S01E04.forced.srt` | 300 lines of Spanish dialogue | `Show - S01E04.es.forced.srt` |
| `Show - S01E05.srt` | 12 lines of signs | Keeps its name, with "Tabularr is not sure which language the text is in, because there is too little text to tell" |
| `Show - S01E05.fr.srt` | French dialogue | Keeps its name, because the name already names a language |
