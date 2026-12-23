---
covers:
  - bin/clean-retired-task-files.php
  - src/Tasks/User/Find
  - src/Tasks/User/Check
  - src/Tasks/Execution/Models/SubtitleCleaningTaskOption.php
  - src/MediaProcessing/Subtitles/Cleaning/SubtitleCleaningOptions.php
  - src/Tasks/User/Subtitles/EmbedSubtitles.php
---

# Task catalog

The Run Task modal offers the tasks that modify files or perform checks beyond Media Table
filters. A task hidden from the modal stays registered for the command line, schedules, and
the API. [TASK_ENGINE.md "Run Task modal eligibility"](TASK_ENGINE.md#run-task-modal-eligibility)
states the rule, and [TASK_ENGINE.md "Task identity"](TASK_ENGINE.md#task-identity) lists
every task's label, handle, and key.

## Installation cleanup

Installers remove retired task source files before provisioning or starting the application.
Task discovery reads PHP files from disk, so an old file left by a copy operation can register
an obsolete task or reference a class whose source has been removed. The `.deb`, the `.rpm`,
the Arch package, and the Windows installer run the cleanup.

For an installation updated by copying files, stop the application, copy the new build, then
run the cleanup before restarting:

```sh
frankenphp php-cli bin/clean-retired-task-files.php
```

The command uses its installed directory by default and accepts an application directory as
its first argument. It removes only the listed retired files after checking their replacements.
An incomplete copy fails without removing any file. Configuration and databases are untouched.
With `--empty` it leaves each file in its place with nothing in it. The `.rpm` runs it so before it
starts the server, because rpm removes the old package's files only afterwards: a retired task's class
would be loaded meanwhile, and rpm names each file it does not find.
Add each task source move or rename to the replacement map in this command.

## Cleaning languages

Subtitle-cleaning tasks share Subtitle Languages to Clean under `cleaning_languages`.
The default is `en, enm, und`, and an empty list or blank text allows every language.
`en` does not cover `enm`, Middle English, which some release writers tag English subtitles with,
so the default lists it on its own.
`und` includes subtitles whose filename or embedded track has no recognized language tag.
The list matches through `LanguageMatcher`, as every language option does.
Aliases such as `es` and `spa` match the same language, and `en` covers `en-US` while
`en-US` covers only itself.
The selected languages apply to previews and execution, including tasks that clean before another operation.
The ad-removal patterns remain English-based.

## Advertisements and a person's strings

The same tasks share Advertisements under `remove_advertisements`, which turns the ad cleaning on
and off while the text corrections still run. It is on by default in the Clean tasks, and off in
the Fix tasks, whose Subtitle Cleaning is off by default too, because cleaning is what the Clean
tasks are named for. Strings to Keep, `strings_to_keep`,
and Strings to Remove, `strings_to_remove`, start empty and work only while Advertisements is
on. Each is a list of whole values, so a string may hold a comma, and
`SubtitleCleaningOptions::fromValues()` reads one text as one string and drops a blank string
and a repeat that differs only in case.

## Unnamed subtitle languages

[Embed Subtitles](../site/content/manual/subtitle-tasks/embed-subtitles.md) assigns an optional language before filtering, tagging, and titling a sidecar
whose name carries none. Both fields appear under Tracks.

| Option | Behavior |
|---|---|
| Missing Subtitle Language: Undetermined | The default leaves a sidecar with no language in its name undetermined. |
| Missing Subtitle Language: Detect from Text | A reliable text detection supplies the language. Uncertain detections and formats without readable text stay undetermined, with the reason and confidence at Verbose. |
| Missing Subtitle Language: Set Language | Every unnamed sidecar takes Language to Set. Save, Test, and launch require one language and no more. |
| Language to Set | A language chip field offers the subtitle language catalog. Only Set Language reads it. |

A VobSub index names its own languages. An index with one language and none in its name takes its own,
which only Set Language replaces. An index with several gives each track its own language, and neither
its name nor these options change them.

Subtitle Languages to Embed matches the resolved language, and Add Language Track Titles uses its
display name. A filename language stays unchanged and is never detected again. An Edit
Subtitles plan supplies every file's language and bypasses both options, except in a VobSub index
with several languages. Dry-run reports name
the assigned language and whether it is detected or set, without writing subtitle text.

## Finder visibility

A question one Media Table filter answers is a filter template under
`web/assets/templates/filter/`, not a task. A finder computes something across files, reads
what MediaInfo does not store, or asks a media manager, and each one appears in the modal.

| Handle | Modal | Reason |
|---|---|---|
| `find-abnormal-episode-size` | Visible | Compares file size with the season mean and records size deviations. |
| `find-abnormal-episode-bitrate` | Visible | Compares bitrate with the season mean and records bitrate deviations. |
| `find-abnormal-episode-duration` | Visible | Computes a trimmed mean and duration deviations. |
| `find-mixed-*` | Visible | Computes group comparisons and custom result columns. |
| `find-tracks-longer-than-video` | Visible | Compares the duration of each audio track, each subtitle track, or both, as Tracks to Compare chooses, with the longest video track and records the longest overrun. |
| `find-audio-start-offsets`, `find-video-start-offsets` | Visible | Reads start timestamps directly from container metadata. |
| `find-low-bitrate-for-resolution` | Visible | Works out each video's bitrate, from the track or the whole file, and compares it with a lowest bitrate for its resolution and its codec's share of it, which no one filter can hold for every resolution and codec at once. |
| `find-interlaced-videos` | Visible | Reads the scan type of the main video stream, never a cover image, and names the order of the fields. |
| `find-duplicate-episode-files`, `find-duplicate-movie-files` | Visible | Compare each file with the other live videos of its episode or film, part by part, and tell a version at another resolution or dynamic range, or a film's other edition, from a duplicate. |
| `find-untracked-episode-files` | Visible | Compares filesystem files with Sonarr's records. |
| `find-upgradable-format-score` | Visible | Queries media-manager profiles and calculates upgrade scores. |
| `show-custom-format-score` | Visible | Reads each file's custom format score and the formats behind it from Sonarr or Radarr. |

`TaskRegistryTest` holds both halves of this table to the registry.

The size and bitrate tasks share season averaging and threshold rules.
Each task compares its own measurement, and missing measurements are excluded from its mean.
Both preserve size, bitrate, and duration context in their result columns.

## Check tasks

The Check tasks open each file to flag the ones with a problem, and the modal shows all
seven under Check. Record File Checksums sits there too, because it records what Check Files
Against Checksums compares a file with.

| Handle | Reason |
|---|---|
| `check-video-integrity` | Decodes the file and flags the first error no ignored pattern covers. |
| `check-video-truncation` | Probes decoding near the claimed end. |
| `check-actual-subtitle-language` | Compares the text of embedded tracks and subtitle files with their language tags. |
| `check-keyframe-gaps` | Finds a Matroska file's keyframes by their block flags and flags keyframes further apart than the Keyframe Gap Limit. |
| `check-browser-stream-skips` | Predicts the stretches of an HEVC file that Plex Web skips in a Chromium browser, and flags more than the Stream Skip Limit. |
| `record-file-checksums` | Reads every byte of a file and records its XXH128 checksum with its size and modified time in `media_file_checksums`, and leaves a file whose record still has its size and modified time. |
| `check-files-against-checksums` | Reads a file again and flags it when its bytes changed while its size and modified time stayed as recorded, and lists a file whose size or modified time changed apart, unread. |

[Check Video Integrity](../site/content/manual/check-tasks/check-video-integrity.md) has a longer default time limit per file, 7200
seconds, because it decodes the whole file. [Record File Checksums](../site/content/manual/check-tasks/record-file-checksums.md) and
[Check Files Against Checksums](../site/content/manual/check-tasks/check-files-against-checksums.md) have 14,400 seconds, because a
100 GB file read at 7 MB/s, over a slow share or under a low Read Speed Limit, takes about four hours.

A file's checksum is the one on its own `media_files` row, or else the newest one on a row of
an earlier version of it with the same `media_item_id`, closed with a reason that says a newer
version took its place, so a rename keeps the checksum and a change at the file's own path finds
the checksum it is compared with. A task of Tabularr that rewrites a file gives it a new size and
modified time and no checksum. Check Files Against Checksums then walks back from the file's row
to the row its checksum is on through `FileChecksumRepository::rewriteByTabularr()`, and when
every step that changed the size or modified time is a task's event from the row it took to the
row it made, while the file on the disk still has the newest row's size and time, it leaves the
file with "Rewritten by", the newest such task, and its date, rather than listing it as Changed. A
step a scan found that changed them is another program's write, so the file reads Changed. Record
File Checksums records the file at its next run. Both tasks stage nothing, because neither writes a copy of a file, and the read
asks the run's `TaskDeadline` between two pieces of 1 MiB, so Stop and the time limits end it.

[Check Keyframe Gaps](../site/content/manual/check-tasks/check-keyframe-gaps.md) and Check Browser Stream Skips find keyframes with
`MatroskaKeyframeFrames`, which walks every cluster's block headers and takes a keyframe from
the SimpleBlock flag, or from a BlockGroup without a ReferenceBlock. The Cues decide nothing,
because mkvmerge's `--cues 0:all` cues every frame and another muxer can cue only some
keyframes. The walk steps over the frame data, but on a network share the read-ahead brings in
most of the file, so a file costs about one read of its size there. x264 and x265 allow about
10 seconds between keyframes by default, so a slow scene with no cuts reaches that. A file
that is not Matroska with a video track is skipped, and one that cannot be read, or whose
sizes point past its end, fails with the reason.

[Check Browser Stream Skips](../site/content/manual/check-tasks/check-browser-stream-skips.md) takes the frames around each keyframe from the same walk.
It finds its files with a query for a `V_MPEGH/ISO/HEVC` video track in the stored MediaInfo,
so a run opens only those videos, and the header read stays the authority.
Plex Web direct streams the video as MP4 segments that each start
at a keyframe, and Chrome, Edge, and Brave parse a segment in 128 KiB pieces. When a piece ends
inside the frame right after an open GOP keyframe, and Plex gives that keyframe the same time
as the first frame the segment shows, the browser keeps none of the segment, and playback
jumps about 10 seconds. A closed GOP encode never skips, and Firefox and the Plex
apps play every file through. `PlexWebSegmentDrops` holds the segment layout the prediction
assumes. The Stream Skip Limit, 0 by default, lists only files with more skips than it, and a file
at or under it still names its skips in the result.
