---
title: Repair Duration Mismatch
description: Repair Duration Mismatch finds video files whose container, sound, or subtitles run past their picture, and remuxes them, trims their subtitles, or cuts the file at the picture's end.
order: 14
covers:
  - task:8721b91f
  - src/Tasks/User/Fix/RepairDurationMismatch.php
help:
  - task:8721b91f
---

## When to use it

Reach for it when:

- a player shows a length longer than the episode
- a player keeps playing a black screen after the end
- a media server, Sonarr, or Radarr reports a runtime that does not match the file

## What it does

A file states its length twice: in the container, and in each track. They should agree. A subtitle whose last line runs past the end, a sound track that plays on after the last frame, or an interrupted download makes the file run longer than the picture holds. A file with no container length at all, or a picture with none, cannot be seeked well.

The task compares the length of the container, and of each audio and subtitle track, with the longest video track's. It repairs a file where any of them runs past the picture by more than *Duration Difference Tolerance*. The results of {task:ced1521b}, which lists the tracks that run past, offer this task.

A container that falls short of the picture is reported and left as it was, because a trim only shortens a file. {task:48523bc2} writes the container again with the length its tracks have, once its *Output Duration Tolerance* is set above the difference.

## How it works

<!-- task:summary 8721b91f -->

1. It reads the file's lengths from MediaInfo, from the library or from the file itself.
2. When the container or the video has no length, it remuxes the file in its own container: an MKV with mkvmerge, any other with FFmpeg. A remux writes both lengths.
3. It reads the lengths again. A file where nothing runs past the video by more than *Duration Difference Tolerance* is done, and one whose container ends before the video by more than that is reported. One that runs past by more than *Auto-Trim Limit* is reported and left as it was.
4. On an MKV with SRT or ASS subtitles, in any language, it cuts them at the video's end. A line that starts after the end is dropped, and one that spans it is shortened. When nothing then runs past the video, the result is kept and the task is done.
5. Otherwise FFmpeg copies the file, with the subtitles cut in step 4, and stops every track at the video's length. That drops the sound and the subtitle lines after it. When the copy's container or a track still runs past, it cuts one second shorter and tries again, up to five times.
6. It keeps what could be read of a file that cannot be read whole, and its line says that a part could not be read.
7. Unless *Finished Output* is *Always Wait*, the new file takes the old one's place and the old one goes to the trash.

The task monitor reports what fixed the file: "Remuxed to restore the missing durations", "Trimmed 1 subtitle to the video's duration", or "Trimmed the file to 42:30". A trim lists the subtitle attempt under it, and *Past the video* lists the container and each track that ran past, and by how much. It names a track and its language as {task:ced1521b} does, such as "Audio 2 (English) +40.0 s".

### Undo

With *Finished Output* at *Always Wait*, the new file waits in [Staged Files](/manual/tasks/staged-files), and *Reject* moves it to the trash.

Once installed, the old file is in [the trash](/manual/tasks/trash) with its full length. Its [File History](/manual/tasks/file-history) shows the change, and *Restore* on the old version puts it back.

## What it needs

<!-- task:needs 8721b91f -->

An MKV needs {setting:tools.mkvmerge_path} to remux and to trim its subtitles, and {setting:tools.ffmpeg_path} to cut it. Any other file needs FFmpeg for both.

## Options

<!-- task:options 8721b91f -->

### Duration Difference Tolerance

The default of 10 seconds leaves alone the small gaps most files have, such as an audio track a second longer than the picture. It matches the default *Track Overrun Tolerance* of {task:ced1521b}.

### Auto-Trim Limit

A gap of a minute or more usually means the file is damaged rather than cut short, and cutting it to the picture's length might lose a scene. A subtitle track that runs on that far past the video may be the wrong subtitle, such as one made for a longer cut of the film or for another episode, and cutting its end would leave lines that do not match the picture. Such a file is reported, so you can look at it. Raise *Auto-Trim Limit* once you have.

## What it skips

<!-- task:skips 8721b91f -->

A file the remux settles reports the remux, not a skip. The same holds when the remux leaves a difference over *Auto-Trim Limit*, or a container that ends before the video.

## What overrides it

<!-- task:overrides 8721b91f -->

Turn on *Ask Connections to Rescan* for the run, so Sonarr, Radarr, and the media servers read the new length.

## Pitfalls and quirks

### The cut can shorten the end by up to four seconds

The first cut is at the video's own length. When the copy still reads long, each retry cuts one second shorter. The last of five attempts ends four seconds before the video does, which may lose the last moment of the credits.

### Audio past the picture is cut

The cut is at the longest video track. Audio that runs on after the last video frame is cut with it, which is what a sound track that plays over a black screen needs.

### Image-based subtitles keep a line that spans the end
<!-- earlier name: picture-subtitles-keep-a-line-that-spans-the-end -->

Only SRT and ASS subtitles are cut line by line. A PGS, VobSub, or other image-based subtitle goes straight to the stream cut, which drops each line that starts after the video's end but keeps a line that starts before it whole. Such a line can leave the track reading a few seconds past the video, which is within the default tolerance.

### A held remux is not trimmed in the same run

With *Finished Output* at *Always Wait*, the remux that restores a missing duration waits in *Staged Files*, and the original stays in place. The task reports "Remuxed to restore the missing durations" and stops there, because a trim made now would start from the original. Accept the remux and run the task again to trim a file that still reads long.

## Examples

An episode whose English subtitle ends 35 seconds after the picture, at the defaults.

```text title="Before"
Container  43:05
Video      42:30
Text 1     English  SRT  last line at 43:05
```

```text title="After"
Trimmed 1 subtitle to the video's duration
Trimmed: Track 3, en, SRT

Container  42:30
Video      42:30
```

A film whose second audio track plays on 40 seconds after the picture, while the container says the picture's length.

```text title="Before"
Container  1:52:10
Video      1:52:10
Audio 1    English  1:52:10
Audio 2    English  1:52:50
```

```text title="After"
Trimmed the file to 1:52:10
No SRT or ASS subtitle
Past the video: Audio 2 (English) +40.0 s

Container  1:52:10
Audio 2    1:52:10
```

A file whose container claims three minutes more than its picture.

```text title="After, over the limit"
The difference of 180 s is over the 60 s that is trimmed automatically
```

An MKV that a stream recorder wrote with no length in its header, with *Finished Output* at *Always Wait*.

```text title="Before"
Episode.mkv
Container  (none)
Video      (none)
```

```text title="After"
Remuxed to restore the missing durations

Staged Files:  Episode.mkv    Container 0:30, Video 0:30
```
