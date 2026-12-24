---
covers:
  - src/MediaInfo/Worker/MediaInfoReadPool.php
  - src/MediaInfo/Worker/MediaInfoRead.php
  - src/MediaInfo/Worker/MediaInfoReadCommand.php
  - src/MediaInfo/Worker/FfprobeCommandRunner.php
  - setting:mediainfo_workers
---

# MediaInfo reads

A scan reads each file's media info with one `mediainfo` process per file, started straight
from the process that runs the scan. MediaInfo Workers, the `mediainfo_workers` setting, sets
how many run at once: a number set by hand stays fixed, and Automatic measures the number
during each run, as "How many reads run at once" below describes. No PHP process sits between the scan and mediainfo, so a scan's memory
grows by the mediainfo processes alone while it reads.

## How a read runs

`MediaInfoService` hands the files to `MediaInfoReadPool::run()`, which keeps up to
`mediainfo_workers` reads running, or as many as the run's `MediaInfoReadPace` allows when the
setting is Automatic, and hands each answer back as it arrives. The service
applies each answer in the scan's own process, as before. The pool starts the next reads in the
slots of the reads that ended before it hands their answers over, because writing an answer can
wait while an enrichment lane of the same scan holds the database's writer, and the slots stood
empty for that wait when the answers were written first.

The service writes the answers of a run together, in one transaction for
`SettingsRegistry::MEDIAINFO_WRITE_BATCH_FILES`, 50, files, or for the files read in
`SettingsRegistry::MEDIAINFO_WRITE_BATCH_SECONDS`, one second, whichever comes first, because
each transaction waits for the write lock while a scan's media server steps write beside it, and a
transaction for each file waited once for each file. Each file is written in a savepoint of its
own, so a file the database refuses fails alone and the others are stored. The pool calls the
service after each pass of its loop, so a held answer is written within about a second even while
no read ends. A caller hears that a file was read only once its row is committed, so the scan
bar's MediaInfo count moves when the files are in the database.

A write that finds another connection writing does not wait for it. It keeps its answers, the
reads go on, and the next pass tries again, through
`SqliteTransactionRunner::runSavepointUnlessBusy()`. Past
`SettingsRegistry::MEDIAINFO_WRITE_HELD_MOST_FILES`, 500, answers held, and at the end of a run,
the write waits for the lock as every write does, because SQLite gives a writer that does not
wait no turn, and a steady run of lane writes could otherwise hold the answers back for the
whole scan. A process killed while it holds answers loses them and writes none of them, and the
next scan reads those files again, because a changed file gets a new row that has no MediaInfo
until its answer is written.

The service checks the size and the modified time of its files as the pool asks for them, and
hands the pool the stale ones. The pool asks for `SettingsRegistry::MEDIAINFO_STAT_TOP_UP_FILES`,
4, at a time while its reads run, until a batch of `SettingsRegistry::MEDIAINFO_STAT_ASK_BATCH`,
200, waits in its queue, so the next files are checked while the ones before them are read and a
read that ends starts the next file at once. No read starts while the service checks, so each
question is kept to a few files: on a lab share with 1 ms added to each packet four files take
about 25 ms to check, against about 60 ms for a read. Checking a whole chunk of 5,000 first held
the reads for 20 s there, and checking a batch of 200 whenever the queue ran dry held them for
about one second of every five. The first reads start once the first four files are checked, and
until the first read ends a scan's line says how many files are checked. A run of files that are
all fresh, which no read waits for, is checked a batch at a time, because each question costs
one child to ask the share.

- Each read is `mediainfo --Output=JSON <file>`, with `--ParseSpeed=0` added for a fast read.
  The level comes from the Detailed MediaInfo setting, which is read as each read starts, and
  each answer records the level it was read at. See
  [MEDIAINFO_PARSE_SPEED.md](MEDIAINFO_PARSE_SPEED.md).
- On Linux and macOS a read runs under the UTF-8 locale that
  `CommandRunner::inheritedEnvironment()` fills in when the server's environment names none,
  because mediainfo under the POSIX locale reads nothing from a file whose path holds a character
  outside ASCII. A container, a service manager, and the Mac's launch agent can each leave the
  server with no locale. Windows has no such locale, and a read there inherits the server's
  environment as it is.
- A read gets 12 s for each read running at once, at least 45 s and at most 60 s, from
  `MediaInfoReadPool::deadlineSeconds()`. Past it, Linux and macOS send TERM, then KILL 5 s
  later, and Windows ends the process tree at once. The file comes back unreadable, and the
  service reads it again once its folder answers.
- A read that has not answered for a patience, 3 s, has its share asked. A share given up
  holds its files: none of them starts, and a read still running on one is ended without
  being waited for. [LIBRARY_SCAN_CONTRACT.md](LIBRARY_SCAN_CONTRACT.md) has the rules.
- An answer that comes after the patience counts as silence only when no read on that share
  finished on its own with an answer within the time one read may take, 45 to 60 s. A share
  whose reads go on finishing within their time is busy, not silent, so its wait is not
  charged to its 2 minutes. The window is a read's time rather than the wait itself, because
  two reads at once on a link they fill end together about every half minute while each wait
  lasts a few seconds. A share that goes silent is charged from one read's time after its last
  read ended. `MediaInfoReadPool::servedReadFiles()` names those reads, and a Library Scan's
  MediaInfo step and Read Detailed MediaInfo share the rule, because both read through the
  same service.
- Read Detailed MediaInfo records a share it gave up as silent for every process, as a scan's
  root wait does, so the schedule passes the task by while every file that waits for its
  Detailed MediaInfo is on such a share, and the share's watch says when it answers again.
  A file counts as on the share when it is under the share's root or under a configured library
  path on it, in the library path's own spelling, because the guard keys a Windows share by its
  host and share name in lower case while the rows keep the path as it was configured, such as
  `//NAS/Media/Films`. [SCHEDULING.md](SCHEDULING.md) has the skip.
- A read that writes more than 8 MB is ended, and so is the wait for one that crashed. The file
  then reads as one mediainfo described nothing of, so ffprobe is asked, and a file it cannot read
  either is recorded as unreadable. On Linux a read takes no more than 2 GB of address space, or
  half the machine's memory when that is less, and one that reaches it ends as a crash does.
- On Windows a file that names other files, which mediainfo would open, or whose read fails part way,
  as of a locked one, is not given to mediainfo
  and goes to ffprobe. `MediaFileReferences` decides it, from the first 64 KB for a playlist, a
  manifest, or an edit list, and from its box headers for a movie. A file that begins as no
  container mediainfo takes at once is searched for an MXF key through its first 16 MB, which is how
  far mediainfo searches. An MKV, MP4, MOV, AVI, WAV, AIFF, FLAC, MP3, TS, M2TS, WMV, WMA, or Ogg
  file begins as one. The pool looks at its running reads between two files that are not given to it.
- A read whose process ended is closed at once. One that has not ended within 0.2 s of KILL,
  such as one waiting in the kernel on a share that stopped answering, is held by
  `AbandonedChildren` and closed by a later reap once it ends.
- The pool fails only when a read cannot start: mediainfo is missing, or `proc_open()` cannot
  start it. The reads still running are ended, and the service counts every file it did not
  read as failed and logs a warning.

## How many reads run at once

How many reads at once read a library fastest depends on its disks more than on the processor.
One spinning drive serves one read at a time, so more reads only move its head back and forth,
while a pool of drives, a solid-state drive, or a share on a fast server answers several
together. So Automatic no longer takes the number from the processor. The processor and the
memory give only the most a run may use, which `AutomaticSettings::mediaInfoWorkers()` works
out as before, and `MediaInfoReadPace` finds the number under it while the run reads.

- A run starts with `MEDIAINFO_READS_AUTO_START` reads at once, 2, and measures in steps. A
  step ends once it is `MEDIAINFO_READS_AUTO_STEP_SECONDS` long, 4 s, and holds
  `MEDIAINFO_READS_AUTO_STEP_FILES` finished files, 40. The first number is measured for two
  steps before any other is tried. Until the run's first search stops, the two steps at the
  first number and each step at a doubled number need only
  `MEDIAINFO_READS_AUTO_CLIMB_STEP_SECONDS`, 1 s, and the same 40 files, because only a clear
  gain moves that climb. A fast disk then has its number about 3 s into a run, where steps of
  4 s took 12 to 13 s on lab guest 955 with 16 processors, and slow storage, which finishes 40
  files in more than a second, takes steps as long as before. A short step holds too few files
  for their sizes to even out, so in one a doubled number is taken at once only for a gain in
  files a second and in bytes a second alike, and any other gain is measured again in steps of
  4 s. Without that rule a step of one second at 4 reads met small files on a share held to
  20 MB a second, finished 86 files a second against 15, and Automatic settled at 4 there,
  where every number read the same and steps of 4 s settle at 2.
- A step's speed is work per second, where the work of a file is the bytes its mediainfo
  process asked the system for plus the work of opening it. Counting bytes rather than files
  is what keeps the files' own sizes out of the measure: a step of large files finishes fewer
  files and asks for more bytes.
- What opening a file is worth in bytes depends on the storage: many MB on a drive that
  seeks, and 0.1 MB on a lab disk held to 100 reads a second. The pace starts from the guess
  `MEDIAINFO_READS_AUTO_WORK_PER_FILE_BYTES`, 2 MiB, and learns the figure from pairs of steps
  measured close together at the same number: when one finished more files a second and
  fewer bytes, the bytes it gave up are what its extra files cost. With the 2 MiB kept, a
  stretch of small Fast reads on that lab disk passed for a gain and Automatic climbed to 8.
  `ProcessReadBytes` reads the count, from `rchar` in `/proc/<pid>/io` on Linux and from
  `GetProcessIoCounters` on Windows.
- The pace tries twice as many reads, up to the ceiling. A gain of
  `MEDIAINFO_READS_AUTO_PLAIN_GAIN`, 1.25 times, is taken at once, and so is a gain of
  `MEDIAINFO_READS_AUTO_BOTH_GAIN`, 1.08 times, in files a second and in bytes a second alike,
  because other files can raise one of the two only at the cost of the other. A gain of
  `MEDIAINFO_READS_AUTO_CLEAR_GAIN`, 1.05 times, is taken only when a second step at the old
  number is slower again and a third at the new number is faster again, so a stretch of easier
  files is not read as a gain. While each doubled number gains, it doubles again, so a fast
  disk reaches its ceiling in a few steps where one read at a time took about 37 s of a 95 s
  run. Once a doubled number does not gain, it tries one more than the best, and goes on
  adding one while that gains. With no gain from one more it measures two more in the same way,
  because one slow step must not end the search, and because storage that gains a little with
  each read gains clearly with two. With no gain from either it tries one fewer once, and then
  it settles. Only a pace measured in bytes doubles, because counted in files each further
  number is another chance for cheaper files to pass for a gain.
- A settled pace keeps watching. Two steps in a row slower than
  `MEDIAINFO_READS_AUTO_SLOWED`, 0.7 times its settled speed, or faster than
  `MEDIAINFO_READS_AUTO_QUICKENED`, 1.5 times, start the search again from where it is,
  because the files moved to another disk or another program took the disk. After
  `MEDIAINFO_READS_AUTO_LOOK_AGAIN_STEPS` settled steps, 16, it also measures more reads
  again, and one fewer, so a number taken too low goes up and one taken too high comes down,
  and each look that changes nothing doubles the wait for the next, up to
  `MEDIAINFO_READS_AUTO_LOOK_AGAIN_STEPS_MOST`, 128. A look that finds nothing faster logs
  nothing new. A search that two slower steps started, and that settles lower than before,
  looks again after `MEDIAINFO_READS_AUTO_LOOK_AGAIN_AFTER_SLOWDOWN_STEPS`, 4 steps, and may
  double again, so a slowdown that passes, such as another program reading the same disk for a
  minute, costs a few steps rather than the 16 that kept 3 reads for the last 53 s of a scan
  that had settled at 4.
- A step is set aside when the run could not keep every allowed read busy during it, or when a
  read in it asked for no byte for `MEDIAINFO_READS_AUTO_STALL_SECONDS`, 5 s, which is a
  share that stopped answering and says nothing about the number.
- The time the pool spends having the next batch checked, in which no read starts, is left
  out of the step, so a slow share's checks do not pass for a slow number of reads.
- A Mac has no count of a process's bytes that needs no special right. There a step holds
  `MEDIAINFO_READS_AUTO_STEP_FILES_UNMEASURED` files, 120, the speed is files per second,
  two more are never measured, and a settled pace is neither watched nor looked at again,
  because files per second moves with the files' sizes.
- The pace lasts for the process that reads, and a pace no read has used for
  `MEDIAINFO_READS_AUTO_KEEP_SECONDS`, 300 s, starts again at 2, so the chunks of one scan
  share one search and a scan an hour later searches again.
- A read's deadline follows the most reads the pace has allowed so far in the run, so a pace
  that went down does not shorten the limit of a read already running.

The run logs each change at info with its reason, such as "Automatic reads MediaInfo from 3
files at once, because neither 4 at once nor 2 at once was clearly faster.", and each step at
verbose. `ScanEnrichmentRunner` shows the same note on the task's line in the task monitor.
Read Detailed MediaInfo reads through the same pool at the detailed level, with a pace of its
own, because a detailed read asks for more of each file than a fast one and the two would spoil
each other's steps. Its line on the Tasks page says how many reads run at once, such as "Read 120
of 5,000 files, measuring with 2 reads at once."

## How the output comes back

On Linux and macOS each read's output is a non-blocking pipe, and the pool waits on every
pipe at once with `stream_select()` until one has output or a deadline is due. The child
starts through `sh`, which closes every descriptor the scan holds, the logs and the databases
among them, before it execs mediainfo.

On Windows a `proc_open()` pipe cannot be made non-blocking, and a socket in its place lost
the output of about one read in four with four running at once: the read came back empty with
exit code 0. So each read writes to `mediainfo-read-<n>.json` in the process temp directory,
and the pool reads and deletes the file once the process has ended. The pool looks at its
reads every 1 ms, doubling to every 8 ms while none ends.

## What it costs

Measured on Windows 10 on 2026-11-17 with the real pool over 363 local music files, already
in the file cache, at Standard:

| Reads at once | Per file |
|---|---|
| 1 | 30.6 ms |
| 4 | 7.6 ms |
| 8 | 5.4 ms |

The PowerShell watchdog that ran each Windows read before took about 316 ms per file, or about
87 ms per file in batches of ten. 5,082 reads in one process left its memory at 8.9 MB and no
output file behind. On Linux under production's FrankenPHP 8.5.12, 3,000 reads in one process
kept its memory and its 8 open descriptors flat.

A first scan of a 5,090-file library, measured on 2026-11-17 on a 16-core Debian 13 lab guest
under production's FrankenPHP, read over NFS at Standard with 8 reads at once. A sampler summed
the PSS of every app process once a second, and each side ran twice:

| | PHP workers | Read pool |
|---|---|---|
| Summed PSS while files are read, median | 750 and 747 MB | 395 and 395 MB |
| Highest sample while files are read | 877 and 837 MB | 513 and 510 MB |
| Highest sample of the whole scan | 877 and 837 MB | 615 and 510 MB |
| Wall time | 1,131 and 1,129 s | 937 and 1,000 s |

The 8 PHP workers held about 388 MB between them. The three FrankenPHP processes left each
count about 13 MB more, because the binary's shared pages are now split among fewer
processes, so the sum falls by about 353 MB. The highest sample of the whole scan now comes as
the enrichment lanes start, before any read, and a one-second sample catches all six lanes
alive only now and then. When it did, they held 302 MB.

## What a newer MediaInfo says differently

A file is read again only when it changes, so a library holds rows of older MediaInfo releases beside
rows of the newest one, and a filter or a file name template has to treat both alike. MediaInfo 26.12
changed the meaning of fields Tabularr stores, and `App\MediaInfo\Parsing\MediaInfoReleaseMeanings`
gives its answer the older meaning before the parser reads it:

| Field | 26.10 and earlier, and what Tabularr stores | 26.12 |
|---|---|---|
| Format of an MP4 or MOV file | `MPEG-4`, with `QuickTime` in the format profile of a MOV | `MP4` or `QuickTime` |
| Width, height, and aspect ratios of a video turned by a quarter | As the file stores the picture | As a player shows it, so swapped |
| Rotation of a picture turned counterclockwise | 270 | -90 |

The stored size is the one ffprobe gives too, which stands in where MediaInfo reads nothing. The
resolution label judges a portrait picture as a landscape one, so it is the same either way.

These differences are stored as 26.12 gives them, because each one is more exact:

- The tracks of an MKV that libavformat wrote with the statistics tags of another file have no
  bitrate, stream size, or cue count, and MediaInfo keeps the copied figures in its extra fields. The
  video's bitrate figure comes from the whole file, as it did when `StatisticsWriterReader` found the
  copied tags, and Rebuild Track Size Metadata takes a video with no stream size as one to rebuild.
- An H.264 video no longer says its frame rate was variable at first, in Frame Rate Mode Original,
  only because the encoder set no fixed frame rate flag.
- A Matroska file gives the rotation its video track holds.

MediaInfo 26.12 also ends with exit code 1 on a file it cannot open. The JSON is the same empty answer
as before, so `MediaInfoService::generateMediaInfoJson()` takes it as one.

## Values Tabularr works out

`App\MediaInfo\MediaInfoDerivation` works out the values Tabularr stores from a read rather than
reads: a file's length, frame count, and overall bitrate counted from the start of its clock, each
video and audio track's start and length taken from its source (`LateClockLength`), each video track's
bitrate figure and where it comes from (`VideoBitrate`), each track's language as a two-letter code,
whether an audio track carries ReplayGain, and an Opus track's bitrate mode, which its encoder options
give, because MediaInfo gives Opus none. A Matroska file keeps the options on the track and an Ogg file
on its General track, which are the track's own when the file holds one audio track. Every read goes through `derive()`, and a row keeps
MediaInfo's own value of each field a rule changed in its `given_json`, so the next version of the
rules works from what MediaInfo gave and never from what an earlier rule made of it. The general row
stamps the version in `derivation_version`. A track count MediaInfo leaves out is 0 as the read takes
it and is no rule of the derivation, because a change of what a count of none means changes the saved
rules that ask for it, which a schema step rewrites. The music tags are not in the derivation yet.

A fix of a rule is a new `VERSION` with the columns it changes under its number in `CHANGED`, and no
schema step. A version may also move a value a stored row keeps elsewhere into its own column, which
reads no file either: version 2 moves the common video and audio fields that a read before schema step
192 kept in `misc_json` into the columns that step gave them (`MediaInfoDerivation::PROMOTED`). Until the files of an older stamp are worked out again:

- `MediaInfoRepository::findRecordByMediaFileId()` works a file out again in memory, so a task
  judges it by the values it will hold, and a task's SQL prefilter keeps such a file under a condition
  on a value it waits for.
- `MediaInfoDerivationDuty`, a duty of the background runner, works the files out the newest first,
  looks again at the end for files whose row is newer than its first one, as a file that moved
  meanwhile has, and takes 50 to a transaction, and checks in the transaction that the file was not read again meanwhile and
  that no other write changed its values, which a statistics writer stored by a task or a read in the
  same second as the duty's own leaves the time of the last write unchanged for, so it compares the
  hash of the values too, and a writer read stored over values the duty changed meanwhile is left to
  `StatisticsWriterBackfillDuty` the same way. It
  waits while a library scan runs or waits, as `StatisticsWriterBackfillDuty` does, and while any
  other task is at work it rests for `MediaInfoDerivationDuty::REST_MILLISECONDS`, 100, after each batch, so the task keeps
  most of its speed and the pass still goes on. On a guest with 2 cores, a move of 3,000 files took 22 s
  alone, 46 s beside a pass without the rest, and 30 s with it, and a pass of 300,000 files takes about
  50 s, or about 11 minutes when tasks run the whole time. It writes no
  MediaInfo History snapshot, because nothing was read again. Over a large library of about 134,000
  files, every file took about 40 s on a development machine, and a transaction held the database
  4 ms at the median and 56 ms at the longest. On a Linux machine with 2 cores and 2 GB of memory,
  the background runner of an installed Tabularr worked out a library of about
  138,000 files in about 52 seconds after an update, and in a pass that changes every video track a transaction
  held the database 3 ms at the median and 42 ms at the longest. SQLite's automatic checkpoint runs
  after a commit has released the database, so it keeps no other write waiting. A batch holds 50
  files because the runner holds each batch twice, as stored and as worked out, and starts again
  once it holds 96 MB: with the Windows package's PHP, a runner working batches of 500 held 110 MB,
  so it started again after every pass and waited a minute before the next, while batches of 50 hold
  84 MB.
- A Media Table filter, a tag rule, and a Folder view count leave a file that waits for a field out
  of a rule on that field and out of its negation, and the filter says how many files it leaves out.
  The Folder view's count and a deep Flat page read the set of the general rows a rule meets as the
  rule's answer, so the set they ask for leaves the waiting rows out itself. A cell shows the stored
  value faded, with a tooltip that says Tabularr is working the value out again, and a sort on the
  column puts the waiting values last. `App\Web\Query\WaitingMediaInfo` names the fields that wait for each version.
  While no file waits, each check is one look at an index for the statement, so a filter or a sort
  costs what it did.
- The journal of changed files reads both tests of a waiting value as covered, because one asks only
  whether any file waits and the other reads only the general row of the file it tests, see
  `WaitingMediaInfo::JOURNAL_COVERED_TESTS`. A Folder view and a Flat view order that hold them stay
  kept across the duty's writes, and a Flat view sorted by a value that waits keeps its order, which
  puts the waiting files last, because no index holds that order. While every file of a large library
  waited, a page sorted by the overall bitrate read its block from the kept order in 26 to 36 ms,
  where sorting every file for each block took about 0.4 s for the first page and about 5 s for a
  page deep in the library.

The bitrate figure of a Matroska file another program than mkvmerge wrote also waits while the file
waits for the read of the program that wrote its statistics tags, which `waits_for_read` marks and
`StatisticsWriterBackfillDuty` makes. Find Low Bitrate for Resolution names such a file as one that
waits, as a task names a file that waits for its Detailed MediaInfo, and the Bitrate column shows its
figure faded. A read that learns the program, the duty's or the one a task makes when it reads a
file again, works the figure and the mark out again with it, so a file that Rebuild Track Size
Metadata rewrote with mkvpropedit holds the figure of its new tags and waits for nothing.

## ffprobe

`FfprobeCommandRunner` runs ffprobe for a file mediainfo read nothing from, through
`CommandRunner::runWithTimeout()` with the same 45 s and 8 MB limits, on every platform. Like every
ffmpeg and ffprobe the app starts, it is told the formats it may use, and the ones that go on to open what a
file names are not among them (`ToolInputFormats`). ffprobe exits 1
on a file it cannot demux, which is a debug line, and a run that ends any other way is a
warning. One that a task's time limit ended is neither, because the limit is no fault of the file or of
ffprobe, so its failure carries the limit as its cause and logs nothing here.
