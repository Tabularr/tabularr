---
title: Edit Subtitle Files
description: Edit Subtitle Files writes the cues you changed by hand in the Edit step of Edit Subtitles into each SRT, ASS, SSA, or WebVTT file, and keeps the original in the trash.
order: 17
covers:
  - task:364c2758
  - src/Tasks/User/Subtitles/EditSubtitleFiles.php
  - src/MediaProcessing/Subtitles/Editing/SubtitleCueEditor.php
help:
  - task:364c2758
---

## When to use it

*Edit Subtitles* runs this task when you save its *Edit* step, where you change the text and times of cues, split, merge, insert, and delete them, find and replace text, and shift cues. It never appears in *Run Task*, because it needs the cues the *Edit* step holds.

## What it does

Some fixes no option makes, such as a cue that holds an advertisement and a line of dialogue, where you want the dialogue and not the ad, or a line the subtitle got wrong. The *Edit* step lets you make each change yourself and see it on the video, and this task writes the file as you left it.

## How it works

<!-- task:summary 364c2758 -->

1. It takes the files the *Edit* step lists, each with every cue as you left it. A file that changed since the *Edit* step read it, by its size or modified time, is skipped, and the task monitor and the toast name it and tell you to open it in *Edit Subtitles* again, so your changes never land on text you did not see.
2. A file whose cues are as the file holds them is counted as needing no change.
3. It writes each cue in the file's own format. A cue you did not change stays as it was. An ASS or SSA cue keeps its style, and a WebVTT cue keeps its position and its identifier, which the *Edit* step does not show. A cue you inserted takes the style or position of the cue before it, and a cue whose text you empty is left out. The header, styles, and notes of a WebVTT, ASS, or SSA file stay where they were.
4. The new text keeps the original's encoding, byte order mark, and line endings.
5. It copies the original into the trash, then writes the new text over the file under its own name, so the file still pairs with its video.

The task monitor's line says "Wrote 6 cues as they were edited".

### Undo

With *Finished Output* at *Always Wait*, the edited subtitle waits in [Staged Files](/manual/tasks/staged-files) and the original stays in place and in use. *Accept* installs the edited text and keeps a copy of the original, and *Reject* moves the edited copy to the trash, so nothing has changed.

An SRT file that {task:38fe7369} read from pictures, and that still waits in *Staged Files*, is edited where it waits: the edited cues are written into the waiting file, with no copy in the trash, and the file keeps waiting until you accept or reject it there.

Unless *Finished Output* is *Always Wait*, the task copies the original subtitle to [the trash](/manual/tasks/trash) before it writes, in the folder of its title. [File History](/manual/tasks/file-history) records the edit as a new version of the subtitle, and *Restore* there, or *Restore Original* in the run's task monitor, puts the original back. The copy lasts as long as the trash keeps it.

## What it needs

<!-- task:needs 364c2758 -->

It needs no outside tool. It needs the cues of the *Edit* step of *Edit Subtitles*, so it runs only from there.

## Options

<!-- task:options 364c2758 -->

The task takes no options of its own, because the *Edit* step holds every change. It takes *Skip Files in Use* and *Ask Connections to Rescan* from the launch.

## What it skips

<!-- task:skips 364c2758 -->

A skipped file keeps its text.

## What overrides it

<!-- task:overrides 364c2758 -->

The options every other task shares are hidden, because the *Edit* step names each file and each cue.

## Pitfalls and quirks

### Signs you type in a WebVTT cue

A WebVTT file gives `&`, `<`, and `-->` a meaning of their own, and an empty line ends a cue. Type them in a cue as you want to see them, and the task writes each so that a player shows what you typed. A tag such as `<i>` or `<v Name>` stays a tag.

### A subtitle inside a video is edited by another task

When you save the *Edit* step with a changed track inside a video, {task:b6201732} writes it into the video.

### The warnings do not stop a save

The *Edit* step warns of a cue that overlaps the next one, a cue that ends before it starts, and a cue with no text. Each is your choice to make, so the task writes the first two as they are in a subtitle file, and leaves out a cue whose text you emptied. A cue that had no text before you opened the file stays as it was. In [a track inside a video](/manual/subtitle-tasks/edit-embedded-subtitles), a cue that ends before it starts ends where it starts.

When no cue of a subtitle has text anymore, *Save* leaves that subtitle out. To remove a whole file, use *Move to Trash* in *Edit Subtitles*.

## Examples

### Cutting an ad out of a line of dialogue

The *Clean* step removes this cue, because its first line is an ad:

```text
2
00:00:03,500 --> 00:00:06,000
Subtitles by SubsWorld. Visit www.subsworld.example
I was at the harbor.
```

In the *Edit* step, delete the first line of its text and save. The file keeps the cue with its line of dialogue alone, and the original waits in the trash.
