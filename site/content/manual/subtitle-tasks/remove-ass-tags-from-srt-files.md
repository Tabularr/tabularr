---
title: Remove ASS Tags from SRT Files
description: Remove ASS Tags from SRT Files strips the ASS override tags, such as {\c&H00FFFF&} and {\fnArial}, that a player shows as text in an SRT file, keeping italics, bold, and underline as SRT formatting and the position tags such as {\an8} that players read.
order: 8
covers:
  - task:49f1f2b8
  - src/Tasks/User/Subtitles/RemoveAssTagsFromSrtFiles.php
  - src/Tasks/User/Subtitles/AssSrtReport.php
  - src/MediaProcessing/Subtitles/Conversion/AssSrtTextConverter.php
  - src/MediaProcessing/Subtitles/Conversion/AssTagsKept.php
help:
  - task:49f1f2b8
---

## When to use it

Reach for it when a player shows `{\c&H00FFFF&}` or `{\fnArial}` on screen as part of the subtitle, or ignores a subtitle that holds such tags. It rewrites each SRT file beside a video in place, and keeps the position tags such as `{\an8}` that Plex, Jellyfin, and most players read. {task:f57a4307} does the same for the SRT tracks inside a video, except that it removes the position tags too.

## What it does

An SRT file converted from ASS by another tool often keeps the ASS override tags inside its lines. Some players read a few of them, such as `{\an8}` for a line at the top. Others show every tag as text, so the picture reads `{\fnArial}{\b1}Run!{\b0}`.

The task translates the tags SRT has a form for, keeps the tags its options keep, and removes the rest:

- `{\i1}`, `{\b1}`, and `{\u1}` become `<i>`, `<b>`, and `<u>`.
- The position tags `{\an1}` to `{\an9}` stay while *Keep Position Tags* is on, which it is by default, and so does every tag *Other Tags to Keep* lists.
- Colors, fonts, other positions such as `{\pos(10,20)}`, drawing shapes, and effects are removed.
- A cue left with no text is deleted.

Removing a position moves the line to the bottom of the picture. Cues that showed at the same time in different places would then sit over each other, so the task joins them into one cue, with the text from the top above the text from the bottom. A cue that keeps its `{\an8}` keeps its place at the top, so it stays a cue of its own.

## How it works

<!-- task:summary 49f1f2b8 -->

A run you start on a library or a folder looks in the library database for its files, so a file copied in since the last scan is found only by a run that reads the disk: one that names the file, one that a trigger or an API call starts, or one with *File List Source* set to *Disk*. A folder outside every library, and a library whose first scan has not finished, is read from the disk.

1. It takes each SRT file of the run, or each SRT file beside a video the run names.
2. It reads the file and converts its tags. A file that holds no ASS tag and no escape, or only tags the options keep, is skipped with "No ASS tags to remove", and nothing is written.
3. Where removing positions leaves cues showing at the same time, it joins them. An overlap shorter than half a second loses the earlier cue's tail instead. Cues whose placement stays keep their overlaps.
4. It writes the file in place, keeping its encoding, byte order mark, and line endings.

The task monitor's line says "Removed ASS tags", with a *Translated to SRT* row and a *Removed* row that count each kind of tag.

### Undo

With *Finished Output* at *Always Wait*, the rewritten subtitle waits in [Staged Files](/manual/tasks/staged-files) and the original stays in place and in use. *Accept* writes it over the original, and *Reject* moves it to the trash, so nothing has changed.

Unless *Finished Output* is *Always Wait*, the task copies the original subtitle to [the trash](/manual/tasks/trash) before it writes, and [File History](/manual/tasks/file-history) records the edit as the next version of the subtitle. *Restore* there puts the original back while the trash keeps the copy.

## What it needs

<!-- task:needs 49f1f2b8 -->

It needs no outside tool, because the conversion runs in Tabularr.

## Options

<!-- task:options 49f1f2b8 -->

The run panel warns that lines placed on screen without a kept position tag move to the bottom.

### Keep Position Tags

It is on by default, and it keeps `{\an1}` to `{\an9}`, the tags that put a cue at the top, the middle, or a side of the screen, which Plex, Jellyfin, and most players read in an SRT file. Turn it off for a player that shows them as text, and every line then shows at the bottom.

### Other Tags to Keep

It sits under *Advanced*, and each entry keeps one more ASS tag in the subtitle. An entry with no value, such as `pos`, keeps every `{\pos(...)}`, and an entry with its value, such as `fs20`, keeps only `{\fs20}`. An entry may be written with its backslash and braces, as `{\fs20}`. The drawing tag `p` is never kept, because its drawing commands would show as text, and a tag the task translates, such as `i`, becomes SRT formatting whatever the list says.

## What it skips

<!-- task:skips 49f1f2b8 -->

A file skipped with "No ASS tags to remove" is left byte for byte as it was.

A subtitle with a second name on disk, such as a file Sonarr hard-linked from its downloads, follows *Hard-Linked Files* on {page:Settings.Tasks}. At the default, *Edit a Copy*, the task gives the subtitle its own copy before it writes, so the other name keeps the original. *Skip* leaves the file with "The hard-linked file was skipped, because Hard-Linked Files is set to Skip", and the next run tries it again. *Edit in Place* changes both names. With *Finished Output* at *Always Wait*, accepting the staged file replaces the subtitle and leaves the other name as it was.

## What overrides it

<!-- task:overrides 49f1f2b8 -->

*Skip Processed Files* starts off, so a subtitle Bazarr replaced since the last run is read again, and *Skip Files in Use* starts on, because a player reading the subtitle would see it change.

## Pitfalls and quirks

### A sign placed another way moves to the bottom

A sign placed with `{\pos(...)}` or `{\move(...)}` rather than `{\an8}` loses its place, so it shows at the bottom, over the dialogue's place, unless *Other Tags to Keep* lists `pos` or `move`. With *Keep Position Tags* off, a sign placed with `{\an8}` moves to the bottom too.

### Cues that showed together become one

Two cues with their own places that showed at the same time become one cue with both texts, top first. A song line and a dialogue line can therefore share a cue.

## Examples

### Tags a player shows as text

`Show - S01E01.en.srt` holds three cues with ASS tags:

```srt
1
00:00:01,000 --> 00:00:03,500
{\an8}{\c&H00FFFF&}PREVIOUSLY{\c}

2
00:00:04,000 --> 00:00:06,000
{\i1}I told you.{\i0}

3
00:00:07,000 --> 00:00:09,000
{\fnArial}{\b1}Run!{\b0}
```

becomes

```srt
1
00:00:01,000 --> 00:00:03,500
{\an8}PREVIOUSLY

2
00:00:04,000 --> 00:00:06,000
<i>I told you.</i>

3
00:00:07,000 --> 00:00:09,000
<b>Run!</b>
```

The color and the font are removed, the italics and bold become SRT tags, and `{\an8}` stays, so `PREVIOUSLY` still shows at the top. With *Keep Position Tags* off, the first cue is `PREVIOUSLY` alone, at the bottom.
