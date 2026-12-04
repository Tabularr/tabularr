---
title: Check Browser Stream Skips
description: Check Browser Stream Skips predicts where Plex Web in Chrome, Edge, or Brave jumps ahead in an HEVC MKV, and lists the files with more such skips than the Stream Skip Limit.
order: 8
covers:
  - task:f87fd7d4
  - src/Tasks/User/Check/CheckBrowserStreamSkips.php
  - src/Streaming/PlexWebSegmentDrops.php
help:
  - task:f87fd7d4
---

## When to use it

Reach for it when an HEVC episode jumps several seconds ahead in Plex Web in a Chromium browser, while it plays through in Firefox and in the Plex apps. It names the files and the places where that happens, without playing them.

## What it does

Plex Web streams an HEVC file to the browser in pieces that each start at a keyframe. Chrome, Edge, and Brave read each piece in 128 KiB blocks. When a block ends inside the frame right after a certain kind of keyframe, an open GOP keyframe whose time equals the first frame it shows, the browser throws the whole piece away without an error, and playback jumps to the next one.

The task:

1. Finds each keyframe by the mark its frame carries.
2. Reads the frames around it.
3. Works out where those blocks fall.
4. Lists each place where the browser would skip.

A file with more skips than *Stream Skip Limit* is listed. The fix is a new encode with closed GOPs, or a different player for that file.

## How it works

<!-- task:summary f87fd7d4 -->

1. It looks in the library database for MKV files the scan found with an HEVC video track, and the run's file filters narrow that list. A video the scan has not read yet is missed, unless the run reads the disk: a run a trigger or an API call starts, or one with *File List Source* set to *Disk*.
2. It reads the MKV's video track. A file that is not an MKV with a video track is skipped.
3. It skips a video whose first video track is not HEVC, a video track compressed inside the file, and one that states no frame rate.
4. It reads the header of every video frame and keeps the frames marked as keyframes, with the size of each and of the frame after it. It ignores the Cues, the index an MKV keeps of its keyframes, because a muxer can list every frame there or only some of the keyframes.
5. It works out each place where Plex Web's piece would end in the wrong spot, and how many seconds the browser would skip there.
6. A file with more skips than *Stream Skip Limit* is listed as *Skips*, with the count, the seconds in all, and the limit, such as "3 stream skips found, 30.0 s in all, over the limit of 0". A file with skips at or under the limit names them too and is listed as *Within limit*, and a file with none reads "No stream skips found" with its number of keyframes.

The first 20 skips are listed by position and length, such as "0:12:40 for 10.0 s", and a line says how many more there are. A file that cannot be opened or read, or that ends before a size it states, fails with the reason.

### Undo

It changes no file, so a run leaves nothing to undo. It holds nothing in [Staged Files](/manual/tasks/staged-files), moves nothing to [the trash](/manual/tasks/trash), and adds no version to a file's [File History](/manual/tasks/file-history).

## What it needs

<!-- task:needs f87fd7d4 -->

It needs the media information a library scan reads to find the video, and reads the file itself, with no tool and no connection to Plex. It reads the header of every frame and steps over the picture, which on a local disk takes under a second for an episode. On a network share it can take as long as copying the file, because the share sends most of the file to reach the headers.

## Options

<!-- task:options f87fd7d4 -->

### Stream Skip Limit

At the default 0, any file with a skip is listed. Raise it to list only the files with many skips, such as 5 to pass a file with one or two skips you can live with.

## What it skips

<!-- task:skips f87fd7d4 -->

## What overrides it

<!-- task:overrides f87fd7d4 -->

## Pitfalls and quirks

### It predicts, it does not play

The prediction follows the way Plex Media Server laid out its pieces when the check was written. A later Plex release that cuts its pieces differently can skip in other places, or not at all.

### A server with a changed transcoder skips less than the check says

Some people who run a Plex server stop these skips by putting a small script in front of Plex's transcoder, so that every stream it starts gets one more option, `-format_options movflags=+skip_sidx`. On such a server the skips stop. The pieces Plex Web receives are then laid out differently from the ones the check works out, so the check still lists skips that no longer happen there. Read its list as the skips the files would have without the script.

A Plex update replaces the transcoder and so removes the script, and the skips come back until the script is put back. From then on the check's list matches what the browser does again.

<!-- fold What is Plex's transcoder? -->

The transcoder is the program Plex Media Server runs to turn a file into the stream a player receives. For Plex Web in a browser it repackages the video into the small pieces this page describes, and it decides where each piece starts and ends. It comes with Plex and lives in Plex's own program folder, which is why a Plex update writes over anything put in its place.

<!-- /fold -->

<!-- fold What does a script in front of it mean? -->

Plex starts the transcoder by its file name. The real transcoder is renamed, and a short script takes its old name. Plex then runs the script, and the script runs the real transcoder with the options Plex asked for plus the one added to it.

<!-- /fold -->

### Only HEVC in an MKV is read

The task selects MKV files whose media information lists HEVC video, so an MP4 or an H.264 MKV is never opened. An MKV with HEVC video behind another video track, such as a cover picture stored as a track, is opened and skipped. A closed GOP encode never skips, so an HEVC file with no skips is common.

### Other browsers play the whole file

Firefox and the Plex apps play every file through, so a listed file only needs attention if people watch it in Plex Web in a Chromium browser.

## Examples

An HEVC episode from a release encoded with open GOPs.

| Result | Its line in the task monitor |
|---|---|
| *Skips* | 3 stream skips found, 30.0 s in all, over the limit of 0 |

Below it, "First skip at 0:04:21", "Keyframes: 512", "Stream skip limit: 0" and the three skips, such as "0:04:21 for 10.0 s".

An HEVC episode encoded with closed GOPs.

| Result | Its line in the task monitor |
|---|---|
| *Within limit* | No stream skips found across 498 keyframes |

An H.264 episode is skipped with "The video is not HEVC".
