---
title: Read Audio for Subtitle Checks
description: Read Audio for Subtitle Checks reads the audio of each video that a subtitle check asks for, in the background, and keeps where people speak in it, so the check can line a subtitle up with the people speaking in the video.
order: 63
covers:
  - task:55d2172f
  - src/Tasks/System/ReadSpeechProfilesSystemTask.php
  - src/Tasks/SubtitleChecks/ReadSpeechProfilesDuty.php
  - src/MediaProcessing/Subtitles/Speech/SpeechProfiles.php
  - src/MediaProcessing/Subtitles/Speech/SpeechProfileFileRead.php
  - src/MediaProcessing/Subtitles/Speech/SpeechTrackChooser.php
  - src/MediaProcessing/Subtitles/Speech/SpeechProfileStore.php
help:
  - task:55d2172f
---

## When to use it

You never start it yourself. Tabularr starts it whenever a check against the audio needs a video whose speech profile it does not keep yet: a new subtitle on {page:NewSubtitles} or a subtitle track inside its video, which [the timing check](../media-table/new-subtitles.md#comparing-the-timing-with-a-track-inside-the-video) uses only once the audio found it in sync, *Check Against Audio*, *Sync to Audio* in *Edit Subtitles*, or a subtitle from Bazarr. It reads each video once and keeps what it read, so a second sync of the same video, or of another subtitle for it, reads nothing from the video again. While {setting:new_subtitles.enabled} is off, it reads only the videos you asked about yourself, and drops the checks a setting asked for before it was turned off.

## What it does

For each video, it reads one audio track with FFmpeg and keeps how loud the voices are a hundred times a second, which is the video's speech profile. A sync lines a subtitle up by comparing the profile with the times of the subtitle's lines, so it needs no speech recognition.

It reads the audio track in the film's original language, as TMDB or TVDB gives it, because a dub is timed to its own voices and lines a subtitle up a little off. When the original language is not known, it reads the track in the subtitle's language, and it never reads a commentary or a track that describes the picture for people who cannot see it. A video whose every audio track is a dub in another language is not read, and the sync says so.

## How it works

<!-- task:summary 55d2172f -->

1. It reads the videos one at a time, the video asked for last first, so the subtitle you looked at last does not wait behind the rest.
2. For each video, FFmpeg reads the chosen audio track from start to end. That means reading the whole video file from its drive, because a video's sound is stored mixed in with its picture. While it reads, the *Sync to Audio* step of *Edit Subtitles* that waits for the video says how far the read has got, such as "It has read 12 of the video's 43 minutes.", and updates the count every few seconds.
3. It keeps each profile in Tabularr's runtime database, about 255 KB for each hour of audio, with the time the read took.
4. A check of a subtitle track inside a video needs the video's subtitle tracks extracted first, so the check starts that extraction, as the *New Subtitles* page does. At its end, the task waits for those extractions and runs each check as its extraction ends, for as long as an extraction ends at least every 5 minutes. A check whose extraction takes longer waits for the next run.
5. A check of a subtitle file that changed since the check was asked, such as one a sync wrote, is dropped without reading the video, because the check was of the file as it was before. Opening the subtitle in *Edit Subtitles* checks it again as it is now.
6. Before each video, and every two seconds while FFmpeg reads one, it checks whether a library scan runs or waits to run. If one does, it stops FFmpeg and ends the run, so the scan has the drives to itself, and it starts again after the scan with the videos that are left.

It runs beside every other task. It does not count toward {setting:tasks.max_parallel_workers}, so it never makes a task you start wait. On a server with little memory, such as 1 GB, it waits while another task runs, and when another task starts it stops after the video it reads and goes on by itself later, so the two do not use up the memory together. A task that waited an hour gets a few minutes beside the others. A check you wait for, such as *Sync to Audio*, does not wait that long: it goes before the others and runs beside the other task while there is memory for it. FFmpeg runs at low priority, so the read gives way to playback and to everything else on the computer: on Linux and macOS at a niceness of 10, on Linux also at the lowest best-effort disk priority when `ionice` is installed, and on Windows at below normal priority. A Tabularr that already runs lower keeps FFmpeg as low as itself, so a niceness above 10, the idle disk priority, or the idle priority of Windows is never raised.

<!-- fold How long does a read take? -->
On a disk inside the computer, a read takes from about 10 to 30 seconds for each hour of audio, and about two minutes for each hour of a Dolby TrueHD track, the lossless sound of a Blu-ray copy, because decoding TrueHD is slow. So a two-hour film takes from about half a minute to about four minutes. A file on a network share can take longer, because FFmpeg reads the whole file: a 17 GB film on a share that reads 20 MB a second takes about 14 minutes. On a small computer with two cores reading over the network from a NAS, a 28-minute episode took 9 seconds and a 2-hour 14-minute film a minute, and the read used about one core of the two.
<!-- /fold -->

### Undo

It changes no file, so there is nothing to undo. Each profile it keeps is dropped once 90 days have passed since a sync last used it, or sooner when all of them together take more than 1 GB, the one used longest ago first. *Prune History and Logs* drops them, and a dropped profile is read again when a sync needs it.

## What it needs

<!-- task:needs 55d2172f -->

FFmpeg, and the video on a drive Tabularr can read. *Run Task* does not offer it.

## Options

<!-- task:options 55d2172f -->

## What it skips

<!-- task:skips 55d2172f -->

A video is not read when:

- every audio track is a dub in a language other than the film's original language,
- every audio track is a commentary or a description,
- it has no audio,
- its file is not found, such as a video on a share that is away, or
- its file changed on its drive since the last library scan or while it was read, in which case the next scan reads the file first, and nothing read from the changed file is kept.

Each of these is kept with its reason and not read again until a sync asks again. The closing line of the run counts the videos it did not read by these reasons.

## What overrides it

<!-- task:overrides 55d2172f -->

Tabularr starts it only while no run of it is going, no library scan runs or waits, and the server has memory for it beside the tasks that run. When a run leaves videos unread or subtitles unchecked and nothing was asked for since, such as a run you canceled or a subtitle whose track waits to be extracted from its video, the next run waits a minute after that run ended, then two, and so on up to an hour. A video or a subtitle asked for anew starts a run at once. In the first five minutes after Tabularr started, a run waits until those minutes have passed, and {page:Tasks} shows when it starts, but a check you asked for yourself, such as *Sync to Audio*, starts it at once. A run that found nothing to do adds no row to {page:Settings.Events} and raises no notification. A dry run reads nothing.

## Pitfalls and quirks

### A video that changed is read again

A profile belongs to the file as it was when it was read. When the file changes on its drive, such as when Sonarr or Radarr replaces it with a better copy, Tabularr no longer gives the old profile to a sync, and the next sync that needs it reads the new file.

### A file on a slow share takes a while

FFmpeg has to read the whole video file to read its audio, so a film on a share that reads at 20 MB a second takes over ten minutes. The videos asked for later wait for it, but no other task does.

## Examples

```text title="Closing line"
3 videos read.
```

```text title="Closing line of a run a library scan interrupted"
Paused for a library scan. The next run goes on after the scan. 1 video read.
```

```text title="Closing line of a run that found only a dubbed video"
Tabularr could not read the audio of 1 video whose audio is only dubbed.
```

```text title="Closing line of a run that could not read videos for two reasons"
Tabularr could not read the audio of 3 videos: 1 whose audio is only dubbed and 2 whose files were not found. 4 videos read.
```
