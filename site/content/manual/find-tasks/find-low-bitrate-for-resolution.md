---
title: Find Low Bitrate for Resolution
description: Find Low Bitrate for Resolution reads each video's stored media information and lists the videos whose bitrate is under the lowest bitrate set for their resolution and codec.
order: 19
covers:
  - task:ee821e77
  - src/Tasks/User/Find/FindLowBitrateForResolution.php
help:
  - task:ee821e77
---

## When to use it

Use it to find the videos most likely to show blocks, banding, or smeared detail, so you can replace them with a better copy. A video squeezed into too few bits for its picture size looks worse than its resolution promises.

## What it does

The task lists the videos whose video bitrate is under the lowest bitrate this task sets for their resolution and codec. It compares each video with fixed figures from published encoding guidance, not with the other files of your library, so a library of small files and a library of large ones are judged alike.

<!-- fold What is a bitrate? -->

A video's bitrate is how much data it uses for each second of picture, measured here in megabits a second, Mbps. A bigger picture needs more data to look sharp, so 1080p needs more than 720p. A newer codec, the method that compresses the picture, needs less data for the same picture than an older one, which is why the task gives HEVC, AV1, and VP9 a smaller figure than H.264.

<!-- /fold -->

## How it works

<!-- task:summary ee821e77 -->

1. It asks the library for the videos whose video bitrate is under the figure for their resolution and codec, for the videos whose video track has no bitrate of its own, and for the videos whose bitrate Tabularr is working out again after an update. A video no scan has read yet is missed, unless the run reads the disk: a run a trigger starts, or one with *File List Source* set to *Disk*. A run that names files checks those files instead.
2. It reads the file's media information from the library, or with MediaInfo when the library has none, and takes the main video stream, the picture you watch. A cover image stored as a video track is never the main stream. A value Tabularr is working out again after an update is worked out on the spot, so the run reads the file as the present rules read it.
3. A file whose bitrate waits for Tabularr to read which program wrote its statistics tags is put off for a later run and listed under *Deferred*, because that read can change the bitrate. Its row says "This task cannot check the bitrate of this file yet, because Tabularr has not read which program wrote its statistics tags. Try again later." *Retry Deferred* checks it again once Tabularr has read the writer.
4. It names the picture's resolution as the *Resolution* column does, so a 1920x800 film counts as 1080p.
5. It takes the video's bitrate from the video track. When the track has none, it divides the track's size by its length, and when that is missing too, it takes the file's overall bitrate less the bitrate of its audio tracks, and the report says so under *Bitrate*. A video track's bitrate more than a tenth away from the file's overall bitrate less its audio is not the stream's own, so the task takes the file's figure in its place, and the report names both.
6. It takes the figure for the resolution from the options, which are for H.264, and for an HEVC, AV1, or VP9 video it takes that codec's share of the figure.
7. A video under the figure is listed as *Low bitrate*, with its share of the figure under *Share of the lowest bitrate*. Any other video is listed as *Enough bitrate*.

The results add the columns *Video Bitrate*, *Lowest Bitrate*, and *Share of Lowest %*, sorted with the lowest share first.

### Undo

It changes no file, so there is nothing to undo.

## What it needs

<!-- task:needs ee821e77 -->

The bitrates come from the media information a library scan reads, and {task:3dd385ff} reads it again. A file the library holds none for is read with MediaInfo during the run.

## Options

<!-- task:options ee821e77 -->

### Where the default figures come from

Each resolution's figure is the lowest bitrate at which Apple's [HLS Authoring Specification for Apple Devices](https://developer.apple.com/documentation/http-live-streaming/hls-authoring-specification-for-apple-devices) streams that picture size, in its table of video bitrates under item 1.25. Below that bitrate, Apple streams a smaller picture instead, so a file under it has fewer bits than Apple gives its size.

| Option | Default | Source |
|---|---|---|
| *Lowest 4K Bitrate* | 15.5 Mbps | Apple streams 3840x2160 from 11.6 Mbps in HEVC and lists no H.264 figure, so this is 11.6 Mbps over HEVC's 75% |
| *Lowest 1440p Bitrate* | 10.8 Mbps | Apple streams 2560x1440 at 8.1 Mbps in HEVC and lists no H.264 figure, so this is 8.1 Mbps over HEVC's 75% |
| *Lowest 1080p Bitrate* | 6.0 Mbps | Apple's lowest H.264 bitrate for 1920x1080 |
| *Lowest 720p Bitrate* | 3.0 Mbps | Apple's lowest H.264 bitrate for 1280x720 |
| *Lowest SD Bitrate* | 0.73 Mbps | Apple's lowest H.264 bitrate for 768x432, the size in its table nearest a DVD's 720x480 |
| *HEVC Share of the H.264 Bitrate* | 75% | Apple streams 1080p from 4.5 Mbps in HEVC and from 6.0 Mbps in H.264, which is 75% |
| *AV1 Share of the H.264 Bitrate* | 50% | Facebook's engineers measured that AV1 [needs about half the bits of x264](https://engineering.fb.com/2018/04/10/video-engineering/av1-beats-x264-and-libvpx-vp9-in-practical-use-case/), the common H.264 encoder, for the same picture: 50.3% less than its main profile and 46.2% less than its high profile |
| *VP9 Share of the H.264 Bitrate* | 75% | The same measure found AV1 needs 34% less than VP9, which puts VP9 at about 75% of H.264, as HEVC |

Apple's HEVC share is a cautious one. The standard's own authors measured that HEVC gives the same picture as H.264 with [about half the bitrate](https://www.microsoft.com/en-us/research/publication/comparison-of-the-coding-efficiency-of-video-coding-standards-including-high-efficiency-video-coding-hevc/), so a lower *HEVC Share of the H.264 Bitrate* is a fair choice when you want fewer HEVC files listed.

### Resolutions between the figures

A resolution between two figures takes the lower one, so a 900p video takes the 720p figure, a 540p or 576p video the SD figure, and a 5K or 8K video the 4K figure. A video smaller than 480p takes the SD figure scaled down by its size: 0.41 Mbps for 360p, close to Apple's 0.365 Mbps for 640x360.

### Other codecs

Every codec other than HEVC, AV1, and VP9 is compared with the H.264 figure. That is lenient for the older codecs, such as MPEG-2 on a DVD or MPEG-4 Visual in an old AVI file, which need more bits than H.264 for the same picture, so a file of those codecs that this task lists is low by any measure.

## What it skips

<!-- task:skips ee821e77 -->

## What overrides it

<!-- task:overrides ee821e77 -->

## Pitfalls and quirks

### Frame rate and HDR

The figures are Apple's for video of up to 30 frames a second. A 50 or 60 frames a second video needs more bits for the same picture, and the task does not ask more of it, so such a video is listed only when it is low even for 30 frames. HDR video is compared with the same figures as SDR, while Apple streams HDR at about 20% more.

### A grainy or still picture

A bitrate says how much data the picture has, not how good it looks. A cartoon or a still picture looks sharp with few bits, and a grainy film needs many. Look at a listed file before you replace it.

### An estimated bitrate

When the video track carries no bitrate and no size, as in an MKV file that FFmpeg wrote, the task takes the file's overall bitrate less the audio. An audio track with no bitrate of its own then counts as video, so the estimate is high, and such a file is listed only when it is low even then.

MediaInfo can give a video track a bitrate that is not the stream's. On a clip of a few seconds it gives the target the encoder was set to. When the track's figure is more than a tenth away from the file's overall bitrate less its audio, the task takes the latter, as "The file's overall bitrate less its audio, because the video track's 4.0 Mbps is far from it" under *Bitrate*. It does so only where the file has one picture, because the file's figure would count a second one as the video too.

An MKV file that FFmpeg, HandBrake, Tdarr, or Unmanic wrote from an MKV that mkvmerge wrote keeps the statistics tags of the old file, so MediaInfo gives every track of it the old file's bitrate, the audio tracks' too. MediaInfo does not say which program wrote the tags, so Tabularr reads that with ffprobe when it reads the MediaInfo of an MKV that mkvmerge did not write. Tags that mkvpropedit wrote, as *Rebuild Track Size Metadata* does with *Rebuild File Container* off, or that the program that wrote the file wrote, as MakeMKV does, are the file's own, and the task reads them as it reads any track's bitrate. Tags that another program wrote are taken as kept from the old file. The task then takes every track bitrate of the file as unknown, but the constant bitrate an AC-3 or DTS track's own headers give, and uses the file's overall bitrate less the audio it knows, as "The file's overall bitrate less its audio, because the file kept the statistics tags of the file it was made from, so MediaInfo's track bitrates are that file's" under *Bitrate*. An AAC or TrueHD track counts as video then, so the figure is high. *Rebuild Track Size Metadata* writes such a file's tags again, and the task then reads its own bitrates. For a file that was already in a library before Tabularr read who wrote its tags, Tabularr reads that in the background after the update, never while a library scan runs, and the figure changes once it has. Until then the task puts the file off, as step 3 of [How it works](#how-it-works) says.

The *Bit Rate* column of the *Video* group on the Media page shows, sorts, and filters by the same figure, so a sort by it lists the files this task lists, and its tooltip says where a figure that is not MediaInfo's own comes from. While a file's figure waits for Tabularr to read the writer of its tags, the column shows the stored figure faded, with the tooltip "Tabularr is working this value out again, and it may change.", sorts it after every other figure, and a filter on the column leaves the file out.

## Examples

At the default figures.

| File | Video | Result | Its line in the task monitor |
|---|---|---|---|
| `Show - S01E01.mkv` | 1080p H.264 at 4.2 Mbps | *Low bitrate* | 4.2 Mbps, under the lowest bitrate of 6.0 Mbps for 1080p H.264 |
| `Show - S01E02.mkv` | 1080p HEVC at 4.2 Mbps | *Low bitrate* | 4.2 Mbps, under the lowest bitrate of 4.5 Mbps for 1080p HEVC |
| `Film (2010).mkv` | 1080p AV1 at 3.4 Mbps | *Enough bitrate* | 3.4 Mbps, at or over the lowest bitrate of 3.0 Mbps for 1080p AV1 |
