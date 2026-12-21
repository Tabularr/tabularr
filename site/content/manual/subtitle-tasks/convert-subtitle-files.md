---
title: Convert Subtitle Files
description: Convert Subtitle Files turns the ASS, SSA, and VTT files beside your videos into SRT, which every player reads, or an SRT file into a styled ASS file with the font, size, and colors you choose.
order: 5
covers:
  - task:a5f62764
  - src/Tasks/User/Subtitles/ConvertSubtitles.php
  - src/MediaProcessing/Subtitles/Conversion/ConvertPreview.php
help:
  - task:a5f62764
---

## When to use it

Reach for it when a TV or a player shows no subtitle for a video whose subtitle file is ASS or VTT, or when you want SRT subtitles drawn in a font and size of your own. It converts the files beside a video. {task:5ae46524} and {task:4f522198} convert the tracks inside one.

## What it does

SRT is the one subtitle format every player and media server reads. A subtitle downloaded from a fan group often comes as ASS, and one from a streaming source as VTT, and some TVs and older players show neither. Converting such a file to SRT keeps every line and its timing, and drops what SRT cannot hold, such as positions, colors, and effects.

The other way, an SRT file has no style of its own, so each player draws it in its own font. Converting it to ASS writes the font, size, color, outline, and shadow into the file, so every player that reads ASS draws it the same.

## How it works

<!-- task:summary a5f62764 -->

A run you start on a library or a folder looks in the library database for its files, so a file copied in since the last scan is found only by a run that reads the disk: one that names the file, one that a trigger or an API call starts, or one with *File List Source* set to *Disk*. A folder outside every library, and a library whose first scan has not finished, is read from the disk.

1. It takes each subtitle file of the run, or each file beside a video the run names. A run from Sonarr or Radarr names the imported video, and the task works on the subtitle files beside it.
2. It checks the file's format against *Output Subtitle Format*. It converts ASS to SRT, SSA to SRT, VTT to SRT, and SRT to ASS, and leaves any other pair as it is.
3. It never overwrites a file: when a file with the subtitle's name and the new extension is already beside it, the subtitle is skipped.
4. It converts the text as the Convert step of *Edit Subtitles* previews it. ASS to SRT keeps italics and bold as SRT tags and a line at the top as `{\an8}`, turns `\N` into a line break, and drops every other tag, such as colors, fonts, and underline. VTT to SRT keeps the cue text with its italic, bold, and underline tags, drops the cue settings, the cue names, the notes, and the voice, class, and timestamp tags, and writes an entity such as `&amp;` as its character. SRT to ASS writes one style from the *ASS Style* options.
5. With *Keep Original Subtitle* off, the converted file replaces the source under the new extension. With it on, the converted file is written beside the source, which stays.

The task monitor's line says "Converted ASS to SRT", or the pair of the file.

### Undo

With *Finished Output* at *Always Wait*, the converted file waits in [Staged Files](/manual/tasks/staged-files) and the source stays in place and in use. *Accept* puts the converted file in place, and *Reject* moves it to the trash, so nothing has changed.

Unless *Finished Output* is *Always Wait*, with *Keep Original Subtitle* off, the source moves to [the trash](/manual/tasks/trash) and the converted file takes its place under the new extension. [File History](/manual/tasks/file-history) records it as the next version of the subtitle, and *Restore* there puts the source back while the trash keeps it. With *Keep Original Subtitle* on, the source never moves, and deleting the converted file undoes the run.

## What it needs

<!-- task:needs a5f62764 -->

It needs no outside tool, because the conversion runs in Tabularr. It reads the subtitle's text, so a file Tabularr cannot read fails with "Could not read the subtitle".

## Options

<!-- task:options a5f62764 -->

### Output Subtitle Format

SRT converts every ASS, SSA, and VTT file of the run, and leaves the SRT files as they are. ASS converts every SRT file, and leaves the others. A run over a folder with both kinds therefore converts one kind and skips the other with "SRT cannot be converted to SRT", which is expected.

### ASS Style

These options shape the ASS file an SRT becomes, and do nothing for a conversion to SRT. The sizes are on a scale where the picture is 1080 high, so a *Font Size* of 52 is about 5 percent of the picture height on any video.

## What it skips

<!-- task:skips a5f62764 -->

A subtitle the task leaves alone is listed with its reason, and the file itself is never touched.

## What overrides it

<!-- task:overrides a5f62764 -->

*Skip Processed Files* starts off. A file already in the run's output format is skipped as not convertible, and if the task remembered it, a later run with the other format would skip it too. *Update Filename Version Tag* is hidden, because a version tag in a subtitle's name would break its pairing with the video.

## Pitfalls and quirks

### Styled ASS loses its look

A sign, a song, or a caption that an ASS file places, colors, or animates becomes a plain line in SRT. The text stays, a line at the top keeps `{\an8}`, and every other position, color, and effect goes. Keep the ASS file with *Keep Original Subtitle* when it carries signs you want to see.

### An existing SRT stops the conversion

The task never replaces a file it did not convert. When `Show - S01E01.en.srt` already exists, `Show - S01E01.en.ass` is skipped with "The target subtitle already exists". Remove or rename the SRT first to convert the ASS.

### Every file of one kind is skipped in a mixed folder

A run converts one way, so in a folder of SRT and ASS files, one kind is always skipped as not convertible. The skipped files are not wrong, and the next run with the other *Output Subtitle Format* converts them.

## Examples

### An ASS subtitle to SRT

`Show - S01E01.en.ass` holds two lines, the second in italics and broken in two:

```ass
Dialogue: 0,0:00:01.00,0:00:03.50,Default,,0,0,0,,Where were you last night?
Dialogue: 0,0:00:04.00,0:00:06.00,Default,,0,0,0,,{\i1}At the lake.{\i0}\NWith Sam.
```

becomes `Show - S01E01.en.srt`

```srt
1
00:00:01,000 --> 00:00:03,500
Where were you last night?

2
00:00:04,000 --> 00:00:06,000
<i>At the lake.</i>
With Sam.
```

A VTT file with the same two cues converts to the same SRT, and a cue setting such as `line:10%` is dropped.

### An SRT subtitle to ASS

With *Output Subtitle Format* at ASS and the default style, the same SRT becomes an ASS file whose one style reads:

```ass
Style: Default,Arial,52,&H00FFFFFF,&H000000FF,&H00000000,&H00000000,0,0,0,0,100,100,0,0,1,2.5,1,2,10,10,40,1
```

The italics become `{\i1}At the lake.{\i0}`, and the line break becomes `\N`.
