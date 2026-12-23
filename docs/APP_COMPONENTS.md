---
covers:
  - src/Library/Scanner/LibraryScanner.php
  - src/Library/Scanner/ScanScopeResolver.php
  - src/Library/Scanner/ScannedFilePipeline.php
  - src/Library/Scanner/ScanEnrichmentRunner.php
  - src/Library/Scanner/ScanChangeAbsorber.php
  - src/Library/Scanner/EdgeHashProcessor.php
  - src/Library/Scanner/EdgeHashFiller.php
  - src/Library/Factories/LibraryOptionsFactory.php
  - src/MediaInfo/Services/MediaInfoService.php
  - src/MediaInfo/Services/FfprobeFallbackProber.php
  - src/MediaInfo/Services/StatisticsWriterReader.php
  - src/MediaInfo/Parsing
  - src/MediaInfo/History
  - src/MediaInfo/Compare
  - src/Web/Presenters/MediaInfoCompare
  - src/Connections/Servarr/Services/ServarrSyncService.php
  - src/MediaServer/Sync/MediaServerSyncPipeline.php
  - src/MediaServer/Sync/MediaServerSatelliteWriter.php
---

# Application components

This guide locates the scanner, metadata adapters, and system task code. The contracts in
[LIBRARY_SCAN_CONTRACT.md](LIBRARY_SCAN_CONTRACT.md),
[MEDIA_IDENTITY.md](MEDIA_IDENTITY.md), and [TASK_ENGINE.md](TASK_ENGINE.md) define their
behavior.

## Library scanning

`LibraryScanner` coordinates scope resolution, reconciliation, enrichment, and progress.
Its collaborators own each phase:

| Component | Responsibility |
|---|---|
| `FilesGoneFromDisk` | Says which paths a media server lists hold no file because the file is gone, by the rule `ScanScopeResolver` tells a deleted folder from a drive or share that is not mounted by. It asks every question through `UnreachableRootGuard`, so a silent share says nothing and holds no page, and a file below a folder this account may not open is not gone. |
| `ScanScopeResolver` | Separates reachable roots, unavailable roots, and vanished or emptied folders beneath a library path that still lists entries. An entry under an fstab share with nothing mounted on it and without its indexed files, or under a mount point an earlier scan recorded, the library path itself included, with nothing mounted on it and without its indexed files, is unavailable, and so is one under an automount still idle after the root wait asked it. `ShareMountPoints` answers all three. It also names each mount point inside a reachable library path that has nothing mounted on it and has lost its indexed files, which the walk leaves unopened, and refuses an explicit file inside one. An explicit missing file remains in scope so its row can be reconciled. |
| `ShareMountPoints` | Records the mounts a scan reaches inside a library path in `runtime.scan_mount_points`, forgets a recorded point whose folder was deleted, and names the mount points holding a path, or lying inside the library paths a scan walks, that have nothing mounted on them, with the reason each one counts. Fstab lines and systemd `.mount` units come from `ConfiguredMounts`, which reads the unit files through `SystemdMountUnits`. |
| `ScannedFilePipeline` | Walks the scope without opening a mount point that is away, classifies files, writes new versions, and reconciles missing files. |
| `WalkSilenceCheck` | Asks whether a library path's server answers once the walk waited long in it, within the scan's limit for silent folders, so the walk leaves out a path that stays silent and opens again the folders of one that answers. |
| `FileChangeClassifier` | Checks the live path, size, and mtime fast path before restore, move, rename, and new-file decisions. |
| `EdgeHashFiller` and `EdgeHashFillPass` | Fill the empty edge hash of a file found unchanged. The pass belongs to one walk and stops reading from a share that stopped answering. |
| `ScanEnrichmentRunner` | Runs the gated MediaInfo and remote metadata phases after reconciliation, and reads no MediaInfo under a path the scan found lost. One `SilentShareBudget` per MediaInfo phase limits each share's silence to the scan's budget. It leaves out of a scoped scan each media manager that `MediaManagerScanCoverage` finds its library paths are not assigned to and each media server that `MediaServerScanCoverage` finds its library paths do not name, runs each metadata provider as a lane beside the others that it tells when a source answers and that ends its process while it has nothing to do, merges the titles the media managers' and media servers' lanes wrote once those have exited while MediaInfo still reads, reads the media managers and media servers of wave 2 side by side, each source with a sizable pass in a lane of its own when at least two have one, and runs the scan's canonical merge at the end, after which it names the merged titles to `PosterSavesOwed`, whose posters Save Posters saves after the scan. A plain scan, a scan of selected paths, and Scan & Update first read what each media server says changed, through `ScanChangeFeedStep`, so the titles that server's feed names join its phase. |
| `ScanChangeAbsorber` | Walks, at the end of a plain scan's MediaInfo pass, the folders that changed while the scan ran: those the waiting scan owes inside its scope, as rows of `scan_owed_folders`, and those of files gone before their MediaInfo was read, the walk's own included. What the walk changes joins the running scan's state, and only the rows it walked then end. `ChangedFolderProgress` shows the walk on the scan's Changed Folders row, and the walk reads only the NFO files it found new or changed. |
| `ScanMediaInfoSwitch` | Reads Read MediaInfo in Library Scans and, while it is off, hands every scan gates that leave the MediaInfo gap fill unread, so `ScanEnrichmentRunner` reads no file with MediaInfo, still walks the folders that changed during the scan, and owes the subtitle track listing of the videos it noted. A forced MediaInfo read and Read Missing MediaInfo are not scans and do not consult it. |
| `ScanPlan` and `ScanProgressReporter` | Give each included phase a share of progress. A plain scan's shares are predicted seconds: each step of the plan is a class in `Library\Scanner\Progress` that declares its own costs and sizes itself from the walk's `ScanWorkload`, and `ScanTimeline` sums the steps' seconds, with the steps that run at the same time as the lanes of a `ScanLaneGroup`. The reporter knows no step by name. The runner brackets the same phases the plan predicts; the task lifecycle owns 100 percent. |

`LibraryOptionsFactory` resolves the `library.episode-range-pattern` CLI define for one scan,
and `MainDatabase` reads `tabularr.db-file`. `ScanStats` accumulates the run's counts and the paths it could not safely process.
`ScanScope` carries the accepted directories and files separately from unavailable roots.
`TitleMetadata`, `EpisodeParseResult`, and `ScannedFile` carry parsed facts without
database access.

`EdgeHashProcessor` returns 16 bytes: the `xxh3_64` digest of the first 64 KiB followed by
the one of the last 64 KiB. Both reads must return their full requested length. An unreadable or
short read returns a failure `Result`, and the row is written with a null edge hash, which a
later scan fills once the file can be read. `EdgeHashReader` reads it for a row written outside
a scan.
`FileChangeClassifier` treats a candidate still present at its old path as another copy,
not as the source of a move. `ScanTitlePathCache` memoizes title path resolution for one
scan and resets at the next scan.

The filename parsers recognize season and episode tokens such as `S01E05` and ranges
such as `S01E01-E03`. `TitleMetadataParser` reads a title folder's name, year, and
embedded TVDB or TMDB ID. The scanner does not assign remote IDs during file discovery;
the adapters fill satellite rows during enrichment. Reconciliation marks an old file
version with `deleted_at` and a reason such as `renamed`, `moved`, or `missing`.
The durable identity rows remain under the rules in
[MEDIA_IDENTITY.md](MEDIA_IDENTITY.md).

`RowUpdatePublisher` reports rows changed by a scan. The null implementation permits
runs without a subscriber, while the Mercure implementation publishes updates for an
active scan task. `ScanProgressReporter` refreshes a long phase's status line after
20 seconds without countable progress, so the task monitor still shows elapsed work. Each
stage row says the same in a sentence of its own after its note, timed from that stage's own
last change.

## MediaInfo

`MediaInfoService` compares the file's size and mtime with
`mediainfo_general_tracks.source_size` and `source_mtime` before refreshing a record.
`MediaInfoService` probes through `mediainfo --Output=JSON` without the full-output
flag. A parallel read holds its records in a `MediaInfoWriteBatch` and writes them about fifty
files to a transaction, as [MEDIAINFO_READS.md](MEDIAINFO_READS.md) describes. `MediaInfoReleaseMeanings` first
gives an answer of MediaInfo 26.12 or later the meaning older releases gave its container names and
turned pictures, as [MEDIAINFO_READS.md](MEDIAINFO_READS.md#what-a-newer-mediainfo-says-differently)
says, and `MediaInfoJsonParser` maps General, Video, Audio, and Text tracks into typed models and
routes music tags through `MusicTagNormalizer`. Mapped fields become columns, and
`MediaInfoFieldNames` names the MediaInfo key behind each one, which the parser, the task
conditions of `FilterEvaluator`, and the manual's MediaInfo fields page read. The `extra`
map and unmapped `misc` values preserve source fields that have no column. A value its
column cannot hold, such as a `BufferSize` listing two numbers or a fraction in an integer
column, stays in `misc` too. The
file system dates in `MediaInfoJsonParser::IGNORE_MISC_FIELDS` are dropped, and the
repository stores an empty `misc` as NULL. The parser keeps the source language and its
normalized ISO-2 value; `und` becomes null. Both parsers hand the record to `MediaInfoDerivation`,
which works out the values Tabularr derives from what MediaInfo gave, keeps MediaInfo's own value of
each field it changed in `given_json`, and stamps the version of its rules on the general row, so a
fix of a rule is a new version that `MediaInfoDerivationDuty` works out in the background, as
[MEDIAINFO_READS.md](MEDIAINFO_READS.md#values-tabularr-works-out) says. Among its rules is `LateClockLength`,
which takes the start of a clock that starts 0.5 seconds or more from 0 off the file's length and
its subtitle tracks' lengths when the file's length holds that start and its longest video or audio
track, as ffmpeg writes the length of an MKV cut out of a longer recording. A video or audio track
that MediaInfo gives no delay takes its `Source_Delay`, in milliseconds, and its `Source_Duration`
first, which is how MediaInfo gives the start of an MP4 whose edit list starts late, and such a video
track then counts the frames of its own length at its frame rate, which the file takes too, because
MediaInfo counts them from 0 of the clock.

`MediaInfoRepository` replaces a record and its track rows in one transaction. It also
relinks those rows to a new `media_file_id` when a move or rename retains the file's
identity. Callers read the `MediaInfoRecord` aggregate instead of assembling raw track
arrays.

`MediaInfoReadFollowUp` finishes the files Read Missing MediaInfo read the way a scan finishes
the files it read: it refines music identity from the tags, routes the people the tags credit,
merges the music titles those files belong to, and lists the subtitle tracks owed for a video a
scan noted. `MediaInfoRepository::countLiveMediaFilesWithoutMediaInfo()` counts the files the
gap fill would read, which `MediaInfoWaitingCallout` shows on the Libraries page while Read
MediaInfo in Library Scans is off.

`MediaInfoHistory` keeps the MediaInfo of a replaced version in `media_file_snapshots` for
`history.mediainfo_retention_days`, copied before Tier 1 deletes its rows.
`MediaInfoSnapshotFields` lists the columns it keeps, the compare's curated fields, and a
track label's inputs. `MediaInfoHistory::find()` returns a version's snapshot as a
`MediaInfoRecord` whose other fields are null.
[MEDIA_IDENTITY.md](MEDIA_IDENTITY.md#what-each-cleanup-path-touches) says which paths take
one.

`TrackMap` pairs the tracks of two versions of a file for the MediaInfo compare. Tracks of one
kind pair by identity, which is format, language, title, channels, and the forced flag, in order
among equals. A leftover Before track and a leftover After track of one language at one place
are a re-encode. A paired track at another track number is moved. Track UIDs take no part,
because a conversion to MP4 drops them and another release of a file carries others, although
mkvmerge keeps them through a remux. `MediaInfoComparePresenter` words the map, its field view and
the summary, whose rows `StagedChangesPresenter::summary()` writes for the Staged Files Changes
panel too, pairing tracks through the same `TrackPairing`, so a re-encode is one changed line
in both. A row reads as changed only when a curated field differs, so a snapshot and the
trashed copy draw the same map, and a flag or delay one side's container does not store
changes nothing. A split compares each part with the whole original.
`MediaInfoVersionReader` reads one version for it: a live file's stored record, else a probe
of the trashed copy, else the snapshot. The trashed-version MediaInfo endpoint probes through
it too.

The analyzers under `App\MediaProcessing\Metadata\Analyzers` take typed records and
centralize codec, container, and subtitle compatibility decisions.

### The ffprobe fallback

ffprobe reads a file only after mediainfo has read nothing from it, and never as the primary
prober. mediainfo fills columns ffprobe has no source for, and its vocabulary is the one the
library holds. mediainfo exits 0 with no media section on some real files, such as MP3s
whose ID3v2 tags run to megabytes, on every MediaInfoLib version tested. A read that crashes, writes
too much, or is refused, as [MEDIAINFO_READS.md](MEDIAINFO_READS.md) describes, counts as one that read
nothing.

| Part | Does |
|---|---|
| `MediaInfoService::isCacheFresh()` | Calls a row stale when its stats match but it describes nothing, so the gap fill's re-queue reaches the fallback. A row with matching stats and content is fresh, and the four track `EXISTS` probes run only for a row that already looks empty. |
| `MediaInfoService::recoverFromEmptyMediaSection()` | Asks `FfprobeFallbackProber` when mediainfo answered well-formed JSON with no media section, and logs a warning naming the file when ffprobe supplies the record. Unparseable mediainfo output keeps its own error. |
| `FfprobeFallbackProber`, `FfprobeCommandRunner`, `FfprobeJsonParser` | Run ffprobe once per file, in the parent process, under the mediainfo command timeout, and map its streams into a `MediaInfoRecord` in mediainfo's spellings. An ffprobe record that also describes nothing is a failure. |
| `MediaInfoGeneral::UNREADABLE_MISC_KEY` | `_ffprobe` in the row's `misc`, written when both probers failed, with the value `timed_out` when a read ran out of time and `no_media` when the file holds no media. A mark written as `unreadable`, before the two were told apart, reads as `timed_out`, so the next Scan & Update reads that file once more. `MediaInfoRepository::UNUSABLE_MEDIAINFO_ROW` and `isCacheFresh()` treat a marked row as done, so a file that is not media is not probed again on every scan. A change to the file's stats rewrites the row without the marker. |

An OptimFROG file never reaches ffprobe, because MediaInfo reads only its size and extension and
ffprobe reads nothing from one. `MediaInfoService` asks `OptimFrogReader` first in both places
it would ask ffprobe, which reads the length, channels, sample rate, bit depth, and encoder
version from the file's header through `OptimFrogHeader`, the tags and ReplayGain from its APEv2
tag, and records `Tabularr OptimFROG header` in `mediainfo_version`.

`FfprobeJsonParser` writes only fields ffprobe has a source for and leaves the rest NULL. Its
track counts are 0 for a kind the file has none of, as mediainfo's are, and a `data` stream counts
as an Other track.
An attached picture counts as an image rather than a video track, because
`UNUSABLE_MEDIAINFO_ROW` reads `image_count` and a phantom video track would follow every
recovered MP3. Music tags are reshaped into the ID3 dialect and passed to
`MusicTagNormalizer`, which stays the one place tag meaning lives. ffprobe's `track` holds
`"N/M"`, a position, so it is renamed to `tracknumber` before normalizing, where mediainfo's
`Track` is the track name. A recovered row records `ffprobe <version>` in
`mediainfo_version`. ffprobe does not surface ID3 UFID frames, so
`musicbrainz_recording_id` stays NULL on a recovered MP3.

ffprobe has one other use, which is no fallback: `StatisticsWriterReader` reads which program
wrote the statistics tags of a Matroska file that mkvmerge did not mux and whose tracks hold a
stream size. `MediaInfoService` asks for it before it stores such a record, or for all of a run's
such files together once a run that reads several files at once has written its records, and the
background runner's `StatisticsWriterBackfillDuty` asks for it of the files a library already held.
Rebuild Track Size Metadata takes a file whose stored writer is another program as one whose track
sizes are wrong.
`VideoBitrate` trusts the tags only when that program is mkvpropedit or the program that wrote the
file, so a figure FFmpeg or HandBrake copied from another file is not read as the file's own.
[LIBRARY_SCAN_CONTRACT.md](LIBRARY_SCAN_CONTRACT.md#the-program-that-wrote-a-matroska-files-statistics-tags)
says when each read runs.

## Media manager and Servarr adapter

`App\MediaManager\Repositories` owns the `mediamanager_*` satellite rows.
`App\Connections\Servarr` speaks the Sonarr, Radarr, and Lidarr APIs. The sync service
fetches remote metadata and writes it through the media manager repositories. It never replaces a
canonical identity with a remote ID. A Sonarr episode may create a canonical entry with
no file, while the title and item relationship remains durable.

| Servarr area | Responsibility |
|---|---|
| `Clients` | Fetch lookup, item, file, episode, tag, quality profile, and rename preview data through the corresponding API endpoints. Several use bounded in-memory caches and expose invalidation after a mutation. |
| `Updates` | Coordinate file and folder rename, remote file edits, tags, rescans, commands, and title removal through the clients. `ServarrProcessor` is the file-management entry point. `ServarrRenamePath` applies the shared rename path rules. |
| `Services` | Resolve title-path context and read custom-format scores. |
| `Models` | `ServarrLanguageMapper` interprets the API's language values. |
| `ServarrSyncService` | Runs scoped quick sync, the owed read pass, and force sync across every title in scope, as one reconcile shared by Sonarr, Radarr, and Lidarr. |
| `Sync` | The adapter of each app, which lists its catalog, looks up one item, maps an item to a title's row, and lists an item's files, and the steps the adapters share. Sonarr's and Radarr's look each title up alone through `ServarrItemReconcile`, and Lidarr's walks its artists for the albums. |
| `MediaManagerSatelliteRepository` | Finds titles needing sync, matches entries, and writes the title, volume, entry, file, and tag satellites. |

`ServarrFileRenameProcessor` gets a rename preview, filters it, then sends a rename
command. `ServarrFolderRenameProcessor` uses Sonarr or Radarr's title PUT endpoint with
`moveFiles=true`. `ServarrFileEditorProcessor` updates file fields through
`episodefile/editor`. `ServarrTagProcessor` creates a missing tag before adding it to a
series or movie. `ServarrSyncCoordinator` sends rescans after local file changes.

`mediamanager_titles.tags_json` stores remote numeric tag IDs as a JSON array.
`mediamanager_tags` maps each connection's remote tag ID to a name. A quick sync asks for
titles without a fresh satellite, and the owed read pass reads each title a scan changed and no
read has answered for yet, so a scan interrupted before a remote response loses nothing. Force sync walks every title in its requested scope.
Fetch failures are tracked so an unanswered API request does not mark a title fresh.

## Media-server sync pipeline

One role-level pipeline syncs every media server into the `mediaserver_*` satellites.
`App\MediaServer\Sync\MediaServerSyncPipeline` owns the order of work and the rules that
keep a partial pass from deleting real data. Each server supplies an adapter that
implements `MediaServerSyncAdapter`, and the role code has no branch per server. An adapter
is a service its connection module lists, and `MediaServerAdapters` holds them keyed by
connection type.

| Part | Owns |
|---|---|
| `MediaServerSync` | The entry points a sync task calls, which pick the adapter of a connection type from `MediaServerAdapters` and turn a `MediaServerSyncRequest` into the adapter's options. |
| `MediaServerSyncPipeline` | The connection loop, the library gates, the freshness watermark, the stamps a check of each Plex show stores without moving the time of the last full walk, the registry prune, the albums decided again after a walk, the library each failed page of a walk lies in, the stale sweep, the merge, the summary line, and the scoped dispatch between fetching by ID and walking, which fetches a title whose stored ID is gone by every ID a change feed gave it, taking the kind of a title that has none from the one server library that holds its folder, and removes the title row of an ID a server answered it no longer holds. A scan of selected paths reads each library it holds whole as a scan of every library reads it, through that dispatch and the walk with its sweep, and reads the rest of its paths title by title inside the fence. |
| `MediaServerSatelliteWriter` | Matching a remote file to its canonical row, the title a stored row links to a server item none of whose files Tabularr still tracks, so the row stays while the server lists the item, the note that the read saw a file at a folder a title left whole, the file, title, entry, and volume upserts, the plain pass's update scope that holds a title it did not find or change, the choice of canonical entry, the page transaction, and the pagination loop, which starts each page on the last item read and takes an item it read already for a move, so a listing that moved shows itself, reads one listing that moved once more, and reads that second time on to the end of a listing that moved again. A listing that names a sort key, a Jellyfin or Emby library walk, starts each page instead at the first item of the run of items that share the last item's sort key, and asks for a larger page while that run fills one, up to 32 times the page size and a page judged under 8 MB. |
| `PlexSyncService` | Plex's section listing, its three-pass show and music walks, each read once more when its listing moved, the fetch by rating key, the full-metadata enrichment pass, and the people writes. |
| `JellyfinFamilySyncService` | Jellyfin and Emby's library listing, the freshness probe, the incremental walk and its count check, the check of each show of a TV library whose count differs, the second read of a library whose listing moved, the artist-scoped music pass, and the batched fetch by ID. |
| `PlexItemMapper`, `JellyfinFamilyItemMapper` | Shaping one remote item into satellite rows, in the units "Media-server satellite columns" lists. |

A pass over one connection runs in this order:

1. The adapter opens the walk and lists the libraries, and the pipeline refreshes their
   display names.
2. The pipeline skips a library of an unsupported kind, one held for the music split, one
   that overlaps no app library path bound to the connection, and one outside a scoped
   pass's paths.
3. On a plain scan, a library whose stored watermark matches what the server reports is
   skipped unless the app tracked new files under it since its last walk. When the scan read
   the server's change feed up to the present, the run's `MediaServerWalkCover` leaves out a
   new file whose title the feed did not name, because the server has not scanned it yet.
4. The adapter walks the library. A complete walk joins the sweep scope and stores its
   watermark when no page failed. A narrowed walk, which proved its own coverage, joins
   neither. A walk that answered every change of the library up to its start, a complete walk
   or a Jellyfin or Emby filtered walk that proved itself, has the library's folders noted for
   Get Recent Changes from Managers and Servers when no page failed. A complete walk the adapter marks as sweepable, which on a pass that does not
   sweep is a Jellyfin or Emby full walk the count check started and that saw every item,
   has that one library's stale rows removed before its watermark is stored. Before each
   library after the first, the pipeline asks the request's `mayGoOn` check, when the caller
   gave one, and a pass told to stop walks no further library and marks its stats as stopped
   early. A fetch by ID asks the same check between its batches.
5. The adapter finishes, which is where Plex runs its enrichment pass.
6. The pipeline prunes registry rows of libraries the server no longer reports, sweeps the
   rows the pass did not see when the pass is a force pass that fetched every page, and
   merges the titles the pass touched or swept.

`ServarrSyncService` does not use the pipeline. It works title by title, finding each title by
its stored ID, the ID in its folder name, the import record in the manager's recent history, or
a bulk fetch of the manager's catalog, with no library walk, no pages, and no watermark. A scan of selected paths fetches the catalog only for the titles of the libraries it holds whole, so a title outside them that the first three ways do not find waits for a later scan. A Lidarr
album is found by the artist its stored row names before the history and the artist list.

## Satellite tables

The `mediamanager_*` and `mediaserver_*` tables hold one row per canonical row per
connection. Each row carries the connection's type in `service`, so a filter can scope to
one service without joining `connections`.

- `service` has no CHECK. A media manager writer takes it from `connections.type` only
  when `ConnectionRole::MediaManager` lists that type, and a media server writer binds the
  `MediaServerService` of a media server type. A new service therefore needs no table rebuild.
- `remote_library_id` is the server's own section or library ID, TEXT for Plex integers
  and Jellyfin GUIDs alike. `media_files.library_id` is the app's library.
- The `mediaserver_libraries` stamps `remote_updated_at`, `remote_scanned_at`, and
  `remote_content_changed_at` are INTEGER version stamps compared only for equality.
  Plex's `contentChangedAt` is a counter rather than a time, so they are not converted to
  datetime text.

A title's tag, label, and collection lists are JSON arrays in the form their source refers
to them. A file's custom formats are rows of a join table.

| Column or table | Holds | Why |
|---|---|---|
| `mediamanager_titles.tags_json` | Remote tag IDs | Servarr references a tag by ID, and a tag can be renamed. |
| `mediaserver_titles.labels_json` | Label names | Jellyfin and Emby labels are free text with no ID, and Plex items carry the name. |
| `mediaserver_titles.collections_json` | Collection names | Plex items carry the name. |
| `mediamanager_file_custom_formats` | One row per file and format, with its list position | Servarr references a custom format by ID, and each row names the `mediamanager_custom_formats` row of the file's own connection. |

`mediamanager_tags`, `mediaserver_labels`, `mediaserver_collections`, and
`mediamanager_custom_formats` map a connection's remote ID to a name, and each references
`connections`. On the reference library of 2026-09-26 no list held an ID or a name its
lookup lacked.

### List filters

A one-value filter on a list reads the satellite rows that hold the value before anything
else, so its cost follows the table it has to pass over. The title tables are small enough
to read in one pass, and `mediamanager_files` is not, which is why custom formats alone
moved to a join table.

| Field | Rows the filter reads | Storage |
|---|---|---|
| `mediamanager_title.tags` | 13,200 title rows, as a `mf.media_item_id` semi-join | JSON |
| `*_title.labels`, `*_title.collections` | The title rows of one service, then each match's winning row | JSON |
| `mediamanager_file.custom_formats` | `idx_mediamanager_file_custom_formats_format` | Join table |

The one pass over every file row cost about 60 ms before the query began, and about
120 ms in the app, where the title passes cost 10 to 40 ms. Hot query ms of a flat load on
a large reference snapshot, before and after schema 98:

| Filter | JSON before | Now |
|---|---:|---:|
| Media manager tag `eq` | 10.5 | 8.8 |
| Plex label `eq`, `contains` | 150, 178 | 40, 65 |
| Plex collection `eq`, `contains` | 141, 152 | 48, 49 |
| Jellyfin label `eq`, `contains` | 102, 152 | 23, 31 |
| Custom format `eq` | 1,923 | 4.0 |

The join table holds 400,000 rows on the reference library, which V98 wrote in about 1.1 s. A
sync that brings a file's unchanged list reads it and writes nothing.

### Media-server satellite columns

Every column holds one canonical unit whichever server filled it. The item mappers of the
Plex and Jellyfin family adapters do all normalization, and the repositories store what
they are given. A column filled in two units stays green in every test and shows wrong
values in the UI.

| Column(s) | Canonical form | Populated by |
|---|---|---|
| `remote_id`, `remote_media_id`, `remote_file_id`, `remote_tag_id`, `artist_remote_id`, `remote_library_id` | TEXT, as the server issued it. Plex integers are stringified and GUIDs keep the case they arrive in. | all |
| `rating_critic`, `rating_audience`, `rating_imdb`, `rating_tmdb` | 0 to 10 REAL. Jellyfin's `CriticRating` is 0 to 100 and the mapper divides it by 10. | all |
| `rating_rt_critic`, `rating_rt_audience` | 0 to 100 INTEGER | Plex |
| `remote_added_at`, `remote_updated_at` on titles, volumes, entries, and files | Naive UTC datetime TEXT through `DbClock`. Plex sends epoch seconds and the Jellyfin family ISO-8601. Jellyfin 12 has no update datetime. | all where supplied |
| `remote_updated_at`, `remote_scanned_at`, `remote_content_changed_at` on libraries | INTEGER version stamps compared for equality | Plex; the Jellyfin family fills only `remote_content_changed_at` |
| `has_trailer`, `has_intro_marker`, `has_credits_marker`, `file_exists`, `file_accessible`, `has_preview_thumbnails` | 0 or 1 INTEGER, where 0 is a value rather than unknown | all |
| `genres_json`, `labels_json`, `collections_json` | JSON array of strings | genres all; labels Plex and the Jellyfin family; collections Plex |
| `guid`, `slug` | Opaque remote strings | guid Plex, Emby `PresentationUniqueKey`, and MusicBrainz-backed music rows; slug Plex |
| `tmdb_id`, `tvdb_id`, `imdb_id` on entries | INTEGER, INTEGER, and TEXT such as `tt0303`, of the episode the server matched | TheTVDB and IMDb all, TMDB Plex and few from Emby. Songs hold none |
| `episode_order`, `episode_order_group`, `remote_episode_order`, `remote_episode_order_name` | The app's `EpisodeOrder` value, a TMDB episode group's ID, and the server's own ID and name, all NULL on the library's order | Plex |
| `library_type` | The title kind `media_titles.kind` stores: `movie`, `series`, or `album` | all |
| `artwork_flags` | Bitmask, see `ArtworkFlags` | all |

One repository in `App\MediaServer\Repositories` owns each table:

| Table | Repository |
|---|---|
| `mediaserver_titles` | `MediaServerTitleRepository` |
| `mediaserver_volumes` | `MediaServerVolumeRepository` |
| `mediaserver_entries` | `MediaServerEntryRepository` |
| `mediaserver_files` | `MediaServerFileRepository` |
| `mediaserver_labels`, `mediaserver_collections` | `MediaServerTagRepository` |
| `mediaserver_libraries` | `MediaServerLibraryRepository` |

`MediaServerSweepRepository` deletes across the four row tables, for the stale sweeps and
a deleted key added again as another type, and deletes the title row of an ID a server answered
it no longer holds. `MediaServerDataPurge` empties a deleted or cleared connection.
`MediaServerTargetRepository` reads the `media_*` chain to find
the canonical row a remote item decorates. `App\Library\Identity\PeopleRepository`
owns every write to `people`, `media_title_people`, and `media_entry_people`. Its name
lookup ignores ASCII case through `idx_people_name_nocase` and prefers the exact spelling.
Two people rows share a name in different case only when their MusicBrainz IDs differ, and
the lookup never creates a new pair.

## System task bodies

`App\Tasks\System` holds the registered system tasks, each an `ExecutableTask` that
`TaskRegistry` names. `App\Tasks\Housekeeping` holds the operation bodies they call, such
as the pruners and sweepers, which are not tasks themselves. The bodies of the scan and of Read
Missing MediaInfo, `LibraryScanRunner` and `MediaInfoSyncRunner`, live in `App\Library\Scanner`
and `App\MediaInfo\Services`. `SchedulingDuty` enqueues due tasks through the normal
task lifecycle, and `ScanFeedFollowUpDuty` starts Get Recent Changes from Managers and Servers a
minute and five minutes after a scan that left files waiting for a media server whose change feed
Tabularr reads. `PruneHistoryAndLogsSystemTask` sequences the run history, job metadata, and log
pruners; database optimization and backups keep their separate schedules.
