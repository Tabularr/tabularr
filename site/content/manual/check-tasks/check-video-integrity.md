---
title: Check Video Integrity
description: Check Video Integrity decodes each video in full with FFmpeg and lists the files with a decoding error, a track that ends early, or timestamps that jump.
order: 7
covers:
  - task:0c099b81
  - src/Tasks/User/Check/CheckVideoIntegrity.php
help:
  - task:0c099b81
---

## When to use it

Reach for it after a disk or a transfer gave trouble, or when a file stutters, freezes, or stops partway in every player. It finds the damage and changes nothing.

## What it does

A file can be damaged and look fine: a download that resumed badly, a copy from a failing disk, or a bad encode. The damage often shows only when a player reaches it, as a green block, a freeze, a skip, or an early end.

The task plays the whole file through FFmpeg's decoder, as fast as the machine allows, and lists every file that reports an error. The first error is shown, so you can judge whether to replace the file.

## How it works

<!-- task:summary 0c099b81 -->

1. It reads the timestamps of every video and audio track with FFprobe. A track that ends more than *Early Track End Limit* before the duration the file states lists the file as *Corrupt*, and so does a track whose timestamps jump further than *Timestamp Gap Limit*. Such a file is not decoded. With both limits at 0, this step is left out.
2. It decodes the tracks *Tracks to Decode* names with FFmpeg, from the first frame to the last, and leaves the subtitles out.
3. Each error FFmpeg reports is compared with *Ignored FFmpeg Errors*. An error that contains one of its entries is counted as harmless, and any other one lists the file as *Corrupt* and stops its check.
4. A file with an error is listed as *Corrupt*, with "Found an integrity error" and the error below it. A file without one reads "No integrity errors found".

When FFmpeg printed lines that matched *Ignored FFmpeg Errors*, the result says how many, such as "3 lines matched Ignored FFmpeg Errors".

### Undo

It changes no file, so a run leaves nothing to undo. It holds nothing in [Staged Files](/manual/tasks/staged-files), moves nothing to [the trash](/manual/tasks/trash), and adds no version to a file's [File History](/manual/tasks/file-history).

## What it needs

<!-- task:needs 0c099b81 -->

The check takes as long as the machine needs to decode the file once, and the task allows two hours per file. Reading the timestamps adds about a second to an episode, and up to a minute to a movie with lossless audio.

## Options

<!-- task:options 0c099b81 -->

### Video Decoder

*Software* finds the most damage, because a GPU decoder hides some errors inside the picture. *Automatic* uses a GPU decoder that works on the machine. A named decoder fails every file on a machine that does not have it.

### Ignored FFmpeg Errors

The two default entries are messages FFmpeg prints for files that play correctly. Add a message you have checked is harmless in your library. Clearing the list makes every reported error fail the file.

## What it skips

<!-- task:skips 0c099b81 -->

## What overrides it

<!-- task:overrides 0c099b81 -->

*Skip Processed Files* starts on for this task, unlike the other checks, because a full decode is long. A file the task already checked is passed over on the next run, so turn it off to check the same files again.

*Dry Run* decodes nothing and lists every file with "Would check video integrity".

## Pitfalls and quirks

### A run over a library takes days

Every file is decoded in full, so a run over thousands of files takes as long as playing them through the decoder. Run it on a folder you suspect, or by a schedule at night, and leave *Skip Processed Files* on so a later run carries on where it stopped.

### A check that cannot finish fails the file

A file that takes longer than its time limit, a decoder that will not start, or timestamps FFprobe could not read, fails with "Could not check video integrity" rather than being listed as damaged. Raise *Time Limit Per File* for long 4K files.

### A copy can lose frames without a word

A disk with a small unreadable area gives mkvmerge only part of an MKV, and mkvmerge writes what it got without a warning. The tasks that rewrite a file compare the frames the source says it holds with the frames they wrote, and refuse such a file with "Part of the source could not be read". Only a file mkvmerge itself wrote says how many frames it holds, so a file from another program, such as FFmpeg or MakeMKV, can lose frames unnoticed. Run this check on the old and the new file to catch it.

### Only the first error is shown

The check stops at the first error that counts, so a file with damage in several places shows one. Replace the file rather than repair it.

## Examples

A file with damaged video halfway through.

| Result | Its line in the task monitor |
|---|---|
| *Corrupt* | Found an integrity error |

The line below it is the first error found. It is one of FFmpeg's own lines, such as `[matroska,webm] 0x00 at pos 11186132 (0xaaafd4) invalid as first byte of an EBML number`, or a gap in the timestamps, such as "The timestamps of audio stream 1 skip 2.0 s at 0:59".

A clean file with two harmless messages reads "No integrity errors found", with "2 lines matched Ignored FFmpeg Errors" below it.
