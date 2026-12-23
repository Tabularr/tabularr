---
covers:
  - src/MediaInfo/MediaInfoParseSpeed.php
  - src/MediaInfo/DetailedMediaInfoMode.php
  - src/MediaInfo/DetailedMediaInfoField.php
  - src/MediaInfo/DetailedMediaInfoNeed.php
  - src/MediaInfo/FastReadFacts.php
  - src/MediaInfo/Worker/MediaInfoReadCommand.php
  - src/Library/Rename/TemplateDetailedMediaInfoNeed.php
  - src/Tasks/Batch/Contracts/UsesDetailedMediaInfoInterface.php
  - src/Tasks/Batch/DetailedMediaInfoCheck.php
  - src/Web/Views/partials/mediainfo-fast-differences.php
  - setting:scan.detailed_mediainfo
---

# MediaInfo parse speed

A MediaInfo read is fast or detailed. A fast read passes `--ParseSpeed=0` and takes only the
start of a file, and a detailed read passes nothing, which is mediainfo's own default of 0.5.
The Detailed MediaInfo setting decides when each file gets its detailed read. On Automatic, the
default, a scan that finds up to 100 new files reads their Detailed MediaInfo itself, and a scan
that finds more reads them fast so they appear sooner and leaves the detailed read to the task
Read Detailed MediaInfo, which reads them in the background, newest files first.
[LIBRARY_SCAN_CONTRACT.md](LIBRARY_SCAN_CONTRACT.md#detailed-mediainfo) says how a scan and the
task share the work. This document records what each level reads,
measured so that the comparison does not have to be run again, and the rules that follow from
it. A new mediainfo version that changes its parsers is the reason to repeat it.

## How it was measured

The comparison ran twice, on the same lab library.

- On 2026-11-17 mediainfo 26.01, the version production runs, read every file at each level.
  The library held 3,092 Matroska files, 1,732 MP3 files, and 46 others. The Speed table and
  the table under "What Fast reads differently" come from that run.
- On 2026-12-01 mediainfo 25.04, the version Debian 13 ships, read every file at the default
  and at 0, 0.1, 0.2, 0.3, and 0.4, on a lab guest with two processors and 4 GB that mounts the
  library over NFS. The library held 3,125 Matroska files, 1,742 MP3 files, and 115 others:
  WMA, M4A, APE, WavPack, WAV, FLAC, MP4, MPEG-TS, and WMV. The bytes of a read are the
  kernel's count of what mediainfo asked for. The subtitle track counts, the tables under
  "Which fast values can hide another value", and "The level of the detailed read" come from
  that run.

In both runs each file's JSON was flattened to one value per track field and compared field by
field against the default level.

## Speed

| Measure | Fast | Standard |
|---|---|---|
| Bytes read from a Matroska file, median | 166 KB | 5.2 MB |
| Cold read from a hard-disk NAS, per file | 47 to 50 ms | 315 to 320 ms |
| Lab first scan, MediaInfo phase, 4,900 files | 110 s | 987 s |
| Lab first scan, whole scan, 5,090 files | 4 min 4 s | 18 min 38 s |
| Peak summed memory of the scan | 1,051 MB | 1,100 MB |

Fast reads files about 9 times faster than Standard, and a first scan finishes about 4.5
times faster. Memory does not change, because a read holds one file's JSON at either speed.

The second run agrees. Its 3,125 Matroska files took 4.6 GB of reads at Fast and 45.0 GB at
Standard, with a median of 154 KB against 10.1 MB for one file.

## Subtitle tracks of the lab files

A detailed read of a Matroska file reads on until it has seen a packet of every track, and the
first packet of a subtitle track can lie far into the file, so files with many subtitle tracks
cost a detailed read the most. The lab's 3,125 Matroska files hold 1.43 subtitle tracks on
average, with a median of 1 and at most 7.

| Subtitle tracks | Matroska files | Standard reads, median | Fast reads, median |
|---|---|---|---|
| None | 125 | 2.9 MB | 119 KB |
| 1 or 2 | 2,738 | 9.8 MB | 153 KB |
| 3 to 7 | 262 | 17.4 MB | 269 KB |

By exact count, 125 files have no subtitle track, 1,892 have one, 846 have two, 189 have three,
59 have four, 8 have five, 3 have six, and 3 have seven. The lab holds no file with twenty or
more subtitle tracks, so the cost of such a file is not measured here.

## What Fast reads differently

535 of the 3,092 Matroska files, 17%, store a different value in at least one
`mediainfo_*_tracks` column at Fast. `MediaInfoParseSpeed::FAST_DIFFERENCES` lists the fields,
and the setting's disclosure shows the same list.

| Track | Field | At Fast | Matroska files |
|---|---|---|---|
| Audio | Video Delay | Empty | 10% |
| Video | Frame Rate Mode | CFR read as VFR, or VFR as CFR | 9% |
| Video | Delay and Delay Source | Empty | 9% |
| Video | Frame Rate Num and Den | Empty, or filled where a detailed read leaves them empty | 5.5% |
| Audio | Delay and Delay Source | Empty | 1.6% |
| Audio | Format Commercial If Any | Empty, such as no Dolby Digital or DTS-HD Master Audio | 1.3% |
| Audio | Channel Layout and Channel Positions | Empty | 1% |
| Audio | Service Kind | Empty, so a commentary track is not marked as one | 0.7% |
| Audio | Compression Mode | Empty, or Lossy for a lossless track | 0.6% |
| Audio | Format Additional Features | Empty, so DTS-HD MA reads as DTS | 0.6% |
| Video | Frame Rate and Frame Count | Empty, on the track and the file | 0.5% |
| Audio | Bit Rate | The DTS core's rate instead of the whole track's | 0.4% |
| Video | HDR Format | Dolby Vision without its HDR10 fallback | 0.2% |
| Audio | Format | TrueHD for TrueHD Atmos | 0.2% |

The `extra` JSON loses more. The AC-3 `compr_*` and `dynrng_*` statistics are missing or
computed from a few frames on most AC-3 tracks, and `dialnorm`, `acmod`, `lfeon`, and `bsid`
are missing on about 1% of Matroska files.

Other formats read the same at both speeds, with one exception. An MP3's Encoded Library
differs on 2.5% of MP3 files, and there Fast usually reads the whole name where Standard reads
a garbled one such as `LAMEª`. With mediainfo 25.04 an MP3's Format Settings Mode Extension
differs as well, on 654 of 1,742 files, where Fast reads `MS Stereo` and Standard reads nothing.

## Which fast values can hide another value

A task that acts on a file by one of the fields above has to know whether the value a fast read
stored is the value a detailed read would store. The second run answers that for each field by
the track's own Format as the fast read gives it, over the 4,347 audio tracks and 3,152 video
tracks of the Matroska files. `FastReadFacts` holds these rules, and a track that matches none
of them never waits.

A fast read either opens an audio stream or leaves it unopened. An AC-3, E-AC-3, DTS, or
TrueHD track it opened carries its Format Commercial If Any and reads the same in detail, in
every column of the table below. A track it left unopened has no commercial name.

| Fast Format | Fast commercial name | Tracks | Format fields change | Channel layout changes | Bit rate changes | Service kind changes |
|---|---|---|---|---|---|---|
| AAC, FLAC, Opus, Vorbis, PCM, WMA | Set or empty | 2,408 | 0 | 0 | 0 | 0 |
| MLP FBA, which is TrueHD | Set | 74 | 0 | 0 | 0 | 0 |
| AC-3 | Set | 671 | 0 | 0 | 0 | 0 |
| AC-3 | Empty | 23 | 23 | 23 | 1 | 23 |
| E-AC-3 | Set | 986 | 0 | 0 | 0 | 0 |
| E-AC-3 | Empty | 6 | 6 | 6 | 0 | 6 |
| DTS | Set | 84 | 0 | 0 | 0 | 0 |
| DTS | Empty | 87 | 25 | 9 | 17 | 0 |
| TrueHD | Empty | 5 | 5 | 5 | 0 | 0 |
| MPEG Audio | Empty | 3 | 0 | 0 | 1 | 0 |

The format fields are Format, Format Commercial If Any, Format Additional Features, and
Compression Mode. The rules that follow:

- An AAC, FLAC, Opus, Vorbis, PCM, or WMA track never waits for its format, its channel layout,
  its bit rate, or its service kind.
- An AC-3, E-AC-3, DTS, or TrueHD track with no commercial name waits for its format. A plain
  DTS track has no commercial name at either level, so the 62 plain DTS tracks wait with the 25
  whose format fields a detailed read changes, 22 of them to DTS-HD Master Audio, because
  nothing a fast read stores tells them apart.
- A fast read gives `TrueHD` only for a track it left unopened, and a detailed read gives that
  track as `MLP FBA` with the commercial name Dolby TrueHD. A fast `MLP FBA` is an opened track,
  TrueHD with Atmos included, and it never waits.
- A track of those four formats with an empty channel layout waits for its layout, and one whose
  fast read stored a layout does not.
- An unopened track of those four formats, and every MPEG Audio track, waits for its bit rate.
- An unopened AC-3 or E-AC-3 track with no service kind waits for its service kind.

The other fields cannot be told from what a fast read stored:

| Field | Fast Format | Tracks that change | What changes |
|---|---|---|---|
| Audio Video Delay | Every audio format | 596 of 4,347 | Empty at Fast, a number in detail |
| Audio Delay | Every audio format but MLP FBA | 64 of 4,347 | Empty at Fast, a number in detail |
| Video Frame Rate Mode | HEVC, AVC, QuickTime | 285 of 3,152 | VFR to CFR on 153, CFR to VFR on 132 |
| Video Delay | HEVC | 274 of 3,106 | Empty at Fast, a number in detail |
| Video Frame Rate Num and Den | HEVC | 171 of 3,106 | Filled at Fast and empty in detail on 98, the reverse on 73 |
| Video Frame Rate and Frame Count | HEVC | 14 of 3,106 | Empty at Fast, a number in detail |
| Video HDR Format | HEVC | 6 of 3,106 | `Dolby Vision` at Fast, `Dolby Vision / SMPTE ST 2086` in detail |

So a track of any format waits for a delay or a frame rate, a video track waits for its frame
count only when the fast read stored none, and a video track waits for its HDR format only when
the fast read stored Dolby Vision without SMPTE ST 2086.

A file's length, and each of its subtitle tracks' lengths, wait for the detailed read while the fast
read left the video track's delay empty, because `LateClockLength` takes the start of a clock that
starts far from 0 off those lengths only once a read gave that start, and a fast read that stored the
delay stored the length the file plays for. A fast read leaves it empty on an MKV whose attachments,
such as fonts of some megabytes, stand before its first cluster, where mkvmerge writes them: on lab
guest 1379 (2026-12-17) a fast read gave no video delay to such an MKV whose clock starts at 20
minutes, and the detailed read gave 1200.000. A `{general.duration}` filename token and a File Filters
condition on the General Duration name that field, `DetailedMediaInfoField::Length`.

## Tasks that need Detailed MediaInfo

Nothing shown waits for a detailed read: columns, the Media Table's filters, statistics, and
pages show what is stored. A task checks at the moment it is about to act on a file, through
`DetailedMediaInfoCheck`, which `BatchItemProcessor` asks last in its pre-check, so a file the
run leaves out for another reason is never asked about. A file with no stored row, or one that
changed since it was read, is read first at the scan's level, as the task would read it, so the
row the check judges is the row the task acts by. The check passes a file unless all of
these hold: the task implements `UsesDetailedMediaInfoInterface`, the step names at least one
field for this file, the file's stored MediaInfo comes from a fast read, and `FastReadFacts`
says a detailed read can change one of those fields for one of the file's tracks.

| Task | Fields it names | When |
|---|---|---|
| Rename from Template | Audio format, audio channel layout, HDR format | The template has a MediaInfo audio codec, audio channels, or dynamic range token, which read the first audio or video track |
| Rename from Template | The field of the token | The template has a `{group.field}` token for a column of the tables above, which can gather every track |
| Rename Files | As Rename from Template | The rename is by a template |
| Rename from MediaInfo | Audio format | Update Audio Tag is on |
| Edit Tracks | Audio format, channel layout, bit rate, service kind, HDR format | Always, because a recipe can pick, sort, or title a track by each of them |
| Rebuild Frame Count Metadata | Video frame count | Always |
| Remove Audio Tracks | Audio format, service kind | Audio Codecs to Keep or Audio Codecs to Remove names a codec, or a role decides, because Remove Commentary Tracks or Remove Audio Description Tracks is on or the run names a required or excluded track role |
| Extract Audio | Audio format, service kind | Audio Codecs to Extract names a codec, or a role decides, because Extract Commentary Tracks is off or the run names a required or excluded track role |

`DetailedMediaInfoTaskNeedsTest` holds the same list. Run Task shows a Detailed MediaInfo label
beside the name of each of these tasks but Rename Files, which only Bulk Rename runs, and the
label's tooltip, the class's own `detailedMediaInfoLabelTitle()`, says when the task waits, as
docs/TASK_ENGINE.md "Task labels" describes. These read a field of the tables and do not check,
each for its reason:

- Fix Incompatible AAC reads the format and channel layout of AAC tracks alone, which read the
  same at both levels.
- Embed Subtitles reads the service kind of subtitle tracks, which a fast read does not change.
- Join Video Parts and the tasks that remux read the file with their own probe as they act.
- Fix Audio Sync Delay acts by each audio track's delay and length, which a fast read can
  leave empty, and reads them itself. Its search finds a video whose stored delay is empty,
  so a fast-read file reaches `processItem()` in the first run. There mkvmerge names the first
  timestamp of each audio track of a Matroska file, which equals MediaInfo's delay. A file
  whose audio tracks all carry one at or under Minimum Delay to Fix is settled without
  MediaInfo. A file with a track over it, or with a track mkvmerge could not time, is read in
  detail by `getMediaInfoForPathInMemory()` at that moment, and nothing is stored. A file in
  another container is measured by FFprobe and fixed in an MKV of it, which is read in memory
  and so in detail. `FixAudioDelayFastReadTest` holds this.
- The detail panel only shows a value.

A run's File Filters read the stored MediaInfo too, and they run before this check, so a filter
on a field a fast read can get wrong would decide a fast-read file by a value nobody checked: it
would leave the file out, as a filter for DTS-HD Master Audio leaves out a track a fast read stored
as plain DTS, or let it in, as a filter that keeps every track but DTS-HD Master Audio lets that
track in. `FilterEvaluator::detailedMediaInfoNeed()` names the fields the filters test, with
`DetailedMediaInfoField::forFilterKey()`, and `DetailedMediaInfoCheck::outcomeForNeed()` judges
every file by them, whether the filters pass it or not, as it judges a task's own fields. A file
whose fast read can hide a value of one of them waits, as below, and the run names it. A run that
reads the file in detail itself judges the filters again by the detailed row. The search of a
library-wide run narrows its files by the filters in SQL, and `FilterSqlCompiler` keeps every
fast-read file for a condition on such a field, because the stored value cannot tell it out.
A query-mode task's search keeps every file its per-file check could act on, so no search leaves
a fast-read file out: the start offset searches keep a track with no stored delay, and Rebuild
Frame Count Metadata finds a file with no stored frame count.

What happens to a file that waits depends on who started the run:

- A run a trigger or another automatic source started reads the file in detail itself, one file
  at a time, just before it acts, and stores the read, whatever the Detailed MediaInfo setting
  says. When that read fails, the file is deferred with the reason. A read is stored only over
  the row it began from, so when the row is written again while it runs, as when a scan or a
  task reads a new file fast, nothing is stored, and the check judges the row again: a row
  another read stored in detail lets the task act, and a row that is still a fast read defers
  the file as one whose Detailed MediaInfo is still being read.
- A run a schedule started defers the file, and the schedule takes it on a later run, once
  Read Detailed MediaInfo has read it. While the setting is Fast Scan Only, which reads no file
  in detail by itself, the file's row says how to get the read instead, as for a person's run.
- A run a person started defers the file with a sentence: while Read Detailed MediaInfo reads
  files in the background, which it does unless the setting is Fast Scan Only, that Tabularr
  cannot act on the file yet because its Detailed MediaInfo is still being read, and otherwise
  that the task needs the file's Detailed MediaInfo and how to get it. The finished run then
  offers Read Detailed MediaInfo and Run Again in its row's menu on the Tasks page and in the
  task monitor, which runs the task again on those files, with the origin
  `read-detailed-retry`, and reads each file in detail just before it acts, as a trigger's run
  does. `TaskFileHistoryRepository::getDetailedMediaInfoWaitPathsForJob()` finds the files by
  the sentences `DetailedMediaInfoCheck::WAIT_SENTENCES` names.
- A dry run says the same and reads nothing, except a dry run of Read Detailed MediaInfo and
  Run Again, which reads, because a person asked for the read and a read changes no file.

Each such deferral carries the cause `FileUseCause::DetailedMediaInfo`, so the closing line of
a run whose files all wait names the wait, and never a program that uses the file.

Edit Tracks plans its edit at launch, from the stored row, so the check above is not enough for
it: a run that reads the file in detail just before it acts would otherwise apply a plan made from
the fast read, which can remove a DTS-HD Master Audio track the fast read stored as DTS.
`TrackEditLaunchPlanner` marks an entry it planned from a row whose fast read can hide one of
`TrackEditMediaInfoNeed::fields()` with `fast_read`. A launch whose run reads the detail itself,
as `DetailedMediaInfoCheck::readsTheFileItself()` says for a trigger, the API, and Read Detailed
MediaInfo and Run Again, reads the file in detail before it plans, and Read Detailed MediaInfo and
Run Again plans a marked entry again from the job's recipes rather than reuse it. A marked entry
that still reaches `EditTracks::processItem()`, as when a background read replaced the row between
a person's launch and the run, is deferred with `DetailedMediaInfoCheck::PLANNED_FROM_FAST_READ`
and never applied. `TrackEditFastReadPlanTest` holds this.

A plan a person makes by hand in the Edit Tracks dialog carries no `fast_read` mark, because it names
each track by its place in the file and its UID, which a detailed read does not change, so it changes the
track the person chose whatever the page called its codec, and `TrackSourceMatcher` refuses a file whose
tracks are others. The person still picks by what the page shows, so a file whose fast read can hide a
track's format, channel layout, or HDR format says so above its tracks, `fastRead` in
`TrackEditorPresenter::fileViews()`, and Read Detailed MediaInfo beside it reads the files that wait
through `TrackDetailedReads`, a few at a time, and changes only what the rows say of the tracks.

Nothing is inserted into a batch that is running. A read a task makes in memory, of a file it
has just written, is always a detailed read.

## The level of the detailed read

The detailed read is Standard, mediainfo's default of 0.5. A lower level would be worth using
only if it stored what Standard stores on every lab file while reading less, and none does.

| Level | Read from the 3,125 Matroska files | Median read of a Matroska file | Median with 3 or more subtitle tracks | Whole run | Files that differ from Standard |
|---|---|---|---|---|---|
| 0 (Fast) | 4.6 GB | 0.2 MB | 0.3 MB | 259 s | 1,544 Matroska, 685 MP3, 1 MPEG-TS |
| 0.1 | 46.6 GB | 10.3 MB | 17.7 MB | 1,480 s | 75 Matroska, 685 MP3, 1 MPEG-TS |
| 0.2 | 46.6 GB | 10.3 MB | 17.7 MB | 1,367 s | 75 Matroska, 685 MP3, 1 MPEG-TS |
| 0.3 | 46.2 GB | 10.3 MB | 17.7 MB | 1,550 s | 57 Matroska, 366 MP3 |
| 0.4 | 46.2 GB | 10.3 MB | 17.7 MB | 2,373 s | 57 Matroska, 366 MP3 |
| 0.5 (Standard) | 45.0 GB | 10.1 MB | 17.4 MB | 1,255 s | none |

The whole run is the time to read all 4,982 files two at a time. The run at 0 came second and
read some files from memory, and the run at 0.4 shared the guest with other work, so the bytes
are the measure to compare and the times only show that no level between is faster than
Standard. At 0.1 and 0.2 the differences reach stored columns: the audio bit rate, bit rate
mode, commercial name, and compression mode of 11 to 13 tracks. At 0.3 and 0.4 they are the
Encoded Library of 6 files, an MP3's Format Settings Mode Extension, and the AC-3 `compr_*` and
`dynrng_*` statistics.

Each level above 0 reads on until it has seen every track, as Standard does, so none of them
reads less of a file with many subtitle tracks, and each samples the audio a little differently,
which is where the differences come from. The first run had found 0.3 equal to
Standard on the 888 Matroska files it tried with mediainfo 26.01, and the second run, over the
whole library, did not. `MediaInfoParseSpeed::detailed()` is the one place that names the level.

## The levels not offered

- 0.7 reads exactly what 0.5 reads, on the 20 Matroska and 162 other files it was tried on.
- 1 reads every byte. It took a median of 31 s per Matroska file, and one Blu-ray file passed
  300 s. Against 0.5 it moved every Stream Size by a few hundred bytes, changed an audio Frame
  Count on 9 of 20 files and added `ConformanceErrors` to the `extra` JSON on 7 of 20. None of
  that changes what the app does.
- -1 applies to MXF files only.

A stored value no case spells reads as Standard.

## The recorded speed

`mediainfo_general_tracks.parse_speed` holds the level each file was read at, `0` or `0.5`.
Rows mediainfo wrote before the column existed were stamped `0.5` by schema version 186, and
rows ffprobe wrote stay empty. The partial index `idx_mediainfo_general_tracks_fast_read` holds
the rows stamped `0`, which are the files Read Detailed MediaInfo has left to read and the files
`DetailedMediaInfoCheck` asks about.

A task that renames, moves, or replaces a file gives the file a new row. A rename or a move
changes nothing inside the file, so `OutputFileReconciler` gives the new row the MediaInfo the
old row had, level included, while the file still has the size and the modified time that
MediaInfo was read at. Otherwise it has the new row read at the level the old row had, so a file
whose MediaInfo was read in detail is read in detail again and never goes back to a fast read
because a task acted on it. A file that changes outside Tabularr is a new file to the next scan,
which reads it at the scan's level.
