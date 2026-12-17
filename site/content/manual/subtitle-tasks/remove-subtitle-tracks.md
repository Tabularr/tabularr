---
title: Remove Subtitle Tracks
description: Remove Subtitle Tracks takes subtitle tracks out of MKV, MP4, M4V, and MOV files by language, format, type, or position, so a player's menu holds only the subtitles you use.
order: 14
covers:
  - task:8ee24614
  - src/Tasks/User/Subtitles/RemoveSubtitleTracks.php
  - src/Tasks/TrackRemoval
help:
  - task:8ee24614
---

## When to use it

Reach for it when a video carries a dozen subtitle languages you never read, image subtitles a TV cannot show, or a commentary track in the way. It removes the tracks your rules name and keeps every other track as it was. {task:5cf91dee} is the same work with one rule, keep these languages.

## What it does

A disc rip or a release for many countries often carries every subtitle the source had: twenty languages, PGS and SRT copies of the same one, SDH and commentary tracks. Each costs a little room, and together they make a player's menu long and its default choice unreliable. Some players also transcode a video to burn in a PGS track they picked by default.

## How it works

<!-- task:summary 8ee24614 -->

1. It reads the video's subtitle tracks from the library's media information, or from the file when the scan has none.
2. It decides each track by the first of these rules that applies:
   1. a language of *Subtitle Languages to Remove*
   2. a format of *Subtitle Formats to Remove*
   3. a language outside *Subtitle Languages to Keep*
   4. a format outside *Subtitle Formats to Keep*
   5. SDH, commentary, and undetermined tracks, when their options are on

   *Subtitle Positions to Remove* narrows the result to the positions it lists.
3. When no rule removes a track, the file is left with "No subtitle track matches these options", and the details say why each track stays.
4. It writes a new file without the removed tracks, with mkvmerge for an MKV and FFmpeg for the MP4 family and MOV, so each file keeps its container. Every other track is copied as it is.
5. It keeps the original file and installs the new one in its place, or holds it in *Staged Files*.

The task monitor's line says "Removed 3 subtitle tracks", with a *Removed* tag for each track, named by its language, and its rule on hover.

### Undo

With *Finished Output* at *Always Wait*, the new file waits in [Staged Files](/manual/tasks/staged-files), and the original stays in place and in use. *Accept* installs it, and *Reject* moves it to the trash.

*Keep Tracks*, in the *Outputs* of the file's row in [Staged Files](/manual/tasks/staged-files#adjust-a-tasks-output), lists each track the task removed with the reason. Check a track to keep it, and *Apply* runs the task again on the original keeping it. *Keep This Track*, beside each removed track in the row's *Changes*, opens the same list with that track checked.

Unless *Finished Output* is *Always Wait*, the original moves to [the trash](/manual/tasks/trash) and the new file takes its path. [File History](/manual/tasks/file-history) records the new file as the next version, and *Restore* there, or *Restore Original* in the run's task monitor, puts the original back with every track while the trash keeps it.

## What it needs

<!-- task:needs 8ee24614 -->

It needs mkvmerge for an MKV and FFmpeg for the MP4 family and MOV. *original* in a language list needs the title's original language, which Sonarr, Radarr, or a metadata provider fills in.

## Options

<!-- task:options 8ee24614 -->

The run needs at least one rule, so a run with every option at its default asks for one before it starts.

### Languages

*Subtitle Languages to Keep* removes every tagged track in another language. *Subtitle Languages to Remove* removes the tracks in its languages. A language covers every way it is written, so `no` covers Norwegian Bokmål and Nynorsk, and `pt-BR` covers a track tagged `pob`. `original` stands for the title's original language, so `en, original` keeps English and, for a Japanese film, Japanese. A track with no language tag is never removed by a language list. *Remove Undetermined Subtitles* removes it.

### Formats

*Subtitle Formats to Keep* removes every track in another format, so `srt` alone removes PGS, VobSub, and ASS. *Subtitle Formats to Remove* removes the formats it names.

### Track Types

*Keep Forced Subtitles* lets a forced track past both language lists, since it translates signs and foreign lines of the audio. The format lists and the other track types still apply to it. *Remove SDH Subtitles* and *Remove Commentary Subtitles* read a track's flags and its title.

### Subtitle Positions to Remove

It counts the file's subtitle tracks from 1, with `last` for the final one. Alone, it removes the tracks at those positions. With another rule, it narrows that rule to the positions it lists.

A schedule and a trigger refuse a preset whose only rule is *Subtitle Positions to Remove*, because each later run of the same video would remove the track that moved into that position. [A trigger whose preset would change the video again at each call](/manual/settings/triggers#a-trigger-whose-preset-would-change-the-video-again-at-each-call) says what a trigger does with one.

## What it skips

<!-- task:skips 8ee24614 -->

A file left with a reason keeps every track as it was.

## What overrides it

<!-- task:overrides 8ee24614 -->

## Pitfalls and quirks

### A file can be left with no subtitles

The task removes every track the rules name, even when that is every track. The run panel warns of it. *Subtitle Languages to Keep* at `en` removes every subtitle of a film with none in English.

### original needs an original language

When Tabularr has no original language for a title, it cannot tell which track is the original. When *Subtitle Languages to Keep* names `original`, the task skips such a file with "Subtitle Languages to Keep names original, and the title has no original language", and every track stays, listed under *Kept*, even with `en, original`. In *Subtitle Languages to Remove*, `original` matches no track on such a title, and the details say "The title has no original language". A sync from Sonarr or Radarr, or a metadata provider, fills the original language in, and a later run then removes what the list asks.

### The whole file is written again

Removing a track means writing the whole file: the task needs room for a second copy, and the original then takes the same room in the trash.

## Examples

### A disc rip with many languages

`Movie (2020).mkv` holds subtitle tracks in English SRT, English PGS, French PGS, German PGS, and English SDH SRT. With *Subtitle Languages to Keep* at `en` and *Subtitle Formats to Keep* at `srt`:

| Track | Rule | Result |
|---|---|---|
| 1, English SRT | none | kept |
| 2, English PGS | Not in Subtitle Formats to Keep | removed |
| 3, French PGS | Not in Subtitle Languages to Keep | removed |
| 4, German PGS | Not in Subtitle Languages to Keep | removed |
| 5, English SDH SRT | none | kept |

The task monitor's line says "Removed 3 subtitle tracks".
