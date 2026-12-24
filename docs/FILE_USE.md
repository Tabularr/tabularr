---
covers:
  - setting:tasks.default_check_file_use
  - setting:tasks.file_use.mtime_enabled
  - setting:tasks.file_use.completeness_enabled
  - setting:tasks.file_use.encoder_sibling_enabled
  - setting:tasks.file_use.encoder_sibling_prefix
  - setting:tasks.file_use.processing_scope
  - setting:tasks.file_use.playback_enabled
  - setting:tasks.hard_link_policy
  - src/Tasks/System/MediaManagerRescanLauncher.php
  - src/Library/FileUse
  - src/Connections/Registry/RemotePathSnapshot.php
  - src/Connections/Tdarr/TdarrQueueProbe.php
  - src/Connections/Unmanic/UnmanicQueueProbe.php
  - src/Connections/FileFlows/FileFlowsQueueProbe.php
  - src/MediaServer/Playback/PlaybackProbe.php
  - src/MediaProcessing/Pipeline/Services/HardLinkGuard.php
  - src/Web/Views/partials/settings/tasks/section-file-use-checks.php
---

# File use

A batch task defers a file another program is writing, encoding, or playing, and picks it up
on a later run. The per-run option `check_file_use`, labeled Skip Files in Use, turns the
check on, and `tasks.default_check_file_use` sets it for every task that does not choose. The
probes it consults are chosen in Settings, Tasks, File Use Checks. This document is the
reference for the probes, their order, the two exceptions for writers the app can account
for, and the hard link policy that sits beside them.

## The inspector

`FileUseInspector::inspect()` is the one authority behind the option. It asks each
`FileUseProbe` in order and returns the first `InUse`. A probe answers one of three
`FileUseState`s.

| State | Means |
|---|---|
| `Free` | The probe answered and found no user of the file. |
| `InUse` | The probe identified a writer, an encoder, or a playback that holds the file. |
| `Unknown` | The probe could not reach its source. |

`Unknown` is never `Free`. It is the inspector's verdict only when no probe found a user and
at least one could not see its source, and the first such probe is the one reported.

A `FileUseVerdict` carries the probe's name, a reason written for a task log line, and a
`FileUseCause`. The run summary counts deferrals by cause, and a cause from an encoder or a
media server also names the connection type, so the count reads "2 in progress or queued in
Tdarr" or "1 playing in Plex".

The composition root orders the probes cheapest first, so a file a local stat already ruled
busy never pays for an HTTP request.

1. `MtimeRecencyProbe`, a stat the caller's existence check already cached
2. `DotSiblingProbe`, one `file_exists()`
3. The connection modules' probes, in the order of `ConnectionsDefinitions::MODULES`:
   `TdarrQueueProbe`, `UnmanicQueueProbe`, `FileFlowsQueueProbe`, `PlexPlaybackProbe`, and
   `JellyfinFamilyPlaybackProbe`

## Where the check runs

| Caller | When | `InUse` | `Unknown` |
|---|---|---|---|
| `BatchItemProcessor::checkItem()` | Admission of each file, before the task looks at it | The file is deferred, and the log says "Deferred" with the reason | Processing continues, and one warning per run says the check is incomplete |
| `AbstractBatchProcessor::claimFileForMutation()` | The last step before a mutating task writes the file | `Result::fileInUseNoOp()`, and the file is deferred | Processing continues |
| `FileStillWritten::check()`, from `ScannedFilePipeline` | A library scan found a new file or a file changed at its own path | Only the proof of a write, an end that will not decode or a file that grew while its end was read, leaves the file as it is for the scan after the write. Recency alone, a user, or an encoder's queue does not | The file is read |

The write-time recheck closes the gap between admission and the write, which in a
season-sized batch can be minutes. It inspects the file and every file that moves with it,
and a verdict for a companion names that file. A file an earlier item of the run moved with
its folder is not checked again, because its use decides nothing and a deferral would leave
its row at the old path.

A deferral is unfinished work rather than a skip. The run wanted the file and could not have
it, so it reaches the summary as deferred and the next run tries again.

A file that waits for its Detailed MediaInfo is counted the same way, with the cause
`DetailedMediaInfo`, although no program uses it. A run whose files all wait for that reason
ends with a line that says so, and the sentence on each file's row says what to do. See
[MEDIAINFO_PARSE_SPEED.md](MEDIAINFO_PARSE_SPEED.md#tasks-that-need-detailed-mediainfo).

A file whose video bitrate waits for Tabularr to read the program that wrote its statistics
tags is counted the same way, with the cause `StatisticsWriter`, when Find Low Bitrate for
Resolution meets it, because that read can change the bitrate. A run whose files all wait for
it ends with a line that names the read. See
[MEDIAINFO_READS.md](MEDIAINFO_READS.md#values-tabularr-works-out).

Import Files has no next run, because a drop is one launch. `ImportLauncher` asks the
inspector about every source before it queues the import and holds the job until a busy one
settles, and the task queues a file its run deferred again. `ProcessState::getDeferredPaths()`
is how the task learns which files those were. See [DESKTOP.md](DESKTOP.md#drop-in).

The rescan a scan queues for a file a media manager has not listed has no next run either.
Sonarr or Radarr moving a title to another filesystem copies it file by file, and a rescan
during the copy records the partial size, while Sonarr drops the rows of the episodes not
copied yet. `MediaManagerRescanLauncher` queues that run with Skip Files in Use on whenever
`tasks.default_check_file_use` is on. The run rescans no title holding a file admission
deferred, nor one where `MediaManagerRescanLauncher::firstInUse()` finds the title folder, a
folder below it, or a file on disk in use. Sonarr gives each copied file its source's
modification time and the scan has not indexed the file still arriving, so the indexed files
alone read settled mid-move, while each file the copy starts keeps its folder hot.

A held title is one skip of the title, "The title waits for a file in use", for its free files,
and admission defers only the files really in use, each with its own cause, so a free file is never
counted as in use and the cause of the hold is never Other. `MediaManagerRescanLauncher::titleWait()`
collects every path of the title in use with the verdict of each, and `TitleWait::sentence()` turns
them into the sentence the skip carries. It names the title, each holding file by its episode number
or name, the cause of each, and the program when a probe named it, as in "The Voice (2011) waits for
S26E07, which is still being copied into its folder, and for 23 files Tdarr has staged to replace.
Tabularr asks Sonarr to rescan it once they are done." It names a busy folder only when no file or
folder below it is in use, because a file being written keeps every folder above it busy. A probe
gives the words for its program's part through `FileUseVerdict::$action`, so the sentence names no
connection type itself.

One wait is one run. A run whose every title waits and that sent nothing asks `RunWait` to look
again at the moment `MediaManagerRescanLauncher::looksAgainIn()` gives, which is once the newest of
the paths in use leaves the hot window, or after `OTHER_USE_WAIT_SECONDS` for any other use, never
sooner than `HELD_MIN_WAIT_SECONDS` and never later than the hold limit. The worker then puts the
same run back in the queue, as [TASK_ENGINE.md](TASK_ENGINE.md#a-run-that-waits-goes-back-to-the-queue)
says, so the Tasks page keeps one row that says what the title waits for and when the run looks
again, and shows the run's result once the files settle. A scan's new ask for a title a run already
waits for joins that run: `MediaManagerRescanLauncher::queueRescan()` and `queueHeld()` leave out
every title `MediaManagerRescanHoldRepository::waitingRuns()` finds an unfinished run waiting for
with the same connections to ask, and a run that finds a title another run waits for skips it with
"Task run N already waits for the title". What Tabularr asks by itself joins a person's waiting run too,
and a person's title never joins a run Tabularr started, because that one has Lidarr add no artist. A run that also asked about other titles cannot wait,
because its rescans are sent, so it hands its held titles to `queueHeld()`, which queues one run for
them once they settle. Titles held by a write and titles held for another use are queued in
separate runs, so a title whose copy settles in two minutes never waits half an hour behind one
being played. The task's row offers no Retry deferred files button, as
`TaskRegistry::keysThatRetryDeferredFiles()` says, because the run that waits already looks again.
For the same reason a run that leaves its busy files to a run that waits, and a dry run, mark them
retried through `ProcessState::markDeferredRetried()`, so the run is never Nothing done and needs
no attention, and the closing sentence of a run whose every file was busy ends with the run's
closing note, which holds the sentence that names what holds the title.

A hold ends `MEDIAMANAGER_RESCAN_HOLD_LIMIT_SECONDS`, 12 hours, after the title was first held,
because a folder something always writes to never settles. The run that finds the title held that
long sends its rescan and logs one line that names the title, the path in use, and the time it was
held. `queueHeld()` queues a title near its limit for the moment it reaches it, and a title its
media manager could not be asked about stays held and is tried again after
`OTHER_USE_WAIT_SECONDS`. Each title is counted on its own in `runtime.mediamanager_rescan_holds`,
from its first hold until it settles or that rescan is sent, so a restart and a requeue keep the
count. `runtime.mediamanager_rescan_hold_runs` has the runs that held it or were queued to look
again. A hold ends with the last of them, unless the app's stop or a crash ended that run, so a move
that starts later is counted from its own start. The rescan sent at the limit answers each of those
runs, and another run holds the title from a new start. A run that asks other connections is counted
apart, so a scan sent to the media servers alone answers no run that waits to ask Sonarr. The count includes
a film being played, whose title the end of the run rescans, because a title whose every file is
deferred at admission forms no batch. See
[LIBRARY_SCAN_CONTRACT.md](LIBRARY_SCAN_CONTRACT.md#a-changed-file-a-media-manager-has-not-listed-is-read-again-and-under-all-changes-rescanned).

One more rescan follows the same setting. The rescan a trigger queues for a file Sonarr or Radarr
reported missing while it is on disk takes `MediaManagerRescanLauncher::runOptions()`, so its run
holds a title in use the same way. A scan asks every title it owes in those runs too, and never asks
a media manager to rescan its whole library, so the same limit ends every hold.

## The probes

### Modification time

`MtimeRecencyProbe` treats a file modified within `FILE_USE_HOT_WINDOW_SECONDS`, 120 s, as
still being written. Every writer moves the mtime, whoever and wherever it is: a Servarr
import, a download client, an encoder copying its output back, rsync from another host, a
person running ffmpeg. It needs no API and works for a writer on another machine.

A modified time ahead of the server's clock comes from a share whose clock runs ahead, which
stamps a copy in flight with its own time, so the file counts as still being written until the
server's clock passes that time and the hot window after it. The probe reads nothing of such a
file, and only Tabularr's own finished write releases it. A time more than
`MtimeRecencyProbe::FARTHEST_AHEAD_SECONDS`, an hour, ahead is a wrong time rather than a clock
that runs ahead, so it reads as settled and no file waits for a time years away. A library
scan's check, `FileStillWritten`, takes such a time as proof of a write too. A share whose clock
runs more than two minutes behind the server's gives a copy in flight a time older than the hot
window, which neither check can tell from a finished file, so such a share needs its clock set to
agree with the server's.

A recent mtime is evidence of a writer only when the app cannot account for that writer. On
the hot branch the probe asks four questions in order, and each can release the file.

| Step | Releases the file when | Cost |
|---|---|---|
| Plan from Edit Subtitles | The run's plan names this path and its task compares the file with what Edit Subtitles read | A hash lookup |
| Writer handover | The run's launch named this path and declared its writer finished, and the mtime is no later than `queued_at` plus `FILE_USE_HANDOVER_CLOCK_GRACE_SECONDS` | A hash lookup |
| Self-write custody | The newest live row at this path was produced by the app, and its recorded size and mtime equal the file on disk | One database read |
| Copy completeness | ffmpeg decodes the file's last second | One process, up to `FILE_USE_COMPLETENESS_TIMEOUT_SECONDS`, and `POSIX_TIMEOUT_KILL_GRACE_SECONDS` more on Linux or a Mac when ffmpeg ignores TERM |

When none releases it, the file is deferred as recently modified. A path the launch named
whose mtime then moved gets its own reason, "after the launch that vouched for it", so a
revoked handover never reads as one that failed to fire.

`tasks.file_use.mtime_enabled` turns the probe off, and `tasks.file_use.completeness_enabled`
turns off the last step alone.

### A plan from Edit Subtitles

Edit Subtitle Files, Clean Subtitle Files, and Fix Subtitle Files implement
`ComparesPlannedFilesInterface`. When one of them runs a plan from Edit Subtitles,
`BatchTaskAdapter` names the plan's files to `WriterHandoverRegistry::admitPlannedFiles()`, and
the probe leaves those files to the task. The task writes a file only while its size and
modified time are what the dialog read, asked before it reads the file and again once it holds
it, so a write since the person looked at the file fails the comparison where the wait would
only have guessed at it. A person who saves twice within a minute has the second edit written,
and a file another program changed is left as it is, with a row, a closing line, and a toast in
Edit Subtitles that name it and say to open it in Edit Subtitles again. Every other run, and every file the plan does not
name, keeps the wait. The next job's `initializeFromJob()` forgets the files.

### Writer handover

`WriterHandoverRegistry` holds the declaration for the current job. The launching endpoint
stamps `writer_handover` on the `jobs` row, and `TaskWorkerService` seeds the registry from the
run, its list of files, and its `queued_at`, replacing all earlier state.

| Launch | Declares a handover |
|---|---|
| A Sonarr, Radarr, or Lidarr trigger for an import, upgrade, or rename | Always |
| A Bazarr trigger naming the subtitle and its video | Yes, for the one file the trigger targets |
| A Bazarr trigger naming the folder alone | No. The run waits `WEBHOOK_DIRECTORY_SETTLE_SECONDS` instead. |
| A script trigger or `POST /api/v1/jobs` | When the caller named target paths |

The declaration reaches exactly the paths it names. A directory vouches for that directory
string and never for a file found inside it. `trigger_source` is a display label and plays no
part, because an API caller chooses it.

A launch that joins a job still in the queue moves the declaration to itself.
`TaskJobLifecycleRepository::renewHandover()` sets `writer_handover` and makes `queued_at` now, so a
file its writer wrote again in the meantime is the one the run vouches for.
A scan launch that adds its files to a waiting scan of other files renews nothing. The job keeps
its `queued_at`, and vouches for its files only while every launch in it did, see
[TASK_ENGINE.md "One waiting scan of each kind"](TASK_ENGINE.md#one-waiting-scan-of-each-kind).

### Self-write custody

A file the app just installed reads as hot, because the task finished writing it a moment
ago. Without custody, a chain of tasks against one file stops after the first step changes it.
`MediaFileRepository::findProducedFingerprintByPath()` returns the recorded size and mtime of
the app's own output, and the probe compares them with the file. Equality is the test rather
than provenance, so a file another writer has appended to since fails it and recency applies
again.

The app's own output is every file a task places in a library as well as every file it
rewrites: an upload through Upload Files or Upload Subtitles, a copy, an import, a split's
parts, and an extracted subtitle. `BatchItemProcessor` records each one it reconciled as an
`added` row of `media_file_events` through `TaskRunHistory::recordPlaced()`, whose
`new_media_file_id` names the file itself, so the fingerprint lookup finds it. File History
and the folder timeline leave these rows out, because the file's own arrival already says the
same thing.

### Copy completeness

`MediaCompletenessInspector` runs `ffmpeg -sseof -1` on the file and reads whether the decoder
produced any bytes. A partial copy announces the full duration in its header while the end is
still arriving, so the last second will not decode. It answers for the copy that the other
evidence cannot separate from an edit that finished seconds ago.

`-sseof` seeks back from the length ffmpeg reads, which ffmpeg adds to the time the file's clock
starts at. An MKV that ffmpeg cut out of a longer recording holds its length on its own clock,
from 0, so one whose clock starts at 10 minutes says 19:35 for 9:35 of film, and the seek lands
10 minutes past its end. mkvmerge writes the length of the same film as 9:35. When the last second
of an MKV whose clock starts 0.5 seconds or more from 0 decodes nothing, the inspector reads the
file's Cues, as the player does: Cues that end within the length mean the length counts from 0, and
the last second before that length is decoded once more, which spends a second check of the budget,
and with no check left the verdict is `Unknown`. A copy still being written has no Cues yet, because
both muxers write them last, so it stays `Incomplete`.

| Verdict | Effect |
|---|---|
| `Incomplete` | The file is deferred with the cause `IncompleteTail`. |
| `Complete`, and the file kept its size and modified time while its end was decoded | The file is released. |
| `Complete`, and the file grew while its end was decoded or within 2 seconds of its last write | The file is deferred with the cause `IncompleteTail`. |
| `Unknown` | Recency decides. |

ffmpeg reads the file as one of the formats `ToolInputFormats` lists, and the last 4 MB of what it
writes are kept.

On Windows the decode runs inside PowerShell, so the inspector answers `Unknown` without starting it
when no ffmpeg can run.

`Unknown` covers an extension outside `PROBEABLE_EXTENSIONS`, a missing ffmpeg, a timeout, an
ffmpeg something else killed before the deadline, such as the OOM killer, and a spent budget of `FILE_USE_COMPLETENESS_PROBES_PER_RUN` checks. The inspector cannot see a
live encode, whose container carries no duration yet and so decodes to whatever exists. The
encoder probes cover that case. A copy of a container that names no duration, as a transport
stream, decodes the same way, and the copy is told apart by its growth: the probe reads the file's
size and modified time again once the decode is over, and a file last written less than
`MtimeRecencyProbe::QUIET_SECONDS`, 2 seconds, before is read again once that much time has passed
since its last write. A file that grew is still being written. The decode takes a fraction of a
second on a local disk, less than the gap between two writes of a copy that comes slowly over a
network, which the second look covers. A file quiet for longer costs no wait, and a writer that
pauses for longer than the look, as a Samba client can, is not seen.

### Encoder output beside the file

`DotSiblingProbe` defers a file while a sibling named with a prepended character exists, the
output some encoders write next to their source. It is off by default.
`tasks.file_use.encoder_sibling_prefix` is the character, one character valid on Windows and
POSIX, and a dot by default.

### Encoder queues

`TdarrQueueProbe` and the `EncoderQueueProbe` subclasses for Unmanic and FileFlows ask each
enabled, usable connection of their type which files it holds. `tasks.file_use.processing_scope`
picks how far that reaches.

| Option | Value | Deferred |
|---|---|---|
| Off | `off` | Nothing, and no request is made |
| Files in Progress | `in_progress` | Files staged or on a worker, whose output replaces the file and loses a change made meanwhile |
| In Progress and Queued | `queued`, the default | Those, and files waiting in the queue |

A queued file has not been touched, but it is the one source that sees a writer before it
writes, because a queued transcode has no mtime to give away. Without a usable connection the
probe sends nothing, and a fallback URL does not activate it.

Each connection keeps a `RemotePathSnapshot` for files in progress, refreshed every
`FILE_USE_ENCODER_IN_PROGRESS_TTL_SECONDS`, and one for queued files. The queue refreshes every
`FILE_USE_ENCODER_QUEUED_TTL_SECONDS`, or `tdarr_cache_ttl` for Tdarr, and is read only while
the in-progress read answers. A hit against a stale set still defers, and a miss after a
failed read is `Unknown`, because a file the encoder is working on would be lost to a change.
Tdarr's snapshots also match a basename prefix of at least 8 characters, because a staged
entry can carry a transformed name.

### Media server playback

`PlaybackProbe` asks each enabled Plex, Jellyfin, and Emby connection what it is playing, and
defers a file being played or held paused. Each connection's snapshot refreshes every
`FILE_USE_PLAYBACK_TTL_SECONDS`, 15 s, with connect and fetch timeouts of 3 s and 8 s.
`tasks.file_use.playback_enabled` turns it off.

A server that does not answer counts as playing nothing, and its stale set is ignored. The
outage logs once at verbose level. A file changed during playback costs an interrupted stream
at most, which does not justify a warning on every run while a server is down.

## Remote answers

`RemotePathSnapshot` is the one shape behind every remote probe.

- A failed fetch keeps the last good set and marks it failed, so the caller can answer
  `Unknown` rather than `Free`.
- It retries after `FILE_USE_REMOTE_RETRY_SECONDS`, doubling per failure up to
  `FILE_USE_REMOTE_RETRY_MAX_SECONDS`, so a blip recovers in seconds and a dead service costs
  one attempt every two minutes.
- The first failure of an outage reports `OutageStarted`, and the probe logs once rather than
  once per file.
- Every remote path goes through the connection's `PathMapper`, so a service in a container
  that sees another mount still matches the local file.

## Hard-linked files

`tasks.hard_link_policy`, labeled Hard-Linked Files, decides what an in-place edit does to a
file with more than one name. Such an edit changes every name, so a torrent client seeding
through another name would serve bytes that fail their piece hashes.

| Option | Value | An in-place edit |
|---|---|---|
| Edit a Copy | `copy`, the default | `FileInstaller::breakHardLink()` gives the file its own copy first, and the other names keep the original. |
| Skip | `skip` | Defers the file with the cause `HardLink`. |
| Edit in Place | `in_place` | Edits the file, and every name sees the change. |

`HardLinkGuard::beforeInPlaceEdit()` applies it at the in-place write seam of the tasks that
edit a file where it stands: the track edits, and Clean Subtitle Files, Fix Subtitle Files, Sync
Subtitle Files, and Remove ASS Tags from SRT Files. It is not a `FileUseProbe`, because a probe defers a file until
its user finishes and a link never finishes. It therefore runs whether or not the run checks
file use. A replacement already breaks the link. A file whose link count reads 1 is treated as
unlinked, and a Windows host reading a Samba share sees 1 for every file. Before the policy it
refuses a file whose real path lies outside every library, as
[LIBRARY_ACCESS.md](LIBRARY_ACCESS.md#edits-in-place) says.

## Reasons that hold

- A reader is not safe by construction. A track edit runs mkvpropedit on the file and then
  renames it, so a stream sees its header change and its path go. The check therefore covers
  any program using the file.
- `Unknown` proceeds. The local probes answer for every file, and withholding the library
  because one remote service is down would leave the task doing nothing. The write-time
  recheck still guards the write.
- Recency is the backbone because it is free and host-agnostic. A deferred file costs one cycle
  of a recurring task, and a half-written file costs a corruption.
- Each exception vetoes the recency inference alone. The sibling, encoder, and playback probes
  still run on fresh output.
- Download clients have no connection type. The hard link policy covers a seeded file the
  media manager imported by hard link, and recency covers a file still downloading.
- No custom check command exists, because a command in settings lets anyone who can change
  settings run code.
