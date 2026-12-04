---
title: Check Video Truncation
description: Check Video Truncation asks FFmpeg for a frame just before the end each video states, and lists the files where none decodes, which marks a file cut short by a failed download or copy.
order: 10
covers:
  - task:0efa4f47
  - src/Tasks/User/Check/CheckVideoTruncation.php
  - src/MediaProcessing/Pipeline/Processors/FfmpegProcessor.php
help:
  - task:0efa4f47
---

## When to use it

Reach for it when a file stops before its end, or after a transfer that may not have finished. It reads a few seconds of each file, so it is far quicker than {task:0c099b81}.

## What it does

A file cut short keeps the duration its header states, so a player shows the full length and then stops early, or the seek bar runs past the end. A download that stopped, or a copy interrupted partway, leaves such a file.

The task asks FFmpeg to decode one frame a few seconds before the end the file states. A file where no frame comes out is listed as *Truncated*.

## How it works

<!-- task:summary 0efa4f47 -->

1. It reads the file's media information and skips a file with no video track.
2. FFmpeg seeks to *Probe Distance from End* seconds before the stated end and decodes one frame there.
3. A file is listed as *Truncated* with "The video is truncated, because no frame decodes 5 s before the end the file states" when FFmpeg runs and writes no frame.
4. A file whose frame is written reads "No truncation found" and is listed as *Complete*, whatever FFmpeg prints on the way. The line below it says what was measured, "A frame decodes 5 s before the end the file states".
5. When FFmpeg cannot finish, the file is *Failed* with "Could not check video truncation", because that tells nothing about the file. That happens when FFmpeg cannot start, when *Time Limit Per File* runs out, and when the run is stopped.

### Undo

It changes no file, so a run leaves nothing to undo. It holds nothing in [Staged Files](/manual/tasks/staged-files), moves nothing to [the trash](/manual/tasks/trash), and adds no version to a file's [File History](/manual/tasks/file-history).

## What it needs

<!-- task:needs 0efa4f47 -->

FFmpeg decodes the probe frame, so a run is refused before it starts when FFmpeg is missing, with "Check Video Truncation cannot run" and the path it looked for. *Run Task*, a schedule, the API, and `bin/run.php` on the command line are all checked. The media information comes from the library, or from MediaInfo when the library has none.

## Options

<!-- task:options 0efa4f47 -->

### Probe Distance from End

The default probes 5 seconds before the end. A larger window catches a file cut short by less, because the probe then lands inside what is missing, and a smaller one passes such a file.

## What it skips

<!-- task:skips 0efa4f47 -->

## What overrides it

<!-- task:overrides 0efa4f47 -->

*Dry Run* reads no file and lists each one with "Would check the last 5 s for truncation".

## Pitfalls and quirks

### Any file without a frame there is listed, cut or not

The frame is the only test, so a file that FFmpeg reads and cannot get a picture from is listed too. That includes a video with a codec FFmpeg has no decoder for, which FFmpeg reports as "Decoding requested, but no decoder found". FFmpeg's lines reach the run log with {setting:task_log_level} at Debug, so read them before you replace the file.

### A video track that ends early reads as truncated

The probe measures back from the end of the file, not of the video. A file whose audio runs on for 10 seconds past its picture has no frame in the last 5 seconds, so it is listed although nothing is missing. Raise *Probe Distance from End* past the gap to pass it.

### A cut MP4 may have no index to read

An MP4 keeps its index at the end unless it was written for streaming, so a cut one cannot be opened at all. FFmpeg reports "moov atom not found", and the file is listed as *Truncated* when the library still holds its media information. With none, MediaInfo finds no video track either, and the file reads "The file has no video track" under *Skipped*.

### A cut AVI or TS can pass

An AVI can write a frame from what is left of it, and a TS works out its stated end from its last data, so a cut one simply states a shorter end. {task:0c099b81} decodes the whole file and catches both.

### A file cut short by less than the window passes

A file missing 2 seconds still has a frame 5 seconds before its stated end. Raise *Probe Distance from End* to catch it.

### A wrong program at the FFmpeg path refuses the run

The program at {setting:tools.ffmpeg_path} is asked for its version once, and an answer that does not start with "ffmpeg version" counts as FFmpeg missing. The run is refused with the path and the first line the program printed. A copy of FFprobe saved as `/usr/local/bin/ffmpeg` reads "The program at /usr/local/bin/ffmpeg is not FFmpeg", followed by the FFprobe banner it answered with. No file is read, so none is listed as *Truncated* by mistake.

### Damage near the end passes when a frame still comes out

The task asks for one frame, so damage after it goes unread. {task:0c099b81} reads the whole file.

## Examples

A season of two-minute episodes at the default *Probe Distance from End* of 5 seconds, each a real file.

| File | What it holds | Result | Its line in the task monitor |
|---|---|---|---|
| `Show (2019) - S01E01.mkv` | The whole episode | *Complete* | No truncation found |
| `Show (2019) - S01E02.mkv` | The first half of the file, copied short | *Truncated* | The video is truncated, because no frame decodes 5 s before the end the file states |
| `Show (2019) - S01E03.mkv` | The whole episode, with damage 6 seconds before the end | *Complete* | No truncation found |
| `Show (2019) - S01E04.ts` | The first half of a TS | *Complete* | No truncation found |
| `Show (2019) - S01E05.mkv` | One minute of video, with two minutes of audio | *Truncated* | The video is truncated, because no frame decodes 5 s before the end the file states |
| `Show (2019) - S01E06.mp4` | The first half of an MP4, with no index left | *Skipped* | The file has no video track |

Each *Complete* line carries "A frame decodes 5 s before the end the file states" below it.
