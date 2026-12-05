---
title: Check Keyframe Gaps
description: Check Keyframe Gaps finds the keyframes of each MKV and lists the files whose keyframes sit further apart than the Keyframe Gap Limit, which makes seeking slow and streaming segments long.
order: 9
covers:
  - task:f85b4440
  - src/Tasks/User/Check/CheckKeyframeGaps.php
help:
  - task:f85b4440
---

## When to use it

Reach for it when seeking in a file lands seconds away from where you clicked, or a streamed file starts slowly after a seek. It measures the distance between keyframes from the frames themselves, without decoding the video.

## What it does

A player can only start the picture at a keyframe. Most encoders place one every few seconds, and at every scene cut. A file whose keyframes sit far apart makes a seek land far from the point you chose, or wait while the player decodes up to it, and a server streaming the file cuts long segments.

The task finds each keyframe by the mark its frame carries in the MKV, and measures the gap between each pair. A file with any gap over *Keyframe Gap Limit* is listed with its longest gap and where it starts.

## How it works

<!-- task:summary f85b4440 -->

1. It reads the header of every video frame in the MKV and keeps the frames marked as keyframes. It ignores the Cues, the index an MKV keeps of its keyframes, because a muxer can list every frame there or only some of the keyframes. A file that is not an MKV with a video track is skipped, and so is a video with fewer than 2 keyframes.
2. It measures the gap between each keyframe and the next, and counts the gaps over *Keyframe Gap Limit*.
3. A file with a gap over the limit is listed as *Long gap*, with its longest gap and the number of gaps over the limit. A file without one is listed as *Within limit*, as "No keyframe gap over 15.0 s" at a limit of 15 seconds, and its longest gap follows on a line of its own.

Each result names where the longest gap starts, the number of keyframes, and the limit. A file that cannot be opened or read, or that ends before a size it states, fails with the reason.

### Undo

It changes no file, so a run leaves nothing to undo. It holds nothing in [Staged Files](/manual/tasks/staged-files), moves nothing to [the trash](/manual/tasks/trash), and adds no version to a file's [File History](/manual/tasks/file-history).

## What it needs

<!-- task:needs f85b4440 -->

It needs no tool and no media information. It reads the header of every frame and steps over the picture, which on a local disk takes under a second for an episode. On a network share it can take as long as copying the file, because the share sends most of the file to reach the headers.

## Options

<!-- task:options f85b4440 -->

### Keyframe Gap Limit

The default is 15 seconds. A longer gap between keyframes makes playback start late and makes seeking and scrubbing slow, because a player can only start a picture at a keyframe. x264 and x265 allow up to about 10 seconds between keyframes by default, so a slow scene with no cuts can reach 10 seconds in a file that is fine, and the default lists none of those.

## What it skips

<!-- task:skips f85b4440 -->

## What overrides it

<!-- task:overrides f85b4440 -->

## Pitfalls and quirks

### A limit under 10 seconds lists many good files

Below 10 seconds, a file that x264 or x265 encoded at its default keyframe distance is listed whenever a scene runs long without a cut, as [Keyframe Gap Limit](#keyframe-gap-limit) explains. Keep the limit above 10 seconds.

### A library on a network share reads slowly

The task reads close to every byte of each file over a share, so a run over a large library on a NAS takes about as long as copying it. Run it on a few folders at a time, or on the server that holds the files.

### MKV only

The task reads MKV files only. A run picks no other files by default, and an MP4 you hand it through *Required Extensions* is skipped with "The file has no Matroska video track".

## Examples

An episode encoded with a 20-second keyframe distance.

| Result | Its line in the task monitor |
|---|---|
| *Long gap* | Longest keyframe gap 20.0 s, over 15.0 s |

Below it, "Longest gap starts at 0:21:14", "Keyframes: 206", "Keyframe gap limit: 15.0 s", and "4 gaps over 15.0 s".

An episode with a keyframe every 2 seconds.

| Result | Its line in the task monitor |
|---|---|
| *Within limit* | No keyframe gap over 15.0 s |

Below it, "Longest keyframe gap: 2.0 s", then where that gap starts, the number of keyframes, and the limit.
