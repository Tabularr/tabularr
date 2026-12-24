---
title: Prune History and Logs
description: Prune History and Logs deletes old task history, events, MediaInfo History, and expired TMDB data, and compresses and deletes old logs, so the database and the logs stay small.
order: 48
covers:
  - task:748b6b6d
  - src/Tasks/System/PruneHistoryAndLogsSystemTask.php
  - src/Tasks/Housekeeping
  - src/MetadataProvider/MetadataProviderExpiry.php
help:
  - task:748b6b6d
---

## When to use it

It runs by itself every day at 04:00. Run it yourself only after changing a retention setting, when you want the effect now.

## What it does

Task history, events, and logs keep growing until something trims them, and the statistics the database uses to plan its lookups go out of date. This task takes care of both.

## How it works

<!-- task:summary 748b6b6d -->

Each step runs even when an earlier one fails, and the task then ends as failed and names the step and why it failed. A Sonarr or Radarr connection that does not answer in step 17 or 18 is no failure of the task: the run ends Completed with errors, and its closing line names the connections first, with why they did not answer, and then says what the run pruned. A connection the connection monitor already found unavailable is not asked.

1. It deletes old per-run task history, as {setting:tasks.prune.enabled} and {setting:tasks.prune.age_days} say. It also drops the values a track edit stored once a later version has replaced the file that edit made, because *Restore* can no longer write them back. It also forgets how an {task:c89a360c} schedule or trigger left a file's tracks when no run has found a file with those tracks for that long, so the next run of the same presets that finds them changes the file once more, as [A schedule or a trigger changes a file only once](../edit-tasks/edit-tracks.md#a-schedule-or-a-trigger-changes-a-file-only-once-when-its-presets-would-change-it-at-every-run) describes.
2. It deletes event history older than {setting:events.retention_days}.
3. It deletes the requests Plex made of the [Tabularr Metadata Provider](../reference/tabularr-metadata-provider.md) more than seven days ago, which *Recent Requests* lists.
4. It deletes the timing comparisons {page:NewSubtitles} made more than 30 days ago, because a subtitle file that a sync rewrote leaves its old comparison behind. It keeps the comparison of every subtitle that is still on the page.
5. It deletes the speech profile of each video that {task:55d2172f} read and no subtitle check used for 90 days, and the speech profile of a video whose file changed or is gone. It deletes the waveforms that the *Edit* step of [Edit Subtitles](/manual/media-table/edit-subtitles#the-waveform) keeps in the same way, those not shown for 90 days and those of a video that is gone. When the speech profiles and the waveforms left take more than 1 GB together, it deletes the ones used longest ago first, of either kind, until they fit. A check that needs a deleted speech profile reads the audio of its video again, and a waveform that was deleted is read again the next time you show it. It also deletes each check of a subtitle against the audio that was asked for more than 90 days ago, and every check of a video that is gone, so a subtitle that needs one is checked again.
6. It deletes what Tesseract read of an image-based subtitle track once nothing has opened it for 180 days. When what is left takes more than 200 MB, it deletes the readings used longest ago first, until they fit. The subtitles made from the images stay as they are, and so do their images in the *Spelling* step of [Edit Subtitles](/manual/media-table/edit-subtitles#check-the-spelling).
7. It deletes the counts Tabularr stores for the top bar and the pages, such as the count of moved titles, that nothing has counted again for 30 days, such as the counts of a Lidarr connection no library uses any more. A count a page still shows is counted again the next time a page asks for it.
8. It deletes old finished task records, as {setting:jobs.prune.enabled} and {setting:jobs.prune.age_days} say, and the file each deleted {task:09d9afa7} run saved.
9. It compresses rotated logs and deletes the ones older than {setting:logging.retention_days}.
10. It deletes expired sign-in attempts.
11. It deletes the MediaInfo kept for replaced files once it is older than {setting:history.mediainfo_retention_days}, or all of it when that is 0.
12. It deletes TMDB data fetched more than 180 days ago, for titles, seasons, and episodes alike, with their plots and crew, for every TMDB connection whether turned on or not, and works out those titles' details again without it. TMDB's terms allow its data to be kept for six months. A match you confirmed and an episode order you chose stay. A run stopped before it worked a title out again finishes that title on the next run. A title waiting in [Metadata Matches](../media-table/metadata-matches.md) for more than 180 days loses its candidates and is searched again by the next scan, and *Matcher Calibration*'s recorded answers and runs older than 180 days are deleted too.
13. It deletes TMDB's posters, backdrops, and photos kept more than 180 days, the cast and crew TMDB gave a title more than 180 days ago or whose TMDB data is gone, and the people only TMDB named.
14. It deletes people no title or episode credits any more, once their record has gone unchanged for a day. A Plex sync that drops a cast list leaves such people behind.
15. It deletes what it stored from NFO files that no library path reads any more, or that have been gone for 30 days. Its record of the files Tabularr wrote itself stays. A title such a file described takes its values from its other sources.
16. It deletes summaries and encoder settings that no title, season, episode, or video track uses any more. Each one is stored only once, however many records share it.
17. For each naming format on {page:Settings.FileNaming} whose *Automatic* box is checked, it copies the format again from the first Sonarr or Radarr connection that answers, so a change made there reaches Tabularr.
18. It asks each Sonarr for the *Series Type* of its series when Tabularr has not read it yet for one or more of them, such as after the update that added it, so each episode takes the format of its series. Once every type is known, it asks nothing.
19. It rebuilds the statistics the database uses to plan its lookups.

### Undo

It changes no media file, but what it deletes does not come back, except from a database backup.

## What it needs

<!-- task:needs 748b6b6d -->

*Run Task* does not offer it. To run it now, use *Run Now* on its row on {page:Settings.SystemSchedules}.

## Options

<!-- task:options 748b6b6d -->

Its one option is the time limit.

## What it skips

<!-- task:skips 748b6b6d -->

Running tasks, and the records that tie your files to their titles, stay as they are. A step whose setting is off does nothing.

## What overrides it

<!-- task:overrides 748b6b6d -->

{page:Settings.SystemSchedules} sets when it runs, and each step follows its own setting.

## Pitfalls and quirks

### It deletes no media file
<!-- earlier name: it-deletes-no-file-you-can-see -->

It deletes no file in your libraries. The only files it deletes are Tabularr's own: rotated logs older than {setting:logging.retention_days}, and the file each deleted {task:09d9afa7} run saved. Every other file Tabularr leaves on disk is the work of {task:aa11a5b7}, and keeping the two apart lets you turn off one without the other.

## Examples

A new install has nothing to prune yet, so the task ends with this line.

```text title="Closing line"
Prune History and Logs found nothing to clean up.
```
