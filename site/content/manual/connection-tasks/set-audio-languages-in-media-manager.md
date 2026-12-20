---
title: Set Audio Languages in Media Manager
description: Set Audio Languages in Media Manager sets the audio languages Sonarr and Radarr record for each file to the languages the file holds, after a track edit changed them.
order: 3
covers:
  - task:1d5e6e3f
  - src/Tasks/User/Manage/UpdateMediaManagerFileLanguages.php
help:
  - task:1d5e6e3f
---

## When to use it

Use it after a track edit that removed an audio track or changed its language, when Sonarr or Radarr still lists the old languages, so their file names, searches, and custom formats use the wrong ones.

> [!CAUTION]
> The task carries the *Deprecated* label, because Sonarr and Radarr keep a language set this way for good: no refresh, rescan, or request hands the languages back to what the file says, so a later track edit leaves the record wrong again unless you run the task again. It still runs for you if you use it. If you do not use it yet, let Sonarr or Radarr read the languages from the file, which they do when they import it.

## What it does

A file's languages in Sonarr or Radarr decide its name, whether a custom format such as *Original Language* matches, and whether a search finds an upgrade. A file whose track was retagged from English to Japanese still counts as English there.

The task compares each file's audio languages with the ones Sonarr or Radarr has on record, and writes the file's real languages into that record:

| File's audio | Sonarr before | Sonarr after |
|---|---|---|
| Japanese, English | English | Japanese, English |

## How it works

<!-- task:summary 1d5e6e3f -->

1. It works one title at a time, and reads every file record Sonarr or Radarr has for the title.
2. It matches each selected file to its record by path. A file with no record fails with "Sonarr has no record of this file".
3. It reads the file's audio languages from its media information, in track order.
4. A file whose languages already match its record is left alone.
5. Once per title, it asks Sonarr or Radarr which languages they know, and looks up each of the file's languages there. A file with a language they have no name for is skipped, unless *Allow Partial Language Updates* is on.
6. It sends the changed records to Sonarr or Radarr in one request per title. A dry run sends nothing.

### Undo

The task changes no file. Set the languages back in Sonarr's or Radarr's file editor. A refresh or a rescan does not undo the change, because Sonarr and Radarr keep languages set through the file editor.

## What it needs

<!-- task:needs 1d5e6e3f -->

It needs a Sonarr or Radarr connection with a root folder that holds the title, and the title's files imported there. It also needs the file's media information, from a scan or read from the file during the run. A run lists only video files and disc images, so the subtitle and NFO files beside them are left out.

## Options

<!-- task:options 1d5e6e3f -->

### Allow Partial Language Updates

When the option is off, a file with even one language Sonarr or Radarr cannot name keeps its record as it is, so the record is never half right. When it is on, the record gets the languages they can name. A record that already has every language Sonarr or Radarr can name is up to date either way, so its file reads as such, as in the last row of the examples below.

## What it skips

<!-- task:skips 1d5e6e3f -->

A file the task cannot match or read is not skipped but fails, with "Sonarr has no record of this file", "Could not read the MediaInfo", "Sonarr did not list the languages it names", or "No media manager owns this title".

## What overrides it

<!-- task:overrides 1d5e6e3f -->

The check for a file in use starts off for this task, because it changes no file.

## Pitfalls and quirks

### The languages it sets stay fixed

The task writes the languages through the file editor of Sonarr or Radarr, the same way a person sets them by hand, and Sonarr and Radarr keep languages set that way. A later click on the "Refresh & Scan" button in Sonarr or Radarr, a rescan, a rename, or a change in the file's size leaves them as they are, even when the file's tracks change again, so run the task again after the next track edit. No request clears a language set by hand: an empty list and the language Unknown are kept as they are too.

### A partial update leaves the other languages out

With *Allow Partial Language Updates* on, the record holds only the languages Sonarr or Radarr can name. The next run compares the record with those languages only, so the file is left alone from then on, and the language Sonarr cannot name never gets into its record.

### Each version names its own languages

Sonarr and Radarr number their languages differently, and new versions add some. Radarr 7 knows Irish and Radarr 6 does not. The task sends only the languages your instance lists, so after an upgrade, a file that was skipped can be updated on the next run.

### A regional variant stays as recorded

Sonarr and Radarr list Portuguese (Brazil), Spanish (Latino), and Flemish beside Portuguese, Spanish, and Dutch. The task compares languages, not regions, so a file recorded as Portuguese (Brazil) with Portuguese audio is left alone. When the task changes the file's other languages, the record keeps Portuguese (Brazil). A language new to the record is added as the main language, such as Portuguese.

### Norwegian Bokmål and Nynorsk are Norwegian

Sonarr and Radarr have a single Norwegian. A track tagged Norwegian Bokmål or Nynorsk is recorded as Norwegian, and a file whose record already says Norwegian is left alone.

### Subtitle languages are not touched

The task writes only audio languages. Sonarr's subtitle languages for a file come from its own scan of the file and the subtitle files beside it.

## Examples

A title in Sonarr whose files had their tracks edited. In the last two rows Sonarr has no name for Welsh. *Allow Partial Language Updates* is off in the third row and on in the fourth.

| File's audio | Sonarr's record | Result |
|---|---|---|
| Japanese, English | English | Set the language to Japanese, English in Sonarr |
| English | English | Sonarr already has English |
| Japanese, Welsh | English | Skipped: Sonarr has no name for Welsh, so nothing is set while *Allow Partial Language Updates* is off |
| Japanese, Welsh | Japanese | Sonarr already has Japanese |
