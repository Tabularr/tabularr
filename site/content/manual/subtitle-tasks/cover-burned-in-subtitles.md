---
title: Cover Burned-in Subtitles
description: Cover Burned-in Subtitles writes an ASS file of opaque boxes beside an SRT subtitle, timed to its cues, so a player draws a box over subtitles burned into the picture and shows the SRT text on it.
order: 10
covers:
  - task:47b73511
  - src/Tasks/User/Subtitles/CoverBurnedInSubtitles.php
  - src/MediaProcessing/Subtitles/Cover
help:
  - task:47b73511
---

## When to use it

Reach for it when a video has subtitles burned into the picture, in a language you do not read or with mistakes, and you have an SRT file with the lines you want. The task turns the SRT into an ASS file whose every line sits on a black box, timed a little wider than the line, so the box hides the burned-in text under it. The video itself is never changed.

## What it does

Burned-in subtitles are part of the picture, so no player can turn them off. Showing a second subtitle on top leaves both readable at once. An ASS subtitle can draw each line on an opaque box, and a box at the same place as the burned-in line covers it.

The task builds that box from the SRT you have:

- Each cue gets a box that appears a little before it and stays a little after it, so the burned-in line never shows at either edge.
- A short gap between two cues closes, so the box does not blink off between them.
- Each line gets a no-break space on both sides, so the box reaches a little past the burned-in text.

## How it works

<!-- task:summary 47b73511 -->

A run you start on a library or a folder looks in the library database for its files, so a file copied in since the last scan is found only by a run that reads the disk: one that names the file, one that a trigger or an API call starts, or one with *File List Source* set to *Disk*. A folder outside every library, and a library whose first scan has not finished, is read from the disk.

1. It takes each SRT file of the run, or each SRT file beside a video the run names.
2. With *Fix Subtitles First* on, its default, it cleans and fixes the subtitle in memory with the Fix options, as {task:dca621c0} would, shaped toward one wide line. The SRT file itself is never rewritten.
3. It times each box: *Box Lead Time* and *Box Hold Time* widen it, *Close Box Gaps* joins it to the next box when the gap between the cues is *Maximum Gap to Close* or less, and a box never runs past the next one's start.
4. It writes the ASS script, one style from the *Box* options and one line per cue, to `<video name>.<language>.ass` beside the SRT, as the Cover step of *Edit Subtitles* previews it.
5. A cover an earlier run wrote at that name is replaced. A styled subtitle at that name, which is not a cover, stops the task, and both files stay.
6. With *Keep Original Subtitle* off, the SRT moves to the trash once the cover is in place.
7. With *Finished Output* at *Always Wait*, it does neither yet: the cover waits in [Staged Files](/manual/tasks/staged-files) beside the SRT, as [Undo](#undo) says.

The task monitor's line says "Covered 2 cues", with "Closed 1 gap" when it joined boxes and "Replaced the earlier cover" when one was there.

### Undo

With *Finished Output* at *Always Wait*, the cover waits in [Staged Files](/manual/tasks/staged-files), and nothing in the folder changes: a cover an earlier run wrote stays at its name, and the SRT stays too. *Accept* puts the new cover at its name, moves the earlier cover to the trash, and with *Keep Original Subtitle* off moves the SRT there as well. *Reject* moves the new cover to the trash and leaves every other file as it was. *Accept* refuses when a file came to the cover's name, or the earlier cover changed or is gone, since the cover was staged, because it replaces only the file that was there. Its message says which, such as "A file took the name `Show - S01E01.en.ass` after the output was staged.", so reject the cover and run the task again. At *Wait When Unsure*, the task has no measure of its own, so every cover takes its place at once.

*Open in Edit Subtitles*, in the *Outputs* of the row in *Staged Files*, opens [Edit Subtitles](/manual/media-table/edit-subtitles) on the SRT, on the *Cover* step with the options of the run, where you move a box or change an option and apply it again. The new cover waits in *Staged Files* in place of the one that waited.

When the cover is installed, a cover an earlier run wrote moves to [the trash](/manual/tasks/trash), and *Keep Original Subtitle* off moves the SRT there too. [File History](/manual/tasks/file-history) records the cover as a new file and the SRT as moved to the trash, and *Restore* there puts the SRT back while the trash keeps it. Deleting the cover undoes the rest, because the video and, by default, the SRT are never changed.

## What it needs

<!-- task:needs 47b73511 -->

It needs no outside tool. The player needs to draw ASS subtitles, as VLC, mpv, and Kodi do, and a font with the name of *Font Name*, which each player finds among its own fonts. A media server that cannot draw ASS on a client burns the cover into the picture as it streams, which costs a video transcode.

## Options

<!-- task:options 47b73511 -->

### Timing

*Box Lead Time* and *Box Hold Time* widen each box past its cue, 200 milliseconds each by default. With *Extend Top Boxes* off, a box at the top only starts earlier, since a cue at the top is often a sign shown for its own time.

### Box

The sizes are on a scale where the picture is 288 high, whatever the video's size, so a *Font Size* of 20 is about 7 percent of the picture height. *Box Padding* widens the box on every side, and *Bottom Margin* places it. Match the box to the burned-in line by watching a few lines in the player, then adjust and run again. The font, the colors, and the padding sit under *Advanced*.

### Fix Subtitles First and the Fix options

*Fix Subtitles First* cleans and fixes each subtitle before it is covered, with the Fix options under *Advanced*, below the cover's own. Their defaults are those of {task:dca621c0} with *Advanced One-Line Reshape*, since a wide box over one line covers better than a narrow box over two. The [Fix Subtitle Files page](/manual/subtitle-tasks/fix-subtitle-files#options) explains each. The *Cover Without Fix* preset turns *Fix Subtitles First* off for a subtitle already fixed.

## What it skips

<!-- task:skips 47b73511 -->

A refused box option stops the run before any file, with "A box option has a value the cover cannot write". *Font Name* takes letters, digits, spaces, dots, dashes, and underscores, and each color is written as `#RRGGBB`.

## What overrides it

<!-- task:overrides 47b73511 -->

*Skip Processed Files* starts off, so a run with new options replaces an earlier cover. *Update Filename Version Tag* is hidden, because a version tag in the cover's name would break its pairing with the video.

## Pitfalls and quirks

### The cover keeps its SRT's flags

The cover's name is the video's name, the SRT's language, its `.forced`, `.sdh`, and `.commentary` flags, and `.ass`. A full and a forced SRT of one language write two covers, `Show - S01E01.en.ass` and `Show - S01E01.en.forced.ass`, and a player reads the second as forced, as it reads the SRT. `.default` is left out, so the cover never becomes the subtitle a player turns on by itself.

### A player shows both subtitles

A player shows the cover as one more subtitle track. Choose it in the player, and leave the SRT off, or both show, one on the box and one under it.

### A box can miss the burned-in line

A burned-in line higher in the picture, or in a larger font, shows past the box. Raise *Bottom Margin*, *Font Size*, or *Box Padding*, and run again, which replaces the earlier cover.

## Examples

### Two cues with a short gap

`Show - S01E01.en.srt` holds:

```srt
1
00:00:01,000 --> 00:00:03,500
Where were you last night?

2
00:00:04,000 --> 00:00:06,000
<i>At the lake.</i>
With Sam.
```

With the defaults, `Show - S01E01.en.ass` holds this style and these two lines, each with a no-break space at both ends:

```ass
Style: Default,Arial,20.0,&H00FFFFFF,&H0000FFFF,&H00000000,&H00000000,-1,0,0,0,100,100,0,0,3,3.0,0.0,2,10,10,26,1
Dialogue: 0,0:00:00.80,0:00:03.80,Default,,0,0,0,, Where were you last night? 
Dialogue: 0,0:00:03.80,0:00:06.20,Default,,0,0,0,, {\i1}At the lake.{\i0} With Sam. 
```

The first box starts 200 milliseconds early and runs on to the second, since the half-second gap is below *Maximum Gap to Close*. The second line is joined onto one row by *Fix Subtitles First*. Border style 3 draws the opaque box, and the task monitor's line says "Covered 2 cues" with "Closed 1 gap".
