---
covers:
  - task:bb3ab062
  - task:df67aee3
  - setting:scan.parallel_enrichment
  - setting:scan.parallel_enrichment_processes
  - setting:scan.read_mediainfo
  - setting:scan.detailed_mediainfo
  - task:344efb6d
  - src/MediaInfo/DetailedMediaInfoMode.php
  - src/Tasks/System/ReadDetailedMediaInfoSystemTask.php
  - src/Scheduling/DetailedMediaInfoScheduleSkips.php
  - src/Tasks/Jobs/ActiveLibraryScans.php
  - src/Library/Scanner/ScanMediaInfoSwitch.php
  - src/MediaInfo/Services/MediaInfoReadFollowUp.php
  - src/Library/Scanner/ScanEnrichmentRunner.php
  - src/Library/Scanner/ScanChangeAbsorber.php
  - src/Library/Scanner/ScanSlicePlanner.php
  - src/Library/Scanner/ScannedFilePipeline.php
  - src/Library/Cleanup/MissingFilesMarkedInTurns.php
  - src/Library/Scanner/EdgeHashFiller.php
  - src/Library/Scanner/EdgeHashFillPass.php
  - src/Library/Scanner/FileSearch.php
  - src/Library/Scanner/Parallel
  - src/Library/Merge/ScanOwedMergeRepository.php
  - src/Library/ValueObjects/ScanPhase.php
  - src/Config/Model/TitleFolderLayout.php
  - src/Config/Model/TitleFolderException.php
  - src/Library/Libraries/TitleFolderEvidence.php
  - src/Library/Libraries/TitleFolderSuggestions.php
  - src/Library/Health/TitleFoldersHoldTitlesHealthCheck.php
  - src/Library/RecentChanges
  - src/MediaManager/Repositories/MediaManagerOwedReadRepository.php
  - src/Library/Libraries/LibraryConnectionServing.php
  - src/MediaServer/Sync/MediaServerLibraryFills.php
  - src/MediaManager/MediaManagerLibraryFills.php
  - src/Nfo/Scan
  - src/Tasks/Jobs/FirstScanHold.php
  - src/Web/Presenters/FirstScanNotice.php
---

# The library scan contract

> A library scan fills in everything the items it finds need, and refreshes nothing an earlier
> scan filled. The scan that first finds a folder asks every source about it: the media
> managers, Lidarr included, the media servers, the metadata providers and, for a title no
> source names, the search by name. A later plain scan asks a source again only about an item
> that source has not answered for, which is what keeps it fast. Refreshing belongs to
> [Scan & Update](../site/content/manual/system-tasks/scan-update.md), and a new item that
> waits for a Scan & Update to be filled in is a defect.
>
> Read MediaInfo in Library Scans is one exception: while that advanced setting is off,
> every library scan, Scan & Update and the scans the folder watcher starts included, fills in
> everything else a new file needs and leaves its MediaInfo for Read Missing MediaInfo, or for
> the next scan once the setting is on again, which reads the files still waiting in its folders.
> [Read MediaInfo in Library Scans](#read-mediainfo-in-library-scans) says what the setting
> leaves out and what it keeps.
>
> Detailed MediaInfo is the other exception: while the Detailed MediaInfo setting is Automatic, a
> library scan that finds up to 100 new files reads the Detailed MediaInfo of each one itself, and
> a scan that finds more reads each file's MediaInfo with a fast read, so it fills in everything a
> new file needs except the few MediaInfo fields a fast read can leave empty or read differently,
> and Read Detailed MediaInfo reads those afterwards in the background, newest files first, as many
> files at once as a scan's MediaInfo reads use and never while a library scan runs. The scans the
> folder watcher starts follow the same rule. Fast Scan Only reads every file fast and leaves the
> rest to a person, and During the Scan reads every file in detail.
> [Detailed MediaInfo](#detailed-mediainfo) says what the fast read leaves and who reads it.

This document is the contract for that rule, and it is the reference for anyone adding work
to the scan path. The rule has been re-broken repeatedly, each time by a change that looked
local and reasonable, because the failure mode is not visible in a diff. The scan keeps
returning correct results and starts costing an hour.

Read [Am I allowed to add this?](#am-i-allowed-to-add-this) before writing code that adds
work to the scan path.

What a scan may remove is a separate contract in
[LIBRARY_BULK_DELETION_GUARD.md](LIBRARY_BULK_DELETION_GUARD.md). A root that is absent,
unreadable, or empty while the ledger says otherwise is unavailable and its rows are kept,
and no unattended pass may soft-delete more than `library.bulk_delete_guard_percent` of the
live library in one go. For an automatic scan, one go is every file automatic scans marked missing
in the last 24 hours that is still missing. A scan a person started is judged by its own files.

---

## What answered means

A first fill asks a source about an item no source has answered for yet. A refresh asks a
source again about an item it already answered for. A plain scan does every first fill and no
refresh, and Scan & Update does both.

A source has answered for an item when it wrote the item's row, or told the app it holds
nothing. Each answer leaves a record the next plain scan reads before it asks again.

| Source | An answer | Recorded in |
|---|---|---|
| Sonarr, Radarr | The title and its files, or "no such title" | `mediamanager_titles` and `mediamanager_files`, or `mediamanager_title_absences` |
| Lidarr | The album, or "no artist holds this folder" | `mediamanager_titles`, or a row in `runtime.mediamanager_artist_folders` with artist ID 0 |
| A media server | The item in its library listing, or two scans of its library that do not list the file | `mediaserver_titles`, `mediaserver_files`, and their siblings, or a row in `runtime.mediaserver_title_absences` |
| TMDB, TheTVDB | The title, or "no such ID" | `metadataprovider_titles`, or the title settled off the owed list |
| The search by name | A verdict on what the title would be searched by | `runtime.metadataprovider_match_attempts`, keyed by the inputs hash |
| An NFO file | Its values, or why it holds none | `nfo_files`, with the size and modification time it had |

The release facts come from the file name and need no source, so they are written with the row,
when it is inserted and when it is revived.
[FILE_RESTORATION.md](FILE_RESTORATION.md#satellite-data-of-a-revived-row) says when a revived row
has none.

A connection that came after a library's first scan has answered for none of its items, so
the answers above are kept per connection. [A connection added after a library's first
scan](#a-connection-added-after-a-librarys-first-scan) says how a plain scan gives it its first
fill.

An outage, a failed page, a failed library listing or state read, a pass that ended early, a
server that has not scanned the file yet, and a source the matcher still waits on are not
answers. A connection that did not answer, or that the connection monitor holds unavailable, is
asked nothing more in the same scan, and the scan's closing line leads with one sentence that names
each such connection once and says why, from the scan's own steps and from every lane, as
[CONNECTIONS.md](CONNECTIONS.md) says of `ConnectionRunWatch`. A connection that answered the scan,
all of its lanes together, with nothing but errors of its own or answers Tabularr could not read is
asked to the end and named in the same sentence. That changes what the scan reports and
leaves what it fills in as this section says. A fill that meets one leaves a record
that it is still owed, such as a `provider-fetch` row of the owed work ledger or a media
server's owed read or an owed media manager read. The next scan that asks the source and covers
the record's title works the record, a scan over selected paths only the records of the titles in
its paths, as [A scan over selected paths stays inside them](#a-scan-over-selected-paths-stays-inside-them)
says, and the answer deletes it, so the set of records empties itself. A record a source keeps
answering without the fact backs off and settles after a fixed number of answers, so a question
the source cannot answer stops costing a request on every plain scan.

### A connection added after a library's first scan

A library is filled once per connection that serves it, not once for all of them. A media
server serves a library when it is enabled and a live path of the library names it, and a
media manager when it is enabled, holds an API key, and a live path of the library is bound to
it. A library scanned with no connections, or before Plex or Sonarr was added, holds no item
that connection answered for, and before this record no plain scan ever asked it, so every
existing title waited for a Scan & Update.

| Role | Record | A library the connection has not filled |
|---|---|---|
| Media server | `runtime.mediaserver_library_fills`, one row per library and server | Its roots join that server's scope alone, and its live files are that server's owed files, see [A scan that dies owes the next scan its files](#a-scan-that-dies-owes-the-next-scan-its-files) |
| Media manager | `runtime.mediamanager_library_fills`, one row per library and manager | The scan owes a read of each title of the library that resolves to the manager and holds no `mediamanager_titles` row of it, before the media manager phases, and records the row |

- Every other connection keeps its record, so a server added to a library that Plex settled is
  read alone and Plex is not asked again.
- A connection that is added, turned back on, or newly checked on or bound to a path of a
  library starts unfilled for that library. A save on Settings, Connections or Libraries, a
  restore, and a settings bundle import forget the record of each pair they make served, through
  `LibraryConnectionServing`, because a connection that served the library before may have
  missed what changed meanwhile. A path that newly names a media server which already serves
  its library, as a path added to that library does, forgets that server's record of the
  library as well, because the server holds the titles under the path from before Tabularr
  tracked them, and a plain scan searches for a new title by name rather than walk its
  library, so only a first fill is sure to read them all. A restore and an import reach it through the
  `ConnectionServingSave` port, with the calls the settings pages make. A taken
  fill also forgets every row of a pair no longer served, which covers a `config.json` edited
  by hand.
- A media server's first fill of a library closes only when the server's pass read it with no
  failed page. A walk places each page it failed in the library it was reading, so a server whose
  pass failed a page in one library keeps that library's record as it was and records no miss for
  that library's owed files, while every other library it read closes, and the next scan reads
  the one library again and not the whole server. A server whose pass threw or did not run, or
  failed a page that lies in no one library, such as its list of libraries or a fetch of titles by
  ID, keeps the record of every library as it was, so an interrupted fill stays open for the next
  scan. A forced pass, such as Get Latest from Jellyfin, follows the same rule when it records the
  libraries it read whole.
- A media server's first fill of a library also closes only when the pass read a server library
  that lies over the library's folders: a library it walked or counted, a library whose titles it
  searched for by name, or a title it read by ID. A pass that read none, as a server whose
  libraries lie over other folders or a path mapping that names the wrong folders gives, keeps
  the fill open, and `runtime.mediaserver_library_fill_tries` counts the scans in a row that read
  nothing. After three more such plain scans, `SettingsRegistry::MEDIASERVER_EMPTY_FILL_RETRIES`,
  the fill closes, and a warning on the Events page names the server and the library and says to
  check the path mapping on the Connections page. A library in a server's list of libraries that
  has no ID counts as a failed page of that list, because Tabularr cannot read it, so that server
  keeps every fill open. FABLE-SCAN's guest 676 showed why: Jellyfin 12.4 listed its 20 libraries
  with no ID, the first scan read nothing from it, and the fill still closed, so the next plain
  scan filled 21 of 3,681 files. A scan whose media server passes run in lanes gets each lane's
  reads and failed pages in the lane's closing summary, `LaneServerReads`, so its settle judges a
  lane's pass as it judges one in its own process. The failed pages also reach the run's
  outcome, `EnrichmentOutcome::$unreadPages`, so the closing sentence says how many pages each
  server left unread and that the next run reads their libraries again, and the run closes at
  warning level rather than as a clean read.
- A media manager's row is written once the owed reads are, because the owed reads carry the
  fill from there: an answer retires each title, and a scan that dies leaves the rest owed. A
  title already owed keeps its place and its read count.
- A save, a restore, or an import that makes a media server or media manager serve its first
  library queues its own read over the libraries it serves, Get Latest from that server's type or
  Get Latest from Media Managers, as adding a metadata provider or turning one on queues Get Latest
  from it, which [A metadata provider turned on after a scan](#a-metadata-provider-turned-on-after-a-scan)
  describes. The run
  reads every enabled connection of its type over those libraries, because the scan family
  has no per-connection scope. Each forced pass that read a library
  whole records it as filled: a forced media-server pass with each connection that read with
  no failed page, and Get Latest from Media Managers with each manager of a type whose pass settled every
  title, so a title that failed, one whose manager could not be asked, and one Sonarr or Radarr does not
  have at its folder each leave the library to the next plain scan. The record is the safety net when that run is canceled. A forced pass whose lanes
  read the servers records nothing, because their reads are not seen in the scanning process.
- An existing install's upgrade, runtime migration R52, keeps a media server's settled library
  for each server that serves it and holds one of its titles, and records a media manager's
  library for each manager bound to it that holds one of its titles. A connection that holds no
  title of a library it serves gets its first fill at the next plain scan of that library that asks it. A fresh `runtime.db`
  over an existing library seeds the same pairs, `LibraryFillSeeds`.

The cost on a plain scan with nothing owed is two reads of the served pairs, a few dozen rows,
and one delete of the unserved ones. A first fill costs what the first scan's read of that
connection cost, once.

### A pass writes only what changed

A plain scan still walks a library whose stamps moved, and that walk lists every item in it.
It writes a media server row, a credit, or a person only when a value differs from the stored
one, so a repeat walk of an unchanged library writes nothing to the database file. A media
manager read writes an episode, track, season, or disc row the same way, so a title read again
for one new file writes only the rows that changed. A repeat plain scan of a copy of
a large library on 2026-11-20 rewrote thousands of such rows with no value changed, and the guard writes none of them in
the same 25 ms.

The rest of a forced pass compares the same way. A Sonarr or Radarr title row is written again
only when the answer changed, as a Lidarr album's is, a custom format or a tag only when its name
or its Include When Renaming changed, and an absolute episode number only when the entry holds
another. A title the media manager still does not hold keeps its `mediamanager_title_absences`
row as it is, so its `probed_at` says since when the answer has held. A walk inserts no season or
episode row of an item set aside as another work, because
`MediaServerAnotherWork::setsAside()` keeps the insert out with the test the merge's delete uses,
so the walk writes no row the merge then deletes. On a lab guest of 1,316 files a Scan & Update
of an unchanged library wrote 3,303 rows before these and 27 after, all of them the job's own
bookkeeping and each library's walk mark. A whole-library scan bumps the `field_population`
cache version only when `ScanStats::changedAnything()` says it changed something, so an
unchanged library takes no `cache_versions` write either.

A first fill's Lidarr walk writes the file rows of the albums it was handed, and not those of the
artist's other albums, whose own scans filled them. The walk reads every track file of an artist
in one request to find the albums, and one artist can hold thousands. Scan & Update writes
them all.

A row that was not written is not announced to the open table either.
[LIVE_ROW_UPDATES.md](LIVE_ROW_UPDATES.md) covers what is.

A plain scan's walk updates only the titles the scan found or changed, the titles under its
scope paths, and leaves every other title it lists to Scan & Update. The scope paths are the
ledger's title folders, the title folders of the files the scan owes a read, and the root of a
library no scan has filled yet. A title outside them keeps its stored labels, collections,
genres, ratings, and cast, gains no fill of an empty column, and has no full metadata read for
it. A new row is still inserted wherever it lies, because a title the walk first finds is the
scan's to fill. A new title, season, or episode row sends its title to the merge, which judges
the item that wrote it. Scan & Update and the forced presets update every title they list.

- `MediaServerUpdateScope` carries the scope on the pass's run. It looks a title folder and
  its ancestors up in a set, because a first scan's scope holds every title folder it found.
  The satellite writer asks it once per title and binds the answer to the upserts' `:updates`, which `UpsertChangeGuard`
  adds to the change test, so a held row writes nothing and is recorded as seen.
- `MediaServerSatelliteWriter::writeTitle()` answers `Held` for such a title, and the Plex walk
  then skips the title's people, tags, and enrichment batch.

- The upserts of `mediaserver_titles`, `mediaserver_volumes`, `mediaserver_entries`, and
  `mediaserver_files` carry a `WHERE` that runs the update only when a value differs, built by
  `UpsertChangeGuard`. A changed row takes the pass's run marker in `updated_at`.
- An unchanged row is recorded as seen in the TEMP table `mediaserver_seen_rows` instead, which
  costs no write to the file, its WAL, or a backup, and a changed row is recorded there as well as
  stamped. The stale sweep and the incremental baseline check read a row as seen when that record
  carries the run marker, or when its stamp is the run marker or a later one
  (`MediaServerSeenRows::seenBy()`). Two passes on one connection can run at the same time,
  because Finish Media Server Reads and Get Latest from All Jellyfin Libraries, All Emby
  Libraries, and All Plex Libraries conflict with no task, so a row one pass wrote can carry the
  marker of the other pass that wrote it after it. The record holds it for the first pass, and a
  row a later pass stamped is not one the earlier pass found left over, though the earlier pass
  may have read that part of the listing before the item was there.
- A pass opens its record with a marker row. A sweep whose marker is gone, as after a reopened
  connection, deletes nothing, because every unchanged row would then look stale.
- `PeopleRepository::replaceTitlePeople()` compares the stored credits first and deletes,
  updates, and inserts only the differences. A plain scan's pass never replaces a cast a
  metadata provider wrote, because that is a refresh. Scan & Update's pass does.
- A person a credit names is never in the reach of Prune History and Logs, so resolving them writes
  nothing unless their Plex key or photo changed.
- A Plex listing carries no labels, collections, or provider ratings, and at most two genres.
  A title row written from one keeps the stored values of all four until the enrichment pass
  reads them, so the walk neither writes a title twice to arrive where it started nor writes
  two genres over a fuller list. A new row takes the listing's genres, and the same pass's
  enrichment batch writes the whole list, with no request beyond the batch it already makes.

## The two tasks, and the line between them

| | [Library Scan](../site/content/manual/system-tasks/library-scan.md) ("Scan Libraries") | [Scan & Update](../site/content/manual/system-tasks/scan-update.md) |
|---|---|---|
| Preset | `scan` | `scan-and-update` |
| Gates | `reconcileFiles`, `populateMediaInfo`, `populateServarr`, `populatePlex` | `reconcileFiles`, `populateMediaInfo`, `forcePopulateServarr`, and `forcedMediaServers` holding every media server type |
| Unit of work | what this run found or changed, and what an earlier run left unanswered | everything in scope |
| Asks a source again about what it answered | never | always |
| Cost | proportional to the *delta* and the unanswered records | proportional to the *library* |
| Runs | often, on a schedule, from the filesystem watcher | rarely, deliberately, by the user |

The three scheduled scan levels conflict with each other in `TaskRegistry`, so Library Scan,
Scan & Update, and Deep Scan & Update never run at the same time. Nothing else kept them apart,
and two of them settling the same owed reads and the same library fill record at once would
each count and close what the other was still reading. A scheduled scan is skipped rather than
queued while a scan at its level or higher is active or queued over all of its folders, and
while a library's first scan is under way, because the queued run would read again what the
running one reads. [SCHEDULING.md "Scan skips"](SCHEDULING.md#scan-skips) states the rule.

A scan that added titles queues one Update Library Statistics run once its last pass ends, for its
libraries, whatever statistics already exist. A person who opened the library while a first
scan still walked had statistics computed then, which held no Recently Added title and were
never recomputed. The scan itself computes nothing, and a scan that added no title queues the
run only for a library with no statistics at all.

A plain scan that finds nothing new, with nothing left unanswered, does nothing beyond the disk walk. A little work is too
much, and so is one cheap query per library path.

`OwedRefreshSettler` runs after a scan has finished and adds no scan work: a run whose
preset covers no owed refresh reads nothing, and any other reads the small `notices` table.

### Deep Scan & Update rechecks every source

Deep Scan & Update is the fallback for anything Scan & Update does not catch. It rechecks
everything Tabularr holds from every source except MediaInfo, which Re-read MediaInfo covers, and
writes only what is stale or wrong, so a run over a library where nothing changed writes no row of
the main database. `ScanGates::deepScanAndUpdate()` is Scan & Update with `fullMediaServerWalk`,
every metadata provider's `Every` pass, and the `recheck` gate.

| Source | What Scan & Update leaves unchecked | What Deep Scan & Update does |
|---|---|---|
| Sonarr, Radarr, Lidarr | nothing, because its forced pass reads every title of its kind in scope | the same forced pass, whose writes compare first |
| Plex | nothing, because its forced pass walks every library in full | the same walk, whose upserts compare first |
| Jellyfin, Emby | an item the server's list of changes since the last read does not name | walks every library in full, `fullMediaServerWalk`, and its upserts compare first |
| TMDB, TheTVDB | every title that already has an answer, which only the daily refresh from the provider's list of changes keeps current | fetches every movie and series title in scope again and writes a title's rows only where the answer differs |
| NFO files | a file whose size and modified time stayed the same, such as one edited in place by a tool that keeps them | reads every NFO file Tabularr has read before and writes one only when its content hash differs |

- The `recheck` gate turns each metadata provider pass into a compare-first pass. A title row,
  its seasons and episodes, its episode orders, its credits, its Detailed rows, and its keyword,
  company, rating, and list links are each compared with the answer before anything is written,
  and an identical answer writes nothing. A changed one writes what any fetch writes.
- A recheck leaves every fetch time and the change feed's mark as they were, because the daily
  refresh reads them to know what it already covered, and an unchanged answer stamped as fetched
  would hide a title from the 150-day refetch that TMDB's terms ask for. A changed answer is
  stamped as a fetch, because it is one.
- Seasons, episodes, and Detailed rows are compared with every column cast to the type its
  bindings use, which `BoundRowCompare` takes from the first row that holds a value in the
  column, because a first row that leaves a column empty, such as a special with no absolute
  number, would otherwise make every later value compare as changed.
- A 429 after every retry, or no answer, leaves a title that holds an answer as it was, its
  episode list and episode orders included, and records no failure, so the next Scan & Update
  fetches none of them again. Such a title counts as one that could not be checked. A provider
  pass that ends early leaves the titles it did not reach as they were, and only the next Deep
  Scan & Update checks them, because no other scan asks again about a title that holds an
  answer. A canceled run leaves the same state, because every write it made compared first.
- A recheck asks a provider about its titles in the order of their IDs, and a pass that ends early
  keeps the last title it was answered for on the connection, in the property `recheck_stopped_after`.
  The next recheck starts with the title after it and goes round to the first one, so a provider that
  ends every pass early still answers for every title in turn. A pass over every title that ran to its
  end clears the property. The place is kept after each chunk of titles that another follows too, so a
  run that a person cancels or a restart ends goes on where it came to. A run over some folders keeps a
  place of its own, `recheck_of_some_stopped_after`, because it would otherwise move the place of the runs
  over the whole library, and the titles behind it might never get their turn. Get Latest from TMDB
  and Get Latest from TheTVDB do the same with `get_latest_stopped_after` and
  `get_latest_of_some_stopped_after`, never with the recheck's, because the two ask for different things.
  A run started by a schedule, the API, or a person does the same with the places.
  `MetadataProviderTitleRepository::placeKey()` names the property, and `MetadataProviderTitleSync::keepPlace()`
  writes it. A deleted or merged title leaves its place as it is, because a place is only a number in the order of the IDs.
- The NFO recheck runs after the scan's own NFO pass, in the same phase, over the files that are
  read, of a known kind, and hold a content hash. It reads each file whole, compares its xxh128
  hash with the stored one, and parses and writes only a file whose hash differs, through the same
  write a changed file takes. Get Latest from NFO Files still rewrites every file, because a person
  asked for it.
- The media managers and media servers need no gate of their own. Their forced passes already
  compare before they write, as [A pass writes only what changed](#a-pass-writes-only-what-changed)
  says, and Deep Scan & Update counts the titles each one changed from the rows those passes
  report.
- Each source's row on the task monitor's checklist says how many titles it corrected once every
  pass of the source has reported, which `ScanProgressReporter::showCorrections()` marks before
  the final merge, so a source whose lane runs twice is not counted from its first pass alone. A
  source with nothing to check says nothing of corrections. The closing line says for every
  source that checked anything how many titles or files it checked and how many it corrected,
  such as "120 titles checked against Sonarr, none corrected", and a provider counts each title
  once, though its last round asks a title again when another source corrected it
  (`MetadataProviderSyncStats::checkedTitles()`). A clean library therefore comes back saying so,
  source by source. A provider that stopped early says that the rest were not checked, why, and
  that the next Deep Scan & Update checks them, from the `endedBy` its outcome carries, and a
  source that checked none says "no title checked" rather than a count of zero. Its row on the
  checklist says the same beside its counter, as in "no title checked, 12 could not be checked,
  and the rest were not checked", because the counter of a pass that stopped still reaches its
  total and "none corrected" beside it would read as a source that checked every title.
- A step whose source could not check some titles or files, or stopped answering, ends done with
  errors on every scan, not with the check mark, because the check mark says every check ran
  without a problem: `ScanEnrichmentRunner::addOutcome()` hands each pass's failures to
  `ScanProgressReporter::recordProblems()`, and the MediaInfo step's failed reads go the same way.
- Scan & Update keeps its `Missing` provider pass and its NFO walk by size and modified time,
  because the daily refresh and the walk keep those current for the common case at a fraction of
  the cost. Its media manager and media server passes compare before they write as Deep Scan &
  Update's do.
- The scheduled Scan & Update is skipped on the day the Deep Scan & Update of the same folders is
  due, [SCHEDULING.md "Scan skips"](SCHEDULING.md#scan-skips) says how, and the Automatic interval
  of 7 to 30 days holds for the longer run, because the run costs one provider request per title
  rather than one per changed title, which spreads well under each provider's limit.
- The provider lanes are most of the run. On a lab guest with a library of more than 500,000 files
  whose provider answers had not changed, a Deep Scan & Update
  run in three parts took about 71 minutes: 2.6 minutes walking the files, under a minute reading
  the NFO files, about 66 minutes in the TMDB and TheTVDB lanes, which ran side by side at 20
  requests a second each and sent about 72,500 and 73,400 requests, and under 2 minutes merging.

## Read MediaInfo in Library Scans

[Read MediaInfo in Library Scans](../site/content/manual/settings/scanning.md#performance) is an
advanced setting in the Performance section of Settings, Scanning, and it is on by default. It
exists for testing and for libraries on disks that read slowly, where MediaInfo is the longest
step of a first scan. While it is off, `ScanMediaInfoSwitch` raises `leavesMediaInfoUnread` on
the gates of every library scan, in `LibraryScanner::scan()`, which every caller passes through,
and in `LibraryScanSystemTask`, whose checklist is planned before the scanner reports. The flag
leaves out exactly one pass, the mediainfo gap-fill, so the scan reads no file with MediaInfo:
not the files its walk found, not those an earlier scan left unread, and not those the walk of
the folders that changed while it ran found.

Everything else a new file needs is filled in the same scan, as this contract asks of every
scan. The walk, the changed-title ledger, the media managers, the media servers, the metadata
providers, the search by name, the NFO files, the unlisted-file check, the merge, and the walk of
the folders that changed while the scan ran all run as they do with the setting on. The flag
modifies `populateMediaInfo` rather than lowering it, so `covers()` and `presetName()` still see
the scan the run is, because a scan the folder watcher queues under the same setting leaves the
same files unread, and an owed refresh a scan settles is not about MediaInfo.

A read of MediaInfo that a person asks for is never left out. The `forcePopulateMediaInfo` gate
ignores the flag, and so do Re-read MediaInfo, Read Missing MediaInfo, a file's own MediaInfo
read, a restore, and a task that reads MediaInfo itself.

The files wait in the same place a failed read leaves them, as live rows with no usable
`mediainfo_general_tracks` row, so nothing new records them:

- Settings, Libraries counts them with `MediaInfoRepository::countLiveMediaFilesWithoutMediaInfo()`,
  which is the gap-fill's own predicate, its enrichment exclusions included, unscoped. The page
  asks only while the setting is off, and after it paints, because the count reads every live
  file row.
- Read Missing MediaInfo reads them and then finishes them as the scan's MediaInfo step does,
  through `MediaInfoReadFollowUp`: it places each song on its album from its tags, routes the
  people its tags credit, merges the music titles whose files gained tags, and lists the subtitle
  tracks a scan owed a listing. Without that step a song it read would keep the album its folder
  named.
- The scan's MediaInfo step enters the title of each file it read in its changed-title ledger,
  which is what sends the media managers and the media servers there, and a task has no ledger.
  So the follow-up owes the next Library Scan a read of the music titles whose files it read, in
  `scan-title-read` rows of the owed work ledger through `ScanOwedTitleReads`. The next Library Scan that reads
  the media managers or the media servers enters each owed title inside its folders in its
  ledger for audio files, every one when it covers every library, and ends the rows once it
  finished, keeping a row written again while it ran. A scan that stops partway leaves them for
  the next. The same holds for a music file whose read failed in a scan and that Read Missing
  MediaInfo reads later.
- A scan with the setting on again reads them through the ordinary gap-fill, because the
  predicate is still true for every one of them. This is the sanctioned absence-driven sweep
  below, and it costs nothing new.
- A video the scan noted for the New Subtitles page has its listing owed as a
  `subtitle-track-listing` row of the owed work ledger at the end of the scan, because the note lives only as
  long as the scan, as it is for a read that failed.

The scan's log says how many of the files it found or changed wait, in one line at info level.

## Detailed MediaInfo

[Detailed MediaInfo](../site/content/manual/settings/scanning.md#mediainfo-and-matching) is a setting
in the MediaInfo and Matching section of Settings, Scanning, and the First Scan step of Setup offers
the same choice. It is the approved exception to "fills in everything": by default a scan that
finds more than 100 new files reads each file's MediaInfo with a fast read, `--ParseSpeed=0`,
which takes the start of the file and stores every track, language, codec, resolution, and
duration, and leaves empty or reads differently the few fields
[MEDIAINFO_PARSE_SPEED.md](MEDIAINFO_PARSE_SPEED.md) lists. The detailed read of those files
happens after the scan and outside it. A scan that finds up to 100 new files reads their
Detailed MediaInfo itself, so a file that arrives alone is complete when the scan ends rather
than up to 15 minutes later, when the schedule of Read Detailed MediaInfo next runs.

| Option | What a scan reads | Who reads the rest |
|---|---|---|
| Automatic, the default | The detailed read when the scan finds up to 100 new files, and a fast read when it finds more | Read Detailed MediaInfo, in the background, after a scan that read fast |
| Fast Scan Only | A fast read | Nobody, until a person runs Read Detailed MediaInfo |
| During the Scan | The detailed read | Nothing is left |

Automatic decides by how many new files a scan finds and never by whether it is the first scan
of a library, because adding a library or a large folder later is just as big. The count is the
files whose MediaInfo the scan reads: those it found new or changed, and those an earlier scan
left without MediaInfo, over every call of the media info phase in the scan.
`ScanMediaInfoSwitch` puts `DetailedMediaInfoMode::detailedScanLimit()`, 100 under Automatic and
0 otherwise, on the gates every scan starts with as `ScanGates::$detailedMediaInfoUpTo`, so a
scan the folder watcher queues gets the same limit as one a person starts.
`ScanEnrichmentRunner` asks `ScanGates::readsMediaInfoInDetail()` with the count, and while it is
true names the files to `MediaInfoService::populateForMediaFileIds()` as ones to read in detail,
which the read pool reads at the detailed level with as many reads at once as MediaInfo Workers
allows. An installation that held After a Fast Scan, the default before Automatic, moved to
Automatic at schema step 283.

`DetailedMediaInfoMode` is the one reader of the setting. Every other read a scan makes, in the
read pool and in the scan's own process, takes its level from `DetailedMediaInfoMode::scanSpeed()`,
which is the fast level under Automatic, and so does the read of a file a task changed. The read stamps
`mediainfo_general_tracks.parse_speed` with `0`, and the partial index
`idx_mediainfo_general_tracks_fast_read` holds exactly those rows. A read a task makes in memory,
of a file it just wrote, stores nothing and is always the detailed read.

Everything else a new file needs is filled in the same scan, as this contract asks of every scan.
The fast read is a whole MediaInfo read as far as the scan is concerned: the file is no gap for
the gap-fill, and every step that follows a MediaInfo read runs on it as it does after the
detailed read. A later plain scan does not read the file again, because it is not missing and
has not changed.

[Read Detailed MediaInfo](../site/content/manual/system-tasks/read-detailed-mediainfo.md) is the
task that reads the rest, and it is not part of any scan:

- Its schedule asks every 15 minutes, and `DetailedMediaInfoScheduleSkips` skips the run while the
  setting is Fast Scan Only, while no file holds a fast read, and while a library scan runs or
  waits. The first two questions are answered from the partial index, so they cost nothing on a
  library read in detail.
- It reads the file with the newest modified time first, with as many reads at once as a
  library scan's MediaInfo reads use: MediaInfo Workers sets the most, and under Automatic a
  `MediaInfoReadPace` of its own measures the number that reads fastest, so a single spinning
  drive that slows down with more reads settles on fewer. `MediaInfoService::readDetailedFiles()`
  hands the files to `MediaInfoReadPool` at the detailed level a batch at a time, and stores each
  read as `MediaInfoService::readDetailed()` stores the read of one file: it replaces the file's
  MediaInfo rows and stamps them with the detailed level, but only while the stored row is still
  the fast row the read began from, checked in the transaction of the write, because a task that installs a new
  file and writes its row while the read runs would otherwise lose that row to a read of the old
  bytes. It asks nothing of a media manager, a media server, or a metadata provider, and it
  changes no title.
- It asks `ActiveLibraryScans` at most once a second while it reads, through the pool's
  `StoppableWorkHold`, and when a library scan runs or waits it ends the reads that run, starts
  no more, and leaves the files it did not read for the next run of the schedule, so the scan
  has the drives to itself. It declares no conflict with the scans, because a conflict holds both ways and
  would make a scan wait for it.

Read New Subtitles yields to a scan the same way. It ends between two batches when a library scan
runs or waits, and the track extractions it asked for, which run in the shared extraction workers,
are background requests that a worker leaves queued while `ActiveLibraryScans` answers that a scan
runs or waits, as `LibraryScanActivity`. An extraction a person waits on, from Edit Subtitles or an
open page, still runs during a scan. The worker asks before each video, so an extraction that had
started when the scan began finishes first.
- It runs beside every other task: `TaskRegistry::keysBesideEveryTask()` keeps it out of the
  count that `tasks.max_parallel_workers` caps, so it neither takes a worker from a task a
  person started nor waits for one. On a server whose memory holds too few runs it waits for the
  others instead, and ends between two files when another starts, see TASK_ENGINE.md "Background
  tasks on a server with little memory".
- A run a person starts on chosen files or folders reads those whatever the setting says, does
  not stop for a scan, and tries again a file whose detailed read failed before.
- A detailed read that fails keeps what the fast read found. When the failure is the file's own,
  the row gets the `misc` key `_detailed`, and the background read leaves the file alone until
  the file changes or a person runs the task on it. A tool that cannot run, a file another
  program holds open, and a folder that does not answer leave no mark. A read that runs out of
  time while other reads run beside it may have been slowed by them, as several reads at once
  share a slow link, so the file is read once more alone after the others, as a scan reads such
  a file, and only a read that runs out of time alone too, while its folder answers, marks it.
- A file renamed, moved, or deleted on disk since the scan stays in the library until the next
  scan finds that, so the run leaves it as it is, logged at Info, rather than fail it. No folder
  watcher reports such a change on a network share, and a failure would end every run of the
  schedule until that scan with an error.

Nothing shown waits for the detailed read. Columns, filters, statistics, and pages show what is
stored. A task checks at the moment it is about to act on a file, and only for the fields that
step uses, which [MEDIAINFO_PARSE_SPEED.md](MEDIAINFO_PARSE_SPEED.md#tasks-that-need-detailed-mediainfo)
describes.

### The program that wrote a Matroska file's statistics tags

A read of MediaInfo, the scan's own, a fast read, and a detailed read alike, also reads with
ffprobe which program wrote the statistics tags of a Matroska file that mkvmerge did not mux and
whose tracks hold a stream size, because MediaInfo 26.10 and earlier name no such program and the
Bitrate column and Find Low Bitrate for Resolution trust the tags only when that program is
mkvpropedit or the program that wrote the file. `StatisticsWriterReader` reads it under the
mediainfo command timeout and stores it in `mediainfo_video_tracks.statistics_writer`, an empty
text when ffprobe lists the file's streams and none names a writer, and nothing when ffprobe gave
no list, so the file is read again later. Such files were 3% of the Matroska files of a lab
library, and each read took 61 ms, so a scan of new files does it in the same scan rather than
owe it. A scan that reads several files at once collects these files while its MediaInfo reads
run and reads their writers together once its records are written, as many at once as its
MediaInfo reads, because one read after another beside the MediaInfo reads made a warm scan of
the lab library 19% slower. An ffprobe that hangs costs a read its whole time limit, 45 s, so once one
such read of a scan has passed it, the scan ends the others and starts no more, which `StatisticsWriterRun`
holds for every MediaInfo pass of the scan, and says so in one line of its log. The files stay owed.

A file a library held before the column existed is read in the background by the runner's
`StatisticsWriterBackfillDuty`, newest files first, as many at once as MediaInfo Workers allows,
for 2 seconds of each pass, and never while a library scan runs. It finds them by the column
being NULL, so it costs nothing once every file is read, and it rewrites only the bitrate figures
and the MediaInfo hash, never the stored record.

## The mechanism: the changed-title ledger

`ScanState` carries the ledger. The reconcile phase writes a title path into it whenever it
changed that title's file set:

- a new file was inserted,
- a file was renamed or moved, which enters the destination title, as described below, and a file
  whose new name numbers another episode moves to that episode, as [MEDIA_IDENTITY.md "A file renamed
  to another episode"](MEDIA_IDENTITY.md#a-file-renamed-to-another-episode) says. The scan's read of
  Sonarr then puts every file of the series on the episode Sonarr has it on, with no request of its own,
  as [MEDIA_IDENTITY.md "A file on the episode Sonarr has it
  on"](MEDIA_IDENTITY.md#a-file-on-the-episode-sonarr-has-it-on) says, so a new file whose name numbers
  another episode, or none, is on Sonarr's episode when the scan ends. A file that replaced another at
  its own path stays on that file's episode meanwhile,
- a file was relinked to a corrected `title_path`,
- a soft-deleted file was restored, and its regenerable data was purged on delete, so it
  needs re-decorating,
- a file gained mediainfo in the populate phase,
- a title with no kind took the kind of its Movie or Series path, as
  [A title takes the kind of its path once the path's type changes](#a-title-takes-the-kind-of-its-path-once-the-paths-type-changes)
  says, which enters it with no file category, so every source reads it.

A fast-path hit writes nothing, and that is the overwhelming majority of files on a repeat
scan. A row with no edge hash is the one exception, which the next section covers.

The `reparseAbsoluteNumbers` force gate is the explicit exception. It re-reads unchanged
series filenames and writes only missing `media_entries.absolute_number` values. The ordinary
scan leaves the gate off and issues no entry update for a fast-path hit.

`ScanEnrichmentRunner` then takes the ledger as the scope of the quick media manager and
media server phases, which do the first fill, each one narrowed to its own file kinds as the
next section says. An empty ledger means the phases do no remote work at all. The force
phases, which [Scan & Update](../site/content/manual/system-tasks/scan-update.md) runs, ignore the ledger and keep using the full
scanned scope, which is what makes them the refresh.

### Which files make a title changed for a source

A source reads a title again only when a file kind it reads changed. Each connection type names
those kinds in `ConnectionTypeDescriptor::$changedFileCategories`, by `FileTypeService` category:

| Source | Kinds that make a title changed for it |
|---|---|
| Sonarr, Radarr, Lidarr | video, audio |
| Plex | video, audio, subtitle |
| Jellyfin, Emby | video, audio, subtitle, text such as an NFO file, image |
| A type that names none | every kind |

- `ScanState::noteChangedTitlePath()` takes the category of the file that changed the title, and
  `changedTitlePathsReading()` gives each source the ledger's titles a kind it reads changed. A
  title a change of no known file entered, as a file that gained media info, is every source's.
- A file of a kind no source names, as a disc image, a `.strm` file, a playlist, or a file with
  no extension, enters the ledger as every source's, `ScanPhase::changedFileCategory()`. Sonarr
  and Radarr import disc images and `.strm` files, and Jellyfin and Emby play them, so a title
  whose only file is one is still asked about by the scan that finds it.
- The quick media manager and media server phases, each lane's scope, and wave 2 take that
  narrowed list. The ledger itself keeps every title, so the companion pass, the NFO read, the
  metadata providers, the final merge, and the tag queue work every title the scan changed.
- The walk owes a media manager read only for a file kind some media manager reads, so a
  sidecar alone leaves no owed read for the next scan to send. The unlisted-file check and the
  media servers' owed reads already count only video and audio files.
- Two scans of 2026-11-26 found tens of thousands of files another program wrote beside
  the videos of one library: NFO files, `-thumb.jpg` images, and
  PNG images. All 704 series entered the ledger, so Sonarr was asked about 704 of 704, which took
  2 min 11 s, and Plex read the full metadata of each. Now only Jellyfin and Emby read them. On
  this PC a scan that found 200 such files beside 40 series sent a Sonarr stand-in 123 requests
  before and none after, and a scan that found one new episode sent 6 either way.

### An empty edge hash is filled

A scan that finds a file unchanged and its row without an edge hash reads the hash and stores
it. A file that could not be read when its row was written has none, and no other run asks for
it again. Every scan does it, whatever its scope, because every scan compares its files in
`ScannedFilePipeline::reconcile()`. The fill changes that one column. It writes no row and no
event, queues no MediaInfo, publishes no live row, and adds no title to the ledger.

- `EdgeHashFiller` compares the file's size and modification time with the row's before the
  read and after it. A file that stopped matching is classified again, as the changed file it
  now is, and its hash is dropped.
- The update writes only a live row whose hash is NULL and whose size and modification time are
  still those. A stored hash is never rewritten, and
  `MediaFilesVersionColumnsAreWriteOnceRule` allows no other update of the column.
- A relinked file keeps its row, so its empty hash is filled in the same way. A stored one is
  not read for.
- A file that still cannot be read is opened once at each walk and logged at debug, so it adds
  no Events row. A Google Drive shortcut stays that way.
- A failed read that took 3 s or more counts against its share's silent-share budget,
  `SettingsRegistry::SCAN_SILENT_FOLDER_LIMIT_SECONDS`. Once that is spent, the share's other
  empty hashes are put off, so a share that stopped answering is not waited for once per file.
  The end of the walk tries them in a random order until one is slow to fail, and leaves the
  rest to the next scan. Files that always fail slowly then never keep the same others empty.

The live snapshot already reads every row, so knowing which ones are empty costs no query. A
scan of a library with none opens no file for it. Restoring a trashed file fills an empty hash
in the same way.

### A title in the ledger is synced whatever it already holds

`ServarrSyncService::syncChangedTitles()` takes the titles at the ledger's paths, not the
titles among them that need a sync. A file Sonarr, Radarr, or Lidarr upgraded, or that
anything renamed, is a new `media_files` row with no `mediamanager_files` row, while its
title still holds a fresh stamp. Filtering the ledger by "needs a sync" processed none of
them, logged `Titles to process: 0`, and left the file undecorated until a Scan & Update.

The pass stays the size of the delta. Each title is matched against the service's file list
for that title, and a title holding a remote ID its own connection stored is fetched by that
ID rather than through the catalog. The paths are titles, so a title below one is not
synced.

### The ledger's third consumer: inbound tag mappings

`ScanEnrichmentRunner::queueAndReconcileChangedTitles()` hands the ledger to three things at
the end of enrichment: the changed-title rule queue, a scoped
`TitleTagInboundSync::readTags($titleIds)`, and then
`ChangedTitleTagQueue::applyToChangedTitles($titleIds)`, which runs every enabled Auto Tagging
rule over those titles, so a title the scan found carries its rule tags when the scan ends. The
inbound sweep goes first, because a rule can read a tag an app gave the title. The rules run
only when one is enabled, and their run costs 60 to 150 ms for 1 to 500 titles and three rules
on a large library, because SQLite narrows each rule's filter to the titles' files.
The full run a saved rule queues stays for Sync Title Tags, and the sends its changes owe wait
for it too, so a plain scan still sends nothing. Three rules bound it, and all three are the
rules everything else on this page obeys:

- It is scoped to the ledger and never wider. The quick Servarr phase is itself scoped to
  the ledger, so the ledger is a superset of every title whose remote tag set can have
  moved.
- An empty ledger issues no statement at all. That is `readTags()`'s own contract for an
  empty ID list, so a plain scan that found nothing new pays nothing.
- `readTags(null)` on the scan path is forbidden. Unscoped it walks whole satellite
  tables, which is the `sync-title-tags` task's job and the explicit Sync
  button's, both of which the user asked for by name.

The ledger is resolved in the parent process at both enrichment arrangements, so this works
identically whether or not the lanes ran. See "Running phases in parallel changes WHEN, never
WHAT" below.

### The tag sync follows a force pass only

A connection whose title tag sync runs with its app is synced after that app's own sync. For
Sonarr, Radarr, and Lidarr that sync is the force Servarr phase, and for a media server its force
phase and its Get Latest from All Libraries task, for Plex, Jellyfin, and Emby alike. `ScanEnrichmentRunner` then queues one
`sync-title-tags` scoped to those connections through `TagSyncTrigger`, at both
enrichment arrangements. It queues and never runs, because the reconcile reads whole catalogs
and satellite tables.

A plain scan raises no force gate, so it queues nothing and issues no remote request for tags.
The quick phases are a first fill, not the app's sync, and the ledger's scoped pull above is all
the tag work a plain scan does.

A Servarr pass that wrote a title recounts `mediamanager_tags.title_count` for that title's
connection, a quick pass included, so a new title's tags count from the scan that found it. A
pass that wrote no title recounts nothing. A media server pass that read or swept a title
recounts `mediaserver_labels.title_count` for its connection after its sweep, a targeted plain
pass included, so a new title's labels count from the scan that found it. That is one grouped
read of the connection's `labels_json`, 16 to 107 ms on a copy of a large library, and a connection
with no label in its catalog, Jellyfin and Emby today, reads nothing more. The section
walk writes a listing row with no labels, and the stored `labels_json` is kept
until the item's metadata answers, so a failed enrichment batch cannot empty a title's labels.

### A scan reads only the media servers a path names

Each library path names its media servers, which the database keeps with the path in
`library_path_media_servers`, and an empty list is None. `MediaServerPathPolicy` turns the list into the paths each connection serves, and every
media-server phase of a scan reads it as it is: the overlap gate, the targeted fetch, the
owed reads, and the notifier. A path that names no server is read by none, and a server the
path does not name is never walked or asked for it. Inside a named path the server's own
library folders still narrow what it reads, so one path held only in part by a server is read
only there.

The overlap gate admits a whole server library, and one library can span a named path and a
path that names another server or none. Each run therefore carries `MediaServerServedPaths`,
and `MediaServerSatelliteWriter` writes no file and no title outside them. A title reached by
guid or by a stored remote ID is checked by its own folder. The freshness probes read only the
served paths, so a file added under an unnamed path never reopens a library. A complete walk's
sweep removes rows an earlier run left under a path that no longer names the server.

### A scan asks only the media managers its folders are assigned to

A scan of some folders leaves out each media manager type when no library path over a scanned
folder is assigned to a usable connection of it, so neither a lane nor the sequential path runs
its phase. `MediaManagerScanCoverage` decides from `MediaManagerPathContexts::libraryPathsOf()`,
which reads the assignments alone, so the decision sends no request. `ScanEnrichmentRunner`
narrows the plan through `ScanProgressReporter::leaveOut()` before any media manager runs. A
left-out manager has no checklist row, no lane, no wave 2 pass, and no owed read in that scan,
and the job log names it and why.

The assignment decides because the sync reads a title only through the connection its library
path is assigned to, `ServarrContextProcessor::create()`. The service's root folders and the
titles the app holds from it decide nothing, so a title outside every root folder is read and a
missing path mapping still warns.

A path lies over a folder that is it, inside it, or around it. The decision matches every path
the sync resolves.

- The paths are those of the database rows and of config.json together. A failed read of the
  rows, or an assignment they do not hold yet, leaves every path config.json names.
- A folder is tried as it is spelled and through the client mounts.
- Names compare as the host's filesystem compares them.
- The scanned folders, their resolved spellings, the scanned files, and the changed titles all
  count.
- A connection that is off, has no API key, or has no address assigns nothing. One usable
  connection keeps its whole type.

A manager that still holds titles under a path no longer assigned to it does two things less
there. The check for files it has not listed skips its titles, so it is asked for no rescan. Scan
& Update starts no tag sync of it, and the daily Sync Title Tags schedule and any Scan &
Update that asks the manager sync those titles' tags.

Scan & Update and Get Latest from Media Managers warn when they leave every media manager out and
the location holds a title, with the warning a pass that read nothing logs. The warning shows once,
and only with a usable media manager set up. A plain scan logs the info lines alone, so a path
set to None on purpose adds no Events row.

Three cases keep every manager and send no request.

- A scan of every library, so a whole-library Scan & Update and a whole-library plain scan run
  as they did.
- A plain scan with an empty changed-title ledger, for a manager that owes no read. Its phase
  would ask the service nothing, so a scan that changed nothing sends no request.
- A scan with no scope folders.

A left-out manager's owed reads stay owed.
[Get Recent Changes from Managers and Servers](../site/content/manual/system-tasks/get-recent-changes-from-managers-and-servers.md) works the
due rows every 15 minutes, and the next scan that asks the manager and covers them reads them too. A large library's
job 15 on 2026-11-21, a search-bar scan of one movie folder, spent 48 s on Lidarr's owed reads
of 14 music titles behind `waiting for Lidarr`, 28 s of it listing 3,177 artists. The line names each
media manager and media server the scan waits for once MediaInfo is read, one fewer as each ends.

### A scan asks only the media servers its folders name

A scan of some folders leaves out each media server type when no library path over a scanned
folder names one of its connections, so neither a lane nor the sequential path runs its phase.
`MediaServerScanCoverage` decides from `MediaServerPathPolicy::connectionsOver()`, which reads
the library paths alone, so the decision sends no request. `ScanEnrichmentRunner` narrows the
plan through `ScanProgressReporter::leaveOut()` before any media server runs and before it takes
the due owed reads. A left-out server has no checklist row, no lane, no wave 2 pass, and no
owed read in that scan, and the job log names it and why.

A path lies over a folder that is it, inside it, or around it. One connection a path names keeps
its whole type, and so does one whose row cannot be read.

Three cases keep every media server.

- A scan of every library.
- A scan with no scope folders.
- A scan with a folder whose library path names no media server, or with a folder under no
  library path.

A left-out server's record stays as it was. The scan sends it no request, counts no read, moves
no due time, and records no miss for it.

| Owed | Read by |
|---|---|
| A timed owed read | [Finish Media Server Reads](../site/content/manual/system-tasks/finish-media-server-reads.md), which `FinishMediaServerReadsDuty` launches at the time it was due |
| An owed read that waits on the server's scan of its library | The next scan that asks the server and covers the title |
| A library the server has not settled | The next plain scan that asks the server and holds the whole library |
| An answer for a title the server has linked since | The next scan that asks the server and covers the title |

### A scoped pass fetches known titles by ID unless a walk costs less

`MediaServerScopeDispatch::decide()` fetches a connection's resolved movie and series titles
by remote ID when the estimated fetch costs less than a walk of the libraries those titles
live in. A tie walks. Past `SettingsRegistry::MEDIASERVER_MAX_TARGETED_ITEMS` remote items the
pass walks whatever the estimates say. With no library size known, the fetch stands below
that ceiling. The dispatch log line carries both estimates.

Opening a library takes at least one request, about what one fetch by ID costs, so each
library adds one fetched item to the walk estimate. A plain walk also passes the freshness
gate and reads nothing from a library whose watermark has not moved. One changed title in a
small library is therefore fetched, which reads it whatever the watermark says.

Each media server type declares its own two costs in its descriptor's `scopeCosts`, a
`ConnectionScopeCosts`, because the servers differ by up to four times on both. A type that
declares none gets the slowest measured fetch and the cheapest measured walk.

| Estimate | Rule | Plex | Emby | Jellyfin |
|---|---|---|---|---|
| Fetch by ID | remote items times the cost of one item | 175 ms | 220 ms | 380 ms |
| Walk | files of the items' libraries times the cost of one file, plus one fetched item per library | 1.1 ms | 1.35 ms | 3.8 ms |
| Ceiling | remote items past which the pass always walks | 2,000 | 2,000 | 2,000 |

The values are the `SettingsRegistry` constants `PLEX_`, `EMBY_`, and `JELLYFIN_`
`TARGETED_ITEM_COST_MICROSECONDS` and `WALK_FILE_COST_MICROSECONDS`, and the ceiling is
`MEDIASERVER_MAX_TARGETED_ITEMS`. The defaults are `MEDIASERVER_TARGETED_ITEM_COST_MICROSECONDS`
and `MEDIASERVER_WALK_FILE_COST_MICROSECONDS`. In a library of 3,285 files Plex fetches up to
21 changed titles, Emby up to 21, and Jellyfin up to 33.

`MediaServerTargetRepository::libraryFileCounts()` sizes a library from its
`mediaserver_titles` rows, a show counting its `leaf_count` and a movie counting one. It takes
about 0.02 to 0.04 s per connection on the 140,000-file copy and runs only when the dispatch has a
resolved title below the ceiling.

Measured on a production server from 2026-10-13 to 2026-10-17. A fetch is timed from each
`scoped dispatch: strategy=targeted` line to its `targeted done` line, and a walk from a
`strategy=walk` line to its `done` line when every library was read in full.

| Measurement | Plex | Emby | Jellyfin |
|---|---|---|---|
| Fetch by ID, mean per item | 175 ms over 1,492 items in 388 passes | 218 ms over 253 items in 155 passes | 382 ms over 282 items in 156 passes |
| Fetch by ID, median pass per item | 52 ms | 236 ms | 233 ms |
| Fetch by ID, slowest item | 6.7 s | 0.58 s | 2.2 s |
| Walk, cheapest per file | 1.13 ms | 1.35 ms | 3.79 ms |
| Walk, mean per file | 1.39 ms over 8 walks | 2.89 ms over 12 walks | 6.56 ms over 13 walks |

The longest whole-connection walk took 654 s, for the Plex libraries of a large library. At the
slowest fetch, Jellyfin's, the ceiling of 2,000 items takes about 760 s.

Job 35979 on 2026-10-17 scanned one folder, one changed title, and walked 8 Plex libraries
in 284 s. Fifty-two due titles of `plex_music` had joined `plex_main`'s
scope and passed the count cap of 50 that this rule replaced. The 53 items estimate 9.3 s
fetched against about 220 s walked.

### A differing count reads only the shows that differ

> A run over every library lists the shows with their episode counts,
> compares them with Tabularr's rows, and reads again only the shows that differ. A show changed
> in the last few minutes is checked again at the next run and stays owed. A file Tabularr's own
> scan finds deleted drops its media server rows without a read of the server.

A Jellyfin or Emby TV library whose count check fails is checked show by show rather than walked
in full. `JellyfinFamilySyncService::checkEachShow()` lists every show of the library with the
number of episodes the server holds under it, which is one request a page of 500 shows, and
compares each count with the episodes Tabularr holds a file row of for that show, which
`MediaServerTargetRepository::showEpisodeRows()` counts by the server's episode ID. It reads again,
by the server's ID for it, only a show whose count differs, which is three requests: the series
item, its episodes, and its seasons. A show the listing no longer names is asked for by its ID, which
answers that it is gone, and then its episodes and seasons are not asked for, because Jellyfin
10.11.11 and 12.4.0 answer a listing under a parent ID they no longer hold with HTTP 400, which
failed both listings, kept the gone show's rows, and made every later run ask for it again. A pass that may remove rows, as the next section says, then removes the
rows of each show it read again that the read did not see, and the title rows of the shows that
are gone. Measured on lab guest 648 on 2026-11-30 with 1,000 stand-in shows of 20,000 episodes,
the listing took 0.8 s on Jellyfin 10.11 and 0.2 s on Emby 4.9, and the count of every show
equaled the episode files in its folder and the episodes the server listed under it.

- A show whose count is lower than Tabularr's rows always differs, because a row is left of an
  episode the server no longer holds. A show whose count is higher differs unless the count
  equals the one the server gave when Tabularr last read the show, because the episodes Tabularr
  holds no row of are then ones it does not track. A show whose folder holds no title Tabularr
  tracks is left alone, because a server library can hold folders Tabularr never scans.
- A file Tabularr's own scan finds deleted loses its media server file rows in the same
  transaction that marks it deleted, through `RegenerableFileDataCleaner::purgeByScope()`, so a
  show that lost only that file matches the server's lower count without a read.
- A show that holds a file Tabularr tracked since the library's last full walk, with no row of
  this server yet, is read again whatever its count, because the server may have saved that
  episode before the last read, and no filtered listing names it.
  `MediaServerTargetRepository::titlesWithUndecoratedFilesAddedSince()` names those shows, by the
  rule `hasUndecoratedFilesAddedSince()` applies to the whole library before a filtered walk is
  trusted. A file the read proves absent is recorded, so it stops counting once the library's
  count is recorded.
- A show that changed in the five minutes before the server's count, by its newest episode's file
  time on Jellyfin and its `DateModified` on Emby, is not read, because the server may still be
  reading it. The library's stored count then stays, so the next run's count check fails again
  and reads the show.
- The library's count and watermark are recorded only when every show adds up: the listing had no
  failed page, its counts add up to the library's count, every read of a show finished, the pass
  removed the stale rows, and no show waits. Otherwise the stored ones stay, and the next run
  checks the library again, which costs one listing and the shows that still differ.
- The library is walked in full instead, as the next section describes, when the server names no
  administrator, because both servers give a show's count only to a request that names one, when
  the library has no full walk yet, when a show carries no count, when the listing does not add
  up to the library's count, or when the shows that differ hold more than 500 episodes and more
  than half of the library's, because the walk then costs about as much.
- Emby shows a request that names a user one of the episodes of a show that share a
  `PresentationUniqueKey`, so a show whose episode numbers Emby could not read counts fewer
  episodes than Tabularr holds rows of. Such a show is read again at every check, which costs its
  three requests and is never wrong. Lab guest 648 had one such show of 51.
- A show that both lost an episode and holds an episode Tabularr does not track can count as many
  episodes as Tabularr holds rows of, so its stale row stays until a walk of the whole library
  that removes rows, which Scan & Update makes.
- A movie or music library whose count check fails is walked in full, because the check counts
  the episodes under each show, and a movie library holds no grain between the library and its
  movies. A check of each album of a music library is not built.
- A movie or music library whose count holds no more than items Jellyfin created and has not
  saved yet waits for the next run instead. Jellyfin writes a new item's row about a minute
  after it is told of the file and stamps its `DateLastSaved` only when its first metadata
  refresh ends, so in that time the count holds the item while the filtered walk does not return
  it. On lab guest 650 on 2026-11-30, 23 of 50 arrivals were listed before Jellyfin saved them,
  for 1 to 418 s, and each whole scan, Scan & Update, and Get Recent Changes from Managers and
  Servers in that time walked the movie library in full, and again at the next run, because a
  full walk while Jellyfin works sees fewer items than the count taken before it and records no
  count. `JellyfinFamilySyncService::awaitsUnsavedItems()` lists the library's newest items by
  `DateCreated`, which is one request, and names each item created after the filtered walk's
  bound, the stored watermark less its overlap, that the filtered walk did not return. The bound
  and not the watermark, because Jellyfin dates an item by its file and writes its row later, so
  a file that arrived just before the stored count was taken can be missing from it with a
  `DateCreated` before the watermark. When those items are at least as many as the items the
  count holds over, the stored count and watermark stay and the library is not walked, so the
  next run's filtered walk returns them once Jellyfin saved them, and a removal they hide shows
  at the first run after that. An item moved in with a file time older than the bound is not
  named that way and still costs a full walk. Emby saves an item when it writes it, so it never
  waits.

`JellyfinFamilySyncServiceTest` holds the rules, each failing on the code before them: a show whose
count differs is the only one read, the count is recorded and the next run's filtered walk adds
up, a show that lost only a file Tabularr found deleted needs no read, a show that changed in the
last minutes waits and is read at the next run, a show the server no longer lists is asked for by
its ID and its rows go, a pass that removes no rows keeps the stored count, a movie library whose
count holds no more than items the server has not saved yet waits, also when one is dated just
before the last read and when they outnumber the shortfall, and one whose count those items do
not explain is still walked in full.

Plex gives no count of a section's items that a filtered walk could be checked against, and its
section stamps move on every file its scan adds or changes in the section, though not on a
metadata refresh, a label or summary edit, or a media analysis, so a plain scan checks a Plex TV section
whose stamps moved show by show instead of walking every show and episode of it, through
`PlexSyncService::checkEachShow()`. A plain scan reads a new episode or a new show the change
feed named by the feed's ID and walks nothing, 11 and 17 Plex requests on lab guest 650 on
2026-12-01, so the check matters when a scan's choice between reading titles and walking their
libraries picks the walk, which it does when the scan's changed titles are many. One listing of the section's shows
gives each show's `leafCount`, which equaled the episodes in each show's folder for 1,000 of
1,000 shows on lab guest 648 and took 0.16 s, and a second listing names the episodes Plex
updated since the section's stored `updatedAt`, or since the newest change the last check saw
when that is later, with a margin of five minutes. Plex's scan of one folder moves only the
section's `contentChangedAt`, so its `updatedAt` stayed ten hours old on lab guest 650, where a
check that asked from it read 86 shows for one changed show. The check stores the newest change
it saw, in Plex's clock, in `remote_saved_watermark`, and a full walk clears it. A show is read
again, by its rating key, as a read of one title reads it, when its count is higher than the
episodes Tabularr holds a file row of for it, unless it equals the count Plex gave when Tabularr
last read it, when Plex updated the show or one of its episodes since, because a show Plex
matched since has values a plain scan fills, and when it holds a file Tabularr tracked since the
section's last full walk that no row of Plex names yet, whatever the file's time, because Plex
can list a file replaced in place under an episode it held before, which changes no count.

A show or an episode Plex updated counts only when the `updatedAt` Plex lists is later than the
one Tabularr stored in the show's or the episode's row when it last read it, and an episode
Tabularr holds no row or no time of counts too. A Library Scan checks a section twice, in its
pass over Plex and again in the pass that reads the titles the scan changed, and the second
check asks from the first check's newest change less the margin, so without the stored times it
would read again every show Plex updated in those five minutes, 36 shows in each scan on lab
guest 650 on 2026-12-01. The stored times also leave out a show that Get Recent Changes from
Managers and Servers or the scan's own read of the change feed read since.

A plain scan's read of a show leaves the stored time of an episode Tabularr already held as it
was, because a plain scan does not refresh a row, so an episode Plex updated after Tabularr first
read it keeps counting while it is in the margin. The margin is for a change Plex's scan stamped
before the newest change the last check saw and saved after it, and Plex's scan moves the
section's `contentChangedAt` when it saves a change, so on a section whose three stamps are still
the ones the last check or walk stored, the check asks from the newest change without the margin,
and a check that lists no episode keeps the newest change the last check stored.
That is the second check of a Library Scan in lanes, which runs because the scan tracked files
since the last full walk, and without the rule it read again the 10 shows whose episodes Plex
updated after Tabularr stored them, in both checks, on lab guest 672 on 2026-12-01.

- A show that lost episodes, and a show Plex no longer lists, is not read, because a plain scan
  removes no row of a Plex section, as its walk of the whole section did not either. Scan &
  Update removes them, because it still walks a Plex section in full.
- Plex's list of a section's shows carries no folder, so a show Tabularr holds no row of is
  found by one batch read of the shows Plex added or changed since the stored `updatedAt`, 50 to
  a request, which gives their folders. A show Plex has not changed since is not read, because
  the last walk read it already.
- When every show read finished, the section's stamps are stored and the time of its last full
  walk stays, so the files tracked since that walk keep counting at the next check, see
  `MediaServerLibraryWalk::checked()`. Otherwise the stored stamps stay, and the next plain scan
  checks the section again.
- The section is walked in full instead on a pass that removes rows, on a section that holds a
  title the change feed named, on a section with no full walk stored, when a show carries no count,
  when Tabularr's rows cannot be read, when a title holds a file no row of Plex names and no show
  Plex lists stands for it, which happens when Tabularr starts to track the folder of a show Plex
  listed long ago, or when the shows to read hold more than 300 episodes and reading them one at
  a time costs more than the walk by the measured costs that choice uses,
  `PLEX_TARGETED_ITEM_COST_MICROSECONDS` a show and `PLEX_WALK_FILE_COST_MICROSECONDS` a walked
  episode, which for a section of 20,000 episodes is more than about 125 shows.

`PlexSyncServiceTest` holds the rules: a plain scan reads only the show whose count went up and
keeps the time of the last full walk, it reads a show whose episode Plex updated, it finds and
reads a show Plex added since the last walk, a second check reads only what Plex changed after
the first, a second check reads no show the first read at the time Plex still lists, and it reads
one whose episode Plex stamped later, a second check of a section whose stamps did not move reads
no show the first read, it walks the section in full for a title no listed
show stands for and when reading the changed shows costs more than the walk, and Scan & Update
still walks the section in full.

### A plain scan removes the stale rows of a library its count check walked in full

A plain scan never removes what a media server pass did not see, because a scoped pass reads only
part of what the server holds, with two exceptions, which Get Recent Changes from Managers and
Servers makes too. One is the check of each show above. The other is a Jellyfin or Emby movie or
music library, or a TV library the check of each show sends to a full walk. A library that a plain
pass walks compares the items the server counts with the count Tabularr stored and the items saved
since, and when the server removed items or saved old ones again that count check fails and sends
the library to a full walk. When that full
walk had no failed page and saw exactly as many items as the server counts, the pass removes the
rows of that one library that the walk did not see, and records the new count, so the next scan's
filtered walk adds up again. Those rows are the server's own listing of its items rather than media
identity, and the walk has just proved that it saw every item the server holds, so nothing it did
not see can still be there. Without the exception the stored count could never change, and every
plain scan that reached the library walked it in full again.

The items saved since are counted by the `DateCreated` each server gives, which is the file's
modified time, and an import by Sonarr or Radarr keeps that time, so an item moved in with an old
file time carries a `DateCreated` older than the stored count. The walk counts such an item as
added when Tabularr first stored every row of it, its file rows and its title or entry row, after
it recorded the count, because the count is recorded only when Tabularr's rows match the server's
items, so an item that count held had rows then. The title and entry rows decide, because Emby
gives a file a new media source ID when the file changes in place, so its file row is stored again.
`IncrementalWalkTally::oldItemIds()` keeps the IDs of up to 2,000 such items, and a listing with more
counts none of them, which fails the check and costs a full walk.
`MediaServerTargetRepository::countItemsFirstStoredAfter()` reads them. On lab guest 632 on
2026-11-30, a movie moved into Videos Movies with the modified time 2024-01-01 sent master's next
walk of the library to a full walk on Jellyfin 10.11 and Emby 4.9, and the walk with this rule
counted it as added and listed nothing in full. An item Tabularr does not track has no rows and
still counts as an edit, so it fails the check as before.

A library the pass did not walk in full keeps every row, and so does one whose walk saw fewer or
more items than the server counts, had a failed page, or read a listing that changed again while
it was read once more. Such a second read still goes on to the end of the listing, so every item
it reaches is read and written, but it counts as one failed page, so it removes nothing from that
library and records no count, and the next pass reads the library again. Only a Jellyfin or Emby walk has a count check, so a plain pass over Plex
removes nothing. The same rule holds when the filtered listing is so long that the walk goes to the
full walk at once, because that, too, means the stored count no longer anchors a filtered walk.
`ScanEnrichmentRunner::runMediaServerPhase()` and `EnrichmentLaneRunner` ask for it through
`MediaServerSyncRequest::$sweepsAfterCountCheck` on every pass that does not sweep, and Scan &
Update, which sweeps every library it walked, does not need to. `MediaServerOwedReadRunner`, the
timed read of Finish Media Server Reads, asks for it as well, because its read of a title the
server lists under no known item, and of every music title, walks that title's library with the
same count check, and a stored count the read never corrected sent every later count check of the
library to a full walk again.

### Two deliberate exclusions

- A title that only lost files is not in the ledger. Its own metadata is unchanged and the
  vanished rows' regenerable data is purged by `RegenerableFileDataCleaner`. Adding it would
  cost a title-path resolve per missing file, thousands of them on a large cleanup, and
  widen the Plex scope to buy nothing. The purge takes the folders a run named. A run that named
  none takes the folders its walk found a file in, and those of the files it marked missing or hid,
  because a folder that is gone holds no file to find. A file kept because its storage dropped is
  not among them, and a run the guard stops purges nothing.
- The source title of a move is not in the ledger, and only the destination is, for the same
  reason.
- A title whose only new or changed files are kinds a source does not read is in the ledger
  but not in that source's scope, as [Which files make a title changed for a source](#which-files-make-a-title-changed-for-a-source)
  says.

### The owed work ledger

The ledger lives as long as one scan, so work done outside a scan, or a scan that stops, owes the
next scan through a record. Most kinds of that record are rows of one table of the main database,
`scan_owed_work_items`, which their writers append to and the scan and the background tasks drain. A row
names a reason, a source where more than one drains it, a subject that is a title folder or an ID,
a detail, the tries that failed, the time the next try may run, the time it was written, and the
number of its write. Each write takes the next value of the sequence `scan_owed_sequences.scan_owed_work_items`
in the same transaction, and a pass that read the rows ends only those still holding the number it
read, so a row written again while the pass ran waits for the next one. `OwedWorkLedger` holds the
sequence.

| Reason | What is owed | Written by | Drained by |
|---|---|---|---|
| `scan-title-read` | A read of a title folder by every source, for its files of one category | `ScanOwedTitleReads` | The next Library Scan that reads the media managers or media servers |
| `subtitle-track-listing` | A listing of a video's subtitle tracks for the New Subtitles page | `EmbeddedTrackChecks::oweListing()` | The gap fill that reads the video's MediaInfo |
| `canonical-merge` | A merge of the canonical columns, by the scan whose merge did not commit | `ScanOwedMergeRepository` | The next scan, or Rebuild Canonical Metadata |
| `provider-fetch` | An answer from a metadata provider connection for a title | `MetadataProviderOwedFetchRepository` | The provider pass of a scan or of a task |
| `title-merge` | A merge of a title whose source data went or gained values, with the detail `1` when data went | `MediaTitleOwedMergeRepository` | The final merge of the next scan, Clear Connection Data, or Prune History and Logs |
| `connection-title-merges` | The merges of every title a connection turned on or off, deleted, marked missing, or brought back holds a row of | `ConnectionUseOwedMerges` | `MediaTitleOwedMergeRepository::oweRecordedConnections()`, which turns it into `title-merge` rows |
| `file-added-dates` | The File Added dates of the files of a media server turned on or off, or deleted, with the last file ID dated as the detail | The trigger `connections_file_added_in_use` | Rebuild File Added Dates, through `FileAddedDatesOwed` |
| `media-manager-path` | A title's new folder that Sonarr or Radarr has not taken yet, with the folder the service held it at | `ServarrProcessor::syncTitleFolderPath()` | `ServarrOwedPathSender`, the first time the service answers a check or a media manager sync |
| `trash-record` | A move into the trash that the trash ledger does not record yet, written before the move | `OwedTrashRecords` | The trash ledger's own record of the copy, through three triggers, or `OwedTrashRecordSettler` |
| `title-handover` | The hand-over of an emptied title's matches, for a title a relink took files from, with the start of the scan as the source, the line of the files as the subject path, and the count of files as the detail | `OwedHandoverRepository::note()`, in the transaction of the relink | `EmptiedTitleHandover`, in the scan that wrote it or the next one |
| `title-left` | A title that a video or audio file left for another title, with the file's line as the subject path and the last row the file had when its line left as the detail, which `TitleMerges` reads to find a title that moved whole. A file that a run recorded at its new folder before the run was stopped is written down too, because the run never gave its title that folder | `LeftTitleRepository::note()`, in the transaction that moves the line | Nothing, and a row older than 7 days is deleted by the next scan's merges |
| `media-manager-read` | A read of a title folder by its media manager after a scan changed a file of it, with the reads that did not answer as the attempts | `MediaManagerOwedReadRepository` | `syncOwedTitles()` in each media manager pass |
| `media-server-read` | A read of a file's title folder by a media server connection that did not list the file, with the reads as the attempts and the library it waits on in the detail | `MediaServerOwedReads` | The media-server phases of a plain scan |
| `media-server-unanswered` | Nothing is owed: a renamed file whose `media-server-read` row ended because the server gave no answer in 14 days, so what Tabularr holds of its series there is of the old file names. The row keeps its detail and has no due time | `MediaServerOwedReadRepository::keepUnanswered()` | The first pass that finds the file, among those that read the series or its whole library on that server, `answered()`, or the next plain scan of every library once the file is gone or has another name, `forgetSettledUnanswered()`. One that does not find it, and Set Episode Order's own read, turn the row back into a `media-server-read` row that is due, `readAnsweredNow()` |
| `sidecar-move` | The sidecar moves that follow a video a task moves, written before the video moves, with the number of the write as the subject | `SidecarFiles::writeDown()` | The run itself, or Finish Stopped Renames or the next run of a task that writes files, through `StoppedSidecarMoves` |
| `name-trade` | Files that trade names, with the one that waits in a hidden folder, written before each step, with the number of the write as the subject | `NameTrades` | The run itself, or Finish Stopped Renames or the next run of a task that writes files, through `StoppedNameTrades` |
| `file-record` | What Sonarr, Radarr, or Lidarr records for a file a task renames, written before the rename, with the number of the write as the subject | `KeptFileRecords::keep()` | The run itself, or Finish Stopped Renames, through `StoppedFileRecords` |
| `rename-run` | A run of a task that writes an Undo list, written before its first file, with the number of the write as the subject, and the run's job and the volume of each library folder that answers in the detail | `StoppedRunLists::begin()`, from `BatchProcessor` | The run itself once it ended whole, or Finish Stopped Renames or the next run of a task that writes files, through `StoppedRunLists` |
| `title-folder-move` | A title folder that Rename Title Folders to Match Media Manager asked Sonarr or Radarr to move, written before the request, with the number of the write as the subject, the folder before the move as the subject path, and the folder after it in the detail | `StoppedTitleFolderMoves::begin()`, or `MovedTitleFolder::followLater()` for a folder another task moved while the database took no write | The run itself once the library has the new folder, or Finish Stopped Renames or the next run of a task that writes files, through `StoppedTitleFolderMoves` |
| `reorder-rename` | The episodes a person chose in Reorder Files for a series no media manager manages, with the rename that follows them, written before the first choice is kept, with the number of the write as the subject, the series' folder as the subject path, and the choices in the detail | `ReorderFiles` | `ReorderFiles` once Rename Files to Episode Order is queued, or `ReorderRenameDuty` when the process was killed before that |
| `speech-profile` | The speech profile of a video a subtitle sync asked for, with one attempt when it cannot be read | `SpeechProfileAsks::ask()` | Read Audio for Subtitle Checks |

## A scan over selected paths stays inside them

> A Scan & Update or a Library Scan over selected paths reads, from every media server, media
> manager, and metadata provider, only the titles under those paths, in every pass, owed reads,
> first fills, and change feeds included. Owed reads and first fills outside the paths stay owed
> and are never dropped. A scan of every library is unchanged. A library whose every path the
> selected paths hold is a whole library, and the scan reads it from the media servers and the
> media managers as a scan of every library reads it, which
> [A scan of a whole library](#a-scan-of-a-whole-library) states. Outside its whole libraries,
> a scoped scan never counts a library or proves a library complete, and it moves no bookmark
> that stands for more than its own titles.

A Scan & Update of one season folder on 2026-11-30,
`009-1 (2006) {tvdb-80814}/Season 01` in an anime library, had a Jellyfin pass that read more than
half of the episodes of TV Shows, a library the folder is not in. Three passes reached past the folder.
The owed reads of titles in other libraries joined the scan's scope, the change feed handed every
title it named anywhere on the server to the scan's passes, and the count check of a library that
scope reached sent it to a full walk.

### The fence

`ScanFence` holds the paths a scan was given, or every library, and `ScanPaths` is a list of paths
the fence holds. Only scan code, the classes under `App\Library\Scanner`, builds a fence over
selected paths, so a fence always holds what a scan was given, and every other caller uses
`ScanFence::everyLibrary()`. Every call by which scan code hands work to a media server, a media
manager, a metadata provider, or the change feed takes the fence or a `ScanPaths`, and
`ScanWorkStaysInsideItsPathsRule` refuses scan code that hands such a call plain paths. A fence of
every library holds every path, so a scan of every library runs as it did.

A scan that was given no paths is a scan of every library, and its fence holds every library even
when it could not open one library path, because the person chose no paths, and a fence over the
folders it could open would make it list no media manager catalog and read no media server library
in full. `ScanScope::$givenNoPaths` carries that from the resolver to
`ScanEnrichmentRunner::run()`. Only the record of which libraries a forced pass read in full
follows the folders the scan could open, so the library it could not open keeps its first fill.

A fence over selected paths also holds the paths of each library whose every path it holds, which
are the libraries it holds whole. `ScanFence::selected()` learns them from the configured
libraries, which `ScanFence::librariesOf()` reads, and `ScanFence::wholeLibraries()` is the part of
the fence that holds them. A library path the scan could not open is not among the folders the
scan was given, so a library with such a path is not held whole.

### A scan of a whole library

A scan over selected paths reads each library it holds whole as a scan of every library reads it,
so a person who scans one library gets what a scan of every library would give that library. A
library the paths hold only in part, and every folder of such a library, stay inside the fence as
the rest of this section says.

| Source | For a library the paths hold whole, the scan |
|---|---|
| Jellyfin, Emby, Plex | Reads each server library that lies over the library's paths as a scan of every library does, through `MediaServerSyncPipeline::syncDispatched()`: by ID where the dispatch chooses IDs, and otherwise by a walk that counts the library, reads it in full where its count or its first fill asks for that, and removes the rows of the items the walk did not see |
| Sonarr, Radarr, Lidarr | Lists the catalog, and the Lidarr artist list, for a title of the library that neither its ID nor the history finds, and a Scan & Update looks every title of it up in the catalog first, as a scan of every library does |
| TMDB, TheTVDB | Reads only the titles in its paths, as for any scan over selected paths |

A server library that lies over a whole library and over another library too is read in full, so
the rows of the other library's titles in it are written as a scan of every library writes them.
The walk moves the bookmarks of the server libraries it read in full, which are their watermark,
saved count, last full read, and Plex section stamps, because it read every item they stand for.
It leaves alone what concerns the whole server: the records and rows of the server libraries the
server no longer lists, which only a pass over every library can tell apart, and the judgment of
whether the server matches Tabularr's libraries, which `syncConnection()` takes as `$serverWide`.
The change feed's saved position follows the rule for any scan over selected paths.

`ServarrSyncService::processTitles()` takes the part of the fence that holds whole libraries as
`$catalogFence`, and looks a title up in the catalog only when that part holds it. A forced pass
looks titles up in the catalog first only when every folder it reads lies in a whole library.

The Tasks page prices a scan's reads before it starts with the same fence, through
`ScanWorkloadCounter::fillSeconds()`, so its estimate for a scan of one whole library, and for a
scan of every library that could not open one library path, matches what the scan reads.

`ScopedScanStaysInsideItsPathsTest` runs a Scan & Update and a first Library Scan of one whole
library, and a Scan & Update of one whole library and one season folder of another, against the
stand-in services. Each must list Radarr's catalog, walk the whole library on each media server,
remove the rows of a movie the servers no longer list, read nothing of the other libraries, and
leave their rows and records as they were, and the scan of every library after a first scan of
one whole library must ask each service about that library what it asks after a first scan of
every library.

### What it reads

Outside the libraries it holds whole, a scan over selected paths reads what this table says.

| Source | A scan over selected paths reads |
|---|---|
| Jellyfin, Emby | Each title in its paths by the ID the server gave it, else by an ID the change feed gave it, else on Emby by its TheTVDB or TMDB ID through `AnyProviderIdEquals` in the libraries that hold its folder, else by its name there, and then that title's seasons and episodes alone. Jellyfin ignores `AnyProviderIdEquals`, so it is asked by name |
| Plex | Each title by its rating key, else by an ID the change feed gave it, else by its name in the sections that hold its folder, and then that title's children and leaves alone. A listing of the sections also reads the default episode order of each library of shows its paths lie in whose order no read has stored, one request to the section's `prefs` a library, which a pass over every library reads anyway, so a later scan asks nothing new |
| Sonarr, Radarr, Lidarr | Each title by the ID stored for it, else by the ID in its folder name, else through the record of the import that wrote its files, else not at all |
| TMDB, TheTVDB | The titles in its paths that the scan found or that owe a fetch |
| The change feed of each media server | One listing of the changes, which is the only request it sends that is not about its own titles |

`MediaServerSyncPipeline::syncInsideFence()` is the media server pass of such a scan outside the
libraries it holds whole. It never walks a library, never counts one, never compares a count, and never proves a library complete,
so it removes nothing a server did not list. A title none of the reads finds is read by no
request, and its files stay owed for the next run that covers them.

Outside the libraries it holds whole, a media manager pass downloads no catalog and no Lidarr
artist list, because both list every title the service holds. A title only the catalog would find is left unanswered, so nothing
records that the service does not hold it, and its owed read stays due for the next run that
covers its library. The Get Recent Changes from Metadata Providers pass, which lists what each
provider changed, belongs to that task alone, and a scan over selected paths does not run it.

### What it leaves for the next run

The owed work outside the paths stays as it was, and the next run that covers it reads it.

| Owed | What a scan over selected paths does with it | Read by |
|---|---|---|
| A media server's owed read of a file outside the paths | Leaves it, with its count and its due time | Finish Media Server Reads, a scan of its library or of every library, or Get Recent Changes from Managers and Servers |
| A library a media server has not filled, or a fill an earlier scan left open, with a root outside the paths | Leaves the record and owes none of its files | The next scan whose paths hold the whole library, a scan of every library among them |
| A media manager's owed read of a title outside the paths | Leaves it | Get Recent Changes from Managers and Servers, or a scan that covers the title |
| A media manager's first fill of a library the paths hold only in part | Owes no title and records nothing | A scan that holds the whole library |
| A metadata provider's owed fetch of a title outside the paths | Leaves it | A scan that covers the title |
| A change feed entry for a title outside the paths | Hands it to no pass | Get Recent Changes from Managers and Servers, or a scan that covers the title |

A new folder in the paths that the feed does not name still waits for the server, as
[A file the feed does not name is not on the server yet](#a-file-the-feed-does-not-name-is-not-on-the-server-yet)
says, because a server lists nothing it has not scanned.

### The bookmarks it leaves alone

A bookmark that stands for more than the scan's own titles stays as it was, because moving it
would tell the next run that titles the scan never read were read.

- The change feed's saved position of a connection, when the feed named a title outside the
  paths. A feed that named only titles inside them, or none, saves its position as before.
- A media server library's watermark, saved count, last full read, and Plex section stamps,
  unless the scan read that server library in full for a library it holds whole.
- A library's first-fill record, with each media server and with each media manager, unless the
  scan holds the library whole, which settles it as a scan of every library does.
- The owed record of every title the scan did not read.

The scan's own titles settle as in any scan: an answer for a title inside the paths deletes its
owed record.

`ScopedScanStaysInsideItsPathsTest` runs the whole application against stand-ins of Jellyfin,
Emby, Plex, Sonarr, Radarr, Lidarr, TMDB, and TheTVDB that record every request. A scan of every
library leaves an owed read, an open first fill, a library whose count differs, a media manager's
owed read and first fill, a provider's owed fetch, and change feeds that name titles outside one
season folder. The Scan & Update of that folder must send no request about a title or a library
outside it other than the feed listings, count no library, list no catalog, and leave every
bookmark above as it was, and the next scan of every library must read what it left.

## The sanctioned absence-driven sweep and the owed media manager reads

Two passes on a plain scan reach past the changed-title ledger. The mediainfo gap-fill is scoped
by the scanned directories, and the owed media manager reads by a record the walk writes. Both
are legitimate for the same structural reason. Their predicate is work not yet done, and doing
it writes the fact that removes the row from the predicate. They are self-extinguishing, so after
one complete scan they return nothing and cost one indexed query. A sweep over whatever is still missing returns the same unfixable rows on every
run, which asks a source again about what it already answered.

1. The mediainfo gap-fill, `getLiveMediaFileIdsWithoutMediaInfo()`. A file either has a
   `mediainfo_general_tracks` row or it does not, and populating it writes one. A read that
   fails because of the file, two deadlines in a row with its folder answering or an answer
   with no media that ffprobe cannot read either, writes a row marked unreadable, which keeps
   the file out until its size or modification time changes or [Re-read MediaInfo](../site/content/manual/system-tasks/re-read-mediainfo.md), the forced
   refresh, reads it again. The marker says which of the two it stands for, `timed_out` for
   the deadlines and `no_media` for a file no reader could describe, because a deadline can
   be the disk's fault on a busy day while a text file stays a text file. So Scan & Update
   and Deep Scan & Update also queue the files in their scope that
   `getLiveMediaFileIdsMarkedTimedOut()` returns, and read each once more with one try. A
   file that answers is stored and loses its marker. A file that meets the deadline again
   keeps its marker and writes nothing, so it costs a Scan & Update at most one deadline, and
   a notice names it. A plain scan, and the scans the folder watcher starts, never ask for
   those files, and no scan reads a file marked `no_media` again. A marker written before
   the two were told apart says `unreadable`, which may stand for either, so it reads as
   `timed_out`, and the next Scan & Update reads each such file once more and stores a marker
   that says which. A deadline met while the folder did not answer is the share's,
   and the file is read again once the folder answers. A failure of the tool or of the run
   writes nothing, so the next scan reads the file again. On Windows a file another program
   holds open without sharing reads, such as a copy still running, is not read and writes
   nothing, so each scan pays one failed open for it until the program closes it. A file
   under a path the same scan found lost is not read at all, and a share that stops answering
   during the pass is waited for within the scan's silent-share budget only; see "No wait
   without a limit" below. Either writes nothing, so the next scan that reaches the share reads
   the file, and a forced refresh leaves it with the media info it had. A file that is gone
   while its folder still answers was replaced or removed after the walk indexed it, which
   Sonarr and Radarr do during a long first scan. It is counted gone rather than failed and
   writes nothing, and its folder is walked again before the scan ends; see "A full scan takes
   in the folders that changed while it ran" below. A file whose folder is gone too counts as
   failed, because an unmounted share looks the same. So does a file under a folder the app's
   account cannot open, because it is there all the same, and the scan warns once for that folder.
   A video the scan noted for the New Subtitles page whose read failed is owed as a
   `subtitle-track-listing` row of the owed work ledger, and the gap fill that reads it later lists its
   subtitle tracks. The owed row adds no read: it is taken only for a file the gap fill reads
   anyway, so a video whose MediaInfo an earlier scan filled in is never read again for it.
2. The owed media manager reads, the `media-manager-read` rows of the ledger, which `syncOwedTitles()`
   reads in each media manager pass. The walk owes a title folder before it writes the file
   that changed it. A read retires the row once the service has answered for the title: it
   holds the title with a fresh stamp and lists every live media file of it that it can list, or
   a probe found it holds no such title or holds its item at another title. A file the service
   cannot list is one `MediaManagerUnlistedFileReason` names: the service lists no episode or
   track at its entry, another listed file holds its entry or, for a movie, the movie, or another
   folder of the album holds the track Lidarr lists, or the scan placed the file at no episode or
   track at all. A series' file whose name holds an air date sits at none too, and the service can list it, so
   its title stays owed, and the read that finds it listed puts it on its episode. The read that retires a title for such files
   logs the title with its reasons, and its detail panel shows them, read live. A read the service
   answered without that counts in `reads` and holds
   the row back until `next_read_at`, by the wait `MEDIAMANAGER_OWED_READ_DELAYS_HOURS` names for
   that read: an hour after the scan's own read and a day after the next. The read after the last
   wait drops the row, three reads over about 25 hours, and the title settles as not listed by its
   media manager, which its detail panel says. [Get Recent Changes from Managers and Servers](../site/content/manual/system-tasks/get-recent-changes-from-managers-and-servers.md)
   works the due rows every 15 minutes, so a read falls due on time rather than at the next scan.
   A change the media manager later reports for a settled title, a trigger receipt or a history
   entry, reopens it for one read through `MediaManagerOwedReadRepository::reopen()`. A read the
   service did not answer counts nothing: an outage, a failed write, or a failed fetch of the
   title's files or of its Lidarr bucket. A folder no media manager covers is dropped, because no
   pass can read it. Runtime migration R49 owed, once, every title with a live file and no probe
   row whose satellite row is missing or incomplete, which is the set the directory sweep it
   replaced read.

A file the user excluded from enrichment leaves sweep 1's predicate rather than only its
work. The Tier-B rules on Settings, Scanning, which index a file and never enrich it, name
files that are never probed, so they write neither a mediainfo row nor an unreadable marker
and would answer `getLiveMediaFileIdsWithoutMediaInfo()` identically on every scan. Filtering
the returned IDs would suppress the probe and keep the candidacy, which is this document's
failure mode. The exclusion is therefore part of the query, as
`lower(file_extension) NOT IN (…)` and `lower(file_path) NOT GLOB …`. That is also why the
settings field takes a glob rather than a regex, because SQLite has `GLOB` and no regex, so
one written rule is enforceable on both sides.

The same holds with the polarity flipped for Tier B's only-list, "Only these extensions". A
file outside it is never probed either, so it carries a third clause,
`lower(file_extension) IN (…)`. Any further narrowing of what gets enriched owes this query
a clause, because suppressing the work without suppressing the candidacy is the failure
whichever direction the rule is written in. See
[`LIBRARY_EXCLUSIONS.md`](./LIBRARY_EXCLUSIONS.md).

The owed reads have to exist because a scan interrupted before its media manager phases leaves
its changes unread, whether it was canceled from the UI, OOM-killed, or lost to a host reboot.
The next plain scan discovers no changes, so the ledger is empty and those titles are never
revisited, and the columns stay blank until someone runs a [Scan & Update](../site/content/manual/system-tasks/scan-update.md).
Users cancel scans without knowing that, and an unrecoverable state reachable by pressing
Cancel is a bug rather than a policy. The record is written before the work it stands for, so
it also covers a title that already held a satellite or absence row when its file changed, which
a sweep of never-probed titles under the scanned directories missed. Each media manager the
next scan of every library asks reads its owed titles whatever folders that scan walks, or none,
and a scan over selected paths reads only the owed titles in its paths. See
[A scan asks only the media managers its folders are assigned to](#a-scan-asks-only-the-media-managers-its-folders-are-assigned-to).

An absence row is written, and an owed read retired, only when the service answered. Writing one
because Sonarr was unreachable marks the title as already asked and suppresses recovery
permanently, which is worse than the gap it was meant to close. `ServarrSyncService` therefore
writes probes and settles owed reads only inside the same fetch-failure bracket that guards
freshness stamps.

A Lidarr album is answered only when an artist was found for it, or when a probe that reached
every artist found no artist owning its folder. An album with neither is unplaced. It gets no
absence row, so its owed read backs off and the next due scan asks again, and the closing sentence
and the Status page count it. A placed album whose candidates' walks did not reach it gets a
second round over the other artists the cache names for its folder, probing first when some
artist with files holds no fresh answer. It is recorded as not in Lidarr only when every artist
with files was walked or probed within the TTL, and otherwise it holds no row and a later scan
asks again.

Lidarr keeps one album per release group, so one album's track files can sit in two folders.
The album row goes to the title that already holds it, else the one holding most of its track
files, else the first one reached. Every other title gets an absence row naming the holder in
`held_by_media_title_id`, which answers its owed read, and its detail panel names the holder's
folder.
A pass whose resolution was complete takes away the row an
earlier pass wrote for an album it leaves unplaced. The first production scan wrote one for
2,587 such albums, which kept them out of every later plain scan. A Scan & Update considers
every album, so it places, rules out, or reopens each of them.

## A changed file a media server has not listed is read again

The watch scan reads the media servers seconds after a change, before any of them has
rescanned, so a renamed or new file's row matches nothing on the server. Nothing changes
again, so no later plain scan would read that title, and the row stayed undecorated until a
[Scan & Update](../site/content/manual/system-tasks/scan-update.md).

`MediaServerOwedReads` keeps a `media-server-read` row of the ledger per file and server
for each changed file a server that covers it did not
list. A server covers a file when a library path that names it holds the file and one of its
library folders, read through `ConnectionRootFolders` and its path mappings, holds it too.
A server whose folders cannot be read covers by the library path alone. A plain scan's
media-server phases read each due title beside the ledger, on the connection whose row names
it and on no other. A due title of `plex_music` never joins `plex_main`'s scope, although both
are Plex. The waits are `SettingsRegistry::MEDIASERVER_OWED_READ_DELAYS_SECONDS`.

One scan settles every waiting row in one transaction against one clock reading, so the rows
it recorded share one due time per read count. The [Finish Media Server Reads](../site/content/manual/system-tasks/finish-media-server-reads.md) task covers
the titles due first, plus any due within
`SettingsRegistry::MEDIASERVER_OWED_READ_COALESCE_SECONDS` of them.
`FinishMediaServerReadsDuty` launches it when the last of those falls due, so no job waits
on a timer. It runs a plain scoped media-server pass for each connection with
due rows, over that connection's titles, respecting watermarks with no stale sweep. It does no disk walk, mediainfo, or Servarr
work. It settles the rows, and the duty launches the next read when it falls due. Every row
it reads is due by then. The rows one scan records cost at most one follow-up task per delay
step, three with the shipped waits of 1, 5, and 15 minutes. The window is 2 minutes, because the
folder watcher scans the episodes of a season a minute or two apart as they arrive, and each scan
records its own due time.

The reads stop at three because more of them brought a task of their own every few minutes for
each scan. On a production server on 2026-12-07, Library Scans #898 and #925 of one series, as its
episodes arrived, brought four Finish Media Server Reads within seven minutes, when each file had
six reads at 1, 2, 5, 15, 30, and 60 minutes. Plex had listed those files by the first read, and
Jellyfin and Emby had not by the second. From 15 minutes on, Get Recent Changes from Managers and
Servers reads each server's change feed, which names the file once the server holds it, and the
row then waits on its library's next scan, as below. A row an older build recorded that has had
its third read gets no fourth: `MediaServerOwedReadRepository::due()` and the follow-up's plan leave
it out, and the next settle of any read ties it to its library's scans through
`MediaServerOwedReadRepository::clockRowsPastTheirReads()`.

A connection the no-match check holds records no row and no due read joins its scope, because a server that
matches none of the app's paths cannot list the file however long it waits. Recording the
miss in `runtime.mediaserver_unmatched_syncs` ends that connection's rows. Its rows start again
after a read that matches a file clears the check.

A row whose title lies under no library path that names its connection ends at the next
settle. The pass reads each connection only under the paths that name it, so such a row
would wait out its reads with nothing read and end with a notice that the server never
listed the file. A path unchecked after its rows were recorded leaves rows like this.

Every media server connection records follow-up reads, and neither the dialog nor config.json
turns them off. `ReadableMediaServers::canRead()` states the eligibility table by Scan
Requests, folder monitoring, and change origin.

### A server that is not watching waits on its library's next scan

A server that neither watches its folders nor is asked to scan learns of a new file only when
it scans that library on its own schedule. A timed read an hour later finds nothing, so a miss
on such a server waits on the library instead of the clock. Scan Requests Off is the type
default, and production ran this way with no folder watch. Of 53 files its watch scans found
after the first scan, Jellyfin and Emby had not listed 33 and 34 on 2026-11-13, and no plain
scan read them again.

The row names the server library that holds the title, in `remote_library_id`, that
library's freshness mark when the row was written, in `library_mark`, and the server's scan
stamp, in `scan_mark`. One listing of the server's libraries reads them, through
`MediaServerSyncPipeline::libraryMarks()`. The mark is the stamp tuple the plain walk's
freshness gate compares: Plex's `updatedAt`, `scannedAt`, and `contentChangedAt`, and the
Jellyfin family's newest `DateCreated`, one request per library. The scan stamp is what moves
when the server scans its folders. Plex's is `scannedAt`. Jellyfin's and Emby's has three parts,
the end time of the last completed `RefreshLibrary` task in `/ScheduledTasks`, one request per
server, and the library's newest `DateCreated` and item count, one request per library, and a
move of any part both stamps give is a scan. The task's end moves when the server's scheduled
task that scans every library runs, or its Scan All Libraries button. A refresh of the one library
and the path scan Sonarr and Radarr ask for run no task, and on 2026-11-30 Jellyfin 10.11 and
Emby 4.9 showed no other sign of them, so those count when the scan listed something new or
dropped something, which is why Sonarr and Radarr ask for them. Such a scan that changes nothing
leaves no sign and counts no scan. A scan of another folder of the same library that changes it
counts too, which can end a row one scan early, and a later listing of the file forgets the
server's answer. A server that cannot list its libraries records the row with no library, and the
next listing places it.

A plain scan works the rows off before its media-server phases, through
`MediaServerOwedReads::due(libraryScans: true)`. Get Recent Changes from Managers and Servers
works them off too, after it reads what each service says changed, through
`MediaServerOwedReadRunner::runLibraryWaits()`, so a row learns of a server's scan at the first
such run after it, within 15 minutes on the seeded schedule, rather than at the next plain scan.
Either run first ends every row whose server now
lists the file or whose file is gone, which costs no request. It then lists the libraries of
each server that still holds rows, once per server. On a server whose feed this scan read up
to the present, a row joins that server's scope when the feed names its file's title, because
the feed names each item the server saved. On a server whose feed the scan did not read up to
the present, or that has no feed, a row whose library's mark has moved joins the scope as a due
timed read does, because an added entry or a metadata edit can carry the file. The read lists
the file and ends the row. Otherwise the row waits from the new
mark, and it counts one scan only when its scan stamp moved too: both stamps are known and
differ. `SettingsRegistry::MEDIASERVER_OWED_READ_LIBRARY_SCANS`, two, is the server's
answer: the row ends with a notice, and `runtime.mediaserver_title_absences` records that the
server does not hold the title. Two, because a scan can start before a copy finishes.

The name matcher, `MetadataProviderMatchReadiness`, takes that record as the media server's
answer, so a title the server will not list is searched by name rather than held for the
server's IDs. Once a read lists the title, the next plain scan forgets the record.

A mark or stamp the server could not give, such as a failed Jellyfin probe, is never a scan,
and a row that had none takes the first the server gives. A row whose server could not say
whether a lookup answered it stays as it was. A row ends without a read when its connection
stops reading, when its title lies under no path that names the connection, or when its library
no longer holds the title. The follow-up task never reads these rows, because no clock says
when they fall due.

A file still unlisted after the third timed read waits the same way. Its row keeps its file and
takes the library and its marks at that settle, so a server that watches its folders but missed
a file reads it after its next library scan rather than giving it up 21 minutes after the scan.
A server that could not list its libraries at that settle ties the row to no library, for the
next listing to place.

A library is filled for the first time on a server until a scan settles it with that server.
`runtime.mediaserver_library_fills` records each library and server a scan settled. A library
with no row for a server is a first fill on that server, whatever the scan changed of it, so a
first scan that died before its settle leaves the scan that walks it to the end filling it for
the first time again, as [A first scan cut off after its walk began](#a-first-scan-cut-off-after-its-walk-began)
says, and a server added later fills it for the first time at its next plain scan. The R52
upgrade, and a fresh `runtime.db`, record each library and server where the server holds a
title of the library.
There a server that lists any file of the library has scanned its folders, so a file it left out
is its answer, records no row of either kind and records the server's answer for its title,
unless the file reached the folder after that scan. A server that lists none of them has not scanned them, as on a Plex section made over an
empty folder, and its misses wait. The next plain scan, one that finds nothing new, still reads
a waiting title once its library has moved, so a provider pass of the same scan fetches a title
the providers owed for want of the server's IDs.

`MediaServerSyncAdapter::libraryScannedThrough()` says when the server last looked at every file
of a library, and a left-out file whose mtime is newer waits. The time is the one the library's
last complete walk stored in `mediaserver_libraries`, not the one the server gives at the settle.
On a server no timed read confirms, such a file waits on the mark of that stored state, the
`walked_mark` of `libraryMarks()`, where any other miss waits on the library's mark now. A server
scan since the walk can list the file already, and its mark has then moved past the walk's, so
the next settle reads the file. Waiting on the mark at the settle waited for the server's scan
after that one, about a day on a nightly scan. The stored rows say what that walk listed, and a
first scan runs for hours across the servers' nightly scans. The server's time at the settle
took a file the server found after the walk as one it left out: on the third purge's database,
15 new episodes on Jellyfin and 14 on Emby, such as Chicago Fire S15E07. Plex gives its section's `scannedAt`, when its last full scan started. A scan of one folder
leaves `scannedAt` alone, so Plex lists files newer than it, and a file older than it is one the
full scan passed. `updatedAt` also moves on a metadata edit and `contentChangedAt` is a counter,
so neither is used. Jellyfin and Emby give the newest entry's `DateCreated`. They take it from the
file's own mtime: of the files of the last 30 days Jellyfin lists on a copy of a large library,
99.7% carry a `DateCreated` within two seconds of their mtime, and Emby matches 97.9%. A file older than
the newest one the server holds was in the folder when the server added that one.
`DateLastSaved` moves on any metadata save, so it is not used.

The two clocks compare. Jellyfin's and Emby's time is the file's own mtime, so there is no second
clock. Plex's `scannedAt` is Plex's clock and the mtime is the writer's, which agree on a host
synced by NTP. A file system that stores local time can slip a whole hour, so a file waits when
its mtime is newer than the scan time less
`SettingsRegistry::MEDIASERVER_FIRST_FILL_CLOCK_MARGIN_SECONDS`, an hour, which errs toward a
read. The mtime is when the file was written, not when it reached the folder, so a file moved in
with an old mtime after the server's last scan is taken as answered, unless the server holds its
title. The change time would catch every such file, but `chown` or `chmod` rewrites it across a
library, as when an install hands the media to a new service account. That would make every file
look new and bring back the rows below.

A server that holds a file's title and lists none of the title's live files holds the title at
another folder, as after a folder rename that keeps the files' mtimes. Such a file waits for the
server's next scan, as the file of a new title does, rather than for Scan & Update. On the
second purge's database three titles of 37 files were held that way with nothing waiting. A
server can also link the title only after it answered, through a provider ID, as Jellyfin and
Emby did for three titles a scan renamed. At the next plain scan, before the answer is forgotten,
`MediaServerTitleAbsenceRepository::relinkedTitleFiles()` names each title a server linked after
its answer while listing none of its files, and those files wait the same way. A link older than
the answer was the one the answer was given with, so it records nothing again.

A server that gives no scan time keeps the rule that a file it left out records no row. That is
a Plex section with no `scannedAt`, which has never been scanned in full, a Jellyfin or Emby
library whose probe found no entry, and any other adapter type. A server that cannot list its
libraries, or a Jellyfin or Emby library whose probe failed, has not answered. Its first-fill
file waits with no library, and the next listing decides it as this paragraph would have.

### A first fill walks the library

A plain scan reads a title no media server has answered for by searching for it by name and then
reading what the search finds by its ID, two requests for each title. A first fill of a whole
library asks about every title in it, so `MediaServerSyncPipeline::libraryWalksThatCostLess()`
prices each server library that holds one of those titles on its own: the searches for its titles
against a walk of the library, at the costs `ConnectionScopeCosts` measured for the server type.
A library no read stored a size for, as on a first fill, is priced by the files Tabularr indexes
in its folders, which the scan has just indexed. Each library that costs less to walk is walked
in place of the searches for its titles, and the walk stores its row in `mediaserver_libraries`,
as Scan & Update does, so the next plain scan reads the library's count and change feed against
that row and walks no library in full. A library that costs more to walk, such as one whose size
is stored and which gains a few titles, keeps the searches, and a scan over selected paths
searches whatever the price, because it never walks. Searches that would pass half of
`SettingsRegistry::MEDIASERVER_MAX_TARGETED_ITEMS` walk every library that holds a title, as
before.

The unlisted-file check after the reads asks each server about every file it is owed for a
library it has not settled, beside the scan's changed files, so a catch-up scan's check asks about
every file such a library holds. The progress bar counts those files before the scan's first
write, through `MediaServerLibraryFills::owedFileCounts()`, which reads the libraries
`unsettledScopePaths()` reads, and prices each at
`UnlistedFileStep::OWED_FILE_COST_MICROSECONDS`. A repeat scan of settled libraries
owes none of them, and its check is priced by its servers and its changed files alone.

On lab guest 692 on 2026-12-01, the first Library Scan of a new data root over 3,827 files asked
Jellyfin 106 requests, Emby 81, and Plex 102, where searching for each title by name asks 433,
406, and 610, the last in 314 seconds of Plex time, and it stored three library rows for each
server. The second plain scan then asked Jellyfin 3 requests, Emby 2, and Plex 42 count checks,
and walked no library in full, where after a first fill that searched it walked two Jellyfin TV
libraries in full. This pricing covers movie and series libraries alone, and a music library
keeps its own pass, which reads the albums of each artist folder.

### A scan that dies owes the next scan its files

The walk opens a settled library's fill records, one per server, before its first write into
that library, through `MediaServerLibraryFills::openLibraryOf()`, as it owes a media manager
read of a title before writing to it, and the scan closes the records of the servers it read at
its settle. The library is the one whose
path holds the file, by the rule the file insert stamps `library_id` with (`LibraryOfPathSql`).
A scan killed or canceled anywhere after a write leaves that library's record open and every
library it did not write into closed. A row an earlier scan left open keeps its time, so a later
walk does not hide it. The next scan whose paths hold the whole library, a scan of every library
among them, reads, for each server, the libraries it serves with no record or a
record an earlier scan left open, through `MediaServerLibraryFills::open()`, and owes that
server each live file such a library added since the server last settled it, unless the library's
first scan was cut off and this scan's walk does not finish it, which
[A first scan cut off after its walk began](#a-first-scan-cut-off-after-its-walk-began) describes. A rename, a move, and a changed file
each give the file a new row, so they are owed as added files are. A library with no record
owes every live file, so its roots join that server's scope in that scan and no other server's.
A library left open joins it by the title folders of its owed files, so a scan canceled after writing a few
files costs the next scan a read of those titles, and each server's scope dispatch still walks
the library when fetching the titles costs more. The owed files are settled with the scan's own
changed files. A library the scan's own walk opened was settled before it and owes nothing
beyond the scan's changes, so a file an app operation added since does not send the scan to
read the whole library. A library left open whose files are all settled is closed at the
settle, so it is not read again. A library whose only such files are the ones this scan changed
costs one pass of `idx_media_files_library_live` and no read beyond the scan's own. A walk that
writes nothing opens nothing, and a dry run's settle closes nothing. A run that reads the media
servers with no unlisted phase, as Get Latest from Plex does, still settles the timed and library
rows it took, and records no miss.

A large library's plain scan of 2026-11-17, job 18, was canceled about 4 s in, after its walk had
added 20 episode files under 9 titles of one library. With the library's root in scope, the next
plain scan's dispatch found about 1,080 titles there and walked it on Plex, Jellyfin, and Emby,
699 of its 824 s. By the title folders, the same dispatch fetches the 9 titles by ID.

A relink that takes a file to another item writes the pair of items down as an
`title-handover` row of the ledger in the transaction that moves the file, so a scan killed after its
relinks and before the hand-over of an emptied title's matches leaves the hand-over to the next
scan, which works it before its connections read. A walk of the folders that changed during the
scan writes its relinks down too, and the scan hands them over once the walk returns.

A relinked or restored file keeps its row and its `created_at`, so a scan killed after
relinking or restoring it does not owe it the media servers. Its path did not change, so a server
that listed the file before still lists it. Owing one would take a record per file, since
`media_files` holds no column that moves on a relink or a restore: 25 µs per file written before
its write, about 1.6 s for a title depth fix that relinks the largest library of the copy, and one check of
0.006 ms on a scan with nothing owed. The next scan that changes the title, or Scan & Update,
reads it.

On the copy of a large library's database, 138,000 files, waiting on every miss of a first scan
recorded 4,800 rows, nearly all old files Jellyfin and Emby never list. The first fill records
257 rows in 237 titles instead: Plex 34, Jellyfin 111, and Emby 112, the files newer than each
library's last scan. It lists each server's libraries once and probes 32 Jellyfin and Emby
libraries. Reading which files each server lists, and their libraries, costs that first scan about
7 s of database time.

Measured on a copy of a large library's database on 2026-11-15, 138,000 live files in ten
libraries, from PHP. Finding the libraries a scan owes reads 0.01 ms when every library is
settled, and the R48 seed takes 0.5 ms. The walk's first write into a library opens its record
in 0.13 ms, resolving the library from the file's path, measured on the copy of 2026-11-17, and
the settle closes ten libraries in 0.13 ms. A walk that writes nothing opens nothing, so a plain
scan with nothing owed still costs that one 0.01 ms read. On the same copy, reading the title
folders a library left open owes takes 0.15 ms for job 18's 9 titles, and about 0.08 s for the worst
case of every title of that library.
Finding the libraries of 500 changed files takes 1.8 ms. A first scan of that library streams
every file once to see that it changed them all, about 11 ms. Recovering
after that scan died reads its file IDs, about 9 ms and 12 MB, and recovering a plain scan
that added 500 files reads 0.1 ms. Forgetting the answers of listed titles reads 0.04 ms for 50
records, and about 0.09 s for the worst case of every title of that library on four servers. The
Jellyfin and Emby scan stamp is one `/ScheduledTasks` request per server per listing, 2 ms
against the lab guest.

The cost is one indexed probe of an empty partial index on a scan with no such row. A scan with
rows pays one library listing per server holding them, plus one Jellyfin or Emby probe per
library holding a waiting title, and reads a title only once its library has moved. On the copy,
the 119 files of the last day leave 239 rows in 219 titles on four servers: recording them takes
58 ms, each plain scan before a library moves 41 to 53 ms, and the scan after the move 39 ms
plus 13 ms to settle.

`LibraryChangeBroadcaster` records app-origin reads after an operation asks the servers to
scan its changed files. The operation supplies the completed file paths separately from
the folders its scan requests name. A moved folder can contain unchanged files, and task
output can share a title with files the task left alone.

App operations write their file rows before a later scan, so those files can take the scan's
fast path and never enter its changed-file ledger. The app boundary therefore records their
reads directly. `ScanEnrichmentRunner` records discovery-origin reads from its ledger.
Each pending row retains its origin through queueing and settlement. A later app change can
upgrade a discovery row without restarting its read count or due time.

`MediaServerNotifier::afterScanLedger()` sends Created for destination title folders and
Deleted for move-source title folders to connections set to All Changes. It sends Deleted for the
title folder of each file the scan found gone and marked missing, `ScanState::getGoneFiles()`, too, once
per title and under the same cap, and a file gone from a library's own folder reaches the server as
that folder's one library scan at the run's end, as a file the scan found new there does. `ScanState` keeps
source folders separately, each with the title folders its files went to, so they never widen the
changed-title ledger. Plex is asked about a source folder only in a library none of those folders
is in, and Jellyfin and Emby are told of every one, with a library scan of the folder where the
server holds its title, other than a Jellyfin movie, and the folder is still there, and otherwise with the one library scan of the
whole library that the scan sends at its end, because they reach such a folder only through their
whole library. Both sets count toward the
notification storm cap, which each server counts over the folders of every connection to it, and dry
runs send nothing. A title folder that is a server library's own folder reaches that library through
the one library scan of that folder that the run sends at its end, by this and by the follow-up read
below, and every other library of the server that holds the title reads it as any title's folder, as
MEDIA_SERVERS.md "No request reads a whole library" says.
A title whose only changed files are NFO files or images, `ScanState::sidecarOnlyTitlePaths()`,
takes no room under the cap, and neither does a source folder whose only files that left are NFO
files or images, because `ScanState::noteTitleMove()` keeps the kind of each moved file. Jellyfin and Emby give it a cap of its own, past which it is left
out, and Plex is never asked about it, because a Plex scan reads no NFO file or image.

Running follow-ups show their servers, file and title counts, first title folder, and read
number. A file the last timed read did not list waits on its library's next scan, see
[A server that is not watching waits on its library's next scan](#a-server-that-is-not-watching-waits-on-its-librarys-next-scan).
A file on a server that cannot list its libraries waits with no library, for the next listing
to place. A file no library holds ends with one notice per title and connection, including the
number of files that server did not list, and records the server's answer.

A read counts only when it read every page of its connection. `MediaServerOwedReads::settle()`
takes the connections whose pass read in full, from `readKeysOf()`, and a row of any other
connection did not get its read. Such a timed row keeps its read count and is due again after
its own age, between one minute and an hour, and its detail says `unanswered` until a read answers, so an
Episode Matching card says Not read yet for that server meanwhile. Any pass that reads the title or its
whole library in full is such an answer. A library row stays as it was. An outage therefore spends none
of a file's reads.

Every row ends by `SettingsRegistry::MEDIASERVER_OWED_READ_MAX_AGE_DAYS`, 14 days from when
it was recorded, whatever its server does. An aged row ends with one notice per title and
connection and records the server's answer, so a server that never scans or never answers
costs a bounded number of reads and leaves the title to the name matcher. For a renamed file of a
series the server showed before, the row goes on as `media-server-unanswered`, which plans no read.

The server has seen the file when its record of the title lists that file's path, which is
the only evidence Plex, Jellyfin, and Emby all give. A read that lists it writes the file's
`mediaserver_files` row, and that row ends the wait. A walk of a library passes the same
freshness gate as any plain walk, so a section whose watermark has not moved since the last
walk is not read again until the server rescans it.

A server that holds a title and lists none of its waiting files is asked once to scan the
title folder. After a read, `MediaServerOwedReadRepository::titlesListingNoWaitingFile()`
finds each title for which the connection wrote a `mediaserver_titles` row at or after the
read began, while it holds no `mediaserver_files` row for any of the title's waiting files.
A satellite row carries the time of the pass that wrote it, so that row is an item the
server holds now, found by this read. The row counts when it is linked to the title or
carries one of the title's tvdb, tmdb, or imdb IDs. A series item with no episodes is linked
by provider ID, and after a move that ID first names the title the files left, which keeps
its identity. That connection alone receives one `Modified` request naming the title folder, or
for a Jellyfin movie, which Jellyfin reaches only through its whole library, the one library scan of
that library at the end of the read, through `MediaServerNotifier::rescanTitlesFor()`, the connection's path mappings, its
request pacing, and its Scan Requests choice. The title's rows record the request in
`rescan_asked_at`, so the title is asked once while any of its rows waits, and a file
recorded later for the same title waits without a second request. A title that lists some
of its waiting files is being filled and sends nothing. A row on its last read sends
nothing, because no read follows to see the result. The rule runs at every settle, so a
plain scan that reads due titles applies it as the follow-up task does.

The request counts as one of the app's changes. Off sends nothing, and Tabularr's Changes
and All Changes both send it. The change behind a pending row may have come from outside
the app, but the request answers what the app's own read found on the server, a title with
none of its files, rather than repeating that change. The requests of one read are a run of their
own, so more title folders than the storm cap become one library scan of the whole library, as a
task's run does.

A server that does not hold the title at all is asked once too, from the title's second read
on, through `MediaServerOwedReadRepository::titlesTheServerDoesNotHold()`, which finds each
title for which the read wrote no `mediaserver_titles` row, by the title or by its IDs, and
lists none of its waiting files. A scan asks each server to scan its changed folders only as
it ends, so a scan stopped before its end by a restart or by Stop never sends that request,
and the scan after it finds the files already indexed and sends none either. A server that
does not watch its folders would then list the files only after its own next library scan,
which Plex runs only when a person turns it on. On lab guest 785 on 2026-12-03 a new movie and
a new album waited through every timed read for that reason. The first read is left out,
because a scan that ended sent its own request a minute before it. This request goes only
where that scan's request would have gone: under All Changes for every row, and under
Tabularr's Changes for the rows of Tabularr's own changes. More such titles on one connection
than the storm cap of `SettingsRegistry::MEDIA_SERVER_NOTIFY_STORM_CAP` send nothing, as a
scan that changed that many folders leaves them to the server's own scanner.

The rule covers every media server type rather than Jellyfin alone. Jellyfin applies a
request for a folder it does not know to the nearest item it does, so a new series folder
refreshes the library root, which creates the series with no episodes. Plex and Emby listed
every episode of the same move on their own, so they rarely meet the rule, and a request for
a folder they already hold costs them one folder scan.

A title folder that is gone is not asked about, because its files went somewhere the app has not
seen yet. Plex would remove the title and add it again at the new folder.

It is legal on the scan path for the reason the two sweeps above are. Its work retires its
own rows: a listed file, a file no longer live, or the server's second library scan without
the file ends the row, so the table drains. A plain scan with nothing pending pays two indexed
reads of an empty table and sends no request.

Three read paths bound this work on a plain pass:

- Unresolved movies and series are located by name search, in batches of
  `SettingsRegistry::MEDIASERVER_MAX_LOCATED_TITLES`, 25, then proved by their mapped folder
  paths. One library listing serves each batch, and each title costs one search per
  overlapping library of its kind. The items a batch finds are fetched before the next batch
  is searched for, and the pass's caller is asked between two batches whether it may go on.
  The searches are priced first, each title as two fetched items, one for its search and one
  for the read of what the search finds. When they pass `MEDIASERVER_MAX_TARGETED_ITEMS`,
  which `MediaServerScopeCost::searchesPassTheCeiling()` answers, nothing is searched for and
  every library that holds a title's folder is walked. Otherwise each server library is priced
  on its own by `MediaServerScopeCost::walkCostsLess()`: a library whose walk, its files and the
  one fetched item that opens it, costs no more than searching for the titles whose folders it
  holds is walked, and only the titles in the other libraries are searched for. Before 2026-11-29 more than 25 titles were never searched
  for, so 60 replaced movies and 5 new series sent a Movies library and each TV library to a
  walk, which costs Jellyfin 5.9 ms a file.
  A title is searched for under the name Tabularr stores and shows for it, and only a title
  with no stored name under its folder's name, read the way a scan reads it, per
  `MediaServerTitleLocation::searchName()`. The search leaves out a trailing year and any
  `{tmdb-…}` or `[imdbid-…]` token. When that name finds no folder, the name before its first
  colon or spaced dash is searched next, and then each of the name's two longest words of at
  least three letters or digits, per `MediaServerTitleLocation::searchTerms()`. Jellyfin and
  Plex match a term as a substring of their own name, punctuation included, so a name read
  from a folder, which has lost the server's colons, slashes, and apostrophes, finds nothing
  until one of its words is searched on its own.
  On Emby, a title with a TMDB ID, stored or in its folder's `{tmdb-…}` token, is first asked
  for by that ID, with `AnyProviderIdEquals=Tmdb.<id>`, and a scan over selected paths adds its
  TheTVDB ID the same way, as `Tvdb.<id>`. An item the answer holds is placed only when its own
  provider IDs hold one of those and its path lies in the title's folder, as a name search's
  answer must. The names are searched only when that finds nothing, so a title whose
  name Emby stores another way than Tabularr, or whose name Tabularr read from a folder that
  holds an ID token, is found with one request. Jellyfin ignores the filter
  and answers with every item of the type, so Jellyfin is asked by name alone.
  Jellyfin and Emby use `searchTerm`, `Fields=Path,ProviderIds`, and `Limit=50`.
  Plex uses `title` and reads at most five show metadata records for their `Location` paths,
  the names nearest the search first.
  Movies use the folder of their file path, which Plex supplies in the listing's `Part`.
  An old folder or another title's folder proves nothing, whatever the name or provider ID.
  On Plex, candidates that all name the same folders are one title held more than once, in
  several libraries or as editions, and every one of them is located, so the targeted fetch
  writes a row in each library. Any other match of more than one candidate is ambiguous,
  locates nothing, and logs a notice. A full page of 50, or a spent metadata budget, proves the
  one folder it shows, and never an absence or the full set of several candidates.
- A targeted fetch whose stored remote ID names a gone item joins that same locate batch.
  Located items are fetched through the targeted path in this pass. An unlisted folder stays
  pending without a library walk or a match-miss verdict. A failed search counts as a failed
  page and leaves the owed read in place. A title missing its kind or its path, or with
  neither a name nor a folder name, is left out of the search alone and keeps the walk for
  itself, at its folder when it has one, and the titles beside it are still searched for. A title left out that has no path keeps the
  walk of the full scope, as the dispatch gives it. Force passes keep their existing fetch,
  walk, and sweep rules.
- A plain pass over a Plex music section reads the albums in scope by their Plex IDs rather than
  paging the section, through `PlexSyncService::readAlbumsById()`. Paging the section for one
  changed album reads every artist, album, and track, about 1,900 tracks in ten pages on the lab's
  library and a large music library in about 29 s. An album's ID is the one Plex's
  change feed gave for a changed track of it, its `parentRatingKey`, or else the one stored with
  its Plex row. The pass asks for the tracks of up to `SettingsRegistry::PLEX_ALBUMS_PER_REQUEST`
  albums at a time, `type=10&album.id=a,b,...`, and checks that the answer holds tracks of every
  album it asked for and of no other. A Plex that does not know the filter lists every track of
  the section, and an ID Plex no longer holds lists none, so either answer, an album with no ID
  yet, an album left out, or a page that fails sends the pass to the artist folders in scope, and
  the proof below holds for both reads.
- The artist folders in scope are read through `PlexSyncService::readScopedArtists()`. A scope
  naming the section root, or more artist folders than
  `SettingsRegistry::MEDIASERVER_MAX_SCOPED_MUSIC_ARTISTS`, walks the section. Plex is asked for
  the tracks under each folder's path, `type=10&file=`, and never for an artist named as the
  folder, because Plex files a folder under the artist its tags name: on the lab's Plex the
  folder `6ix9ine` belongs to the artist "Tekashi 6ix9ine", and a lookup by name left 4 of 35
  album folders of a first Library Scan without Plex rows until a Scan & Update. A folder Plex
  lists no track under is one it has not scanned yet. Plex reads a comma in the filter as "or",
  so a folder with a comma in its path is asked for by its longest part without one, and the
  pass keeps the tracks inside its scope. A Plex that does not know the filter
  lists every track of the section, and the pass reads every folder in scope from that one
  list.

Measured on 2026-10-16, a Scrubs name search returns two series on each server.
Jellyfin 10.11 takes about 150 ms, Emby 4.9 takes 40 to 70 ms, and Plex takes about 70 ms.
Each Plex show metadata request takes about 70 ms. The Matrix returns four movies on each
server, and Plex needs no metadata request to locate them.
Jellyfin ignores both `AnyProviderIdEquals=tvdb.465690` and `Path`, returning all 2,741 series.
Plex's `guid=tvdb://465690` returns zero, so neither adapter uses those filters.

Measured on the lab's Jellyfin 10.11.11 and Plex 1.43.3 on 2026-10-16, a search matches a
substring of the server's name. `24` and `Sanctuary` find their series, and `24 (2001)` and
`Sanctuary (2008)` find nothing, because neither server keeps a series year in its name.
`Star Trek - Picard` misses the server's `Star Trek: Picard`. A large library names 512
series with a year, as Sonarr does for `Scrubs (2026)`. Emby 4.9.5 matches words and finds
all of these, and it reports a `TotalRecordCount` of 0 beside an item it returns, so a full
page is told by its item count.

Measured on the lab's Jellyfin 10.11.11 and Emby 4.9.5 on 2026-11-29, over all 1,142 movie and
series folders, Jellyfin holds most titles under the provider's name, such as `13: The Musical`,
`9-1-1: Lone Star`, `1/1`, and `Angel's Egg`, while the folders say `13 The Musical`,
`9-1-1 - Lone Star`, `1 1`, and `Angels Egg`. Searched for under the names their folders give,
Jellyfin found 506 titles with the full name and the part before a colon or dash, and 1,128 when
the two longest words followed, for 1,833 searches against 1,160. The 14 it still did not find
are held under another title, such as `Catfish: The TV Show` for the folder `666 Park Avenue`, or
are names made only of digits whose punctuation the folder lost, such as `1201` for `12:01`. Emby
matches the start of each word and splits words at punctuation itself, so it found the same
titles under either name, but it finds nothing for a term that still holds the folder's
`(2018) {tmdb-413576}`. Emby answers `AnyProviderIdEquals=Tmdb.17803` with the one movie, and
Jellyfin ignores that filter.

Replayed on the same lab on 2026-10-16, a 38-episode series moved between the two TV roots and
a plain scan sent Created for the new folder and Deleted for the old. The scan read no
library. Plex and Emby listed every episode by the first follow-up read. Jellyfin refreshed
the library root, the nearest item it knew, which created the series with no episodes and
left it so for 16 minutes. One `Modified` request naming the series folder made Jellyfin
list all 38 episodes 60 seconds later, and the next follow-up read ended the owed reads.
That request is the one the rule above sends. Without it, Jellyfin's owed reads wait out
three timed reads and then its library's scans.

The same move replayed with the rule on 2026-10-16 ended at the second read. Jellyfin
recreated the series with no episodes 63 seconds after the scan. The first follow-up read
found it there, linked by tvdb ID to the title the files left, and sent one `Modified`
request for the new folder. Jellyfin refreshed that folder 60 seconds later, and the second
read, 3 minutes 18 seconds after the move, listed all 38 episodes on every server and ended
every owed read. No pass walked a library.

Measured on job 34454 on 2026-10-14, twelve moved files trigger walks of whole libraries on
Plex, Jellyfin, and Emby. Those walks take 2 min, 10.5 min, and 4.75 min.
Neither server listing the old HQ folder nor the 2001 series satisfies the moved title's path.
With remote monitoring off, that absence can persist for hours and each owed read remains a
bounded search.

### A first scan cut off after its walk began

A first scan that a restart or a cancel cuts off after its walk began leaves its libraries
holding files, a path whose first scan started and has not finished, and either no media server
record or a record its walk left open. The files its walk had not reached are not in the
database yet, and neither are the music tracks that a finished scan builds in its MediaInfo step,
so the servers' answers for them would have nothing to land on. `MediaServerLibraryFills::open()`
therefore leaves such a library's fill to the scan whose own walk reaches the end of each of those
paths, which are the roots `ScanStats::getFinishedWalkRoots()` names, the same roots the first
scan's stamp is written for. A scan whose walk does not finish them, such as a trigger scan of a
few folders, owes the servers none of the library's files, adds none of its paths to a server's
scope, and closes none of its records. It still reads its own changed files there on every
server, as any scan does, so a new item waits for nothing. The scan that walks those paths to
the end reads the library on each server once and closes the fill. A path whose first scan never
started holds no file a scan indexed, so it holds no fill back. The progress bar leaves the same
libraries out of its price for these reads, because `MediaServerLibraryFills::unsettledScopePaths()`
takes the folders the walk reads.

After a purge, a restart cut off a first scan after its walk had indexed about three
fifths of the files and before any music track existed. The next scan, a Sonarr trigger of 3
folders, took up the first fill of every library on four servers, with all their owed file reads, and
spent about 16 minutes reading Plex, Plex Music, Jellyfin, and Emby, and the full scan after it read Plex
and Plex Music again from the start, because the files and tracks those reads had missed were
there by then.

A path whose first scan started and whose folder then stays unreachable holds its library's fill
back only until a scan that covers the path cannot open its folder at the start or finds it gone
from disk, because `ScanStats::getRootsThatReleaseTheFill()` names those roots beside the roots
the walk finished. That scan reads the library on each server and closes the fill, so a share
that stays away no longer keeps the rest of the library unread on the servers, and the files the
folder holds once it is back are changed files that their own scan reads. A root lost partway
through the walk still holds the fill back, because the next scan walks it, and one that stays
away is then a root that scan could not open. The progress bar prices the same reads. The cost is
one read of the unfinished paths, a few dozen rows at most and none once every first scan has
finished, and one path comparison per such path and root.

### A scan reads what each media server says changed before it reads the server

At the start of each media server phase of a plain scan, a scan of selected paths, and Scan & Update, the scan reads one part of the change feed of each server it asks, through the code and the cursor that Get Recent Changes from Managers and Servers uses, so a change is acted on once, whichever reads it first. A title the feed names joins that server's scope, and the item IDs the feed gives replace a stored ID the server no longer holds, so the title needs no name search. A movie folder that holds two release files gets both IDs, because Jellyfin and Emby list it as two movie items. Get Recent Changes from Managers and Servers reads the titles it names in the same way, by the IDs its changes gave. A folder the feed names that Tabularr does not hold is queued for a scan, also when it lies under the scan's own folders, because the feed is read after the walk, so such a folder arrived after the walk passed it. The first read that lists the change queues the folder at once, a scan that keeps the cursor included, and records the change in the cursor under `ConnectionChangeCursor::QUEUED_SCANS`, so no later read of the same changes, a scan's or a run's of Get Recent Changes from Managers and Servers, queues the folder again. Scans that read the same changes in a row, while a server does not answer for their titles or while the changes name a title outside their folders, therefore never queue one another, and a new folder never waits for a later read. A read asks the stored cursor whether an earlier read queued the folder at the moment it is about to queue, because a scan and a run can read the same server at once and the other read may have queued and taken in the same changes since this read began, so the cursor counts both the changes it records as queued and those a read took in. A change the server makes again to the same item carries a new key, so it queues the folder once more. The read that takes the changes drops them from the record when it saves the cursor. Each save of the cursor, the record of a queued folder, the cursor a read moves on, and the count of reads that ran out of time, reads the stored cursor and writes it back in one write transaction that `BEGIN IMMEDIATE` opens, through `ConnectionChangeCursorRepository::change()`, so another read's save waits for it and then adds to what it wrote, rather than being written over. A server that gives a scan's read or a run's read no answer, or that the connection monitor holds unavailable, is owed a read under the owed work ledger's reason `recent-changes-read` (`OwedRecentChangesReads`), because a change it did not list may name a new folder that no scan reads until a read comes. When the connection monitor's own check next sees the server answer, `OwedRecentChangesReadLauncher` starts one run of Get Recent Changes from Managers and Servers for that server alone, through the task's `only_connection` option, also while the task's schedule is off, and a read that saves the server's cursor settles the debt. The run sends the reads of recent changes a run sends and nothing else: no library scan and no metadata refresh. A server that answered with something Tabularr could not use is owed nothing, because the monitor sees it answer at once and a run every five minutes would read it no better. The scan a scan queues carries every item ID the feed gave the folder, as one Get Recent Changes from Managers and Servers queues does, so it fetches the folder's title by them, because the scan that queued it took the change and a search by the folder name finds nothing when the server names the title otherwise. A scan that runs its sources in lanes reads the feeds while the lanes run, and the progress line says "reading what the server says changed" in each server's part until its read answers. The read stops after about 30 seconds. When it stops before it reaches the present, or the server says it saved most of its items again, the scan concludes nothing from the feed and reads the server as the rest of this contract says. A feed read up to the present also tells the scan what the server does not hold yet, as the next section says.

### A file the feed does not name is not on the server yet

A server saves an item when it scans the item's file, and its change feed names every item it saved since the cursor, so a new file whose title the feed did not name is a file the server has not scanned yet. A server cannot list a folder the moment Sonarr's trigger fires, because it has not scanned it yet, and no walk of its library can find what it has not scanned. On a server whose feed the scan read up to the present, such a file therefore does not send a library to a walk, neither through the stamp gate's check for files Tabularr tracked since the library's last walk nor through the Jellyfin and Emby check that sends a filtered walk to the full walk. It waits as the reads in [A server that is not watching waits on its library's next scan](#a-server-that-is-not-watching-waits-on-its-librarys-next-scan) wait: the scan after the feed names its title reads it, and once the server's own scans have passed it without listing it, the Events page says so.

Three kinds of file still count, because the feed cannot speak for them: a file under a title the feed named, because the server saved something of that title; a file under a title the pass walks without having asked the server about it by its stored ID, by the ID the feed gave, or by a search for its name, such as a title with no movie or series kind, because the server may have held it long before Tabularr tracked it; and every file of a library the scan fills for the first time on that server, such as one whose library path was just added or newly names the server, or one whose first scan was cut off, because a first fill exists to find what the server held before. A file the server held long before Tabularr tracked it is found in those ways: a title that is new to Tabularr is searched for by its name, which asks the server whatever the file's age, and a library that is new to the server is read as a first fill.

Where the feed was not read up to the present, every check stays as the rest of this contract says: a feed read that stopped at its 30 seconds, a server that says it saved most of its items again, a server whose feed failed, a server with no feed, and a scan's lanes, which run beside the feed read and do not hear it. Get Recent Changes from Managers and Servers follows the same rule for each part it reads up to the present.

When a scan ends with files waiting for a server whose feed Tabularr reads, Get Recent Changes from Managers and Servers runs again about one minute and about five minutes after the scan ends, through its own code and cursor, so it reads the feeds and the titles they name and no whole library. A server often scans a new folder within a minute or two of Sonarr's trigger, so its files get their rows within minutes rather than at the next scan. A run is skipped when nothing waits any more, when a scan or the task is queued or at work, because that work reads the feeds itself, and when its time passed while it could not start, so a scan has at most these two, and a newer scan's runs replace an older one's. Each run shows in the Task Monitor with the scan and the files it is for.

## A changed file a media manager has not listed is read again, and under All Changes rescanned

Sonarr, Radarr, and Lidarr find a file renamed outside them only when they rescan its title,
and a watch scan reads them before that. `UnlistedFileRescans` therefore runs after the
scan's media-manager phases. It finds the changed live media files, of every primary media
extension and audio included, that have no `mediamanager_files` row in a title the media
manager holds by an ID. A file no rescan would list, by `MediaManagerUnlistedFileReason`, is left
out, so the title its read just retired stays retired.

Under every Scan Requests setting the title stays owed a read. Get Recent Changes from Managers and Servers or a later
plain scan reads it again an hour and a day later, a plain read that sends no command, so the
file gets its row once the media manager's own rescan or monitoring has it.

Only when that connection's Scan Requests is set to All Changes does the scan also ask for a
rescan. It asks once per read: a title is asked again only after a later read that still did
not list the file, and never after a rescan finished for it. It queues [Ask Connections to Rescan](../site/content/manual/connection-tasks/ask-connections-to-rescan.md) for those
titles, `SettingsRegistry::MEDIAMANAGER_UNLISTED_RESCAN_CAP` per run, chained until every such
title has been asked, rather than leaving the rest of a bulk discovery for a person to start by
hand. That task waits for the rescan command to finish and then reads the titles with a scoped
[Get Latest from Media Managers](../site/content/manual/system-tasks/get-latest-from-media-managers.md). Lidarr has no per-title rescan command, so `LidarrFolderRescan` rescans
the title's own folder instead, through the same `MediaManagerTitleRescan` port.

The run has Skip Files in Use on, so a title whose file is still arriving is held until the
file settles. Sonarr and Radarr move a title to another filesystem by copying it file by file,
and the scan that finds the copy reads it mid-write. On the lab on 2026-11-22, with no folder
watch, a rescan sent then left Radarr recording 277,299,200 bytes for a 3,150,202,004 byte film
five minutes after the move ended, until the next scan of the folder. A rescan during Sonarr's
copy made it drop the rows of the 5 episodes of 12 not copied yet, which Get Recent Changes from Managers and Servers
restored after the move. [FILE_USE.md](FILE_USE.md#where-the-check-runs) describes the hold,
which adds no work to the scan and ends 12 hours after the title was first held.

The scan never asks a media manager to rescan its whole library, however many titles it owes and
whatever share of the library they are, because Sonarr, Radarr, and Lidarr then rescan every title
they hold where a few changed. On lab guest 1377 on 2026-12-16, Radarr's `RescanMovie` with no movie
named rescanned all of its 1,048 movies, where one per title rescans only those asked. Only the
Rescan All item of a connection's menu on the Connections page, whose name says it covers the
whole library, sends that command. Every owed title goes to the chained runs, which hold a title whose file is in use, so the
scan reads neither the command queue nor any title's files in use before it queues them.

| Pass | Cost |
|---|---|
| Many unlisted titles of one connection | One run of Ask Connections to Rescan for each `MEDIAMANAGER_UNLISTED_RESCAN_CAP` titles, chained, each sending one rescan command per title and one read of the titles it rescanned. A rename of 8,900 titles outside Tabularr sends 8,900 commands in about 360 runs, and each command rescans only its title |
| One title's rescan command | About 1.06 s. Measured as one Sonarr `RescanSeries` command, posted to `/api/v3/command` and polled on `/api/v3/command/{id}`, against a test server of 18 series, for one series. A single sample on lab-sized media, not a load test; `LidarrFolderRescan` runs the same chained batching and was not timed separately, so this stands only as an order-of-magnitude figure for it too |

The completed command is the signal, rather than a guessed delay, so the file gets its row
once the media manager has it. A scan that changed no file sends no request. Under the other Scan
Requests settings the owed read finds the file once the media manager's own rescan lists it, and
a [Scan & Update](../site/content/manual/system-tasks/scan-update.md) reads it whenever it runs. Neither Scan & Update
nor Get Latest from Media Managers asks the media manager to rescan, because both read what it
already holds.

## Get Recent Changes from Managers and Servers reads what a service says changed

[Get Recent Changes from Managers and Servers](../site/content/manual/system-tasks/get-recent-changes-from-managers-and-servers.md) is a system
task outside the scan path. It asks each enabled media manager and media server what it changed
since the task last read it, and acts on each change it is told of. Its unit of work is the
service's own change record since a cursor, so its cost follows the changes and not the library,
and a run with no change costs one request per connection and writes nothing.

| Source | Change record | One quiet run costs |
|---|---|---|
| Sonarr, Radarr | `GET /api/v3/history/since?date=…`, every record at or after the date, unpaged | One request |
| Lidarr | `GET /api/v1/history/since?date=…` | One request |
| Plex | `GET /library/sections`, then for each section with a folder that a library path covers, `GET /library/sections/{key}/all?type=…&updatedAt>>=…` of its movies, episodes, or tracks, and for such a section whose `updatedAt` or `contentChangedAt` moved, `GET /library/sections/{key}/all?type=…&addedAt>>=…` too | Two requests and one for each such section |
| Jellyfin, Emby | `GET /Items?Recursive=true&MinDateLastSaved=…` of every movie, episode, and track, with `UserId=…` on Jellyfin and none on Emby, and the server's clock from its `Date` header | One request, Jellyfin's full-access user kept from the first |

A media manager answers its history since the cursor in one answer of no upper size, and the task
can ask it for nothing smaller, so `ServarrHistoryFeed` reads an answer of any length from the
response stream one record at a time, within
`SettingsRegistry::RECENT_CHANGES_CONNECTION_READ_LIMIT_SECONDS`. A read that fails keeps the
cursor, so a limit on the size would fail every later run the same way. On lab guest 628 on
2026-11-29, Sonarr 4 answered a day of 100,349 records as 135 MB in 90 seconds, and the read held
63 MB for the changes it kept. Sonarr 4 sends nothing until its whole answer is built, which for
that day took 75 of the 87 seconds on lab guest 637 on 2026-11-30, so the time limit can run out
before a single byte arrives.

A history that takes longer than that limit to arrive takes as long on every later run and grows
with every import, so it would hold the cursor for good. A read that ran out of time after the
manager was connected to fails with `TransferFailure::TimeLimit`, and the task counts it under the
key `ConnectionChangeCursor::TIMED_OUT_READS` of the cursor's state, which it takes out before the
adapter sees the state. The first such read keeps the cursor and says in the closing line that the
next run asks again. After `SettingsRegistry::RECENT_CHANGES_TIMED_OUT_READS_BEFORE_MOVE`, two, in a
row, the cursor is placed where a first read places it, an hour before the run, and the closing
line says that the earlier changes are left to the next library scan, which finds every file on
the disk without them. A read that arrives in time, or fails another way, ends the row.

Measured on the lab's Sonarr 4 and 5, Radarr 6 and 7, Lidarr 2, Plex 1.43.3, Jellyfin 10.11.11,
and Emby 4.9.5 on 2026-11-21. Plex's `updatedAt>>=` and `addedAt>>=` are strictly after the
moment. A new item Plex has matched counts in the first, because its `updatedAt` is when Plex
added it, but Plex gives an item it has not matched no `updatedAt`, which lab guest 622 showed on
2026-11-29 for every new file its Plex, cut off from its metadata service, listed. The read
therefore also asks a changed section for what Plex added since the moment and names each added
item that has no `updatedAt` after it, because otherwise a scan would count Plex's library scans
toward giving up a file that Plex lists. Each change names the rating key of its title, a movie's
own and an episode's `grandparentRatingKey`, as Jellyfin's and Emby's name their IDs. The read of Jellyfin sends the user because
Jellyfin applied `MinDateLastSaved` only with a user context when it was measured then. On
2026-11-28 Jellyfin 10.11.11 and Emby 4.9.5 both applied it to a recursive query with or without a
user and under a `ParentId`, which the count of saved items per library relies on. The read of Emby
and its counts send no user, because Emby shows a request that names a user only one of the items
that share a `PresentationUniqueKey`, so when two of them were saved since the moment, the read
for a user was given only one, which lab guest 616 showed on 2026-11-29 with two copies of a movie,
as MEDIA_SERVERS.md explains.

A quiet run over those six connections took 0.28 s and sent one request to each, and the
first real read sent Plex one listing per section to learn their stamps. At the seeded 15
minutes that is 96 runs and 576 requests a day. Each run still writes its job row.

### It decides what to read, and never that nothing changed

A change record can be trimmed, and a file copied in by hand is in no record. This task may only
decide what to read again from what a record names. It never concludes that a title the record
does not name is unchanged, so it settles nothing by absence, joins no sweep scope but the one
below, and retires no owed read except by reading it. The owed media manager reads stay the
safety net for a canceled or crashed scan, and a plain scan works them as before.

- A changed file in a title the library holds reads that title again from the connection that
  reported it. A media manager reads it through `syncChangedTitles()`, after `reopen()` owes it one
  more read, so a title settled as not listed is answered or settles again. A media server reads
  it in a plain scoped pass with no sweep, keyed to that connection alone, as
  [Finish Media Server Reads](../site/content/manual/system-tasks/finish-media-server-reads.md)
  does, except that the pass heeds no library watermark. Jellyfin and Emby stamp a library with
  its newest item, which an edit of an item already there leaves as it was, so a pass that walks
  the library for its changed titles, because a walk costs less than fetching them by ID, would
  otherwise skip it as unchanged and read none of them. A lab clone of Emby 4.9.5 measured that on
  2026-11-29, where a run that named 51 changed titles asked the library for its newest item
  and nothing more.
- A Jellyfin or Emby TV library whose count check fails is checked show by show, and the shows
  whose count differs are read again and lose their stale rows, as
  [A differing count reads only the shows that differ](#a-differing-count-reads-only-the-shows-that-differ)
  states. Any other Jellyfin or Emby library that such a pass walks in full because its count
  check failed is the one sweep this task makes, the same one a plain scan makes, which
  [A plain scan removes the stale rows of a library its count check walked in full](#a-plain-scan-removes-the-stale-rows-of-a-library-its-count-check-walked-in-full)
  states. The count check compares the items the server counts with the
  stored count and the items saved since, and it fails when the server removed items or saved
  old ones again, which sends the library to a full walk. When that full walk had no failed page
  and saw exactly as many distinct items as the server counts, the pass removes the rows of that library
  that the walk did not see, and records the new count, so the next run's filtered walk adds up
  again. Those rows are the server's own listing of its items rather than media identity, and the
  walk has just proved that it saw every item the server holds, so nothing it did not see can
  still be there. The exception exists because without it the stored count could never change,
  and every run walked the same libraries in full: on production, four TV libraries for 20 to 40
  minutes a run. A library the pass did not walk in full keeps every row, and a walk that
  saw fewer or more items than the server counts removes nothing. The same holds when the
  filtered listing is so long that the walk goes to the full walk at once, because that, too,
  means the stored count no longer anchors a filtered walk.
- A file the library holds no live row for, or still holds after the service removed it, queues a
  plain targeted scan of its title folder through the `ChangeScanQueue` port. The folders are added
  to the waiting plain scan, or queue one under the `recent-changes` trigger, and a running full
  scan takes them in as it takes in the watcher's. See
  [A full scan takes in the folders that changed while it ran](#a-full-scan-takes-in-the-folders-that-changed-while-it-ran).
  The scan carries every ID a media server's changes gave each folder, by connection, as the
  job option `feed_item_ids`, which a join adds to. This run takes the change, so the scan's own
  read of the server's feed names nothing, and the carried IDs join that connection's titles in
  `ScanChangeFeedStep` as the feed's own would: the title is fetched by them rather than searched
  for by the folder's name, which finds nothing when the server names the title otherwise, and
  the walk checks the folder's files. A media manager's IDs are its own and ride on no scan. A
  running scan does not take in a queued scan that carries IDs, because it has read its feeds
  already, so that scan runs after it.
  This is the change feed a network share has for changes made elsewhere, because the folder
  watcher sees only the changes this host makes through the mount.
- Each run reads the owed media manager reads that are due, which costs one indexed query when
  none is. With no usable media manager connection nothing reads them, so the run neither asks
  for them nor counts them in its closing sentence.
- Each run then works the media server reads that wait on a library's next scan, as
  [A server that is not watching waits on its library's next scan](#a-server-that-is-not-watching-waits-on-its-librarys-next-scan)
  says, so the notice that a server did not list a file comes within one run of the server's
  second scan, however that scan was started. It costs one indexed query when no read waits, and
  otherwise one listing of the libraries of each server a read waits on, with the requests of
  their scan stamps.

Reading a title a service answered for is a refresh by the questions in
[Am I allowed to add this?](#am-i-allowed-to-add-this), and it is allowed here because the
service names that title as changed and the cursor retires the change once it is read. A
change the task has acted on is never asked about again.

### The cursor

`runtime.connection_change_cursors` keeps one row per connection: `since`, the newest change taken
in, in the service's own clock as Unix seconds, the keys of the changes taken in inside the
overlap before it, and what the adapter keeps between reads, such as each Plex section's stamps
or the Jellyfin user. Each read reaches `RECENT_CHANGES_OVERLAP_SECONDS` before `since`, so a
change stamped earlier than it was committed, or a clock the app and the service disagree on,
is still read, and a key read twice inside the overlap counts once.

| Source | A change's key | `since` moves to |
|---|---|---|
| Sonarr, Radarr, Lidarr | The history record's ID, which rises with each record | The newest record's date |
| Plex | Rating key and `updatedAt`, or `addedAt` for an item with no `updatedAt` | The newest item's `updatedAt`, or its `addedAt` when it has no `updatedAt` |
| Jellyfin, Emby | Item ID and `Etag` | The server's `Date` when the read began |

A first read asks nothing, because the scans cover what came before, and places the cursor
`RECENT_CHANGES_FIRST_READ_LOOKBACK_SECONDS`, an hour, before the app's clock. Plex, Jellyfin,
and Emby are then read on their own clock, so a server whose clock runs up to an hour behind the
app's still has the changes it stamped in that gap read. A cursor moves only past changes that
were acted on. A connection that does not
answer, or a library lookup that fails, keeps its cursor, and so does a connection whose folders
the scan queue refused and a media server whose read of the changed titles failed a page, so the
next run reads the same changes again. A run queues the scans a part asks for as soon as it reads the
part, before it reads the part's titles, and records the changes that named those folders in the cursor,
under `ConnectionChangeCursor::QUEUED_SCANS`, so a run that keeps the cursor leaves no folder waiting, and
the next run, which reads the same changes again, queues none of those folders again. The record keeps a
change until a read takes it in and saves the cursor, and a read that saves the cursor keeps what another
read recorded since it began. Before it queues them, a run asks the database to take a write of the stored
cursor, through `ConnectionChangeCursorRepository::confirmWritable()`, because a record that cannot be
saved leaves the same folders to the next run and to each scan the run queued, which would queue them
again without end, so a run whose cursor the database refuses queues nothing. A run that is killed between
the queue and the record has queued the folders, and the next run queues them once more, so no folder is
lost. Every save of a cursor keeps what other reads recorded since it began, and a read that ran out of
time or failed saves only its count of reads that ran out of time on the stored cursor, so a run whose
request was in flight while a scan queued a folder and took in its change neither drops the scan's record
nor moves the cursor back from where the scan saved it. A media manager's failed read needs no such hold, because
the read it was owed first stays due.

A media server's feed names the server it read in the state, under `ConnectionChangeFeed::SERVER_STATE`:
Plex's machine identifier, and the ID of Jellyfin and Emby. A connection that answers as another
server than at its last read starts over as a first read, because the old server's clock and keys say
nothing of the new one. A cursor from before the server was named takes the server of its next read.

### A connection is read in parts

A server that saved most of its library again, as Jellyfin does after its own library scan,
answers with every item, 500 to a page. On 2026-11-27 the live Jellyfin answered each page in
time and every run read page after page until it was stopped, and because the cursor was saved
only when the whole run ended, the next run began at the first page again and the scans waited
behind it all day. A read therefore has three bounds, and each part it finishes is kept.

- A part holds at most `RECENT_CHANGES_READ_PART_CHANGES`, 5,000 changes. The run acts on the
  part, reading its titles again and then queueing its scans, and saves the connection's cursor before
  it reads the next part, so a run that stops, fails, or dies never reads a finished part again.
- A media server's part also ends between two pages once its changes name
  `RECENT_CHANGES_READ_PART_TITLES`, 1,000 title folders, which `ChangedTitles` counts through
  `ConnectionChangeQuery::took()`. One more page names at most 500 titles more, so a part stays
  under `MEDIASERVER_MAX_TARGETED_ITEMS`, 2,000, and its titles can be fetched by ID. On
  2026-11-28 a part of 5,000 Jellyfin changes named about 4,100 series, so the scope dispatch
  walked four whole libraries for 38 minutes. The dispatch still walks a library when its cost
  model prices the walk lower, as for 1,000 changed titles in a library of a few thousand files.
- One connection's reading stops at `RECENT_CHANGES_CONNECTION_READ_LIMIT_SECONDS`, 10 minutes.
  The limit is asked after each part, and from the second part of a run on also inside a media
  server's read of the part's titles through `MediaServerSyncRequest::$mayGoOn`, which the
  pipeline asks between two libraries of a walk and between two batches of a read by ID. A batch
  holds about `MEDIASERVER_TARGETED_STOP_BATCH_SECONDS`, 15 seconds, of items at the server's
  measured cost, so the read stops within about one batch of the limit. A part stopped inside its
  read of titles keeps its cursor, and its changes are not counted, so the next run reads that
  part again. The run keeps what it read, logs a notice that names the time the read took, says
  so on its row and in its closing sentence, and goes on to the next connection, so one slow
  server never leaves the others unread.
- The read of titles of a run's first part asks only the run's own time limit and Stop, so it
  finishes, its cursor is saved, and the connection's limit then ends the connection's read
  after it. A part names up to about 1,500 titles, and a read by ID costs about 0.38 seconds a
  title on Jellyfin, so a full part takes 380 to 570 seconds, and on a server 1.6 times slower
  than the lab a part the limit stopped would be read again from its first title by every run
  and never finish.
- The run's own time limit and a Stop are asked between two pages and inside the read of
  titles, and a part that was read and not acted on is read again by the next run.

A connection that was not read, or that its limit stopped, is named in the closing sentence with
a sentence of its own that says why and what the next run does, such as "The request for the
recent changes of Jellyfin failed, so the next run asks again from the same place." A read whose
pages failed says the server did not answer, as in "Lab Jellyfin did not answer 8 of the requests
for the 26 titles its recent changes name, so the next run reads those changes again." A run with a
connection that was not read ends Completed with errors, and so does a run in which a media server
did not answer some of the requests for the titles it read after the last connection, because
those titles were not marked read: its closing sentence says, for example, "Lab Jellyfin did not
answer 10 of the requests for the titles it read by themselves, so the next run reads those titles
again."

A part keeps the cursor's `since` and its seen keys, so the next part asks for the same changes,
and the feed's place moves on in the adapter's state. The part also adds the key and the stamp of
each change it took in to the cursor's `taken`, which the row stores in its state under
`ConnectionChangeCursor::TAKEN_IN_PARTS` and which no adapter sees. Each part keeps only the
changes inside the overlap before the newest of them, because no later read lists an older one
again. A change that `taken` holds counts as seen in the parts that follow, and the read that
finishes moves `since` to the newest change of all its parts and counts every one of them inside
the overlap before it as seen, because its last part holds only some of them. On lab guest 650 on
2026-12-01 a cursor built from the last part alone stayed for ten hours at a bulk add of 20,000
episodes, which Plex had added within ten minutes, past a new episode that the first part held,
and each read named the 316 shows of the earlier parts again with no seen key for them. A feed
that answers the moment its read covers, as Jellyfin and Emby do, moves `since` to that moment.
Jellyfin and Emby keep the index of the next item and the server's `Date` at the
first page of the read, which the whole read covers once it finishes, so an item saved while the
read went on falls inside the next read. Plex keeps the section, the index in it, and as
`resume_seen` the rating keys of the last 100 items the part was given, and a section the read
did not finish keeps the stamps of the last read, so the next read lists it again. A place kept
for another server is not used.

Plex lists a section's items updated since a moment by its own order, and an item Plex deletes
moves every later item one place earlier. Each page of a section after the first therefore asks
`RECENT_CHANGES_RESUME_MARGIN`, 100 items, before where the last one ended and skips the items
the last page gave, and the first page of a part that goes on in a section does the same with
the rating keys in `resume_seen`. When that page holds none of them, Plex deleted 100 items or
more before the place, as it does when a whole show is removed, so the read has lost its place
and starts the section again at its first item, which gives the items before the place once
more and passes over none. A place kept without `resume_seen` goes on without that check. A lab
clone measured the check on 2026-11-29, where two reads of Plex lost their place to 150
deletions before their second page, started the section again, and were given every changed item
still listed, 50 of them after the place.

Plex's stamps move with what a scan finds, a new or a deleted item, and not with an edit. An edit
of a movie's title or summary through Plex's API and a refresh of its metadata left the movie's
`updatedAt` and its section's `updatedAt` and `contentChangedAt` as they were, and an analysis of
the movie's file moved the movie's `updatedAt` and neither stamp of the section, measured on that
clone. The read therefore finds no edit made in Plex, and Scan & Update or Get Latest from All Plex
Libraries reads it.

Jellyfin and Emby list the saved items in `JellyfinFamilyApiClient::SAVED_ITEMS_ORDER`, the
series, album artist, album, season, episode, and name, so the changes of one series come
together and fall in one part or two parts that follow each other. Emby also takes `Id` last, so
two items with the same names keep their order. Jellyfin ignores `Id` and Emby answers HTTP 500
to a sort name it does not know, so only Emby is sent it. Each page after the first of a part
asks `RECENT_CHANGES_RESUME_MARGIN`, 100 items, before where the last one ended, and skips the
items the last page gave, because an item the server saves again during the read leaves its
place and moves every later item one place earlier. The last 100 IDs of a part are kept in the
state as `resume_seen`, so the next part's first page skips them too. When a page that starts 100
before the place holds none of the IDs the read was given last, on the next part's first page or on
a later page of the same read, the server deleted 100 items or more before the place, as it does
when a whole show is removed, so the read has lost its place and starts again at the first item of
the same moment, which gives the items before the place once more and passes over none. A lab
clone of Emby 4.9.5 measured it on 2026-11-29, where 150 deletions before a read's second page
made the read start again and be given all 561 changed items still listed, 50 of them after the
place. The state names the order
as `order`, and a place kept without it, which the unsorted listing gave, starts from the first
item of the same moment, because its index means nothing in the new order. While it reads, the row says
which connection it reads and how far it got, as "Reading the recent changes of Jellyfin,
connection 2 of 7: 2,500 of 19,600 changed items read.".

### A run walks a library at most once

A media server's part names up to about 1,500 titles, and the scope dispatch walks a library
when its cost model prices the walk lower than reading the part's titles by ID, as for 1,000
changed titles of a large movie library. A flood of changes larger than one part, as after
a person switches a Plex library to another metadata agent and Plex saves every movie again,
would otherwise walk the same library once for each part. On a production server on 2026-12-07
each run walked "Movies on Plex" for about 65 seconds 8 or 9 times, until its 10 minutes ran out,
while the cursor stayed where the flood began, so every run started there again.

A walk that read every page of a library with no failed page saw each item the library held
when its first page answered. A filtered walk of Jellyfin or Emby that read its whole listing
read every item the server saved since the last walk that covered the library began, and that walk
read every item saved before it, so it answered every change of the library up to its own start as
well (`MediaServerLibraryWalk::narrowedThroughItsStart()`). That holds for a filtered walk that
proved itself, for one that leaves items the server has not saved yet to the next run, because the
server lists such an item as changed only once it saves it, after the walk began, and for the check
of each show that follows a filtered walk whose count differs, because the filtered walk read every
saved item first, and an episode the server added or removed without saving it is no change the
server lists. The pipeline notes the folders on this
machine of a library either walk read through `MediaServerSyncStats::noteWalkedFolders()`, and
`RecentChangesSync::readAndAct()` keeps them for the rest of the run, each with the newest change
stamp the read had taken before the walk began. A later part of the same run then reads again
only the titles it names outside those libraries:

- A title in a walked library each of whose changes was stamped before that moment's second, or
  carries no stamp, is answered by the walk and is not read again. It counts among the titles the
  run read. A change with no stamp comes from Jellyfin or Emby, whose cursor moves no further than
  the server's clock at the read's first page, which came before the walk, so a change saved
  after it is listed again by the next read. Jellyfin and Emby key a change by the item's ID and
  etag, which every save of the item changes, so a walk that serves the run asks for each item's
  etag and keeps that key in `MediaServerSyncStats::readKeys()`. A change with no stamp is counted
  as seen when the walk kept its key, because the walk read the item as the change names it, and is
  otherwise not counted as seen, because the server saved the item after the walk passed it, or the
  walk kept no key for it, and the next read lists that key again. Counted as seen, such a change
  was passed over by every later read until the server saved the item once more. A run keeps at
  most `SettingsRegistry::MEDIASERVER_READ_KEYS_LIMIT` keys, about 20 MB, and a key past it leaves its
  change to the next run.
- A title in a walked library with a change stamped in that moment's second or after it is left
  to the next read, because a stamp counts whole seconds, so a change in that second may have
  been saved after the walk began and after the walk passed the item. Its later changes are not taken in, and the
  cursor's `since` moves no further than the walk's moment, which a part that is not finished keeps
  in the cursor's state under `ConnectionChangeCursor::WALKED_THROUGH`, so a run that stops before
  the read finishes keeps it too. The next read lists those changes again, and its own run walks
  the library once more if its cost model says so.
- A folder of a library the run does not hold queues its scan as any other part's does.

So the cursor moves past every change the walk answered, and the next run asks only for what the
server saved after the walk began. A walk that the run's limit or Stop ended, or that failed a
page, notes nothing and keeps the cursor, as any part's read of titles does, and so does a read of
the albums of some artists of a music library. Plex's check of each show never runs in this read,
because a library the changes name is read without its stamps, so Plex walks its sections whole, a
TV section included. The run's closing
sentence counts the titles each walk answered and those left to the next run.

On the lab on 2026-12-08, Jellyfin listed 60 movies of a library of 935 as saved since the cursor,
and the run read the library with a filtered walk that proved itself and read all 60 and no other
title, so the filtered walk answers every change up to its start.

On a fake Plex that listed every movie of a large library as changed at once, at 65 seconds a walk,
0.175 seconds a title read by ID, and 1.5 seconds a page of 500 changes, the run before this rule
walked the library 9 times in 612 seconds and kept the cursor at the flood's start for two runs,
and the run after it walked once in 132 seconds and moved the cursor past the flood. While Plex
went on saving 1.5 movies a second, runs walked 2 to 6 times in 138 to 410 seconds before, and
once in 74 to 84 seconds after.

### A server that saved most of what it holds is read by library

After its own full refresh, Jellyfin or Emby lists most of what it holds as saved again, and on
2026-11-28 the live Jellyfin was read in parts for 20 to 40 minutes in every run without catching
up. `JellyfinFamilyChangeFeed` therefore checks the first page of a read that starts afresh: when
that page's total is more than one page, one request with `Limit=0` counts what the server holds,
and when the saved items are more than half of it (`SavedLibraries::mostOf()`), one more count per
library, with `ParentId` and `MinDateLastSaved`, names the libraries that hold saved items. The
answer then holds no change and names those libraries in `ConnectionChangePage::$savedAgain`,
covering through the first page's moment.

The run reads each of those libraries that overlaps a library path, once, through the same scoped
pass that reads changed titles again, with the libraries' folders as its titles, keyed to that
connection alone. It does not respect the watermark, because a library saved again keeps its count
and newest item, and the pass may remove the rows of items a full walk proved gone, as
`sweepsAfterCountCheck` allows. A library most of which was saved again is walked in full at once,
and the others through their walk of the items saved since their last walk. The cursor then moves
to the first page's moment, and the state keeps that moment as `libraries_through`, from which the
next read asks at the earliest, because the overlap before the cursor would hold the whole resave
again while the libraries' read covered everything saved before it began. The answer comes only
when a read starts afresh, so the read of the libraries is always the run's first part, and like
the first part's read of titles it asks only the run's own time limit and Stop, not
`RECENT_CHANGES_CONNECTION_READ_LIMIT_SECONDS`, because a slow server walks a large library for
longer than 10 minutes, and a read that limit stopped would be started again by every run and never
finish. A read of the libraries that failed a page or that the run stopped keeps the cursor, so the
next run finds the same libraries again.

On lab guest 572 a real Jellyfin 10.11.11 and Emby 4.9.5 that saved all 2,200 items of the fixture
again were each read with one count, one count per library, a full walk of the TV library, and a
walk of the 200 saved movies, in 4 seconds, the run right after read no change, and the run after
one movie was saved again read that movie alone.

### When it runs

The seeded `recent-changes` schedule runs it every 15 minutes. `RecentChangesScheduleSkips`
skips a run while a scan level covers a whole library, because that scan reads the same
changes, and the cursors wait, so the next run reads every change the skipped one would have.
It also skips while no media manager or media server connection has a change feed. The task
conflicts with every scan-family task in `TaskRegistry`, because both read media manager titles
and settle their owed reads.

## A scan refreshes the planner statistics of a table it outgrew

A scan analyzes a `main` table that has grown far past its recorded row count, once when
reconcile ends and once after the media-manager and media-server passes. The statements that
follow then plan from real counts, which matters most on a first scan.
[PLANNER_STATISTICS.md](PLANNER_STATISTICS.md#inside-a-scan) states the thresholds and their
cost. This reads no file and fetches nothing, so it is neither a fill nor a sweep.

## A large scan builds the index of the file names once

The index of the file names, `fts5_search_file_names`, which the Media Table's Search box reads, is
written by three triggers on `media_files`, and a trigger writes it for each new file in that file's
own write. A scan whose walk adds more than `SettingsRegistry::SCAN_FILE_NAME_INDEX_ASIDE_FILES`
(20,000) new files drops the three triggers before its next write of new files, writes the rest of
its files without them, and when its walk ends rebuilds the index from `media_files` and creates the
triggers again, in one write transaction. A smaller scan keeps the triggers, because a rebuild reads
every file of the library. `FileNameIndexPause` decides and does both, and `ScannedFilePipeline`
calls it around its walk, so a scan that stops partway or fails still rebuilds when its walk returns.

A process that dies with the triggers dropped leaves the index short of the files written since, so
each walk and the background runner's start while no library scan runs look for the triggers first,
and either one that finds them missing rebuilds the index. An update stops a running scan, so the
schema sweep that ends an update, `CurrentSchema`, leaves the triggers of an index that has them
missing, because triggers made without the rebuild would keep that scan's files out of the index for
good once later files pass their IDs. A search reads the files the index does
not hold yet straight from `media_files`, those whose ID is higher than the last ID the index holds,
so a search during or after such a scan finds every file. This reads no file and asks no source, so
it is neither a fill nor a sweep.

## The title folder warning records two facts

A scan records what the title folder health item reads, and the item never calls a service or
walks a folder. [Title folder exceptions](#title-folder-exceptions) describes the warning.

| Fact | Written by | Cost |
|---|---|---|
| Each Sonarr, Radarr, and Lidarr connection's root folders | The Servarr pass, after its title loop | One `GET /rootfolder` per connection per `TITLE_FOLDER_ROOT_FOLDER_READ_SECONDS`, whatever the library size |
| One folder with an ID tag inside each title folder without one | The reconcile slow path, from the files it already handles | A string test per slow-path file, and one seek per recorded title folder to prune the ones left empty |

Neither widens a scan's scope. The root folder read follows the pass's own connections, and the
prune removes the rows it reads, so a folder that is gone stops being read.

## Title folder exceptions

A library path's Title Folders setting says how deep its titles sit. A folder directly under the
path can read differently, such as `Kids` holding shows directly under it or `Collections`
holding films one folder down. Each such folder is an entry of `title_folder_exceptions` on the
path in config.json, with the folder's name and its own `title_depth` counted from the folder.

```json
{
  "path": "/media/TV",
  "title_depth": 1,
  "title_folder_exceptions": [
    { "folder": "Kids", "title_depth": 1 },
    { "folder": "Collections", "title_depth": 2 }
  ]
}
```

- An exception is one folder name with no slash, so it can never point into another library
  path. Library paths still never nest, and the folder takes its connections, servers, access,
  and trash from the path that holds it.
- `ConfigNormalizer` refuses an empty name, a slash, or `..`, two entries for one folder and a
  depth outside 0 to `TitleFolderException::MAX_TITLE_DEPTH`. It drops an entry equal to the
  path's own setting. An entry whose folder is missing on disk is kept, because a share can be
  down.
- `TitleFolderLayout` is the one authority for where a title folder is. The title path
  resolver, the watcher's event mapping, the hidden path rule, and the music check all ask it,
  and no other code does depth arithmetic.
- A changed exception reaches existing files through relink. The scan resolves the new title
  paths, and a file whose path, size, and mtime are unchanged is relinked to its new title. The
  title the files leave stays as an empty durable title until a purge, and it hands its matches to
  the new titles the scan made for its files before the connections read them, as MEDIA_IDENTITY.md
  "A title emptied by a new title depth hands its matches on" says. A library added inside a
  removed library's folder at another title depth relinks its files the same way.

The Title Folder Exceptions dialog lists the folders on disk directly under the path, the first
folder of every live file under it and the stored exceptions. It shows the changed and suggested
folders by default and pages the rest on the server. `TitleFolderSuggestions` suggests a depth
from the live files already indexed, so a suggestion costs no walk, and only the user's choice
changes anything.

The app never writes an exception itself. Folder shape cannot tell a category from a title, so
the `library.title_folders_hold_titles` health warning reports two signals that can.
`TitleFolderEvidence` derives it on every read from the facts the scan recorded above.

| Signal | The folder's titles sit |
|---|---|
| A Sonarr or Radarr root folder one folder below a library path | Directly under it |
| A Lidarr root folder one folder below a library path | One folder down |
| A title folder directly under the path whose name has no ID tag, holding a subfolder whose name has one | Directly under it |

A signal warns only when the path's current layout reads the folder at another depth, and two
signals that disagree about one folder raise nothing. Setting the exception clears the warning
at once. The Servarr pass also logs a warning for an unmatched title folder that its service
holds items strictly below.

A root folder that is a library path itself speaks for the path's own Title Folders. The
`library.path_title_depth` health warning reports such a path when its setting reads the titles
at another depth than the connection keeps them, as a music path read Directly Under Path under a
Lidarr root folder finds no album. `TitleFolderEvidence::pathFindings()` derives it from the same
root folder reads, and two connections that disagree about one path raise nothing. Choosing the
depth clears the warning at once.

A video file that sits where a path keeps its title folders is a title of its own, which suits a
film kept loose in a Movie path or a path of the Other type, so those are never warned about. On a
Series path such a file is an episode outside its series folder, which becomes a title with no
series and no episodes. The `library.series_files_at_title_depth` health warning counts those
titles on each Series path, names the first, and asks for the files to be moved into series
folders or for the path's depth to be changed. `TitleFolderEvidenceRepository::titlesThatAreVideoFiles()`
reads the titles under the path whose path is a live video file, one seek each, so the warning
clears after the scan that follows the fix.

The path dialog prevents the common case. A new path's Title Folders follows its media type
until the user chooses a depth, so Music opens on One Folder Down and every other type on
Directly Under Path. An edited path keeps its stored depth.

## A title takes the kind of its path once the path's type changes

A title made on a path of the Other type has no kind, and the matching with TMDB and TheTVDB reads
only titles whose kind is movie or series. When a person sets such a path to Movie or Series, the
Library Scan that follows fills the kind of each title under it that has none, so the matching
reads those titles. It runs once reconcile ends, through `TitleKindFill`, over the scan's folders,
and enters each title it filled in the changed-title ledger, so the media managers, the media
servers, and the providers read it in that same scan. It changes no kind a title already has, and
it fills nothing in a title that holds no live file, because a provider would otherwise be asked
about a title nothing is in. A folder of the scan that lies below a title folder, as a season folder
does, is read from its title, because the walk names only the folders that hold files. In the same
transaction as the kind, `TitleFileRelinker` places each live file of the title again by the rules
of the path's new type, so a film takes a film's line and an episode the line of its season and
episode. The lines the files left stay with no file, because a scan never deletes a title, a volume,
an entry, or a line, and no file on disk moves. Nothing records the change of type, because
a title with no kind under a Movie or Series path is the state the change leaves, so a scan stopped
before it reached the fill, or before the fill's commit, leaves both to the next scan of the path. See
[MEDIA_IDENTITY.md "A title's kind after its path's type changes"](MEDIA_IDENTITY.md#a-titles-kind-after-its-paths-type-changes).

The fill reads the titles of each Movie or Series folder of the scan through one range of the title
path index, which visits every title of the folder, and passes a folder of an Other path by without a
read. On a copy of a large library the read took 10 ms for its largest Movie path
and at most 0.2 ms for each Series path. A watcher's scan of one title
folder reads that folder's one title. Once every title of a path has a kind, the read writes nothing
and enters nothing in the ledger, so a plain scan sends no request for it.

## Tier T3 of the Lidarr artist resolver places what the scan found

`LidarrArtistResolver` places an album title under the Lidarr artists that might own it. T1 is
the folder path and T2 the MusicBrainz artist ID, read from the files' album artist tags and the
title's merged ID, and both are free because both sides are already at hand. For the folders they leave, a pass asks in this order:

1. The `mediamanager_artist_folders` cache. A row within `SettingsRegistry::MEDIAMANAGER_ARTIST_FOLDER_TTL_DAYS`,
   14, places the folder or answers that no artist holds it. A Scan & Update skips this step.
   Once the unplaced folders are settled, the pass also reads the fresh rows of every folder T1
   or T2 placed, its own probes' answers among them, and adds their artists, so a folder holding
   albums of two artists reaches both.
2. The release group tier, `GET /album?foreignAlbumId=` with the title's MusicBrainz release group
   ID, which places an album in one request. It runs only when every title still unplaced carries
   an ID and the lookups cost fewer requests than step 3 would. An empty answer places nothing,
   because the files may sit under another release group, so step 3 still asks about that folder.
3. T3, `GET /trackfile?artistId=` for each artist with files that holds no probe within the TTL
   and that the walk does not read. A plain scan probes every such artist in one pass, so the scan
   that finds an album places it. A Scan & Update probes every artist again, up to
   `SettingsRegistry::MEDIAMANAGER_ARTIST_FOLDER_PROBE_MAX`, 500, the artists probed least recently
   first, and the next one carries on where it stopped.

The walk then reads every artist that holds a candidate. It sends the same `GET /trackfile` request
T3 would, so `recordWalkedArtist()` records the folders each response shows, and T3 never probes an
artist the walk reads. `ServarrFilesClient` hydrates the shared response for album matching and file
decoration and reports field drift. The response is released after that artist. A failed fetch
withdraws the candidate albums' freshness stamps and records nothing.

After the walk, `settleUnanswered()` answers the titles still unplaced:

- A title whose folder belongs only to artists the walk read is answered, because none of their
  track files reached it.
- A folder no artist holds gets a negative row, artist ID 0, only when every artist with files
  holds a probe within the TTL or was walked this pass. A negative means Lidarr does not know the
  folder, and it suppresses asking again for a whole TTL, so a pass that left an artist unasked
  has not earned one.
- Any other title stays unplaced with no absence row, and the next scan asks again.

| Pass | Cost |
|---|---|
| First scan of a connection | One probe per artist the walk does not read. On the first production scan the walk read 2,554 of 3,175 artists, so at most 621 probes, about 267 s at 0.43 s each |
| A new album by an artist with a fresh probe | None, from the cache |
| A new album by a new artist | About one probe, or one release group lookup |
| A new album Lidarr does not hold | One probe of each artist without a fresh probe, so at most once per TTL |
| An empty changed-title ledger | None. The pass reaches no resolver |

A plain scan never asks Lidarr again about a folder it answered within the TTL, so the cost of a
full sweep recurs at most once per TTL. Refreshing those answers is Scan & Update's job, and the
rule rides on one negation at the single `resolve()` call site in
`LidarrSyncAdapter::syncLidarrArtists()`:

```php
bypassCache: !$restrictToRequestedTitles,
```

The three first-fill entry points, `syncQuick`, `syncChangedTitles`, and `syncOwedTitles`, read
the cache. The two force ones, `syncForce` and `syncForceForDirectories`, bypass it. The owed read
pass belongs on the first-fill side, because it fills the hole an interrupted scan left rather
than refreshing an answer.

## A title whose folder moved is asked about before its new folder's files resolve

The walk of each slice ends with `MovedTitleClaims`, which runs before the slice's first write.
It reads the title folders of the files the database does not hold, and for a folder no title
holds, finds a title of the same kind that holds a media manager row and carries the folder's
TheTVDB or TMDB ID, or its name when it carries no ID, an album's with its artist folder. The
library's title depth says whether an album has an artist folder and how far up the check for a
folder that answers goes. Only a candidate whose folder is gone from a parent that answers costs
a request, which asks the media manager serving the new folder whether it lists the candidate's
item there. A title it lists there moves to the new folder, so the slice's files find their
items on it. MEDIA_IDENTITY.md
[A title folder moved outside the app keeps its title](MEDIA_IDENTITY.md#a-title-folder-moved-outside-the-app-keeps-its-title)
states the conditions.

It passes [Am I allowed to add this?](#am-i-allowed-to-add-this). The folders are this run's new
ones, and a request is made only for a title whose folder this run finds gone. A folder is new
once, because the scan leaves a title at it, moved or made, so the next scan asks nothing about
it. A scan that moved nothing makes no request. The
request runs outside every write transaction, and a service that does not answer moves nothing.

## A title whose folder moved merges before the connections read

A move done as a copy then a delete leaves a title at each folder, and the scan merges the old
title into the one that holds its files. `LibraryScanner` calls `TitleMerges::settle()` after the
identity pass and the emptied-title hand-over and before the connections read, with the files this
scan marked missing and the files it matched while their storage listed nothing. It relabels each
missing file that has a live copy of the same content first found at most 7 days before it left as
`moved`, merges each title that emptied in those 7 days into the one title that holds the copies of
its video and audio files, and enters the kept title in the changed-title ledger, so this scan's
connections read it with the choices it took. MEDIA_IDENTITY.md
[A title whose folder moved merges by itself](MEDIA_IDENTITY.md#a-title-whose-folder-moved-merges-by-itself)
states the conditions.

It passes [Am I allowed to add this?](#am-i-allowed-to-add-this). It needs no ID the final merge
writes, because the files are the link, and it scales with what left: the partial index of removed
files finds the titles that emptied in the window, and each of their last files costs one seek of
`idx_media_files_edge_live`, 0.012 ms a file on a copy of a large library. A scan that removed
nothing in the window reads nothing else. Only a title the files did not settle asks its media
manager, outside every write transaction, and a service that does not answer merges nothing, so a
later scan in the window asks again. The merges go in write transactions of at most a quarter of a
second, each title in a savepoint of its own, and other writers write between two of them, as
[A title whose folder moved merges by itself](MEDIA_IDENTITY.md#a-title-whose-folder-moved-merges-by-itself)
says. On a private data root, 2,000 titles merged into one folder in 12 s and 20,000 in 4 minutes,
and another writer that wrote every quarter of a second never waited a second meanwhile.

## A scan marks its gone files a chunk of folders at a time

At its end a library scan marks the files it found gone as deleted and purges their regenerable data,
the MediaInfo, the media manager's and the media servers' files, and the release facts nobody edited,
as FILE_RESTORATION.md
[Satellite data of a revived row](FILE_RESTORATION.md#satellite-data-of-a-revived-row) says.
`MissingFilesMarkedInTurns` cuts the gone folders and files into chunks of 200, the chunks
`PathScopeCondition` reads by, and gives each gone file to the chunk of the deepest gone folder that
holds it. A chunk's files are marked and their data purged in one transaction, so a folder is marked
and purged whole or not at all. A transaction takes chunks until it held the write lock a quarter of a
second, through `WriteLockTurns`, and other writers write between two transactions, as the merges of
the section above do.

The first transaction judges the gone files again through `MissingFilesGuard` and picks the time it
marks them with, so a person's purge or another scan that marked them meanwhile is seen, and a scan
the bulk deletion guard holds back marks nothing. A scan that stops or ends between two transactions
leaves the files of the chunks it did not reach live, and the next library scan finds them gone and
marks them. A failed transaction after the first leaves what the ones before it marked, logs how many
it marked of how many, and the next scan marks the rest. Nothing here deletes a title, an item, or an
entry, because only a confirmed purge does.

It passes [Am I allowed to add this?](#am-i-allowed-to-add-this): it marks and purges the same rows
as before, in the same statements, only in more transactions. On a private data root with every file
read by MediaInfo and half of the folders gone, another writer that wrote every quarter of a second
waited at most 0.27 seconds while 20,000 gone folders were purged, where it waited 8.5 to 10.5 seconds
when the purge ran in one transaction, and the purge took 7.6 to 9.9 seconds in 200 chunks against
8.5 to 10.6 seconds in one, in four runs of each.

## A scan knows its gone files before it writes a new one

A scan walks each piece of its folders before it writes the new files of that piece, so the live rows
of the piece that the walk did not find are known before any of them. The scan records their paths in
`PathsGoneFromTheDisk` for the length of its walk, and `MediaIdentityRepository::lineOf()` reads them
with the count of live files each line holds, `media_item_live_files`, rather than asking the disk
about each live file of a place. A path the walk did not list is not always a file that is gone, because
a file outside every library, in a work folder, or excluded from the walk is still there and the scan
keeps its row live, so lineOf asks the disk about the recorded files of a line before it gives that
line to a new file, as the scan's end asks about each missing file. The rows the scan keeps without
asking the disk, beneath a folder the walk could not open, a linked folder whose target is gone, and a
share that is away or silent, are not recorded, so no line of theirs is given away and nothing is asked
on a share that does not answer. A new file of an episode whose old file is gone then continues the old
file's line, as an upgrade does, and a new copy of an episode whose every copy the walk listed gets a
line of its own after one read of the place's lines, however many copies the place holds. The record is
emptied when the walk ends, however it ends.

The record also holds the folders and files the scan covers and the pieces its walk has not read yet.
A new file of a title whose folder the walk has not read whole, because a later piece holds part of it
or because the scan covers only some of its folders, is held and written after the last piece, the
videos and songs first and then their side files, as each piece writes its own. By then every live
file of the title in the scan's folders is either read or recorded gone, so the new file continues the
line of the file it replaced wherever in the title that file was. A full scan asks the disk only about
the files it did not list, and a narrowed scan, such as one the folder watcher starts, asks the disk only about the
live files of the new file's place outside its folders. A held file has no row until then, so no page
shows it on a line it would leave, and a scan that stops before its last piece leaves it for the next
scan, which finds it new. Each held file is asked about again before it is written, through
`UnreachableRootGuard`, because it waited for the rest of the walk, and one the disk no longer holds, or
whose share gives no answer, is left for the next scan rather than listed where nothing is.

It passes [Am I allowed to add this?](#am-i-allowed-to-add-this): it reads nothing a scan did not
read, because the walk and the piece's live rows are read already, and the disk is asked only about
the live files of a new file's own place that the walk did not list or that lie outside a narrowed
scan's folders, which scales with the copies of that one file and not with the library. It marks
nothing earlier, because the gone files are still marked at the scan's end.

## A scan leaves a running move alone

A task that moves files writes each one's new path in the database right after the file moved, and a
title's new folder at the end of its run. A library scan that walks the same folders in between finds
files at paths no row has and rows whose files are gone, so it would make a second title of the new
folder and mark moved files as missing. Before a run of such a task touches a file, it writes the title
folders the file leaves and goes to in `job_held_folders`, through `RunFolderHold`, which every move of
`FileTransfer` and every rename that Tabularr asks Sonarr or Radarr for goes through. A scan asks
`RunHeldFolders::leave()` about a path it has no row for, about a row whose file it did not find, and
about the folder of a title it would merge, split apart, or hand matches from.

- The scan leaves what is in a held folder as the database has it: it adds no new file, marks no file
  missing, and merges no title there. It reads every other folder as always, and the scan is no
  failure. Its closing line says how many folders it left, why, and that they are scanned once the
  task has ended.
- The scan marks each folder it left as asked for. Once the run is done with a folder,
  `HeldFolderScans` queues one plain library scan of the folders that scans asked for, so nothing a
  scan left waits for the next schedule. A folder no scan met is owed no scan.
- A folder is held for as long as its run is running. A title whose files stayed in its folder is
  released when the run has finished the title, and a title whose folder changes at the run's end,
  because its new folder is in the database only then. A run that failed, was stopped, or was killed
  with its worker holds nothing, and `HeldFolderDuty` queues the scan it owes, within 30 seconds of
  when Tabularr closed the run.
- Copy Files leaves every file where it is, and an upload adds one, so neither holds a folder. A
  conversion or another rewrite leaves its file at its path or beside it in one step and its run over a
  library takes days, so it holds none either.
- A folder that Sonarr, Radarr, or a person moves by themselves is held by no run, so a scan that meets
  it halfway reads what is there, and the titles merge by themselves afterward, as
  [A title whose folder moved merges before the connections read](#a-title-whose-folder-moved-merges-before-the-connections-read)
  says.

It passes [Am I allowed to add this?](#am-i-allowed-to-add-this). It asks no service, and it asks the
database only about new, missing, and moved files, with one seek of the primary key for each folder
above the path.

## A full scan takes in the folders that changed while it ran

A first scan of a large library runs for most of a day. The watcher, Get Recent Changes from Managers and Servers, and
the Sonarr, Radarr, and Lidarr triggers queue each change they see meanwhile as one waiting
scan, which waits behind the running one, and on the first production scan a change made in its
first hour waited 20 hours. Media info also reaches some files hours
after the walk indexed them, and Sonarr or Radarr has replaced a few by then.

So at the end of its media info pass a run that does what a plain scan does walks those folders
in its own process, through `ScanChangeAbsorber`:

1. It reads the folders waiting scans owe inside its scope, through the `QueuedWatchScans`
   port, with `ScanFoldersOwedRepository::foldersWithin()`, which reads the rows of
   `scan_owed_folders` and the number of the last write each one saw. The read changes no folder.
   `ScanFoldersOwedRepository::isTakenInByARunningScan()` names the scans it reads, in the table
   below.
2. It adds the title folders of the files the media info pass counted gone, and of the files
   the walk listed and then found gone from their folders.
3. It waits for the folders through `LibraryRootWait` and resolves them with
   `ScanScopeResolver::resolveFolders()`, which checks them as the run's own folders are checked
   and walks them as named.
4. `ScannedFilePipeline::reconcile()` walks them, and `ScanState::takeInChangesFrom()` merges
   what the walk changed into the running scan: its media info work, its changed titles, and its
   counts. Media info is read for the files the walk queued, continuing the pass's count.
   `NfoReadPass` then reads the NFO files of those folders that the walk found new or changed,
   which are the files owed since the walk began. The scan's own NFO pass has tried every file
   owed before then, so a file it could not read, and that has not changed since, waits for the
   next scan rather than being opened a second time, because a file that cannot be read is opened
   once per scan.
5. `ScanFoldersOwedRepository::takeWalked()` then ends the rows the read found that the walk
   covered, in one transaction. A waiting scan left with no folder ends completed in the same
   transaction, its line naming the running job and its record naming the folders taken from it,
   and one with a folder the walk did not cover keeps that folder.

| A queued scan | Taken in | Because |
|---|---|---|
| A plain scan the watcher, Get Recent Changes from Managers and Servers, a trigger, the API, or a restore queued | Yes | It asks for what the walk does, and the app started it |
| A person's scan, from a button, Save and Scan, or the search bar | No | `MissingFilesGuard` judges a person's scan apart, and the walk runs as the app's |
| A schedule's run, a retry, or a Run for Real | No | Their records name that run |
| Re-read MediaInfo, Scan & Update, or any other kind | No | The walk does what a plain scan does, and no more |
| A scan whose delayed start has not come | No | Its files have not settled |
| A scan of every library | No | It holds no folders to take over |

A folder the walk did not cover is one the scope left out, such as a folder on a share that did
not answer, or one holding a folder or file the walk could not open. It stays owed to its waiting
scan, which runs after the full scan, and the log says so. Nothing is ended before the walk
returns, so a cancel or a crash during it leaves the waiting scan queued too. A folder written
again after the read stays owed, because its change may have come after the walk passed it, and
a folder added after the read was never read. Every write of a row takes the next number of a
sequence that never goes back, and the take ends a row only while it still holds the number the
read saw, so no clock is compared and no change made in the second of the read is lost.

While the walk runs, the task monitor shows a row of its own named Changed Folders, after NFO
files. `ChangedFolderProgress` reports the walk's files step on it, as in "walking 120 folders
that changed during the scan" with the count of the files the walk has compared, and then "reading
NFO files in the folders that changed" with the count of the NFO files read, and the row ends with
its totals, as in "120 folders, 3,400 files, 210 NFO files", and the time it took. The walk is no
phase of the plan and owns no part of the bar, because it runs inside media info's step, and the
row appears only once the walk begins, so a scan whose walk finds no changed folder shows none.
Meanwhile the MediaInfo row and every lane that waits for media info say "waiting for the folders
that changed during the scan", and the log names the folders the walk takes before it starts and
how long the walk and its NFO read took after it ends. On a lab guest of 20,000 videos, a walk of
200 folders took 20,300 files, because a replaced episode sends its whole show's folder, in 1.5 s,
and read only the 200 NFO files that changed, in 0.6 s.

The titles the walk changed are in the ledger, so the Servarr, media server, and merge phases
after it enrich them as their own. In the parallel arrangement every one of them joins wave 2
in both shapes, `ScanState::getTakenInTitlePaths()`, those the ledger held before the walk
too, because the lanes may have read them before the walk changed their files. A title whose
file Radarr replaced is usually one of those, so wave 2's media server pass is what reads the
new file. A forced refresh does not take the queue, because a waiting scan of changed folders is a
plain scan, and a force run does not do what it does.

While the scan runs, the task dashboard's Active Now cards and the sidebar's task activity
count the queued scans it will take in on the running scan's card, as in "3 folders changed
during the running scan. Sonarr asked for a scan of those folders 50 times.", where the sources
are the trigger sources that queued and joined those scans, and `ScanSources::words()` writes
the sentence. Each of those queued scans still has a card of its own, because Active
Now shows every run that has not finished, and the card says which scan it joins, as in
"Joins Library Scan #12". The Media Table's task chips and the top bar's count show the same runs.
The queued run's task monitor names the running scan that walks its folders.
`RunningScanIntakeReader` decides it as the absorber does: the running scan does what a plain
scan does, its media info step has not ended, and every folder of the watch scan lies inside its
scope. A watch scan with a folder outside, or one queued after media info ended, shows as it is,
because it runs afterwards. So does one written after the absorber read the folders, because the
take leaves it that folder. The absorber keeps the number of the last write its read saw in the
running job's option `owed_read_seq`, and the reader compares it with the last write to each
waiting scan's folders, `ScanFoldersOwedRepository::lastWritesOf()`.

The closing sentence says what became of a gone file: "3 files were replaced or removed before
their media info was read; this scan indexed what replaced them." A file counted gone after the
walk is left to the next scan, and the sentence says so.

The files total counts files, not events. The job row's total, the job log's "Scan completed.
Scanned N files" line, the Events page's "'Library Scan' finished" line, the closing line of
`bin/library-scan.php`, and `scan.finished`'s `filesScanned` all report it. A closing line that
says why the run completed with a caveat replaces the Events line's count.
A gone file no row held leaves the total when the walk finds it gone. A gone file a row holds
stays in it until the walk taken in marks the row missing, because a same-name replacement
keeps it. The walk taken in adds the paths it found new and subtracts the rows it marked
missing, and a renamed, moved, or relinked file adds nothing, because the total counted it at
its old path. The new and missing counts count rows, so a row this scan added and the walk
taken in then marked missing counts as new and as missing, because the scan wrote it and
ended it, and the counts agree with the rows the database holds. A file still unreadable in
that walk counts once. `ScanStats::addChangesFrom()` holds the rule. On the lab's 942 files, a
first scan during which Radarr replaced two films reports 942 files, 944 added, and 2 missing.

## A scope directory that is not on disk is refused, not walked

`LibraryScanner::scan()` resolves its scope through `ScanScopeResolver` before anything is
walked. A configured directory that is not a directory on disk never reaches the reconcile
phase, and if none of them exist the scan returns a failure naming them and touches nothing.

This is a data-safety rule rather than input validation. Reconcile soft-deletes the live rows
the walk did not produce, and a missing directory produces none, so its whole row set reads
as vanished. From inside the scan, a deleted folder and an offline mount, or a `config.json`
copied from another host, are the same observation, and only the first makes the soft-delete
correct. The milder symptom was a scan of a Linux path on a Windows machine, which logged
`Invalid directory:` at warning level, walked nothing, and finished as a success reporting
`Scanned=0`, with no error and nothing to click on. The hang was upstream, because a missing
library path was fatal in `DirectoryValidator`, which is `exit(1)` from
`Bootstrap::initialize()`, before `TaskWorkerRunner` installs the guard that marks a job
failed. The worker died at boot and the job sat in `starting` forever. It is a warning now,
and refusing to scan an absent path is the scanner's job, where it can be reported as a
failed run.

Two consequences follow:

- A library-wide run stays unscoped when every root is present, because naming the roots
  would drop live rows that sit outside every configured library path. It narrows to the
  surviving roots only when one is missing.
- A folder genuinely removed from disk is still cleaned up by scanning its parent or its
  library. A scan whose named paths all lie inside its library paths and are all gone or
  unreachable, such as the removed folder itself or a watched folder whose share went,
  completes at warning level with its "Nothing to scan" sentence and raises no failed-task
  alert, because the scan has absence rather than evidence and the root health checks own a
  folder that stays away. A scan with nothing to open that named a library path itself, or
  ran over every library, fails, because its scope is a whole library.
  `ScanScope::$namedOnlyBelowLibraryRoots` tells them apart, and the scanner gives only the
  first the file-not-found kind `LibraryScanSummary::isNothingToOpen()` reads.
- A run over every library, or over libraries named by ID, that finds no library folder
  fails with "Nothing to scan" before the scanner runs. When every library it names is removed, the
  sentence says so instead of asking for another library. `LibraryScanSystemTask` refuses it,
  because a scanner given no folder walks nothing and would report a completed scan of an
  empty library. The command line reads `library_paths`, the one store of the library paths, as
  the web app does, so this refusal means the database holds no library, whether or not the web
  app ever started on the data root.
- A target that is a file on disk is scanned as that one file. `ScanScopeResolver` decides it
  after the folders have answered, so a `--dir` naming a film and a loose film from the
  watcher both scan the film.
- A Mac's mount point with nothing mounted on it counts as not on disk, though `is_dir()`
  says yes. A share leaves one behind for a moment while it unmounts, and the scope resolver
  refuses it with "Nothing named Media is mounted in /Volumes" rather than walking a folder
  that refuses a listing.
- A mount point where a share belongs and nothing is mounted now is left out before the walk
  enters it, so the scan adds no file there and treats nothing indexed under it as gone. It is
  a point an earlier scan recorded with a share mounted on it, or a point `/etc/fstab` or a
  systemd `.mount` unit names, read as away by the rules of "A root that goes away during the
  scan" below, so a point that holds three quarters of its indexed files is walked as a folder.
  When the point is a library path itself, or holds a folder or a file the scan names, the
  resolver refuses that entry with the reason that names the point. When the point lies inside
  a folder the scan walks, `ShareMountPoints::unmountedInside()` names it in
  `ScanScope::$awayShares`, the walk lists it in its parent and never opens it, as it does a
  share that stayed silent, and the reconcile keeps the rows under it with the warning that
  says nothing is mounted there. The folder is left unopened rather than walked, because
  another program can write into a bare mount point while its share is away, and nothing
  written there belongs to the library. Once the share is mounted again, the point is walked as
  before, its files are the rows they were, and a file written while it was away is hidden
  under the mount and is never indexed.

### A root whose share does not answer

A root on a hard NFS mount whose server has gone does not fail. The first call that opens
it waits in the kernel until the server answers, and a process waiting there cannot log or
update its job. Measured on Debian 13 in October 2026, a scan sat at `starting` with no
message for 15.5 min, its worker in `lstat` before the task wrote a line.

So nothing in a scan, a task, or the background runner opens a root before the root has
answered someone else:

| Where | What asks | What a silent root gets |
|---|---|---|
| Every process boot, `DirectoryValidator` | the library paths and the trash directory | skipped after `SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS`. The first process of a start reports it as a warning and one Events row, through `LaunchLatch`, and the rest write a notice, so a task worker reaches `markRunning()`. The child gets the same patience to start, and one not started by then leaves the paths unchecked with a notice |
| `LibraryScanner::scan()`, before the resolver | `ScanScopeResolver::roots()` and the shares mounted inside them, through `LibraryRootWait` | the job's message and one notice naming it. The roots' silences share one budget, `SettingsRegistry::SCAN_SILENT_FOLDER_LIMIT_SECONDS`, 2 min. A root still silent when it is spent is left out, and each later silent root gets one patience. The resolver refuses every entry inside a root left out unopened, its rows are kept, and the roots after it are asked in a new probe |
| `TaskWorkerService`, before a task's `validate()` | the folders holding the job's targets, through `TaskTargetWait`, for every task outside the scan family | the same message and notice, and the task goes on when it answers. A scan is not held here, because it asks the same folders itself |
| The background runner's watcher, `WatchDuty` | each watched root, at each presence check and before a due folder fires, through a `PathAnswerPoller` | left out of the watch scope with one notice, and added back with one notice when it answers. A due folder under it waits |
| The background runner's `RefusedLibraryRecheckDuty` | each refused root, through the same poller | left for the next recheck |
| The background runner's `RefusedShareScanDuty` | each share a scan refused while its mark held, every 30 s, through `UnreachableRootGuard` | not asked while its mark holds, asked with the guard's patience once it ends, and given one scan of every folder it is owed once it answers |
| A scan's media info pass, `MediaInfoService` | a file's folder after a read that failed or met its deadline, and on Linux and a Mac each file and its folder before the pass stats the file, in one question per batch | waited for within the share's `SilentShareBudget`, `SCAN_SILENT_FOLDER_LIMIT_SECONDS` for the whole pass. A share still silent when it is spent is given up: its files are left unread with nothing written, and the pass names it in one warning |

#### A root on a share already marked as not answering

A root whose share `UnreachableRootGuard` has already marked as not answering is refused at once,
as the folder pickers and Edit Subtitles refuse it, rather than waited for the whole limit again.
The guard reads its marks without asking the share, from the records `SilentShares` keeps for every
process, so a scan in a task worker sees the mark a page request made. `LibraryRootWait` puts the
root on the job's message, "did not answer when Tabularr last asked, so the scan goes on without
it and scans it once it answers", hands it to the resolver with the roots it gave up on, and the
resolver refuses it unopened with `LibraryRootWait::MARKED_REASON`, keeping its rows as it keeps a
silent root's. Measured on guest 1088 on 2026-12-08, before this rule, scan 47 waited its 2 minutes
on an NFS share the picker had marked a minute earlier.

A share that comes back is still scanned. The root wait writes each folder it refused to
`RefusedShareScans`, one record per share under the runtime folder, and the background runner's
`RefusedShareScanDuty` asks the guard about each recorded share every 30 s. While the mark holds,
the share is not asked. Once it ends, the duty asks about the share's first folder with the guard's
patience, so a share still silent costs that patience and is marked again. A share that answers
gets one scan, with the trigger `auto`, of every folder it is owed, and its record is settled. A
folder refused again after the duty read the record stays owed.

A child that has not started within `SettingsRegistry::CHILD_START_SECONDS` asked nothing, and
no caller blames the folder for it. A wait logs one notice and goes on, and the runner's poller
leaves the path unchecked for that pass, keeping what it last knew.

The first three ask through a `PathAnswerProbe`. On Linux it is a `/bin/sh` child that runs
`test -d` on each root, opens it, and prints a line as each returns, so the waiting happens in
the child and the scan keeps its own clock. The open matters: NFS answers a stat from its
attribute cache for up to a minute, and the watcher keeps that cache warm, while an open
revalidates with the server. On a Mac the child also runs `/bin/df -P` on each root, because
the Mac's SMB client answers both the stat and the open of a cut share from its cache, while
`opendir()` asks the server for the folder's file system and blocks there. Measured on macOS 27
on 2026-11-11, a scan of a cut share passed the probe in 3 s and then held 154 s in the
resolver's `opendir()`, and with `df` the 2 min wait began 4 s in. The runner asks through a `PathAnswerPoller`, which keeps a
child per silent root open across passes, so a long silence never starts a second child for
it. The watcher counts the directories it watches from a `find` child too. One spawn over four NFS roots took a median 0.59 ms on Debian 13,
paid once per scan and once per boot. Stop ends the worker's process group and the child
with it.

On Windows the child is the PHP CLI with no ini, and its answers come back on a socket,
because `stream_select()` cannot wait on a Windows process pipe. It asks only UNC roots, so a
library on a local disk pays nothing. The SMB client fails an open on a silent server, after
up to 40 s the first time and at once after that, so after a failed open the child connects to
the server's port 445. A connect that times out means the share is still silent, and the child
asks again. A refusal, a name that does not resolve, or a connection means the server answered,
so an account the share refuses still fails with its own reason. The SMB client fails opens
for a while after the server returns, so a server that answers again after a silence gets
30 s for the open to succeed. A scan of a share that has gone therefore waits and says so, as
on Linux, for the limit. Without the limit a lab scan on 2026-11-11 waited 9,088 s on a server
that dropped its packets, until the server was let through, and 23 min on one that reset each
connection, until the run was stopped. One silent root held every root asked after it.
`PathAnswerChild` holds both children.

A root whose share answers with an error, such as a stale NFS handle, has answered. The
resolver refuses it with `PathState::Unanswered`'s sentence, "Its share did not answer",
rather than "The folder does not exist". `PathReachability` reads that error through
`posix_access()`, because a thread-safe PHP reports every failed path lookup as ENOENT. A
scope with nothing to open fails at notice level, so the task's failed event is the run's
one Events row.

### A root that goes away during the scan

A root that answered at the start can stop answering while the scan walks it. Reconcile then
sees every row the walk had not reached as vanished. Measured on macOS 27 on 2026-11-11, an
SMB share silenced mid-walk served listings and `stat()` from the Mac's cache for about 50 s,
then failed each uncached file with ETIMEDOUT, and the system sometimes unmounted it. Before
this rule, 978 to 1,642 of 2,008 files read as deleted, depending on how far the walk got.

`ScannedFilePipeline::finalizeMissingFiles()` therefore judges every missing row by the
library or work folder path that owns it, the storage the pre-flight vouched for, and keeps
every row under a path it finds lost. A path is lost when any of these holds:

- A file the confirm pass finds absent fails `PathReachability::storageFailed()`, so the
  storage could not answer for it. The rest of that path is then skipped unasked, because a
  silent share costs a timeout per question. On Windows it reads the Win32 error code through
  `Win32PathError`, because PHP's warning text names no cause there. The code is the status of
  one `NtQueryAttributesFile` call, mapped by `RtlNtStatusToDosError` as `GetFileAttributesW`
  maps it, so nothing PHP runs between two FFI calls can replace it. Measured on Windows 11
  on 2026-11-11, a share whose server dropped or reset its packets answered code 53, the
  network path not found, and a missing folder on a live share code 2.
- The path now lists no entry at all: gone, an empty mount point, or a share that will not
  open. A library that holds files cannot be empty unless its storage went.
- On Linux, `/etc/fstab` or a systemd `.mount` unit mounts a share at or above the row and
  nothing is mounted there now, which `ConfiguredMounts` reads from `/proc/self/mounts`.
  `SystemdMountUnits` reads each unit's `Where=` from systemd's unit directories, where the
  first directory naming a point wins, so a unit's mount point counts before any scan has seen
  it mounted. A unit name is read from the first directory holding it, so a unit masked in
  `/etc/systemd/system` hides the packaged unit of that name, as it does from systemd. A unit
  masked there or in `/run/systemd/system` hides an `/etc/fstab` line of its name too, because
  systemd then mounts nothing there, measured with systemd 257 on 2026-11-11. systemd names an
  fstab line's unit for its mount point with the symlinks resolved, so the mask is looked up by
  that name, and only for a point nothing is mounted on by name, which is read from the disk
  anyway. Measured with systemd 257 on 2026-11-12, a mask spelled from a line's own path through
  a symlink left systemd mounting there. Measured on Debian
  13 on 2026-11-11, a unit's share unmounted with no scan record of it kept all 10 of its files.
  This holds for a mount point nested under a library path that stays up, and for one another
  program wrote into while the share was away, which then lists entries. Measured on Debian 13
  on 2026-11-11, a folder written into an unmounted share's mount point took all 1,000 of its
  files to missing. A mount point that still holds three quarters of a spread sample of its
  indexed files holds them, whatever fstab says, which `UnmountedSharePoints` decides. That is a
  stale or `noauto` line over a folder used directly, or a line under a share mounted by hand at
  a parent folder.
- On Linux and on a Mac, an earlier scan saw a share mounted at a library path, at a folder
  inside one, or above one, that holds the row, and that folder now has no mount-table line and
  does not hold its indexed files. A mount made by hand has no fstab line and no unit file, so
  each scan records every mount it reaches in a library path, the library path itself included,
  and every network share mounted above a library path, in `runtime.scan_mount_points`, and
  `ShareMountPoints` reads that record. A share mounted above a library, such as `//nas/media`
  on `/mnt/smb` for a library at `/mnt/smb/Films`, leaves the library folder missing below an
  empty folder once it unmounts, which a scan read as a folder renamed, moved, or misspelled
  before such a share was recorded. A local disk above a library is not recorded. A Mac has no
  `/proc/self/mounts`, so its table is the `mount` listing, which `MacMountListing` reads and
  which lists a share that stopped answering at once. A recorded folder that holds three
  quarters of a spread sample of its indexed files is an ordinary folder again, by the rule
  `UnmountedSharePoints` applies to an fstab point, so a folder another program wrote into while
  the share was away is still away. Measured on Debian 13 on 2026-11-28, a share mounted by hand
  on the library path itself and unmounted with a show folder written into the bare mount point
  kept all 18 of its files and added no title, and a show deleted on the server while the share
  was mounted took its 3 files to missing. A scan that saw no mount keeps the record, because an
  unmounted share is what it is for. Measured on Debian 13 on 2026-11-11, a
  hand mount and a mount unit unmounted beside a deleted local film took all 20 of their files
  to missing before this rule, and keep them now while the film is marked missing. Measured on
  macOS 27 on 2026-11-11, an SMB share mounted with `mount_smbfs` inside a library folder and
  cut at its server held the walk until macOS unmounted it, and the scan then read the empty
  mount point and took all 8 of its files to missing before this rule reached a Mac, and keeps
  them now, whether macOS or the user unmounted it. A request that opens such a file, through
  `PlayableFileLocator`, answers 503 as for a share that is not answering, where it answered
  that the bytes were gone. `UnreachableRootGuard` reads the same listing, so while the silent
  share is still mounted, the request asks it from a child and answers 503 within the child's
  patience, where it waited until macOS unmounted the share. The child reads the file's first
  byte last, because the Mac's SMB client answers a stat from its cache after the server goes
  silent while an open waits for the server. Measured on macOS 27 on 2026-11-11, a request
  whose child only stat()ed the file waited 150 s in its own open().
- A recorded mount point whose share is gone for good is retired by deleting its folder, and
  the warning and the refusal both say so, except for a point that is a library path itself,
  whose folder is the library folder. For that point they say to remove the path from its
  library in Settings, Libraries, because a scan refuses a library path whose folder is gone
  rather than mark its files missing, which `LostRootReason::retireAdvice()` decides from the
  library paths its callers pass. A scan forgets a recorded point whose
  folder is gone while its parent folder is there on the same filesystem as the library path,
  so a parent share that is itself unmounted forgets nothing. That scan marks the point's
  files missing. Measured on Debian 13 on 2026-11-11, `rmdir` of a retired hand mount point
  took its 10 files to missing on the next scan and emptied the record.
- The record lives in `runtime.db`, because a mount point belongs to the machine and the main
  database is what a backup carries to another one. A restored backup that named this
  machine's mount points would keep the files of an empty folder on the new machine forever.
  Losing `runtime.db` costs one scan per hand mount: until a scan sees the share mounted
  again, its empty folder marks its files missing, a scan with the share back restores them,
  and the bulk deletion guard stops a loss that large. Fstab lines, unit files, and
  automounts need no record.
- On Linux, a systemd automount point holds the row and, after the walk opened it, shows only
  its `autofs` line, so the automount could not mount its share. Before anything opens the
  folder the same line counts as mounted, because opening it is what mounts the share. The
  pre-flight reads the line again after the root wait has opened it, as the pre-flight
  section below says. Measured on Debian 13
  on 2026-11-11, an automount whose server refused NFS held the walk for 90 s, systemd's mount
  timeout, and its 10 files were kept.

The owning path is asked rather than the walked root, for two shapes the walked root misses.
A root that drops after the pre-flight and before the walk reaches it yields no file, so
nothing of the walk says it was there. A loose film scanned on its own walks no folder at all.
A row no library owns is left to the file check.

The walk asks the same of a move. A file whose signature matches a live row whose file is gone
takes that row as moved or renamed only while the library path owning the row lists an entry
and no mount point holding it has nothing mounted on it. Otherwise the file is new, and the row
stays live for the rule above to keep. An automount counts as mounted here, because the walk has
not opened it. Measured on a Debian 13 lab on 2026-11-22, a library whose bind mount was gone and
an identical copy of its show in a second library had the copy take the four old rows as moved
onto the new title, and the rows came back live on the old title when the mount returned.

A lost path inside a library path is narrowed to the deepest mount point holding it, so a
share that fails inside a library keeps only its own rows, and a real deletion beside it is
still marked missing.

A share mounted inside a library path is asked with the scan's roots, through
`LibraryRootWait`, before the walk opens anything. The walk lists folders in its own process,
so a silent share would hold it for as long as the share's client waits. A share still silent
after the 2 min wait is listed in `ScanScope::$silentShares`, and nothing in the scan asks it
again. The walk passes it by its path, without the stat() that listing its parent would make,
and passes by a slice root or an explicit file inside it. Its rows are kept under
`LostRootReason::SilentShare` before any file check, and the rest of the library is scanned.
Measured on macOS 27 on 2026-11-11, an SMB share cut at its server inside a library held a scan
for 422 to 560 s before this rule, and each of those calls alone, the stat(), a slice root's
open, and the first file check, held it until the share answered.

A share that goes silent after the root wait has asked it holds the scan in the kernel, where
the scan can say nothing. `ScanScopeResolver` and then `FileSearch` therefore write the library
path they are opening or walking to `ScanWalkRecord`, a file per worker under the runtime folder,
and `TaskWaitFolders` gives that path to `TaskStallDuty` for a scan launched with no target
paths, so the Tasks page says "Waiting for /mnt/nfs to answer" while it waits. Each folder is not
asked before it is opened, because that would cost a child process per folder. A pause of
`FileSearch::WAIT_SECONDS` or more is counted against that library path, and the closing line
says which path did not answer and for how long. Measured on Debian 13 on 2026-11-28, an NFS and
a Samba share each cut for 60 s during a plain scan were named on the job within 3 to 5 s, the
closing lines said 1 minute 7 seconds and 1 minute 13 seconds, and every row was kept. A cut
that landed between the root wait and the walk held the scope resolver for 72 s, which the
record now names too.

`LibraryRootWait` asks `WalkSilenceCheck` about the server of each root that answered its stat
and its open, within what is left of the same budget, so a share whose client answers from its
cache while the server is silent is left out before the walk opens anything. After each such
pause `FileSearch` also asks `WalkSilenceCheck` whether the library path's server answers, with the pause counted toward `SettingsRegistry::SCAN_SILENT_FOLDER_LIMIT_SECONDS`, the
same 2 min limit the root wait gives. A path still silent at the limit is left out with the root
wait's sentence, its rows are kept under `LostRootReason::SilentShare`, its folders are not
reported as unreadable, and every later walk of the scan passes it by. A path whose server
answers has each folder that failed in the pause opened again once, the wait goes to the
closing line, and its silence ends there, so the next pause is asked with its own seconds. On
Linux the check connects to the server of the share the path is on, port 445 for SMB and 2049
for NFS, through `PathAnswerChild::POSIX_SERVER_SCRIPT`, rather than ask the stat and the open
the root wait asks, because the SMB client answers those from its cache for the share's root.
An SMB server is also sent an SMB2 negotiation and answers once the first byte of its reply
arrives or it closes the connection, because the kernel completes a connection before the Samba
service takes it, so a service that hangs accepts the connect while every request waits.
Measured on Debian 13 on 2026-12-03 with every `smbd` process stopped for 20 s, three times:
the connect answered at once, so the check without the negotiation answered in 0.01 s, and with
it the check waited all 20 s and answered within 0.01 s of the service running again.
Measured on Debian 13 with a soft CIFS mount on 2026-11-29: with the server silent, the stat and
the open answered in under a second, the walk's first call waited 252 s and was then answered,
each title folder's open after it failed after 82 s, a statfs and a listing of the share's root
waited past 3 s for all of a 6 minute silence, one statfs answered after 17 s while the server
was still silent, and a connect to port 445 answered 2.6 s after the server did and never
before. Before this check, a plain scan of a Samba share whose server went silent waited 82 s
for each title folder, logged each wait as one the walk went on from, and reported the folders
it could not open as a permissions fault.

On a Mac the check finds the share in the list `/sbin/mount` prints and connects with
`/usr/bin/nc -z -G 3`, through `PathAnswerChild::MACOS_SERVER_SCRIPT`, because a Mac has neither
`findmnt` nor `timeout`. Measured on macOS 27 on 2026-12-03 against a Linux guest that dropped
every packet from the Mac: the list answered in 0.02 s while the server was silent, the connect
failed after 3.03 s, and with the guest's Samba and NFS services stopped it was refused after
1.04 s, which counts as an answer. It matters for a share mounted with `soft`, whose client
answers the stat, the open, and the statfs of the library folder from its cache and fails a
listing of a folder it has not cached after 0 to 18 s while the share stays mounted, so the root
wait reads the share as answering. Before the Mac had this check, a plain scan of such a share
right after an earlier scan ended as completed while the server was silent: on Samba after
30 s, with "did not answer for 30 seconds when the scan began, so the scan waited and went on
once it answered", and on NFS after 12 s with nothing said. Now the root wait leaves the share
out after 2 minutes with the silent share's sentence, every row is kept, and a server that
answers within the 2 minutes lets the scan go on. A share mounted with the default options waits
in the kernel instead, so the root wait's own limit leaves it out as before: a Samba mount's
first stat waited 611 s, after which macOS unmounted the share, and every call on an NFS mount
waited until the server answered.

A root that answered the root wait only after `FileSearch::WAIT_SECONDS` or more is named in the
closing line too, with how long it was silent, so the line says why the scan took that long.

`ScanStats::recordRootsLostDuringScan()` carries the paths, the kept count, and each path's
`LostRootReason` to `ScanOutcomeSentence` and to the warning log line. Each names why its path
was lost: it stopped answering or emptied, fstab mounts a share there, a systemd mount unit
mounts one there, an earlier scan saw a share there, or its systemd automount could not mount
its share. A path that still lists entries reconciles a gone file as before. A mount made by
hand that no scan has yet seen mounted is the one shape this cannot see, because its empty
folder looks like a folder the user emptied.

A Mac library under `/Volumes` gets one more question. Measured on macOS 27 on 2026-11-11
against a Samba share cut at its server: the Mac's SMB client answers from its cache for about
30 s, then lists a folder it has not cached as empty with no error, and answers each file in it
"No such file or directory", while the library folder still lists its cached entries for up to
30 s more. A scan that ended in that window took 4,810 of 5,000 files to missing, stopped only
by the bulk deletion guard. A fresh mount cut while idle answers "Operation timed out" for
those files instead, which the first rule above catches. So when a missing file's own folder
is there and lists nothing, `VolumeSettleWait` asks the library folder again every 2 s for up
to 40 s, and a library folder that stops listing in that time is lost. A folder emptied on purpose, as Sonarr leaves a season
it deleted, costs that wait once, and its files are then marked missing. A folder that is gone,
or still lists other files, is a deletion at once. Measured on 2026-11-11: three cuts 8 to 16 s
into a rescan reached the wait, and each library folder stopped listing within 4 s of it, so
4,316 to 4,546 rows were kept. A real deletion that emptied 20 folders took 42 s against 2 s.

A folder the walk listed and then could not open is reported with the lost paths when its
library path is gone or lists nothing, or its fstab share is unmounted, rather than as a
permissions fault. A share unmounted 60 ms into a walk on Debian 13 otherwise named 51 of its
folders under "Check ownership and permissions". A library path that is there and will not
open stays a permissions fault, or on a Mac a privacy refusal.

A file the walk listed and then could not stat follows the same rule. Under a lost path, or
under a library path that is gone or lists nothing by the end of reconcile, the files are one
warning per path that names why, and they count as kept there rather than unreadable. A file
whose library path still answers keeps its own line, which blames a removal or permissions,
unless its folder lists without it, below. Measured on Windows 11 on 2026-11-11, a share
dropped 2 s into a rescan otherwise failed 919 files one line each. The walk leaves its unreadable folders to the scan the same way, so a
folder on a lost path has no line of its own. A folder listed before its share dropped fails
its `stat()`, so `isDir()` answers false and it reaches the walk's file branch before its
descent fails. `FileSearch::withoutUnopenedFolders()` keeps it out of the file list. Measured on
the same share, 121 folders were otherwise counted as unreadable files beside 390 real ones.

A file whose folder lists without it by the end of reconcile was replaced or removed after the
walk listed it, as Radarr does when it upgrades a film. It is said at info rather than warned,
counts gone rather than unreadable, and its title folder is walked again before the scan ends,
as a file gone before its media info was read is; see "A full scan takes in the folders that
changed while it ran". The film is indexed in the same scan, so a first scan never leaves it
for the next scan to announce as a new title. A file its folder still lists, or whose folder
cannot be listed, keeps its line.

A file whose row the database did not answer about is neither new nor unchanged.
`FileChangeClassifier` classifies it `Unanswered`, which logs the failed read and registers no
row, and the scan counts it as reached, so the row it may have stays off the missing list. The
next scan asks about it again, because a failed read taken as no row would make a file that has
a row look new.

The pre-flight applies the lost path tests above. A scope entry gone from disk is a deletion, and a loose
film a scope file, only while its library path lists something, so an unmounted mount point
vouches for nothing beneath it. A scope entry under an unmounted fstab share or mount unit is
refused with "Nothing is mounted at", whatever its folder lists, unless the folder holds its
indexed files, and a unit's refusal says to remove the unit once the folder holds the files
itself. Only a configured mount point that holds a path the scan asks about is asked of the
disk, because one under a silent share holds the question for that share's timeout. A scope
entry under a recorded mount point that is empty with nothing mounted on it is refused the
same way, naming the earlier scan and how to retire the point. An fstab on a Mac, which its
automounter reads, decides nothing, and a recorded mount point counts there as on Linux.

An automount point is the `autofs` line systemd or the autofs daemon keeps in the mount table,
and the fstab rule reads it as mounted. The root wait's question mounts its share. A point
still idle afterwards, with no share's line after its own, is a share that failed to mount, so
every scope entry under it is refused with "The share mounted on demand at" and asked nothing
more. Each question under it starts another mount, and five failed starts in 10 s stop the
automount until someone restarts it, so the share stays away after its server returns.
Reconcile applies the same rule. A missing file under an automount still idle after its own
question keeps every row under that point unasked, and an automount inside a library that the
walk could not open is reported with the lost paths rather than as a permissions fault. The
boot check in `DirectoryValidator` reads the table the same way after its own probe, because
it runs in every CLI process, the scan's included. Measured on Debian 13 on 2026-11-11, a scan
of an idle automount with its server away asked 7 times over SMB, 2 s apart when the server
refused, and twice after these rules, once at boot and once in the scan. Over NFS each extra
question held the scan 90 s, 632 s in all.

### No wait without a limit in the media info pass

The media info pass reads after the walk, so a share can stop answering during it. Each share
then has the scan's silent-share budget, `SettingsRegistry::SCAN_SILENT_FOLDER_LIMIT_SECONDS`,
for the whole pass, held in a `SilentShareBudget`. A share is `//server/share`, a Windows drive,
a Linux mount other than `/`, or `/Volumes/name` on a Mac. Every wait on one of its folders
spends from the budget, and its folder is the job's message while it waits.

- A read that met its deadline or failed asks its folder at once, inside the pool's loop, so a
  share that stopped answering is given up while the pool still has its files to hand out.
- On Linux and a Mac a `/bin/sh` child opens each file's folder and stats the file before the
  pass stats it, because a stat on a hard NFS mount whose server has gone waits in the kernel
  with no limit, and the wait then happens in the child. The preparation asks
  `SettingsRegistry::MEDIAINFO_STAT_ASK_BATCH` files in one question, each folder once before
  its first file, and any other stat asks alone. The folder's open is what reaches the server.
  NFS answers a stat from its attribute cache, so a stat alone answered at once with the server
  already silent, and the pass's own stat of that file within `MEDIAINFO_STAT_ANSWER_SECONDS`
  then waited with no limit once the cached attributes ran out: measured on Debian 13 on
  2026-11-11. A path silent for a patience spends that patience from its share's budget, and
  the file's folder is waited for within the rest. Asking each share once every few seconds
  instead left the stats between two questions to wait in the pass: measured on Debian 13 on
  2026-11-11, a hard NFS share cut 2 s into a forced refresh's preparation held it in the kernel
  until the server came back. A share cut in the moment between the child's answer and the
  pass's stat can still hold that stat when the file's cached attributes run out in that
  moment, and with attribute caching off, `noac` or `actimeo=0`, whenever it is cut there.
- Windows is not asked, because its SMB client fails a stat on a silent server, about 85 s
  after the server stopped answering on the lab guest. A stat held for a patience or more
  counts toward the share's budget once the share proves silent, so the share is silent for
  the budget in all and not the stat plus the budget.
- A read that has not answered for a patience may be waiting on its share, so the share of
  its file is asked, within its budget, and again each patience after.
- A share whose budget runs out is given up. The pool starts none of its files and ends each
  read still running on one. Nothing is written for a file under a given-up share, not even a read that arrived, because
  applying one stats the file. Each is counted skipped, not failed.
- A read is ended without being waited for. `AbandonedChildren` closes a child that ends
  within 0.2 s and holds one that does not, and each later reap closes it once it ends, so it is
  never a zombie. A `mediainfo` child that waits in the kernel ends once its call returns, and
  init reaps one that outlives the scan's process.
- The pass ends with one warning per given-up share: "Media info skips N files under X, because
  it stopped answering for 2 min during the media info pass." A root the scan found lost is held
  from the start, and is an info line, because the walk already warned. No preset walks and
  forces a refresh at once, so a forced refresh meets a lost share only as a root the scan's
  first wait left out of its scope, which it never reads.

A populate outside a scan, such as Re-read MediaInfo or a restore, gets a budget of its own and
reports it the same way.

Read Detailed MediaInfo gives each share the same budget for its whole run, in one
`SilentShareBudget`, which also holds the pool's reads of a share once it is given up. A detailed read that failed after a patience or more
counts toward its share's budget, and the share's folder is then waited for within what is
left. A share whose budget runs out is given up: every other file under it is left as it is
and counted as left, and the run ends with one warning per given-up share, "X stopped
answering for 2 minutes, so what is under it waits for the next run."

## A linked folder is walked under one path

A folder inside a library that is a symbolic link or a Windows junction is walked only when no
library or work folder holds its target. Its files are then stored under the link's path, the
path Plex and Sonarr store. A folder reachable both through a link and by its own path inside a
library is stored under its own path. Each file therefore has one stored path.

`FileSearch::entersLinkedFolder()` decides each link before the descent, through the shared
`LinkedFolderTargets`.

| The link's target | What the walk does |
|---|---|
| A folder that holds the link, such as the library root | Prunes it as a loop, with a notice |
| A folder inside a library or work folder | Prunes it, with a notice naming the path its files are stored under |
| A folder another link of this walk entered | Prunes it, with a warning |
| Gone, for a junction | Records it as an unreadable directory |
| Gone, for a symbolic link | Lists it as dangling and warns that the link cannot be opened |
| Anywhere else | Enters it and records the link in `runtime.scan_followed_links` |

The rows below an unreadable directory or a dangling link are kept, as LIBRARY_BULK_DELETION_GUARD
describes. Windows answers a dangling symbolic link with its gone target from `realpath()` and
with size 0 and mode 0 from `stat()`, so the walk and `FileChangeClassifier` test for a folder
and a regular file rather than for a failed call.

A linked folder the walk could not open warns once per state of the link. `ScannedFilePipeline`
remembers it in `runtime.scan_unreadable_files` with what `lstat()` says about it, as it does a
file it could not stat. A later scan that finds the link unchanged logs it, and the count of rows
kept only below such links, at info, so a link left behind after its target was deleted is one
Events row. The walk itself logs a notice for a linked folder it cannot open, not a warning.
The warning says "the link" and "what it links to", because a symbolic link to a film whose
film was deleted is dangling in the same way and is kept the same way.

A folder the walk meets under two paths that are not links, as when a bind mount shows a folder
a second time inside a library, is the same device and inode with the same listing, which
`FileSearch::isAFolderAlreadyWalked()` reads. The walk keeps the path the library already stores
files under, whichever the listing names first, and names the other as the same folder under
another path. A targeted scan of the other path reads the held one, through `BindMounts`, which
reads `/proc/self/mountinfo`. So the library holds one title for the folder. A row under the
path not kept stays while its file is there, and a file deleted through either path is marked
missing at the next scan, because the missing check asks the disk.

A path a request names keeps the link's spelling too. `LibraryPathSpelling::canonicalize()` and
`ScanScopeNormalizer` answer the link's path when no library holds the target, so a targeted scan,
a `--file` below a link, and a watcher event store the same path a full scan stores.

A sliced scan finds what an unsliced scan finds, under the same paths. `ScanSlicePlanner` lists a
linked folder as a child like any other and never splits one, so the walk always meets the link
itself as a slice root and decides it by the table above. A slice below the link would neither
record it for the watcher nor keep its rows when the target is gone. A configured root that is a
link is walked as a folder and splits as one.

A scan replaces the recorded links under the folders it walked and keeps the row of a link it
could not open. The watcher reads that table, as FILESYSTEM_WATCHING "Linked folders" describes.

Three more rules follow from one stored path per file.

- `PlayableFileLocator` serves a file whose stored path, with traversal collapsed, lies inside a
  library or work folder, wherever a link leads.
- An emptiness test never removes a link. [Delete Title](../site/content/manual/manage-tasks/delete-title.md) and [Move Files](../site/content/manual/manage-tasks/move-files.md) skip a linked folder when
  they prune empty folders, because `rmdir()` on Windows removes a link whose target still holds
  files.
- A file behind a link goes to its own library's trash folder, by a verified copy when the
  target is on another device.

## A scan holds one slice at a time

The reconcile phase holds the live snapshot and the missing-path index of one slice rather than
of the whole library. `ScanSlicePlanner` splits the scope into slices of about
`SCAN_SLICE_TARGET_FILES`, 50,000 live files, bounded by `SCAN_SLICE_MAX_DIRECTORIES`,
`SCAN_SLICE_MAX_DEPTH`, and `SCAN_SLICE_MAX_DIRECT_FILES`.

The slices partition the scope, so every live row and every file on disk under a root belongs to
exactly one slice. A directory splits into the union of the children the live table knows and
the children on disk. The live table alone would miss a new folder, and the disk alone would
miss a folder deleted whole, whose files then would never be marked missing. A directory's own
loose files are a slice of their own, scoped by file rather than by range.

Splitting reads live row counts, so a scope the database knows nothing about, such as a first
scan, is one slice. The mediainfo populate feed is bounded separately, by
`MEDIAINFO_POPULATE_CHUNK_SIZE`, 5,000 files per chunk, which is what bounds a first scan.

---

## A scan owes the posters of the titles it merged

A new title gets its poster with everything else a scan fills in, and the scan waits for none. Once
the final merge has committed, `ScanEnrichmentRunner` names the titles it merged to
`PosterSavesOwed`, which writes one small file that also says whether a person started the scan, and a merge that failed names none. The titles of a
Get Latest run are named in the same way, because it ends in the same merge. The background runner
then starts Save Posters for the titles whose poster is not saved, after the scan has ended and
never beside one, so the requests for posters take nothing from the scan's own. A scan whose titles all have
their posters saved starts no run. [CACHING.md](CACHING.md#the-artwork-cache) says which poster is saved and
when the saving stops.

## Metadata providers

A metadata provider anchors each title on the IDs its sources hold and hands its titles to the
final merge. When a scan's enrichment runs in lanes, each provider runs as a lane of its own
beside the media managers, the media servers, media info, and the other provider, as
[A provider's lane](#a-providers-lane) says. A scan without lanes runs each provider's phase in
the scanning process after every media manager and media server phase and before the final
merge. [METADATA_PROVIDERS.md](METADATA_PROVIDERS.md) is the role's contract beyond the scan.

| Scan | `MetadataProviderPassKind` | Scope | Fetches |
|---|---|---|---|
| A library path's choices saved | `Owed` | The owed list | A title of it whose stored answer is not current |
| Library Scan | `Changed` | The changed-title ledger and the owed list | A title with no row, a failed last fetch, a moved ID, or a row asked in another order, language, or country, and searches for a title no source names |
| Scan & Update, Search Missing | `Missing` | Every movie and series title in scope, and the owed list | The same |
| Get Latest from the provider | `Every` | Every movie and series title in scope, and the owed list | Every title |
| Deep Scan & Update | `Every`, rechecked | Every movie and series title in scope, and the owed list | Every title, writing only the rows whose answer differs |
| Get Recent Changes from Metadata Providers | `Refresh` | The titles the provider's change feed names since its last read, those asked in another language or country, and the owed list | Every title of its scope |

- Search Missing on a Missing view of Metadata Matches runs one provider's `Missing` pass over
  every library and nothing else, so it walks no disk. Its `search-missing-<type>` preset runs
  under that provider's Get Latest task.
- Saving a library path's language, country, or episode order owes the titles it makes due and runs
  the provider's `Owed` pass, the `fetch-owed-<type>` preset of its Get Latest task. It fetches and
  searches nothing else.
- A plain scan that found nothing new reads the owed list and makes no request when it is empty.
  The owed list retires itself, because an answer deletes the row, so it is the absence-driven
  shape this contract allows.
- Every pass but the owed one and the refresh searches by name for a title no source names, once the media
  managers and media servers that cover it have answered. A plain scan therefore fills in a new
  title with no ID itself, and an unchanged attempt keeps it from searching twice. A title whose
  every ID the provider no longer holds, or whose records name another work, is searched in the
  same chunk, so its first scan answers it too.
- Each connection keeps its own owed rows. A pass owes every title the scan found before it
  fetches or searches, and the answer settles the row, so a pass that stops partway leaves owed
  what it had not answered. A title stays owed when the provider was held unavailable, the pass
  ended first, a fetch failed for a reason other than "not found", the search waited on a
  source, or every ID was gone or refused in a refresh, which cannot search. The next scan that
  covers the title works those rows, so a new title never waits for Scan & Update.
- A fetch the provider answered with a failure counts in the row's `failures` and waits
  `METADATA_PROVIDER_OWED_FETCH_RETRY_HOURS` before the next try, four times longer after each
  further failure: 1, 4, and 16 hours. The fourth such failure settles the row, and the failed
  title row leaves the title to Scan & Update. An outage, a held provider, or a pass that ended
  counts nothing, because the provider did not answer.
- Scan & Update fetches only what is missing, because the daily refresh keeps the rest fresh.
  Get Latest from the provider refetches every title when a person asks. Deep Scan & Update
  refetches every title too, compares each answer with the stored rows, and writes only what
  differs, as [Deep Scan & Update rechecks every source](#deep-scan--update-rechecks-every-source)
  says.
- The refresh reads the feed one day per request, because TMDB serves at most 500 pages and a day
  of movie changes took 186 on 2026-11-13. It starts at the day every held title is covered
  through, the feed's mark or the oldest fetch when that is later. Coverage older than
  `METADATA_PROVIDER_CHANGE_FEED_WINDOW_DAYS`, 60, also refetches every title last fetched before
  that window, and a day too large to read whole refetches every title fetched before that day
  ended. That is the proof "Fetching less is only allowed when the pass can PROVE it fetched
  enough" asks for.
- The refresh also refetches every title last fetched `METADATA_PROVIDER_REFETCH_AGE_DAYS` ago or
  more, 150, because TMDB's API terms forbid keeping its data for more than six months, and the
  day's slice of the oldest titles, so no day refetches a library fetched in one day.
  [METADATA_PROVIDERS.md "What the daily refresh fetches"](METADATA_PROVIDERS.md#what-the-daily-refresh-fetches)
  sizes the slice.
- The final merge repays every owed merge, the `title-merge` rows of the ledger, through
  `mergeTitlesAfterSourceRemoval()`, because a failed fetch can clear the data that was a title's
  only source of a value. The clear writes the row in its own transaction, so a scan stopped before
  its final merge leaves the debt for the next scan or the daily sweep. A scan that changed no title
  repays them too, whenever the ledger owes one, because owed work never waits for an unrelated
  change, and it pays one lookup of the ledger when it owes none.
- A series' seasons and episodes are fetched with its title, in the order `EpisodeOrderChain`
  resolves. A series whose stored episodes were fetched in another order is due, so a changed
  order refetches it on the next pass of any kind that covers it. So is a title asked in another
  language or country, or before that was recorded. A plain scan covers the titles it found or
  changed, so a changed setting never turns one into a refetch of the library. The next daily refresh
  or Scan & Update fetches the rest, whichever runs first.
- A new series gets every episode order TMDB and TheTVDB offer for it from the pass that finds it,
  whether or not its files fit Aired, and the pass asks only for the orders Tabularr does not hold.
  A later pass asks again only for a series the provider's change feed lists as changed, or whose
  files stopped fitting Aired, or that a media server comes to show in an order it does not hold.
  Scan & Update fetches no held order again. Aired is not stored a second time for a series whose
  files fit it, because its episodes are the provider's episodes the pass stores.
  [METADATA_PROVIDERS.md "How the files fit an order"](METADATA_PROVIDERS.md#how-the-files-fit-an-order)
  holds the rule, and the Fetch Other Orders task brings a library scanned before it up once, which
  Tabularr starts by itself after such an update, as that section's list says.
- The episode map is built inside the merges a scan already makes, over the titles they cover, and
  sends no request. A title's first fill may ask TMDB for the episodes the map leaves open, in the
  pass that fetched them and once per ID.
- The phase skips a provider the connection monitor holds unavailable. A pass also ends after five
  requests in a row with no answer, 24 answers in a row with a server error, a refused key, or three
  requests in a row still rate limited after their retries, and stops when the database refuses its
  writes, and the next run resumes.
- Music titles are never in scope, because no provider serves albums.

### A metadata provider turned on after a scan

A plain scan's provider pass covers the titles that scan found and the owed list, so a title found
while TMDB or TheTVDB was off, or before it was added, is in no pass of that provider until
something owes it. A save that makes a metadata provider usable therefore owes that provider every
movie and series title it holds no match for, which is every such title with no
`metadataprovider_titles` row of the connection, a title it searched before and found nothing for
included. A provider becomes usable when Setup or the
Connections page adds it, turns it back on, or gives it a key, and when a restore or a settings
bundle import brings it, and each of these saves goes through the `ConnectionServingSave` bracket,
whose `ProvidersTurnedOn` compares the usable providers before and after the save.

- The save also queues Get Latest from that provider, as adding it does. That run's `Every` pass
  covers every movie and series title and searches by name for each title no source names, so the
  titles are matched without waiting for a scan.
- A title the save owes stays owed until a pass of the provider answers for it, so when the queued
  run is canceled, the next plain scans work the owed list, fetch each title by the IDs its
  sources hold, and search by name for each one no source names, from the folder name and year
  Tabularr reads. Each title then ends matched, or waiting in Metadata Matches for a person. A
  scan's pass that does not fetch every title, as a plain scan's does not, takes at most
  `METADATA_PROVIDER_OWED_TITLES_PER_PASS` owed titles, 1,000, oldest first, beyond the titles of
  its own scope, because a provider turned on for a large library owes it every title, and a scan
  that worked 46,605 of them would hold the scan queue for about 3.8 hours, so a file found
  meanwhile would wait for it. The rest stay owed for the next scans, and Get Latest, whose pass
  fetches every title, works the whole list, as Get Recent Changes from Metadata Providers does.
  A title of that share which the pass worked and left owed, as it leaves a title no source names
  while no pass searches, goes to the back of the owed list, so the next scan's share reaches the
  titles behind it rather than taking the same 1,000 again.
- While Match Titles by Name is off, no pass searches, so a title no source names stays owed, and
  the first pass after it is turned on searches it.
- A title the provider already owes keeps its place, its failures, and its wait. A save that leaves
  a provider usable owes nothing and queues nothing.
- The scan's step for the provider counts the owed titles it worked, so a pass whose titles all
  waited on a source or on the search reads as the titles it worked rather than "nothing to do".

### A provider's lane

A provider needs a title's anchor, not the whole scan's. A title whose IDs are stored, or that a
person, its folder's token, or its NFO file anchors, needs nothing from this scan's sources. A
title a source names for the first time can go once the sources covering it have answered. TMDB
reads nothing TheTVDB writes, and the episode map is built in the final merge, so the two
providers need nothing from each other either. A provider's work is requests its own throttle
paces and answers to read, which crowds no other lane.

So a scan whose enrichment runs in lanes runs each provider with a `Changed`, `Missing`, or
`Every` pass as a lane of its own, `MetadataProviderLaneRunner` in `bin/scan-enrich.php`. It
starts with the other lanes and never waits in the queue, because it waits on their answers.
The lane limit does not count it, but Automatic plans one lane's share of memory for it before
it counts the others, as
[Running phases in parallel changes WHEN, never WHAT](#running-phases-in-parallel-changes-when-never-what)
says. Its pass is the sequential phase's, with the same scope, owed rows, and throttle, worked in
rounds:

| Round | Works | Fetches |
|---|---|---|
| The first | Every title of the pass and the owed list | Each title a person, its folder's token, or its NFO file anchors, and each title whose every covering source has answered, which a stored ID from an earlier scan shows |
| Each later one | The titles a round left, and those whose anchor inputs changed since a round worked them | Each title whose every covering source has now answered, and each title whose anchor moved |
| The last | The same, once every source has answered | Every title still due, and the search by name for the titles no source names |

- A source has answered for a title as `MetadataProviderMatchReadiness` decides for a search:
  each usable media manager and media server covering the title holds it, probed it, or recorded
  that it does not hold it.
- A source that moves an anchor to another record has the title fetched again. One that moves
  it to the record the lane fetched this scan, as Sonarr naming the ID the folder's token named,
  writes the new anchor onto the row with no request. Anchor priority and the ID conflict are
  [METADATA_PROVIDERS.md "Which ID wins"](METADATA_PROVIDERS.md#which-id-wins)'s.
- The scanning process tells the lane through its inbox, `LaneInbox`: when another lane ends,
  when media info's walk changes and wave 2 end, the titles they added to the ledger, and that
  every source has answered once the unlisted check is done.
- A lane that has worked a round and finds nothing in its inbox saves its bookkeeping and ends
  its process, because the wait for the media managers and media servers can last hours and
  gives it nothing to do, and PHP keeps the peak of a round's memory until its process ends. The
  bookkeeping is the rounds' titles, the anchor digest each was worked at, the titles still open,
  how far the lane read its inbox, and each connection's pass: its counts and stats for the
  final merge, the conversions and misses it read or recorded, each media server's library
  folders, which cost a request each, and the titles it already fetched. It goes in
  `runtime.scan_provider_lane_states`, one row per scan run and lane, keyed by the run's lane
  folder, and holds no key or token.
- The scan starts an ended lane again, as its next pass, when it has something to tell it: titles
  it found since, a source that answered, or the word that every source has answered. It also
  starts the lane when its inbox holds a line posted while the lane was ending, and every
  `SCAN_PROVIDER_LANE_SWEEP_SECONDS`, 300 s, while a source lane runs or wave 2 works, so a title
  a long source answers is fetched before that source ends. While only media info runs, nothing
  can move an anchor, so the lane stays ended. The new process reads the bookkeeping back, reads
  the anchors once, works a round if something is due, and ends again when nothing is.
- The events the scan posts to an ended lane are written once the lane runs again, so a scan
  killed in between leaves no line that no lane reads.
- A person's match in Metadata Matches during the scan, or another job's write to a media manager's
  or media server's rows, moves an anchor without telling the lane. The last round reads every
  title's anchor, so such a title is fetched in this scan, later than a lane waiting in its
  process might have fetched it, and with the same request.
- A later pass whose bookkeeping is missing treats every title of its scope as due and owes each
  one to the final merge, because the lost row named the titles the earlier passes wrote. A lost
  row costs time and never skips a title.
- A lane the scan gave no state key, whose bookkeeping cannot be saved, or whose line saying it
  ended cannot be written to its progress file, such as on a full disk, waits in its process
  instead, because the scan reads a lane with no such line as done and would never run its last
  round. It gives the memory back through `MemoryReclaimer` when it starts to wait for the next
  round, and only then rather than on each poll of its inbox, because the release also empties
  the lane's SQLite cache, which the next round fills again. It reads its titles' anchors again
  every `SCAN_PROVIDER_LANE_SWEEP_SECONDS` while the scan tells it nothing.
- The scan deletes its lanes' bookkeeping when it ends. A scan that Cancel or its time limit
  stops runs no cleanup of its own, so the process that ended its worker deletes the rows of
  every scanning process that is gone, and a scan whose process was killed any other way leaves
  them to the next scan's start, which deletes them the same way.
- An ended lane runs no process, so the stall watchdog never stops one. One the scan never
  started again closed none of its passes, so its outcome is not complete.
- A title wave 2 or the media info gap fill adds after the lane started is owed and fetched in
  the same scan.
- The lane writes its rows and merges nothing, as every lane does. The final merge covers its
  titles, and the scan's merge when the connection lanes finish leaves them to it.
- A canceled scan, or a scanning process that is gone, stops the pass at its next chunk, so it
  sends nothing more and its owed rows wait for the next scan. A stopped pass records nothing
  about the provider.
- A title an earlier search matched waits for the last round, where the match step decides it
  again, as it does in a scan without lanes.
- An `Every` pass forces each title until a round settles it, so a title a round held is still
  forced in the round that works it.
- A lane that stops owes the titles the scan told it about. A lane that exits without its
  summary, in its first pass or a later one, or that the scan could not tell something or start
  again, has the scan owe the provider every title of the ledger, so the next scan that covers
  them fetches them.
- After the unlisted check each provider's stage waits for its lane and shows what is left of
  its pass: the titles the sources answered last, the anchors they moved, and the searches.
- The refresh and the owed pass never run as lanes. Neither reads what the scan's sources write.

## A file still being written waits for the scan after the write

A scan that finds a new file, or a file that changed at its own path, asks
`FileStillWritten` whether the file is still being written before it gives the file a row. The
question is the one a task asks before it touches a file, `MtimeRecencyProbe` under the File Use
Checks settings, and only its proof of a write counts: a file modified in the last two minutes
whose end will not decode, or whose size or modified time moved while its end was decoded or
within 2 seconds of its last write, as [FILE_USE.md](FILE_USE.md#copy-completeness) says. A
transport stream names no length in its header, so the end that has been copied decodes, and only
the growth gives the copy away. The look costs a file whose last write was under 2 seconds before
at most 3 seconds, and every other file nothing. A file merely modified in the last two minutes is read, because
the folder watcher's scan follows the last write of a copy by its quiet period, 15 seconds, and a
finished file left by that scan would wait for a scan that nothing starts.

A modified time ahead of the server's clock, up to an hour ahead, is proof of a write too, because
a share whose clock runs ahead gives a copy in flight its own time, so the file waits until the
server's clock passes that time and the two minutes after it, and its end is not read. A time
farther ahead is a wrong time and reads as settled. A share whose clock runs more than two minutes
behind the server's gives a copy in flight an older time, which no check tells from a finished
file, so such a share needs its clock set to agree with the server's, as
[FILE_USE.md](FILE_USE.md#modification-time) says.

Such a file is left as it is. A file copied over a library file keeps its row, its MediaInfo, and
its matches, so a player open on it plays on, and a new file gets no row yet. The path was counted
as seen, so no row is marked missing, and the run's closing sentence counts the files it left and
says the next scan of their folders reads them. `ScanStats::getStillWritten()` holds the count.

Which scan reads the file once the write ends:

| Setup | The scan after the write |
|---|---|
| Any | The scan that left the file queues one plain scan of its folder, through `StillWrittenScanLauncher`, for the end of the file-use check's hot window, two minutes later. A file that lies in a library's own folder, or in a folder that holds a library, is scanned alone, because a scan of that folder walks the whole library, so such a file that is renamed once its write ends, as a download client renames a `.part` file, is found by the folder watcher, a page, or the next scan of the library instead. A scan that leaves the file again while that scan waits launches the same scan again, which moves its start later rather than adding another. When the queued scan finds the file still being written, it queues the next one twice as far ahead as it waited, up to 16 minutes, so a file written for three hours is scanned about fourteen times rather than ninety, and a file that never stops changing four times an hour. |
| Folder watcher on, and the write made on this machine or through its mount | The copy's last write is a `close_write` event, so the watcher scans the folder after its quiet period and reads the finished file first. |
| A page that shows the file, while Auto-Scan Folders with Changed Files is on | Check Files on Disk queues a Scan & Update of the folder, because the file changed after the last such scan started, and it may read the file first. |

The queued scan is the one that holds for a share written by another machine, which the watcher
does not see, a library with the watcher off, and a file no page shows. A scan that another reason
started first leaves it a walk of a folder whose files are read already.

A scan of the same folder made while the write goes on leaves the file again, so a page left open
on a file copied in place for eight minutes queues a Scan & Update at each check of its rows, as
before, and each one keeps the row where each one gave a new row before.

## Files that trade names are left as they are

While files trade names, one of them waits in a hidden folder and another can be at its path, so a
library scan that took the disk as it is then would mark a waiting file missing and register a file
under the number of another one. The same holds between a stop in the middle of a trade and Finish
Stopped Renames, which gives every file a name. A scan therefore asks `UnfinishedTradeFiles` after it
read the disk, and leaves every path that an unfinished trade names, the sidecars and the folders
beside the videos included. `FileChangeClassifier` answers `FileClass::InTrade` for such a file it
meets, and the missing files pass leaves out such a row before it asks the disk. The run or the
finisher moves the records itself once each file has its name, so no library scan is owed for them.
The rows are read again for every file that is new or changed and once for the missing files, because
a trade can begin or end while a scan runs.

## A file without a title

A picture or an nfo in a music library's artist folder has no title, as
[MEDIA_IDENTITY.md "A file without a title"](MEDIA_IDENTITY.md#a-file-without-a-title) says, and
costs a plain scan nothing. So has a file kept loose on a Movie path that is neither video nor
audio and pairs with no film. One that pairs with a film takes the film's title, as a side file
kept loose on an Other path or in a work folder takes the title of the video it pairs with, as
[MEDIA_IDENTITY.md "A side file of a film kept loose joins the film's title"](MEDIA_IDENTITY.md#a-side-file-of-a-film-kept-loose-joins-the-films-title)
says, and its title path is the film's on every scan, so an unchanged one is a fast-path hit too.
Each scan reads the film of such a file with one range of the title path index for each name the
film could have, its own name up to each dot, hyphen, or underscore, longest first, and stops at the
first that a film holds.

- An unchanged one is a fast-path hit from the live snapshot, read from memory.
- Its folder owes no media manager read, it claims no moved title, and it enters no ledger.
- It joins its album when the album's title is created, inside that write and below that title
  folder alone. A side file joins its film when the film's title is created, inside that write,
  from the files without a title whose paths start with the film's name. No pass looks for files
  waiting for a title, so none repeats on later scans.
- A title held by a live row of the snapshot sends it to the slow path, which joins it. That
  is the one repair, and it retires its own candidate.

## NFO files

While NFO reading is on for a path, a plain scan also reads an NFO file whose size or modified time
changed, and reads no NFO that stayed the same. A new item's NFO is read by the scan that finds it.

- A file on disk that changed is not a source asked again about what it answered, because the file
  that answered is gone. It is the same rule a video that changed takes.
- Reading is off until a library path turns it on. With every path off and no file this installation wrote, a scan
  does no work for NFO files but one query whether there is one, and its plan has no phase for them.
- A path that reads none and holds files this installation wrote is noted too, because what those give goes once one
  is gone or somebody changed it. A scan there opens a file only when it is one of those and its size or
  modified time changed, or when it is new and has the size and modified time of one that may have moved.
- The walk lists every folder already, and a noted file is stat'd once with the walk's own stat. The
  comparison is one range read of `nfo_files` per slice. A scan of an album folder alone stats the
  `artist.nfo` of the folder above and lists that folder, because its walk does not.
- The files of artists are joined to their people again after the final merge, which is three queries, and
  none where no file of an artist was read. The people come from tags, so a file cannot be joined once for good.
- The read of a new or changed file is owed in `nfo_files.read_owed`, which the read settles, so a
  scan that stops leaves the rest to the next scan of those folders. A file that cannot be read is
  opened once per scan, as a file with no edge hash is, and one on storage that is away is not.
- The pass scales with the delta. A scan that finds nothing new opens no NFO file and writes nothing.
- The read writes no `media_files` row, and puts no title in the changed-title ledger. It owes a merge
  of each title whose values it changed, which the final merge repays after its own titles, and alone
  when it has none.
- A read that changes the IDs a title's file names owes the title a provider fetch, which the provider
  pass of the same scan works. A title that stands on another source's ID owes none, and one that stands
  on its folder's ID owes one only where the file may raise or clear its ID Conflict. A series whose file
  names another episode order owes one too.
- Get Latest from NFO Files is the refresh, which rewrites every file. Deep Scan & Update reads every
  file again too, but writes only one whose content hash differs from the stored one, so it catches a
  file edited in place with its size and modified time kept. [NFO_FILES.md](NFO_FILES.md) has the rest.

## The progress bar spends time

The bar of a scan that walks the files, a plain scan, Scan & Update, or Deep Scan & Update, is
the share of the scan's predicted time that has passed. As each slice of the walk returns,
`ScanWorkloadCounter` counts what it found: the files the database already holds, the new files
by class, which is audio, video, or other by extension, and the new titles they name, music,
series, or other. Each step of the plan turns that count into its own seconds, from the costs
a large library's first scans, the plain scan after them, and its Scan & Update measured, which the
step's class in `Library\Scanner\Progress` and each connection type's `ConnectionScanWeights`
hold. Re-read MediaInfo and the force passes that do not walk keep the calibrated weights.

The bar knows no step by name. A step declares its work in seconds and says how far through it
it is: the walk and media info earn their time file by file at each file's class's cost, and
every other step by its own count of the units it works. `ScanTimeline` sums the predicted and
earned seconds over the plan, a finished step at the time it took, the running step at the time
it has run plus its estimate for what is left, and a step still to come at its estimate. The steps
that run at the same time are the lanes of one `ScanLaneGroup`, which counts wave 1 as long as
its slowest lane and each held lane's wave-2 passes after it. A step that needs to know of
another asks every step a question, as the merge asks each source what share of its titles it
changed, so a new scan step is a class of its own and a line in `ScanStepCatalog`.

| Step | Cost |
|---|---|
| The walk's comparison | 17.3 ms a new audio file, 35.6 ms any other new file, 107 µs a file it already holds, the files of the slices not walked yet included |
| Media info | 18.8 ms an audio file and 47.4 ms a video file with 8 reads at once at Standard parse speed, scaled by `mediainfo_workers`, and a ninth of that at Fast. While Detailed MediaInfo is Automatic, a scan that finds up to 100 new files reads them in detail, so they are priced at Standard, and the MediaInfo step says so again when it sizes its files |
| A media manager or media server | the new albums at its own cost per held album, which is all it adds while media info runs. A media manager whose connections have a pace reads them at it instead: each folder that holds a new album as one artist, each new album, and the artist list once, at the slowest pace of the type's usable connections, and a pace that never read the list prices it at the type's constant |
| A forced media manager's first pass, in Scan & Update and Deep Scan & Update | every title of its kind in scope, the database's and the walk's new ones, at its type's `forcedTitleMicroseconds`: 98 ms for Sonarr and an unmeasured type, 64 ms for Radarr, and 146 ms for Lidarr, whose new albums wait for wave 2 |
| A forced media server's first pass | every file in scope at its type's walk cost, its music left for wave 2 when the walk found new music |
| A media server reading an unsettled library | every file of the library at its type's walk cost, 1.94 ms for Plex, 2.71 ms for Emby, and 5.34 ms for Jellyfin and an unmeasured server, plus one request per library |
| A metadata provider | every new series at its `ConnectionScanWeights::$seriesTitleMicroseconds`, 174 ms for TMDB and an unmeasured provider and 123 ms for TheTVDB, every other new title that is not music at its `$titleMicroseconds`, 45 ms for TMDB and 63 ms for TheTVDB and an unmeasured provider, and 220 µs every other title it holds. A deep scan's pass asks about every movie and series in scope, the database's too, so it is priced at its requests a title at the rate limiter's 20 a second, which `ConnectionScanWeights` holds: 1 request a movie for both, and 3.42 a series for TMDB and 3.67 for TheTVDB, measured on the lab's large copy, where a movie took 50 ms and a series about 200 ms |
| Companions and the unlisted check | 18 µs a title and 56 µs a file |
| The merge | every title in scope after a forced pass and the walk's new titles otherwise, at 1.13 ms a title no source changed, and 5 ms a title a source changed plus 25 µs for each of its files. Until the scan counts the changed titles as the merge starts, the largest share any provider's pass has found changed so far stands for them. Guest 941 merged 938 series whose provider data had all changed, 34,923 files, in about 5.5 s |
| The merges owed | 1.13 ms for each title the ledger owes a merge, which the merge step repays after its own titles and counts as part of its step. A connection turned on or off owes a merge of every title it touches, which the scan owes before it counts them when the save recorded the connection alone, and on guest 941 the repayment of about 69,500 of them took 84 s of a Deep Scan & Update's 296 s while the bar stood at 99% |
| Media info beside the media servers' lanes | 4 times its cost while their first pass runs, which takes 20 s and 30 ms a title of the largest server lane's own list |
| A media manager's owed reads in wave 2 | each owed title at its type's cost, 139 ms for Lidarr, which the lab measured for 14 albums whose artist Tabularr stored, in 1.62 and 2.26 s, and 21 ms for Radarr, Sonarr, and an unmeasured type. A pass that holds an album with no stored artist also reads Lidarr's artist list once, priced once at 1.45 s, the gap the lab measured between 1.59 s an album with the list and 139 ms without it. Those costs were measured on a Lidarr of 3,160 artists and stand only for a Lidarr connection that has no pace of its own yet. Each pass that walks a Lidarr connection's artists times it in three parts, the artist list, the tracks of each album, and the rest, which is the artists' part, and `MediaManagerReadPaces` keeps that pace in `runtime.mediamanager_read_paces`. The next scan prices the connection's owed reads at it: one artist for each stored artist of an owed album and one for each album with none, each album, and the list once when an album has no stored artist, at the slowest pace of the type's connections. A walk that failed keeps no pace |
| The fixed reads after the group | 1.23 s for each media server the unlisted check reads, and 3.5 s for each metadata provider, before their first unit |

- A sliced walk sizes the slices it has yet to reach before it reaches them. The planner counts
  only the files the database holds, so after a purge or on a new library a slice it sized near
  0 can hold tens of thousands of files. Before the first slice the scan asks the media servers what
  the scope's unscanned library folders hold, through `UnscannedFileCounter`, which gives
  Setup's First Scan step its count, less the files the database holds there. The files the
  walk finds replace their part of that count. With no count, as with no media server, the
  slices the database holds nothing in are sized by the walk's own rate, the new media files of
  an average walked slice. The larger of the two stands, and every step after the walk is sized
  for the whole walk, in the mix of files and titles the walk has found so far.
- While the walk runs the bar stays within the walk's share of the predicted time. A slice
  larger than its size grows the scan's time behind a bar that keeps what it spent. A large library's
  first scan after a purge met 12 slices, sized each only as it reached it, and read 85% when
  its walk ended at a third of the scan.
- A step that counts its own work is resized by that count. Media info takes its queued files'
  classes, and the providers, the companion check, the unlisted check, and the merge take their
  totals.
- A finished step counts the time it took. The running step counts the time it has run plus
  its remaining share of its estimate, and a step still to come counts its estimate. In the
  parallel group, wave 1 counts its own time the same way.
- The walk's comparison and media info earn each file at its class's cost. Production walked
  and read its music first, and an audio file cost it a third of a video file, so one cost for
  every file put the bar 12 points ahead. The walk queues each new file with its class. The
  gap fill keeps that class and classes a file an earlier scan left unread by its stored
  extension. A large library's first scan of 2026-11-17 lost every class to the gap fill, and its
  bar ran 9 points ahead through the music.
- A scan stopped after its first write into a library leaves that library's media-server settle
  open, and the next plain scan reads the title folders of the files it added there on each
  media server that had settled it, and the roots of a library a server never settled, as after
  the server was added, on that server alone. As the walk first returns,
  `MediaServerFillEstimate` prices that read through the same scope dispatch the pass runs.
  The group holds each such server's first pass at half its lane, and its wave-2 pass spends
  the priced time.
- Each update spends the band left in proportion to the time earned since over the time now
  left. The bar never rewinds, and it holds at 99 until the last step ends.
- Each step after the furthest one begun keeps one point of the bar,
  `SettingsRegistry::SCAN_STEP_RESERVE_PERCENT`, which `ScanPlan::timeShareCeiling()` holds, and
  spends it once it runs. A step that runs far past its estimate therefore stops below the later
  steps' points instead of carrying the bar to 99 before they begin. A Library Scan of the sixth
  purge read 99 percent for an hour of media server reads at step 8 of 13. The price is that in
  the last minutes of a scan whose last steps are short, the bar trails the time by those points.
- Media info that has read a tenth of its files for 10 s is sized by its pace when that pace is
  slower than its estimate, as a metadata provider is, because its costs were measured on a fast
  disk. That holds both when it runs as its own step and when it reads beside the connections in
  the scan's first group, where its pace sizes what wave 1 has left. On a lab guest at 2 Mbit/s a
  scan of 400 new files read 96% at 70% of its time and then stood at 96 to 98% while the reads
  took the rest, and the same reads beside a connection read 96% at 66% of the time.
- A walk that runs `WalkStep::SLOW_FACTOR` or more times slower than its estimate prices media
  info at its own factor, up to `WalkStep::SLOWDOWN_CAP`, because the reads come from the
  share the walk lists. The factor is the walk's time over the cost of the files it has compared,
  taken once it has run 10 s and compared a tenth of its estimate and again at each update until
  it ends, because the bar never rewinds and would otherwise climb against media info's fast-disk
  estimate while the walk runs. `WalkStep::beforeTick()` tells it to every step that reads from
  the shares, and media info scales its estimate and the time each read earns alike. On a lab guest's
  Samba share with 20 ms added each way, 300 new files walked 4.5 times slower than their estimate,
  and the bar read 64 to 66% when the walk ended at a fifth of the scan's time, where it read 89%
  before. A large library's own walks ran 1.02 to 1.19 times their estimate, under the factor.
- That factor scales the Standard price of a read even while the scan reads at Fast, because a
  read over a slow share is network round trips, which Fast does not save: the same guest read a
  file over that share in 437 ms at Standard and 544 ms at Fast. A scan of 303 new files there,
  read at Fast with 2 reads at once, put its bar at 70%, 82%, and 89% at a quarter, half, and 70%
  of its time while Fast's ninth priced each read, and at 20%, 45%, and 65% priced from the
  Standard cost. `MediaInfoReadCosts::fileSeconds()` drops the Fast speedup while the slowdown
  is above 1, and a walk under the factor leaves a fast disk's reads at Fast's price.
- Media info reads slower while the media servers' lanes run their first pass beside it.
  A large library's repeat scan of 2026-11-20 read 211 video files in 41.9 s where they cost 10.0 s,
  and its first scan read 27 audio files a second beside six lanes against 120 once the media
  servers' lanes had ended. The part of media info left inside the lanes' expected first pass
  takes 4 times as long. A file read there earns only its cost, because the first scan read its
  music there at about twice its cost, and earning four times put the bar 4 points ahead.
- A media manager's owed reads are priced as the walk first returns, with the media servers'
  unsettled libraries, from `MediaManagerScanSync::countOwedTitles()`. Lidarr's are the dearest:
  14 owed albums took 22.3 s of wave 2 on a large library's repeat scan, which held no album, so the
  bar priced none of it.
- The unlisted check and each provider open with reads that take seconds whatever they count,
  3.7 s and 7.0 s on that scan, and a step with nothing to count adds none. The unlisted check
  opens what each media server of the scan read, its folders and its marks, so its opening is
  priced at 1.23 s for each media server in the plan: that scan read three, guest 941's Deep Scan
  & Update read three and took 2.3 s with nothing changed, and guest 949's Music scan read none and
  took 5 ms, where the fixed 3.7 s held the bar at 42% when the check began.
- Scan & Update and Deep Scan & Update force their media managers and media servers to read
  every title in scope, which `ScanPlan::forces()` names. Before the walk the scan counts the
  titles the database holds in scope by kind, through `ScanWorkloadCounter::titlesInScope()`,
  one grouped count per outermost folder. Each forced lane's first pass runs beside media info,
  and wave 1 lasts as long as the slowest of them and media info. A lane is sized by its
  estimate until it has done a tenth of its pass, and then by its own pace, because a remote
  server answers at its own speed. Media info reads slower for as long as the slowest forced
  media server runs beside it.
- A metadata provider's pass is sized by the fetches the scan counts before it,
  `MetadataProviderDueTitles`: each title of its scope with no row, a failed fetch, or a row asked
  in another language or country than the install's, and each title the connection owes. An
  `Every` pass owes its whole scope. The count takes about 0.2 s a provider on a large library.
  It cannot see a moved ID or a series due for its episodes in another order, so once the pass
  has run 10 s and worked a tenth of its titles its own pace sizes it. A large library's Scan & Update
  of 2026-11-24 fetched every series of the library it scanned for 11 of its 15 minutes, because
  every row was due that day. Sized by the walk's new titles its replay ran 64.6 points ahead,
  and sized by the count within 3.
- A provider whose lane runs beside the group counts its stage still to come as its opening reads
  and the part of its fetches the lane has not done, less the time the group and the stages before
  it still take. A scan that runs its enrichment in lanes expects its providers as lanes from its
  start, and the scan clears that when it runs them as phases after all. A first scan's lanes
  finish beside media info, so each provider's stage counts its opening reads alone. Counted as
  stages still to come, the lanes held a large library's first scan 12.1 points behind its elapsed time.
- While its lane fetches beside the group a provider's row is active with the lane's count and the
  note `fetching beside the other lanes`. Its stage then starts from that count, and its row times
  the lane from the group's start. The bar spends only the stage's own time, because the group's
  time holds the rest.

Replayed through the real reporter, a large library's first scan of 2026-11-17 reads within 3 points
of its elapsed time throughout, with the providers and without them
(`ScanProgressReporterFirstScanReplayTest`). That scan takes 14.3 hours without them and 16.2
with them, because a first scan owes each provider every movie and series
there. The plain scan after it reads within 3 points of its 14 minutes
(`ScanProgressReporterRepeatScanReplayTest`). An earlier scan stopped 4 s in had left one
library unsettled, and the three media servers' walks of it were 11 of those minutes. Unpriced,
they held the bar at 99 for 12 minutes. The plain scan of 2026-11-20, job 6, found 202 new
files and read 93% at 54% of its 180 s. Replayed with the terms above it leads by at most 12
points, at the walk's end (`ScanProgressReporterNewFilesReplayTest`), because that walk compared
its known files at 131 µs each where their cost is 107 µs. A wrong estimate is what moves the
bar off the clock.

A large library's first scan after a purge, walked in 12 slices, reads 33% when its walk ends at 35%
of the scan and keeps within 5 points of its elapsed time, with the media servers' count
(`ScanProgressReporterSlicedFirstScanReplayTest`). With no count the walk still ends at 33%,
and the bar waits there for the walk's last stretch, because nothing sizes its largest slice
before the walk reaches it. `ScanProgressReporterSlicedWalkShapesTest` walks the same slices in
Scan & Update, Deep Scan & Update, a scan with no media server, and a music scan.

`ScanProgressReporterScanAndUpdateReplayTest` replays a large library's Scan & Update of its series
library from `production-scan-and-update.csv`, every count and time read at a fifth, and Scan &
Update and Deep Scan & Update after a purge, which production has not run: the purge's sliced
first scan with forced lanes at that Scan & Update's rates. The Scan & Update keeps within 5
points of its elapsed time with providers that fetch only what is due. After a purge both keep
within 5 points with the media servers' count and read 33% when the walk ends. With the
weights they read 1% there and lagged 34 points, and one percent held for up to 5 hours.

## First scan

A library has had its first scan when every live path of it that holds anything has been
walked to the end once. The scan stamps `library_paths.first_scanned_at` through
`LibraryFirstScans::recordWalked()` for each root it walked to the end, and the stamp covers
every library path at or under that root. A root lost partway or skipped as unreachable stamps
nothing, so it keeps warning until a later walk finishes it. A walk below a library path stamps
nothing, because it never saw the whole path. A work folder is never pending, because no scan
fills it.

An unstamped path is pending only while its folder lists at least one entry. An empty folder,
a missing one, and a share that gives no answer hold nothing a scan has yet to read, so a
library such as an empty Trash never holds the notice open. `pendingFor()` lists only the
unstamped paths, through `UnreachableRootGuard`, so a silent share costs its patience once.

Purge Scanned Data is the one thing that clears a stamp, and it clears the record that the
first scan started, which the next section describes, with it. `LibraryDataPurger` clears the stamps
of the purged library's paths, or of every path at, above, or under the purged folder, in the
purge's own transaction, and also when the scope held nothing left to purge. The scan after a
purge reads every file anew, so it is a first scan to the gate.

Migration V184 stamps every path of a library that already holds an indexed file, so an
upgrade does not warn about libraries a user has used for years.

### Before a library's first scan has started

A person who chose Later on Setup's First Scan step expects nothing to scan until they start
it. So the folder watcher, Get Recent Changes from Managers and Servers, a trigger from Sonarr, Radarr, Lidarr, or
Bazarr, and a schedule queue no scan of a library path whose first scan has not started, and
add none of its folders to a scan already queued. A scan they queue for other folders still
runs. A person's scan, a script trigger's, and the API's run as before, and so does Run Now on
a schedule, because a person presses it.

A scheduled scan of every library names each library path when it starts, so it leaves out the
paths that have not started and reads the rest. Its job carries the names of the libraries it
left out in the `first_scan_left_out` option, and `LibraryScanSystemTask` writes one line into
the task log that names each of them and says that their first scan has not started. When no
path is left, the schedule starts no run, and the launch answers with a warning that names the
libraries, which is the one Events row of that scheduled time. The schedule tries again at its
next time.

A path has started its first scan once a library scan has indexed a file under it, which
`library_paths.first_scan_started_at` records, or once it holds a stamp. `ScannedFilePipeline`
sets the record through `LibraryFirstScans::recordStarted()` the first time a walk of that scan
indexes a file under a path that has none, and `recordWalked()` sets it with the stamp. Nothing
else sets it, so a task that registers its output through `LiveFileRegistrar::register()`, such
as a conversion that writes a new file beside its source, leaves the path waiting, although its
file row lies under the path. A scan that a person, Setup, the API, or a script queued starts it
too, while that scan is active or queued and reaches the path. A first scan stopped before it
indexed a file therefore leaves the path not started, and one stopped after it indexed a file
leaves the path started, so the next scheduled scan reads the rest of it. `FirstScanHold`
decides it, and `LibraryFirstScans::notStartedPaths()` reads both columns in one query. The hold
reads every active and queued job that the held sources did not queue, through
`TaskJobRepository::listActiveJobsNotTriggeredBy()` with no limit, because a person's scan queued
behind 200 other runs is still a first scan that has started. The runs of the watcher, the
change feeds, the triggers, and the schedules start no first scan, so the query leaves them out,
and the hold answers as fast with thousands of them queued as with none.

The stamp also decides which scan takes up a media server's first fill after a first scan was cut
off, as [A first scan cut off after its walk began](#a-first-scan-cut-off-after-its-walk-began)
says, and what the scan tells the subtitle checks. `ScannedFilePipeline` reads the
paths that hold no stamp through `LibraryFirstScans::unstampedPaths()` when its pass begins, and
each subtitle or video file it gives a new row under any other path is reported to
`SubtitleChecks` once, a subtitle as arrived from a scan and a video as arrived on its media
item, as [SUBTITLE_MANAGER.md](SUBTITLE_MANAGER.md#subtitle-checks) describes. A Library Scan that
a Bazarr trigger started reports its subtitles as arrived from Bazarr instead, through
`LibraryScanner::listNewSubtitlesAs()`, because Bazarr 1.5 names only the video's folder and the
subtitle it downloaded is the one that scan finds. A renamed or
moved subtitle is reported with the row it had before, so its row follows it to another library
or title folder. A file under an
unstamped path is not reported, because an existing library starts with no subtitle waiting to
be checked, and only what arrives after its first scan finished is new. A later scan gives an
unchanged file no new row, so it reports nothing again, which keeps the call within the rule that
a scan refreshes nothing an earlier scan filled.

A video's subtitle tracks follow the same stamp. A renamed or moved video takes the rows of its
tracks to its new row at once, and so does a video whose date changed while its size and its
edge hash did not, because its bytes are the same. Any other new or changed video is noted in
`ScanState`, so
`ScanEnrichmentRunner` lists its tracks through `EmbeddedTrackChecks` once MediaInfo has read
them in this scan. It reads them only while List New Subtitles and List Embedded Subtitles are
both on, so with the switches as they come no scan reads anything more, as
[SUBTITLE_MANAGER.md](SUBTITLE_MANAGER.md#checked-subtitle-tracks) describes.

A path moved to another library in one save, as Move to Library on Settings, Libraries moves it, keeps
its row and so its record, whichever library the save writes first, and it does not wait for Start
First Scan. A media server keeps its fill record of the moved files under the library they joined, so
no scan reads them again as a first fill, and the move queues no scan and no read.

A library holds one row of a path, whatever letter case spells it. When a path moves into a library
that holds a retired row of it from an earlier removal, the moved row stays the path's row, and the
retired row is folded into it: the moved row takes the retired row's record of a first scan when it
has none and a file row still lies under the path, and the retired row and its media server rows are
deleted. Change Media Location does the same where a library moves back to a path it gave up. A save of
a library that holds a live row and a retired row of one path does the same, and
migration V317 folds every such pair an earlier move left.

A path that is removed keeps its record on its removed row. A path added again at the same folder,
or at a folder inside it, takes the record of a removed row at that folder only while a file row
still lies under the new path's folder, because the scan that started it is what left those
rows, and a purge or a removal that took the rows away leaves nothing a first scan has read. A
new library at a folder an earlier library scanned, or at a folder inside it, therefore does not
wait again, and one at a folder whose files were purged waits for Start First Scan. A folder
whose name only starts with the removed folder's name, such as `Videos More` beside `Videos`, is
not inside it.

Migration V248 adds the column and sets it on every path that holds a stamp or has a file row
under it, removed or not, on a live path or a removed one, so no library that a scan has already
read waits again after an upgrade. The rule before it counted any file row under a path, and V248
keeps that answer for every path that existed then. The watcher drops the held folders before a queued scan could take them in,
`ChangeScanLauncher::foldersToScan()` drops them for Get Recent Changes from Managers and Servers, whose connection then
moves its cursor on, and `TaskFirstScanGate::scanTargets()` drops them from a trigger's scan
and from a schedule's. A trigger's scan queues nothing when no folder is left and records the
trigger's receipt as skipped.

Nothing that was passed over is lost, because the first scan walks the whole path and reads
every file in it, whenever the file arrived. Purge Scanned Data removes a library's file rows
and clears its stamps, so the library has not started again, and it waits for Start First Scan
as a new library does.

The Media Table and Settings → Libraries name each library that has not started its first scan,
say that a scheduled scan leaves it out and that changes there start no scan until it has, and
offer Start First Scan, which queues one Library Scan of those libraries. The notice reloads
when a scan changes state and when the scan button is nudged, so it goes away once the scan is
queued, also while live updates are down. On Settings → Libraries it reloads when a library or
a path is saved or deleted and when scanned data is purged too, through the `libraries-changed`
event of `settings-libraries.js`, because a library starts to wait at those moments and no scan
changes state to say so. The task engine reads the stamps, as TASK_ENGINE.md "Before a
library's first scan" describes.

Setup's First Scan step starts no scan of its own. Start Scan queues one Library Scan of every
library with an unstamped path through `LibraryScanService::queueScansForPaths()`, which the
Scan Libraries button calls, and Later leaves them unscanned until a person presses Start
First Scan, as [Before a library's first scan has started](#before-a-librarys-first-scan-has-started)
says. Its figures are
`FirstScanEstimator`: the files the media servers count in those paths, which
`UnscannedFileCounter` asks for. A sliced scan asks for the same count, as [The progress bar
spends time](#the-progress-bar-spends-time) says. The figures hold no time, because
the steps' costs hold another install's disks and its 8 media info workers, and a computer that
has scanned nothing has no cost of its own. It lists no folder, and its step names each media
server it asked. On a tree of 138,000 files in 18,400 folders served over
NFS and SMB, a full walk took about 35 s and 31 s with cold caches and 5 s and 9 s warm, and a
walk of random title folders within a budget of 1, 2, or 4 s missed the total by -43% to +420%,
because a few title folders hold most of the files. The media servers held 96.8% of
a large library's files, every video and audio file but 201, and the rest were images and subtitles.

### A first scan that did not finish

A first scan that a restart, a crash, or a cancel stops after it indexed a file and before its
walk ended leaves the path started and unstamped. From then on `FirstScanHold` holds nothing
there, because the path has started, so a trigger's scan of a few folders runs, the Start First
Scan notice is gone, and the Media Table shows a library that is only partly read with nothing to
say so. On production on 2026-11-29 a restart cut off the first scan after a purge, a Sonarr
scan of three folders ran next, and nothing but the logs said that the first scan had not
finished. Tabularr therefore tells the person, and starts nothing.

`UnfinishedFirstScans` names a library while a live path of it has `first_scan_started_at` set
and `first_scanned_at` empty, and a scan-family job that reached the path ended `failed`,
`canceled`, or `completed_with_errors` at or after the time the path's first scan started. A
scan that completed with errors counts, because a root it could not open stays started and
unstamped, and a root it walked to the end is stamped, so it names no library. A job reaches a
path when one of its folders holds the path or lies in it, or, when it has no folders, when its
`library_ids` names the library or names none. `TaskJobRepository::scansEndedShortSince()` reads
those jobs, newest first and at most 1,000, from the earliest start among the unfinished paths,
so a scan that ended before a path started never names it. A completed scan is no cut off, so a
Sonarr scan that completes after the failure leaves the library named, because it read only
its folders. A queued or running scan that will walk the whole path hides the library, because
it is the first scan again: one whose folder holds the path, or one with no folders that names
the library or every library. A smaller scan does not hide it, and neither does a run that the
folder watcher, Get Recent Changes from Managers and Servers, Bazarr, or a media manager queued,
which `listActiveJobsNotTriggeredBy()` leaves out because thousands of them can wait and each
reads only the folders that changed. A scheduled scan hides it, because it walks whole libraries. The library stops being named
when a walk of the whole path stamps it, or when Purge Scanned Data clears the start, which
makes it a library that has not started.

The first scan notice in the Media Table and on Settings → Libraries names these libraries under
"The first scan of this library did not finish", as a warning, and says that the Media Table
does not show all of their files and that the files it shows may still lack details. A library
that also has a path that has not started is named once, as not scanned yet. The button reads
Start First Scan Again when the notice names no library that has not started, and Start First
Scan otherwise, and either one queues one Library Scan of every library the notice names. The
notice reloads on `scan-state-changed`, which a failed scan sends too, also one the reaper ended
through `ClosingRunUpdate`.

The scan's own message says it as well. When `TaskJobLifecycleRepository::markFinished()` or
`forceCancelFinalize()` ends a scan-family job as `failed` or `canceled`, and its write is the
one that ended the job, `UnfinishedFirstScans::jobNote()` names the libraries the job reached
whose first scan has started and not finished, and the sentence is added to the end of
`error_message`. That covers a worker that ends its own run, a cancel, a forced cancel, and
the reaper's "The task stopped unexpectedly", which all write through those two methods. A
second terminal write loses, so the sentence is added once.

## Am I allowed to add this?

Ask, in order:

1. Does it touch the network, or scale with the size of the library rather than the size of
   the delta? If not, it is probably fine.
2. Does it fill in something this run found, or something an earlier run asked about and got
   no answer for? Then it belongs in the scan, scoped to the changed-title ledger or to a
   record the answer retires.
3. Does it ask a source again about something that source already answered? That is a
   refresh. It belongs to [Scan & Update](../site/content/manual/system-tasks/scan-update.md), behind a `force*` gate.

The tell for a violation is a query with no scope, or one scoped to the scanned directories
rather than to what changed. `findTitlesNeedingSync($someDirectory)` is the canonical example.
It reads like the titles that need work here, but a title that can never sync stays in its
result set forever, so it is every title that has ever failed, again, on every run.

What makes a directory-scoped pass legal is whether doing the work removes the row from the
predicate. `findTitlesNeedingSync()` fails that test, because an unmatchable title answers it
identically every time. The owed media manager reads pass it, because an answer deletes the
row and an unanswered read counts toward a limit that drops it. A new pass that cannot
name the fact it writes that retires its own candidates is a refresh and belongs behind a
`force*` gate.

## Running phases in parallel changes WHEN, never WHAT

A scan may run its enrichment in concurrent lanes, and `scan.parallel_enrichment` turns that
off. The scanning process works the media-info phase while one child process running
`bin/scan-enrich.php` per provider type runs Sonarr, Radarr, Lidarr, Plex, Jellyfin, Emby, TMDB,
and TheTVDB at the same time. A metadata provider's lane works as
[A provider's lane](#a-providers-lane) says. `EnrichmentLane` has one case per connection phase of `ScanPhase`, and two
connections of one type, such as Plex Main and Plex Music, share their type's lane. The slowest
provider is then the whole cost rather than the sum of a lane's providers. A lane child's one
argument is its connection type, which the child does not read. It names the process, so the
memory widget lists the child as Scan lane with that type's name.

`ParallelEnrichmentCoordinator` lanes a scan when at least two workstreams are each big enough
to be worth a process. Media info is one candidate rather than the gate, because on a Scan &
Update it is often a handful of files while the force passes run for an hour. A force pass lanes
like anything else. The sequential path in `ScanEnrichmentRunner` is the fallback for the
setting, a plan with fewer than two sizable workstreams, a scope that partitions to nothing, and
a spawn that failed.

The task monitor shows one progress row per provider, and a provider with no usable connection
has no row.

`scan.parallel_enrichment_processes` caps how many lanes run at once, and the rest wait in
order and start as running ones exit. Every planned lane still runs in the same scan, so the
cap changes when a lane runs and never whether it does, and no new title waits for a later
scan. A lane holds its peak memory until it exits, because the PHP heap never shrinks, and on
production-sized catalogs each working lane measured 318 to 382 MB. Automatic reads the memory
available when the lanes start, narrowed by any cgroup headroom, and plans 384 MB a lane after
it keeps memory for the scanning process and for each metadata provider lane.

- The scanning process already holds what it held when its lanes started, so Automatic keeps
  what it grows by afterwards, which follows the number of files the scan walked: 384 MB for
  the tasks the queue starts beside the scan and 128 MB for each 100,000 files. On the lab
  guest with stand-in services, a first scan of 69,887 files grew by 132 MB after its lanes
  started, which the 384 MB holds, and a first scan of a large library by about 1.3 KB a file,
  most of it in the check for unlisted files and the final merge, where a machine that queues
  its lanes still runs some of them. The queue started follow-up tasks of 130 to 390 MB beside
  both. A scan that continues an interrupted one walks few files or none, so
  `ScanEnrichmentRunner::filesTheScanHolds()` counts the files it holds instead: the larger of
  the files it walked and the files whose media info it still reads, and every file of the
  library when it takes up the final merge the interrupted scan left, because that merge covers
  the whole library.
- A metadata provider's lane starts whatever the limit is, so Automatic plans 384 MB for each
  before it counts the others. On the larger library the TMDB lane held up to 371 MB and the
  TVDB lane 324 MB.
- With the stand-in services on the same 2-core guest and a scan of 69,887 files, Automatic
  read 886 MB available on 2 GB and runs one lane at a time beside the TMDB and TVDB lanes,
  2,674 MB on 4 GB and runs three, and 14,686 MB on 16 GB and runs eight, the most it runs. Six
  at once on a 2 GB machine left 248 MB available and made each lane two to three times slower.
- Windows reads its available memory through kernel32, and through CIM in PowerShell where FFI
  cannot reach kernel32, such as PHP's built-in web server under `ffi.enable=preload`. The CIM
  query gives up after three seconds, because the page and the scan plan wait for it. Memory
  that stays unknown is planned as the 886 MB the 2 GB guest had available, which runs one lane
  at a time beside the metadata provider lanes, and the derivation says the figure was assumed,
  because every lane at once is the plan a small machine cannot hold.

The Scanning settings page shows the figure for a scan of every file the library holds,
beside every metadata provider with a usable connection.

A lane's database cache is the scanning process's own cache size or 64 MB, whichever is
smaller. `LaneSupervisor` starts a queued lane from the same drain the scanning process calls
inside its media-info loop, so a queued lane does not wait for media info to finish. Its stall watchdog stops a running lane whose progress file has not grown for 900 s
once the scanning process waits for its lanes, and only the running lanes, so a lane queued
behind a stalled one still starts. A lane that works for a long time writes a note at each step
it counts, as Plex's full-metadata step does after each batch of 50 titles, read or failed. A
batch waits at most `PLEX_API_FETCH_TIMEOUT_SECONDS`, 30 s, so that step is never silent for
anywhere near 900 s, however slow the server is. On the 2 GB lab guest, with Plex's stand-in
answering each batch in 29 s, the Plex lane read full metadata for 21 minutes after media info
ended, wrote a note every 30 s, and was never stopped.

A drain can start inside another one. A drain forwards each lane event to the progress
reporter, and the reporter's publish heartbeat drains the lanes. `LaneSupervisor::drain()`
returns at once when another drain is under way, because the outer drain is already reading
every lane. A nested drain would forward each event twice and reap a lane the outer drain then
saves back as running. A lane counts as running only while its process handle is open, so the
cleanup never terminates a lane that has already finished.

Each sync hands the titles it wrote to the scan rather than merging them, and
`ScanEnrichmentRunner::runFinalMerge()` runs the canonical merge after every source has
finished, on the parallel and the sequential path alike. A merge reads the satellites in one
transaction and writes in a later one, so a merge running beside another source's write would
commit canonical values from a stale read. The final merge costs 1.13 ms a title, about 16 s on
a large library's 13,800 titles. A scan whose lanes finish while media info still reads also merges
their titles then, as [A merge when the connection lanes finish](#a-merge-when-the-connection-lanes-finish)
says.

`ScanOwedMergeRepository` records the debt before the first satellite write and settles it
when the final merge commits, and no earlier merge settles it. A scan killed in between leaves its row, and the next scan or
`RebuildTitleMetadataSystemTask` repays it with a whole-library merge, because no later scan knows which
titles the dead one touched. A debt recorded again while a merge runs outlives that merge. A debt
belongs to a job, so a scan never settles another scan's debt while that scan is still writing.

A lane's shape follows the gates and never widens them. A lane spawned for a plain scan runs
the quick calls over the changed-title ledger, and one spawned for a force pass runs the
force calls over the scan's directories. Which shape a lane takes is decided by the same
`ScanGates` the sequential path reads, so laning a force pass does not make a plain scan do
force work, and the gate table above is untouched by any of this.

This contract applies to a lane exactly as it applies to a phase. Every lane makes the same
calls, with the same scope and the same predicates, that the sequential path would have made,
and the only difference is which process runs them and in what order. A reviewer can diff the
requests made and the rows written between a sequential and a parallel run of the same scan
and find nothing but ordering. A change to the parallel path that altered either side of that
diff is not parallelization. It is new work, and it needs the questions above answered on its
own merits.

### A merge when the connection lanes finish

Once every lane has exited and media info still has a batch of files to read, the scan merges
the titles the lanes wrote, between two of media info's batches. The final merge still runs at
the end and covers every title again, so a value media info, wave 2, or a provider adds later
lands there. What the media servers show of the merged titles is judged by the final merge alone, because
the scan records only after its lanes which renamed files it awaits on the servers, and judging them
before that would take a series' wrong episode marks off and announce them again later.

A large library's third first scan, job 1 of 2026-11-19, shows what it is for:

| Moment | Into the scan |
|---|---|
| The walk's comparison ends and media info starts | about 1 h 3 min |
| The last lane, Radarr, ends its first pass, with every movie and series written | about 1 h 15 min |
| Media info ends and wave 2 starts | about 2 h 20 min |
| The providers start | about 2 h 43 min |
| The final merge writes 13,800 titles | about 3 h 7 min |

Posters came from the lanes' rows as soon as they were written, but each of the 9,400 movies
and series showed its folder's name, with no year, IDs, or details, for about 1 h 50 min after its
sources had answered. A media info batch is 20,000 files, at most 16 min there, so the merge
runs within that of the last lane's exit and costs about 11 s.

It keeps the rules of a merge beside a source's write:

- No media manager or media server writes while it runs. Their lanes have exited, and media
  info waits between two batches in the same process, with no read in flight and no write open.
  A provider's lane may still write its own rows, and the final merge covers those titles.
- The albums wave 1 held back are left out, because their tags are still being read and wave 2
  has not given them a Lidarr verdict.
- It settles no debt. Media info, wave 2, and the providers still write after it, so only the
  final merge settles the scan's `ScanOwedMergeRepository` row.
- It tells the open table about the rows the lanes and the merge changed, as the final merge
  does after it.

A media info pass of one batch has no boundary to merge at, so a repeat scan, whose lanes
usually outlast its few hundred files, runs only the final merge. A lane that is still running
at the last boundary leaves its titles to the final merge too. The merge makes no request and
scales with the titles the lanes wrote, the scan's ledger, so it passes
[Am I allowed to add this?](#am-i-allowed-to-add-this).

### Wave 2 reads its sources side by side

Wave 2 decides each source's passes after media info ends, as the sections below say: each media
manager's sync of its held albums and the titles media info added, then its owed read pass, and
each media server's music pass and growth pass. A source with a sizable pass, one that walks the
albums wave 1 held back, as Lidarr's sync and each media server's music pass do, or one that reads
at least `SettingsRegistry::SCAN_PARALLEL_MIN_QUICK_TITLES`, 20 titles, then makes its passes in a
lane of its own, a `bin/scan-enrich.php` child, when at least two sources have one. The scanning
process makes the other sources' passes meanwhile, so wave 2 takes about as long as its slowest
source rather than the sum of them, and a scan with one sizable source reads every source in its
own process, because one source alone in a lane only adds the cost of starting it.

A lane makes each pass with the same calls, scope, and flags the scanning process would use. The
owed reads, the first fills, and the change feed are the scanning process's record, so it reads
the feed and resolves which titles each connection reads for them before the lanes start, and a
lane gets those titles, kept inside the scan's fence, with its passes. A lane's summary carries
what each pass wrote, and the scanning process keeps the same books on it that it keeps on a pass
of its own: the rows it announces after the final merge, the counts of the scan's outcome, what
each connection read, which settles the first fills and the owed reads, whether the change feed's
titles were read, which saves the feed's cursor, and the titles the final merge covers. Every
media manager's owed read pass runs in the scanning process, a laned manager's after the lanes
join, as
[Fetching less is only allowed](#fetching-less-is-only-allowed-when-the-pass-can-prove-it-fetched-enough)
requires.

Automatic plans the lanes' memory as it plans wave 1's, read when wave 2 starts and beside the
metadata provider lanes that still run, so a small machine runs fewer of them at once and the rest
wait their turn in the same scan. A lane that dies is taken up as a wave 1 lane that dies is: the
final merge covers the whole library, a media server pass the lane did not finish reads as one that
failed every connection, so the libraries it fills stay open, the reads it owes stay owed, and its
change feed's cursor is not saved, and a media manager's titles wait for the next scan's ledger.

## Fetching less is only allowed when the pass can PROVE it fetched enough

A phase may narrow what it asks a remote server for, by time with `MinDateLastSaved`, or by
ownership with `AlbumArtistIds` on a music library. Both are the same bargain, and the same
three rules apply to either:

1. It proves its own completeness, on evidence, before its result is accepted. The
   incremental walk reconciles an item count, and checks that no media file Tabularr started
   tracking since the library's last full walk is left without a row of that server, unless
   the server cannot hold the file yet, in which case a full walk could not find a row for it
   either. The server cannot hold a file written after the watermark the walk read from,
   because such a file cannot be an item the server saved before that watermark, and the
   filtered listing holds every item saved since. A file counts as written after the
   watermark when its mtime is newer by more than
   `SettingsRegistry::MEDIASERVER_WALK_NEW_FILE_CLOCK_MARGIN_SECONDS`, an hour, and not later
   than now by more than that hour. A proven walk whose listing started after Tabularr tracked
   such a file and found no item for it has proven the server had not scanned it, and every proven
   walk after it reads from the watermark the one before it took, so
   `runtime.mediaserver_file_absences` keeps the file with the watermark that walk read from,
   and the file is measured against that watermark until the server lists it, rather than
   counting again once a later walk moves the watermark past its mtime. A file Tabularr
   tracked while a listing ran is not kept by that walk, because the listing may have passed its
   item before Tabularr tracked it, and the newest file ID read before the listing starts tells
   the two apart, so a scan that tracks a file and walks within the same second keeps it. On a
   server whose change feed the scan read up to the
   present, the server cannot hold a file whose title the feed did not name either, whatever
   its mtime, as [A file the feed does not name is not on the server yet](#a-file-the-feed-does-not-name-is-not-on-the-server-yet)
   says, unless the pass walks that title without having asked the server about it or the
   scan fills the library for the first time on that server. Where the feed was not read up
   to the present, a file moved in with an old mtime still sends the library to the full
   walk, and so does every file that is old on the server and new to Tabularr. The
   artist-scoped music pass declares the
   album titles in scope and checks it came home with all of them, except an album whose live
   files are all newer than the library's scan time less
   `SettingsRegistry::MEDIASERVER_FIRST_FILL_CLOCK_MARGIN_SECONDS`, because the server cannot
   list it yet. The scan time is the later of the one the last complete walk stored and the
   one the server reports now, as `MediaServerSyncAdapter::libraryScannedThrough()` reads each.
   Such an album's files wait for the server's next scan as a new movie's do, and an artist
   folder the server has no artist for is passed over when every album under it is such an
   album. An older album that does not come back still sends the library to the full walk,
   because the server then dropped it or credits it to another artist, and so does a new album
   whose folder the server's change feed, read up to the present by the scan, named, because the
   server has scanned that album. An album that comes back
   can still come back short, because a listing by album artist leaves out a track the server
   credits to another album artist, as Emby does for a track with a guest artist, so the pass
   then compares the tracks of each album in scope with the files it holds a row of on that
   server, a new album the server listed anyway among them. A track newer than the scan time
   waits as a new album does, unless the server listed a track of the album at least as new,
   because the server then read the folder after the track was written, and a track Tabularr
   tracked before the library's last full walk does not count, because that walk settled whether
   the server lists it, as it does for the incremental walk. The pass owes the server's album
   that holds any other missing track a read by that album's ID and makes it. One title can hold
   several of the server's albums, so the pass finds the album by asking the server for a track
   it listed in the same folder, which names its album. An album still short after that read, a
   folder with no listed track, more such folders than
   `SettingsRegistry::MEDIASERVER_MAX_SCOPED_MUSIC_ARTISTS`, or a read that failed sends the
   library to the full walk. A filter that returns too
   little fails with an HTTP 200 and no symptom anywhere downstream, so the proof is the only
   thing standing between fast and wrong.
2. Falling back is normal and is cheap to reason about. Every upsert on these paths is
   idempotent, so a narrowed attempt that fails its proof re-runs as a full walk in the same
   pass. That is wasteful and never wrong, and a fallback is not optimized away by weakening
   the proof.
3. A narrowed pass claims nothing about the library. It may not join the sweep scope, may not
   stamp `last_walked_at`, and may not seed an incremental baseline, because it saw a slice.
   Sweeping on a filtered pass would delete every satellite row the filter legitimately
   skipped, every row of a music library.

Rule 1's proof has to be about what the pass wrote rather than what it saw. The artist-scoped
music pass proved its coverage from the tracks it fetched, because a track names the album it
belongs to. Emby then answered the album-by-id fetch with zero items on every batch, because
a user context suppresses `MusicAlbum` there and returns HTTP 200 with no error, and the pass
declared "261 albums … no full walk needed" having written no album row at all. The tracks
really had arrived, so the proof held, and it was proving the wrong thing. Where a proof is
indirect like this, the fetch it stands in for needs its own floor. Here, a targeted batch
that returns none of the IDs it asked for is a failed page, because every one of them came
from items the same pass had just fetched.

Get Recent Changes from Managers and Servers narrows by time too, and is not one of these
passes. Its media server reads are plain scoped passes, and a narrowed walk among them claims
nothing, as rule 3 says. A full walk among them saw the whole library, so it records the
incremental baseline only when it proves it saw every item, and it removes a library's stale
rows only in the one case its own section describes. See
[Get Recent Changes from Managers and Servers reads what a service says changed](#get-recent-changes-from-managers-and-servers-reads-what-a-service-says-changed).

The deep tier, `ScanGates::fullMediaServerWalk`, is the pass that exists to re-read everything
and reconcile against the server, so no narrowing may apply to it. That is what bounds how
long a wrong row can survive.

These rules fall out of that, and they are structural rather than advisory:

- An album this scan is still reading gets no Servarr verdict until the media-info phase
  completes. Lidarr's artist resolution reads the MusicBrainz ID that media-info extraction
  writes and the merge materializes. A Lidarr pass that ran first would lose that tier,
  conclude there was no match, and persist that verdict as a `mediamanager_title_absences` row
  through the sanctioned probe sweep above, permanently suppressing the recovery it exists to
  provide. A wrong answer written into a durable marker is worse than no answer.

  The scope of that rule is the scan's deferred set, meaning the albums owning at least one
  file in this scan's pending-media-info queue, rather than music as a category. An album
  whose tags an earlier scan already read has settled inputs and is enriched in wave 1 like
  anything else. While `MusicTagIdentityRefiner`'s one-time catch-up is still pending, every
  album is unsettled and the set widens to all of them.
- Media-server music is held back per section rather than per title. A completed walk
  advances the section's freshness watermark, so skipping titles inside a walk that then
  stamps the section would make a wrong attach permanent, because the next incremental walk
  would see the section as unchanged and never revisit it. Skipping the whole section leaves
  the watermark alone, so a crash before wave 2 means the next scan walks it.
- The owed read pass runs in the parent, after the join, and after wave 2's lanes join too. It
  is unscoped by the ledger, so it would drag deferred albums into the concurrent wave and
  reintroduce the problem above.
- The bar spends the group's band by time, and a plain scan spends the whole bar that way, as
  [The progress bar spends time](#the-progress-bar-spends-time) says. Wave 1 lasts as long as
  its slowest member, sized by the media info files at their class's cost, and moves the bar
  as fast as that member does. A lane's wave-1 pass runs beside media info and adds no time,
  so a lane that ends it early takes no share at once. Each held lane's wave-2 passes follow,
  sized by the held albums at that lane's measured cost per album, and the lanes wave 2 reads side
  by side take as long as the slowest run of them, as
  [Wave 2 reads its sources side by side](#wave-2-reads-its-sources-side-by-side) says. On a large library's first scan
  that is 6 h 28 min of wave 1 to about 1 h 40 min of wave 2, and on the lab's 4,946 files and
  141 albums it is 83 to 17. A wave-2 lane that has run for 10 seconds is sized by its own
  pace instead, and the lanes still to come by their estimates scaled by how far the lanes so
  far missed theirs. Each update spends the band left in proportion to the time earned since
  over the time now left, so a slow server slows the bar rather than stopping it, and the bar
  never rewinds. A media server pass counts as its units only the libraries it walks, so a
  music pass spends its whole share on the music sections. Wave 1 and wave 2 both work the
  same four satellite phases, so a lane exiting is not the phase finishing.
  `ScanProgressReporter::holdLaneAt()` takes the
  title counts of the two passes and the held album count, all known when the group opens,
  and `setParentLane()` hands the phase to wave 2. Crediting the whole slice at the wave-1
  lane end makes the scan claim to be finished while its longest phase has not begun. On a
  music library that is 0 titles to wave 1 and all of them to wave 2, and it read
  `done · done · done · done · done` at 99% for 89 minutes of a 90-minute scan.
  Each wave-2 pass counts its own work under its own name, as in `pass 2 of 3: music`, and a
  pass with none leaves a finished lane as its child left it. A finished row names only the
  passes that did work, so Lidarr, whose first pass holds every album and whose third finds no
  never matched title, ends reading `held albums and new titles`. A pass that notes its work
  and counts nothing leaves the row the count it took over. A finished lane whose passes counted
  in more than one names each with its own count, as in `7,100 titles found by the file scan,
  then 8 titles not yet answered`, and shows no single counter. The counts are not added up,
  because an owed read pass can read titles an earlier pass counted, and the fourth purge's Radarr
  row read `8 / 8` after a 50-minute first pass when only the last pass's count stood. A first pass held for
  the libraries an earlier scan left unfinished counts `titles in every library but the unfinished ones`, so
  the sentence reads `Radarr read 7 titles in every library but the unfinished ones, then 162 titles not yet
  answered.` A finished media server row counts
  no units, so it keeps what its passes matched, as in `203 titles, 4,946 files`, from the moment a lane's
  summary reaches the scanning process, which `LaneSupervisor` hands on as a `read` event, so a server that
  finished while another still reads says what it read rather than its last note. A held lane whose wave-1 pass ended
  reads `waiting for media info`, then `waiting for its turn` once media info ends, with no
  liveness clause until its next pass starts, whether the scanning process or a lane of wave 2
  makes that pass. Each
  lane's first pass names what it leaves: Lidarr the held albums, a media server its music, and
  Sonarr or Radarr the titles media info adds. A pass never adds its total to
  an earlier pass's, which read 24 libraries for the 8 that Jellyfin and Emby hold. It owns an
  even part of what the lane has not earned yet, so its count starts at 0 and the bar never
  rewinds.
- The concurrent group ends after wave 2. The unlisted-file check, the metadata providers'
  stages, which show what is left of their lanes, and the final merge then run as stages of their
  own, `Checking unlisted files` and
  `Merging metadata`, rather than under the name of the last lane. Inside the group the check
  ran about 40 min on a large library's first scan as `Emby`.

### Two waves is not two walks

Wave 2 walking the media servers after wave 1 already walked them reads like a duplicate, and
it is the first thing anyone notices in a long scan's log. It is not one, because the waves
partition the library and the split is the music boundary. Measured on job 2, a `scan-all`
with `{"scan_gates":"scan"}` over 138,000 files and 13,800 titles in about 5 h 30 m, the
`mediaserver_titles` rows carry the proof in their own timestamps:

| Pass | Rows written | `library_type` |
|---|---|---|
| Wave 1 lane | 19,800 titles, 136,000 files | `movie` and `show`, no `album` |
| Wave 2 parent | 13,800 titles, 178,000 files | `album` and nothing else |

There is zero overlap, on every one of the four connections. The lane's scope was 9,200
title paths and the deferred set the other 4,600 of the 13,800, partitioned rather than
repeated. Wave 2's walk of about 33 m was the only walk the music libraries got, and it attached about
59,200 files per media server that wave 1 had walked past.

Three things make it look like a re-walk, and all three are cosmetic:

- `resolved=0 unresolved=4600 … "no in-scope title is targetable"`. Music can never be
  targeted, because `MediaServerScopeDispatch::decide()` accepts `movie` and `series` only, for
  the grain reasons in both services' comments, so a music pass reports this forever whatever
  the pass before it wrote. The reason string names which of its two causes fired, and the
  services label the pass `music-only`.
- A connection holding none of the app's music still opens. `plex_main` listed 18 sections
  and walked none, with 17 skipped by the music split and its one `artist` section,
  `Audiobooks`, skipped for no app-library overlap. That is correct, and cheap enough to
  leave alone.
- Each phase runs a second, near-instant pass. That is the ledger-growth pass rather than a
  second music walk. It reached the music section and was turned away by the watermark the
  pass before it had just advanced, logging `section "Music" (2): watermark unchanged`, so it
  now excludes music outright. See `ScanEnrichmentRunner::runWaveTwoMediaServer()`.

It is a one-time cost rather than a per-scan one. `hasDeferredMusic()` widened to every album
on that run only because `MusicTagIdentityRefiner`'s one-time catch-up was still pending. The
catch-up is retired, so a scan that adds no music defers nothing and wave 2 walks no section
at all.

Narrowing wave 2 is not the fix. If a future scan pays for it again, the question is which of
those two gates opened, the deferred set or a moved watermark, and both are answerable from
the job log without re-reading a 5.7 GB database. Wave 2 names each of its media-server
passes there, as `Wave 2 Plex pass over held-back music sections: …`, because each service
is called twice per phase and its own summaries are identical in shape.

## What this cost the last time it was broken

Adding Lidarr and Plex-music support pushed [Library Scan](../site/content/manual/system-tasks/library-scan.md) from about 1 minute to about
50 minutes on a large library. The scan itself was correct throughout, at `new=0` with
nothing to do, and the diff that caused it contained no obviously expensive line. Measured on
job 23540, over 136,000 files with zero changes:

| Cause | Cost per run |
|---|---|
| 3,559 titles permanently in the "needs sync" set, re-processed every run: 2,848 unplaceable music titles + 687 under `Trash/` that can never resolve to a Servarr connection | the trigger for everything below |
| Those music titles dragging in the T3 probe sweep, 500 calls at about 0.43 s | about 215 s |
| The Lidarr artist walk over the resulting buckets (a `findTitleIdByFilePath` per track file) | tens of seconds |
| Plex watermark checks + a full section walk across the whole scanned scope | ~40 s |

The probe cache never converged. With 2,919 candidate artists and a 500-per-run cap, the
`exhausted` flag stayed false, so the negative rows that would have ended the sweep were never
written, and the 14-day TTL reopened the whole pool before it could drain.

None of that was discovery. Every one of those titles had already been examined and found
unplaceable on the previous run, and on the run before that.

---

## Enforced by

| Test | Pins |
|---|---|
| `ScanGatesTest::testAScanThatLeavesMediaInfoUnreadRunsNoGapFillAndIsStillTheSameScan` | the flag leaves out the gap-fill alone, keeps the preset and `covers()`, and never a forced read |
| `LibraryScannerBoundaryTest::testAScanLeavesMediaInfoUnreadWhileReadMediaInfoInLibraryScansIsOff` | every scan passes the setting before enrichment, and with it on the gates arrive as they came |
| `LibraryScanSystemTaskTest::testAScanWhileReadMediaInfoInLibraryScansIsOffNamesNoMediaInfoStep` | the checklist planned before the scan reports names no MediaInfo step |
| `ScanEnrichmentRunnerTest::testAScanThatLeavesMediaInfoUnreadReadsNoFileAndStillWalksTheFoldersThatChanged` | no file is read with MediaInfo, and the folders that changed are still walked and the media managers asked |
| `ScanEnrichmentRunnerTest::testAScanThatLeavesMediaInfoUnreadOwesTheListingOfTheVideosItNoted` | the videos noted for the New Subtitles page are owed a listing |
| `ScanEnrichmentRunnerTest::testAScanAndUpdateReadsTheFilesWhoseReadsTimedOutOnceMore` | Scan & Update queues the files in its scope marked after timeouts, beside the files with no MediaInfo |
| `ScanEnrichmentRunnerTest::testAPlainScanLeavesTheFilesWhoseReadsTimedOut` | a plain scan never asks which files timed out |
| `MediaInfoServiceBehaviorTest::testAScanAndUpdateReadsAFileMarkedAfterTimeoutsOnceAndKeepsTheMarker` | one try, and a second timeout keeps the marker and writes nothing |
| `MediaInfoServiceBehaviorTest::testAScanAndUpdateStoresAFileMarkedAfterTimeoutsThatItCanReadNow` | a file that answers is stored and loses its marker |
| `MediaInfoServiceBehaviorTest::testAScanAndUpdateNeverReadsAFileNoReaderCouldDescribe` | a file no reader could describe is never read again |
| `MediaInfoRepositoryTest::testTheWaitingCountIsTheNumberOfFilesTheGapFillWouldRead` | the Libraries page's count is the gap-fill's own predicate |
| `MediaInfoSyncRunnerTest::testTheFilesItReadAreFinishedAsAScanFinishesThem` | Read Missing MediaInfo hands every file it read to the follow-up |
| `MediaInfoReadFollowUpTest` | the follow-up places, routes, merges, and lists in the scan's order |
| `MediaInfoReadFollowUpTest::testTheMusicTitlesOfTheFilesReadAreOwedARead` | the music titles of the files Read Missing MediaInfo read are owed to the next Library Scan |
| `ScanOwedTitleReadsTest` | a scan enters the owed titles inside its folders in its ledger for audio files, ends them once it finished, and keeps one owed again while it ran |
| `LibraryScannerTest::testAPlainScanReadsTheTitlesReadMissingMediaInfoChangedAndSettlesThem` | a plain scan reads an owed title from the media servers and settles it |
| `FileSearchLinksTest` | each row of the linked folder table, for a symbolic link and a junction |
| `FileSearchLinksTest::testASlicedAndAnUnslicedWalkReturnTheSamePaths` | a sliced walk through the real planner stores what an unsliced walk stores |
| `ScanSlicePlannerTest::testALinkedFolderOverTargetIsNotSplitBelowTheLink` | a linked folder stays one slice rooted at the link |
| `FileChangeClassifierTest::testASymbolicLinkWhoseTargetIsGoneClassifiesAsUnreadable` | a dangling link is never stored as an empty file |
| `FileChangeClassifierTest::testAFileWhoseRowReadFailsIsLeftUnanswered` and `ScannedFilePipelineTest::testAFileWhoseRowReadFailsIsLeftForTheNextScan` | a failed row read registers no row and marks nothing missing |
| `FullScanCleanupTest` | a scan of every library purges the regenerable data of a gone folder's files as a scan of that library does, and no other library's, no dropped storage's, and nothing after a stopped run |
| `ScanEnrichmentRunnerTest::testQuickServarrDoesNothingWhenTheScanChangedNothing` | empty ledger ⇒ no Servarr call |
| `ScanEnrichmentRunnerTest::testPlainPlexDoesNotContactPlexWhenTheScanChangedNothing` | empty ledger ⇒ no Plex call |
| `ScanEnrichmentRunnerTest::testQuickServarrRunsOverTheTitlesTheScanChangedNotTheScannedDirs` | the scope is the ledger, not `rawDirs` |
| `ServarrSyncCoverageTest::testAChangedTitleIsReadAgainByItsIdAndItsFileGetsItsRowBack` | a ledger title with a fresh stamp is still synced, by its ID, and its new file gets its row |
| `MediaManagerSatelliteRepositoryTest::testFindTitlesAtPathsSelectsExactlyThoseTitlesWhateverTheyHold` | the ledger's paths select those titles and no title below them |
| `ScanEnrichmentRunnerTest::testAScanWithNothingChangedAndNothingDueReadsNoMediaServer` | nothing changed and nothing due ⇒ no media-server call |
| `ScanEnrichmentRunnerTest::testADueOwedReadJoinsThePlainMediaServerScope` | a due read joins only its own connection's scope |
| `MediaServerOwedReadsTest::testEachConnectionOfOneTypeReadsOnlyItsOwnTitles` | two connections of one type each get their own due titles |
| `MediaServerSyncPipelineTest::testOwedReadsOfOneConnectionNeverWidenAnother` | sixty due titles of another connection leave a one-title scan targeted |
| `MetadataProviderTitleSyncTest::testAPlainScanSearchesATitleItFoundWithNoId` | a plain scan fills in a new title no source names, by name |
| `MetadataProviderTitleSyncTest::testACoveredPathIsNotSearchedWhileItsMediaManagerHasNotAnswered` | a title waiting on a source is owed, and the next scan searches it once the source answers |
| `MetadataProviderTitleSyncTest::testAMediaServerWhoseLibrariesDoNotHoldTheTitleIsNotWaitedOn` | a server whose library folders exclude the title never holds up its search |
| `MetadataProviderTitleSyncTest::testAFoundTitleWhoseFetchFailedIsOwedAndANotFoundAnswerIsNot` | a failed fetch is owed, and "not found" is an answer |
| `MetadataProviderTitleSyncTest::testAProviderTheMonitorHoldsUnavailableIsSkippedWithoutARequest` | a provider held unavailable owes the titles the scan found |
| `MetadataProviderOwedFetchRepositoryTest::testOneConnectionsSettleLeavesAnotherConnectionsRowOfTheSameTitle` | one provider's answer never settles another's debt |
| `MetadataProviderOwedFetchRepositoryTest::testAConnectionOwesEveryMovieAndSeriesTitleItHoldsNoAnswerFor` | a provider turned on owes every movie and series title it holds no match for, and keeps an existing debt as it was |
| `SetupConnectionsTest::testAProviderTurnedBackOnOwesItsTitlesAndQueuesItsFetch` | a provider turned back on in Setup after a scan owes its titles and queues Get Latest from it |
| `ConnectionFirstFillTest::testAProviderTheSaveTurnedOnQueuesGetLatestFromIt` | every save of connections, the Connections page, a restore, and an import included, queues Get Latest from a provider it turned on |
| `MediaServerScopeDispatchTest::testFiftyThreeTitlesInALargeLibraryAreFetchedById` | job 35979's 53 items in a 38,000-file library are fetched by ID |
| `MediaServerScopeDispatchTest::testTitlesInASmallLibraryWalkWhenTheWalkIsCheaper` | a walk estimated cheaper than the fetch is taken |
| `MediaServerScopeDispatchTest::testTheCeilingHoldsWhateverTheWalkCosts` | past the ceiling the pass walks and reads no library size |
| `MediaServerScopeDispatchTest::testEachWalkedLibraryCostsAtLeastOneFetchedItem` | one title in a two-file library is fetched rather than walked |
| `MediaServerScopeDispatchTest::testASmallPlexLibraryFetchesTwentyChangedTitles` | Plex's measured cost fetches 20 titles of a 3,285-file library that a flat 300 ms walked |
| `MediaServerScopeDispatchTest::testJellyfinBreaksEvenAtADifferentCountThanPlex` | each server type breaks even at its own count in the same library |
| `MediaServerScopeDispatchTest::testTheCeilingHoldsAtEachServersMeasuredCost` | 2,001 items walk on every server type |
| `ScanEnrichmentRunnerTest::testADueOwedReadRidesWaveTwoWhenTheLanesRan` | …at the parallel arrangement too |
| `MediaServerOwedReadsTest::testARowEndsWhenTheServerListsTheFileOrItsReadsRunOut` | the pending table drains |
| `MediaServerOwedReadsTest::testEachReadPolicyCell` | a miss no timed read can confirm waits on its library's scan |
| `MediaServerOwedReadsTest::testAServerNeitherAskedNorWatchingWaitsOnItsLibrarysNextScans` | a moved library reads the title, and the second scan without the file is the answer |
| `MediaServerOwedReadsTest::testOnAServerWhoseFeedWasReadUpToThePresentARowJoinsWhenTheFeedNamesItsTitle` | on a server whose feed was read up to the present only a title the feed named is read, and the server's scans still end the others |
| `MediaServerOwedReadsTest::testARowWhoseLibraryHasNotMovedJoinsWhenTheFeedNamesItsTitle` | a title the feed named is read though its library did not move |
| `MediaServerOwedReadsTest::testAConnectionWithNoFeedReadUpToThePresentKeepsTheMarkRule` | a server whose feed was not read up to the present keeps the mark rule |
| `ScanEnrichmentRunnerTest::testAFeedReadUpToThePresentDecidesTheWaitingReadsBeforeThePassTakesThem` | the feed decides the waiting reads before the server's pass takes them |
| `MediaServerOwedReadsTest::testAWaitingFileTheServerListsEndsWithoutAListing` | a listed or gone file ends its row before any request |
| `MediaServerOwedReadsTest::testOnlyAServerWithWaitingRowsIsListedAndOnlyOnce` | no waiting row, no listing |
| `MediaServerOwedReadsTest::testAMarkTheServerCouldNotGiveIsNoScan` | a missing mark never counts as a scan |
| `MediaServerOwedReadsTest::testAFileUnlistedAfterTheLastTimedReadWaitsOnItsLibrarysNextScan` | the third timed read hands its file to the library's scans |
| `MediaServerOwedReadsTest::testAFirstFillAServerHasScannedRecordsNoneOfItsFiles` | a first fill a server lists files of records no row, and a later new file does |
| `MediaServerOwedReadsTest::testAFirstFillWaitsOnAFileNewerThanTheServersLastScan` | a left-out file newer than the server's last scan waits, an hour of clock slip included, and an older one does not |
| `MediaServerOwedReadsTest::testALateFirstFillFileWaitsOnTheMarkTheWalkStored` | on a server no timed read confirms, such a file waits on the walk's mark, so a server scan since the walk reads it at the next settle |
| `MediaServerOwedReadsTest::testALateFirstFillFileDecidedAtTheNextListingWaitsOnTheMarkTheWalkStored` | …and so does one the next listing decides |
| `MediaServerOwedReadsTest::testAFirstFillOnAServerWithNoScanTimeWaitsOnNothingItLeftOut` | a server with no scan time keeps the first-fill rule |
| `JellyfinFamilySyncServiceTest::testANewAlbumTheServerHasNotScannedLeavesTheScopedPassStanding` | an album whose files are all newer than the server's last scan, the clock margin included, does not send the music library to the full walk |
| `JellyfinFamilySyncServiceTest::testANewAlbumTheFeedNamedThatDoesNotComeBackWalksTheLibrary` | a new album whose folder the change feed named and that the read of its folder's artist does not bring back sends the music library to the full walk at once |
| `JellyfinFamilySyncServiceTest::testAMissingAlbumOlderThanTheServersLastScanStillWalksTheLibrary` | a missing album older than that scan, or with one file older than it, still walks the library |
| `JellyfinFamilySyncServiceTest::testANewArtistFolderWithOnlyNewAlbumsIsPassedOverRatherThanWalked` | an artist folder the server has no artist for and whose albums are all new is passed over |
| `JellyfinFamilySyncServiceTest::testAFailedProbeTakesTheScanTimeTheLastWalkStored` | the scan time the last complete walk stored stands when the probe fails |
| `PlexSyncServiceTest::testTheLibraryMarkIsTheSectionListingsStamps` | Plex's scan time is the section's `scannedAt` |
| `JellyfinFamilySyncServiceTest::testTheLibraryMarkIsTheProbeReadWithoutAWalk` | the Jellyfin family's scan time is the newest entry's `DateCreated` |
| `MediaServerOwedReadsTest::testAFirstFillTheServerHasNotScannedWaitsOnItsNextLibraryScan` | a first fill a server lists nothing of waits on the library and is read once it moves |
| `MediaServerOwedReadsTest::testAnAppChangeWaitsWhereAFirstFillWouldNot` | an app change is never a first fill |
| `ScanEnrichmentRunnerTest::testAScanThatFindsNothingReadsTheServerBeforeItsProviderPasses` | a scan that finds nothing reads a moved library's titles before the provider passes |
| `MetadataProviderTitleSyncTest::testATitleWaitingOnAServerIsFetchedByItsIdsOnTheScanThatReadsTheServer` | the owed title is fetched by the server's IDs, with no search |
| `ScanEnrichmentRunnerTest::testAPlainScanTakesTheReadsWaitingOnALibraryTheServerHasScanned` | a plain scan reads a moved library's waiting titles on their own connection |
| `PlainScanFillsWhatItFindsTest::testAFileAMediaServerHasNotListedWaitsForItsLibrarysScanAndTheNextPlainScanReadsIt` | the rule test's media server case: a record until the server scans, then a read |
| `MediaServerOwedReadsTest::testAServerAddedAfterALibrarysFirstScanFillsItAlone` | a server added after a library's first scan owes every live file and reads the root on its own scope, and the server that settled it owes nothing |
| `MediaServerOwedReadsTest::testAServerWhoseReadFailedKeepsItsFirstFillOpen` | a server whose read failed keeps its first fill open for the next scan |
| `MediaServerOwedReadsTest::testAServerWhoseReadFailedInOneLibraryKeepsOnlyThatLibraryOpen` | a server whose pass failed a page in one library keeps that library open and closes the others it read |
| `MediaServerOwedReadsTest::testAFailedPageInNoKnownLibraryKeepsEveryLibraryOpen` | a failed page that lies in no one library, or whose libraries' paths are unknown, keeps every library open |
| `MediaServerOwedReadsTest::testAForcedPassThatFailedInOneLibraryRecordsTheOthers` | Get Latest that failed a page in one library records the other libraries it read |
| `MediaServerSyncPipelineTest::testAFailedPageIsPlacedInTheLibraryItsWalkRead` | a walk places a failed page in the library it read, and a failed list of libraries in none |
| `MediaServerOwedReadsTest::testATriggerScanOfOneFolderLeavesAnUnfinishedFirstScansFillToTheScanThatWalksIt` | after a first scan cut off after its walk, a trigger scan of one folder owes no file of the library, reads no path of it, and closes nothing of it |
| `MediaServerOwedReadsTest::testTheNextFullScanReadsTheServersOnceAndClosesTheFill` | the scan that walks the unfinished paths reads each server once over the library and closes the fill |
| `MediaServerOwedReadsTest::testARowTheCutOffWalkLeftOpenWaitsForTheScanThatWalksThePath` | a record the cut-off walk left open waits the same way and keeps its time |
| `MediaServerOwedReadsTest::testOnlyAStartedFirstScanThatHasNotFinishedHoldsTheFillBack` | a walk below the path does not finish it, and a path never started or finished holds nothing back |
| `ScanEnrichmentRunnerTest::testTheFillIsOpenedWithTheRootsTheWalkFinished` | the fill learns the roots the walk finished, less a root lost partway |
| `ScanEnrichmentRunnerTest::testTheFillIsOpenedWithTheRootsTheScanCouldNotOpen` | a root the scan could not open or found gone releases its library's fill, and a root lost partway does not |
| `ScannedFilePipelineTest::testTheFillIsPricedForTheFoldersTheWalkReads` | the progress bar prices the fill for the folders the walk reads |
| `MediaServerOwedReadsTest::testARecordOfAServerThatNoLongerServesTheLibraryIsForgotten` | a server unchecked or turned off starts unfilled when it serves the library again |
| `ScanEnrichmentRunnerTest::testAnUnsettledLibraryJoinsTheMediaServerScopeAndItsFilesAreSettled` | an unsettled library joins its own server's scope alone |
| `ScanEnrichmentRunnerTest::testAServerWhosePassFailedKeepsItsFillOpen` | a failed page keeps the server's record as it was |
| `ScanEnrichmentRunnerTest::testAServerWhosePassFailedInOneLibrarySettlesTheOthers` | a failed page placed in one library keeps that library open and settles the others |
| `ScanEnrichmentRunnerTest::testAForcedMediaServerPassRecordsTheLibrariesItReadAsFilled` | Get Latest from Plex records the libraries it read with each connection that read them |
| `MediaManagerLibraryFillsTest::testAManagerBoundAfterTheFirstScanOwesItsUnansweredTitlesOnce` | a media manager bound later owes its unanswered titles once |
| `ScanEnrichmentRunnerTest::testAPlainScanOwesTheMediaManagersTheirFirstFills` | a plain scan owes the media managers their first fills before their phases |
| `LibraryConnectionServingTest::testANewlyServedLibraryIsForgottenAndAConnectionThatServedNothingIsNamed` | a save forgets each newly served pair and names a connection serving its first library |
| `ConnectionFirstFillTest::testEachConnectionThatStartedServingQueuesItsOwnUpdate` | that connection's own Update is queued over its libraries |
| `R52LibraryFillsPerConnectionTest::testEachServingConnectionThatHoldsATitleKeepsTheLibraryFilled` | the upgrade keeps a fill only where the connection holds a title |
| `ScanScheduleSkipsTest::testAScanAtItsLevelOrHigherOverItsFoldersSkipsTheScheduledScan` | a scheduled scan skips behind a scan at its level or higher over all of its folders, in either mode |
| `ScanScheduleSkipsTest::testNoScheduledScanRunsWhileALibrarysFirstScanIsUnderWay` | no scheduled scan runs during a library's first scan |
| `ScanScheduleSkipsTest::testAnAutomaticScheduleWaitsOnlyForAScanThatCoversItsFolders` | an automatic Scan & Update or Deep Scan & Update runs after a watch scan of one folder |
| `LibraryScanSystemTaskTest::testAScanThatAddedTitlesRecomputesItsLibrariesStatistics` | a scan that added titles queues one Update Library Statistics run |
| `MediaServerOwedReadsTest::testOneSettleMovesEveryWaitingRowToOneDueTime` | one settle gives its rows one due time |
| `MediaServerOwedReadsTest::testTheFollowUpReadsOnlyTheTitlesDueAndStartsWhenTheLastOfThemFallsDue` | a follow-up reads only the titles due |
| `MediaServerOwedReadsTest::testTheRowsOfOneScanCostOneFollowUpPerDelayStep` | at most one follow-up task per delay step |
| `MediaServerOwedReadsTest::testAFileIsReadAgainAtOneFiveAndFifteenMinutesAndThenWaitsOnItsLibrary` | a file is read again three times, at 1, 5, and 15 minutes, and then waits on its library's scans |
| `MediaServerOwedReadsTest::testARowPastItsThirdReadGetsNoFourthAndWaitsOnItsLibraryFromTheNextSettle` | a row an older build left past its third read gets no follow-up and is tied to its library at the next settle |
| `MediaServerOwedReadsTest::testTheReadsOfTwoScansAMinuteAndAHalfApartRunAsOneTask` | the reads two scans owe 90 seconds apart run as one task |
| `MediaServerOwedReadsTest::testAConnectionTheNoMatchCheckHoldsRecordsNothingAndItsRowsEnd` | a held connection records and reads nothing |
| `MediaServerOwedReadsTest::testARowWhosePathNoLongerNamesItsConnectionIsEnded` | a row whose path stopped naming its connection ends without a notice |
| `MediaServerOwedReadsTest::testALocatedSeriesListingNoChangedFileIsAskedToScanItsFolderOnce` | a title the read found with none of its files is asked once |
| `MediaServerOwedReadsTest::testAnEmptySeriesLinkedToTheTitleTheFilesLeftCountsByItsProviderId` | …also when the server's empty series is linked to the title the files left |
| `MediaServerOwedReadsTest::testASecondReadDoesNotRepeatTheRequest` | …and never again while its rows wait |
| `MediaServerOwedReadsTest::testAPartlyListedSeriesSendsNothing` | a title listing some of its files is not asked |
| `MediaServerOwedReadsTest::testScanRequestsOffSendsNothing` | Off is never asked |
| `MediaServerOwedReadsTest::testATitleTheServerDoesNotHoldIsAskedAboutOnceFromItsSecondRead` | a title the server does not hold is asked once, from its second read |
| `MediaServerOwedReadsTest::testThisAppsChangesAsksAboutAnUnheldTitleOnlyForTabularrsOwnChange` | …under Tabularr's Changes only for Tabularr's own change |
| `MediaServerOwedReadsTest::testMoreUnheldTitlesThanAScanAsksAboutSendNothing` | …and not past the storm cap |
| `MediaServerOwedReadsTest::testAnOlderTitleRowOrTheLastReadSendsNothing` | a title the read did not find, or a last read, sends nothing |
| `MediaServerNotifierTest::testAFollowUpRescanAsksOnlyTheNamedConnectionForTheTitleFolder` | the request goes to the one connection whose read found the title |
| `MediaServerSyncPipelineTest::testARecordedMissEndsTheConnectionsOwedReadsAndAMatchEndsNone` | raising the check ends the connection's rows |
| `ScanEnrichmentRunnerTest::testTheScanAsksForARescanOfATitleWhoseChangedFileTheMediaManagerDidNotList` | an unlisted changed file asks its media manager to rescan, at both arrangements |
| `ScanEnrichmentRunnerTest::testAScanThatChangedNoFileAsksForNoRescan` | nothing changed ⇒ no rescan |
| `UnlistedFileRescansTest::testATitleTheMediaManagerHoldsWithAnUnlistedChangedFileIsRescanned` | only an unlisted media file in a held title, with the switch on, Lidarr included |
| `MediaManagerSatelliteRepositoryTest::testFindTitlesWithUnlistedFilesSkipsAFileTheServiceCannotList` | a copy of a listed track owes no read |
| `UnlistedFileRescansTest::testMoreTitlesThanTheCapAsksInChainedBatches` | bulk discovery is asked in batches of the cap, chained |
| `UnlistedFileRescansTest::testOnlyAllChangesRequestsAnUnlistedFileRescanAndEverySettingKeepsTheReadOwed` | every Scan Requests setting reads again, and only All Changes sends a command |
| `UnlistedFileRescansTest::testATitleIsAskedOncePerReadAndNeverAfterARescanFinished` | one command per read, none after a finished rescan |
| `UnlistedFileRescansTest::testManyUnlistedTitlesOfOneConnectionAreAskedTitleByTitleNeverAsTheWholeLibrary` | past the cap, even every title the connection holds, the titles are asked in chained runs and never as one library rescan |
| `ScannedFilePipelineTest::testANewFilesTitleIsOwedAMediaManagerReadBeforeItsRowIsWritten` | the walk owes the read before the work it stands for |
| `ServarrSyncPersistenceTest::testAnOwedReadWritesTheOwedTitleRetiresItsDebtAndLeavesANeighborAlone` | an owed read fills its title and retires only its own debt |
| `ServarrSyncCoverageTest::testBulkOutageKeepsEveryOwedTitleDue` | an outage retires nothing |
| `MediaManagerOwedReadRepositoryTest::testTheWaitsAreAnHourThenADayAndTheThirdReadSettles` | an answer without the fact waits an hour, then a day, and settles |
| `MediaManagerOwedReadRepositoryTest::testAReportedChangeReopensASettledTitleForOneRead` | a reported change reopens a settled title for one read |
| `TriggerHookControllerTest::testSonarrImportLaunchesTaskWithEpisodeFilePath` | a trigger receipt reopens the titles it names |
| `RecentChangesSyncTest::testAFirstReadStartsTheCursorAnHourBackAndAsksNothing` | a first read asks nothing, and the next reaches a server clock an hour behind |
| `RecentChangesSyncTest::testAQuietConnectionIsAskedOnceFromItsCursorAndWritesNothing` | a quiet run costs one request per connection and writes nothing |
| `RecentChangesSyncTest::testAnImportOfAFileTheLibraryHasNotWalkedQueuesAScanOfItsTitleFolder` | an unwalked file queues a scan of its title folder |
| `RecentChangesSyncTest::testAChangeToAHeldFileReadsItsTitleAgainFromTheMediaManager` | a held title is read again, owed one more read first |
| `RecentChangesSyncTest::testACursorWaitsWhenTheScanItAskedForCouldNotBeQueued` | a cursor moves only past changes that were acted on |
| `RecentChangesSyncTest::testAMediaServerReadThatFailedAPageKeepsTheCursor` | a media server whose read failed a page reads the same changes again |
| `RecentChangesSyncTest::testACursorOfAnotherServerAtTheAddressStartsOverAnHourBack` | another server at a connection's address starts as a first read |
| `RecentChangesSyncTest::testOwedReadsThatAreDueAreRead` | the due owed reads run beside the changes |
| `RecentChangesScheduleSkipsTest::testAScanOfAWholeLibrarySkipsTheRun` | a scan of a whole library holds the run and its cursors |
| `RecentChangesSyncTest::testAScanReadsOnePartAndSavesTheCursorOnlyOnceItsTitlesWereRead` | a scan reads one part of a server's changes, and its cursor moves only once the scan's pass read the titles |
| `RecentChangesSyncTest::testAScanQueuesAFolderItDoesNotHoldAlsoUnderItsOwnFolders` | a folder the feed names that Tabularr does not hold is queued, also under the scan's own folders, which the walk has passed |
| `RecentChangesSyncTest::testScansInARowQueueAFolderOnceAtTheFirstScanThatReadsItsChange` | the first scan that reads a change queues its folder, also when it keeps the cursor, and no scan after it queues the folder again |
| `RecentChangesSyncTest::testAFolderARunQueuedWhileAScanReadTheSameServerIsNotQueuedAgain` | a scan that saves its cursor keeps the changes a run recorded while the scan read the same server |
| `RecentChangesSyncTest::testARunAndAScanWhoseReadsOverlapQueueAFolderOnce` | a run and a scan that both list a change before either queued its folder queue the folder once |
| `RecentChangesSyncTest::testARunWhoseReadFailsKeepsWhatAScanRecordedMeanwhile` | a run whose read ran out of time or failed keeps the change a scan recorded while the run's request was in flight |
| `RecentChangesSyncTest::testARunWhoseReadFailsKeepsTheCursorAScanSavedMeanwhile` | a run whose read ran out of time or failed leaves the cursor where a scan saved it while the run's request was in flight |
| `RecentChangesSyncTest::testAFullRecordDropsItsOldestChangeWhoseFolderTheNextReadQueuesOnceMore` | a record of 5,000 changes drops the oldest, whose folder the next read queues once more and then never again |
| `RecentChangesSyncTest::testASilentServerHoldsNoFolderAnotherServersChangesName` | a server that answers nothing holds no folder that another server's changes name |
| `ScanEnrichmentRunnerTest::testTheProgressLineSaysTheFeedIsReadWhenTheLanesRan` | a scan in lanes says in the progress line that it reads a server's change feed while the read waits |
| `RecentChangesSyncTest::testAScanLeavesAServerThatSavedMostOfWhatItHoldsToTheTask` | a server that saved most of its items again gives the scan nothing and keeps its cursor |
| `RecentChangesSyncTest::testAScanReadStopsAtItsLimit` | the scan's read asks for no page past about 30 seconds and is then not the present |
| `RecentChangesSyncTest::testAFloodOfChangesInOneLibraryIsWalkedOnceAndTheCursorMovesPastIt` | nine parts of 1,000 changed titles in one library walk it once, the later parts read only a title in another library, and the cursor moves past the flood |
| `RecentChangesSyncTest::testAChangeAfterTheWalkBeganIsLeftToTheNextRunWithTheCursorAtTheWalk` | a title changed after the walk began is not read, the cursor stops at the walk's moment, and the next run reads it |
| `RecentChangesSyncTest::testTheWalksMomentOutlivesARunThatStopsBeforeTheReadFinishes` | a run that stops after the walk keeps its moment, so the run that finishes the read stops the cursor there |
| `RecentChangesSyncTest::testAChangeWithNoStampThatAWalkAnsweredIsReadByTheNextRun` | a Jellyfin change a walk answered in a later part, whose key the walk did not keep, is not counted as seen, so the next run that lists it again reads it |
| `RecentChangesSyncTest::testAChangeWithNoStampIsSeenWhenTheWalkReadItsEtag` | a later part's change whose key the walk read counts as seen, and one the server saved after the walk passed the item is read by the next run |
| `MediaServerSyncPipelineTest::testAPassNotesTheFoldersOfOnlyTheLibrariesWhoseWalkAnsweredEveryChange` | a pass notes a library as walked only after a walk that answered every change up to its start with no failed page |
| `JellyfinFamilySyncServiceTest::testAFilteredWalkThatWaitsForUnsavedItemsNotesItsLibrary` | a filtered walk that leaves items Jellyfin has not saved yet to the next run notes its library |
| `JellyfinFamilySyncServiceTest::testACheckOfEachShowNotesItsLibrary` | the check of each show after a filtered walk whose count differs notes its library |
| `JellyfinFamilySyncServiceTest::testACheckOfEachShowWithAShowThatWaitsStillNotesItsLibrary` | …and so does one whose show changed too recently to be read, which keeps the stored count |
| `ScanEnrichmentRunnerTest::testAPlainScanReadsTheFeedAndItsTitlesJoinTheServersPass` | the titles the feed names join their own connection's pass, even when the scan changed nothing |
| `ScanEnrichmentRunnerTest::testAServerPassThatFailedAPageKeepsTheFeedsCursor` | a pass that failed a page keeps the feed's cursor |
| `ScanEnrichmentRunnerTest::testDeepScanAndUpdateAndADryRunReadNoFeed` | Deep Scan & Update and a dry run read no feed |
| `ScanEnrichmentRunnerTest::testTheFeedsTitlesRideWaveTwoWhenTheLanesRan` | …at the parallel arrangement, where the titles ride wave 2 |
| `MediaServerSyncPipelineTest::testAGoneTitleTheFeedNamedIsFetchedByTheFeedsIdWithoutASearch` | a replaced movie is fetched by the feed's item ID with no name search |
| `PlexChangeFeedTest::testEachChangeNamesTheRatingKeyOfItsTitle` | Plex's feed names a movie's rating key and an episode's show key, so a replaced Plex movie is fetched by its new key |
| `MediaServerSyncPipelineTest::testAPlainPassRemovesTheTitleRowOfAnIdTheServerNoLongerHolds` | a read by ID that the server answers with a gone ID removes that title row and keeps the title's other rows |
| `MediaServerSyncPipelineTest::testAFailedReadByIdRemovesNoTitleRow` and `PlexSyncServiceTest::testATargeted404FromAPlexThatFailsItsIdentityIsNoGoneTitle` | a failed read, and a 404 from a Plex that fails its identity, remove no row |
| `MediaServerSyncPipelineTest::testALibraryHoldingAFeedTitleIsWalkedWhateverItsStamp` | a library that holds a title the feed named is walked whatever its stamp says |
| `MetadataProviderTitleSyncTest::testAPassThatStopsPartwayLeavesTheFoundTitlesItHadNotAnsweredOwed` | a provider pass owes before it fetches |
| `MetadataProviderTitleSyncTest::testAFetchThatFailsTheSameWayEveryTimeWaitsLongerAndIsThenSettled` | a provider failure backs off and settles |
| `ScanGatesTest::testDeepScanAndUpdateRechecksEverySourceButMediaInfo` | Deep Scan & Update walks Jellyfin and Emby in full, fetches every title from every provider, and rechecks, and Scan & Update does not |
| `MetadataProviderTitleSyncTest::testARecheckOfUnchangedAnswersWritesNoRow` | a provider recheck of unchanged answers writes no row of the main database, links and Detailed rows included |
| `MetadataProviderTitleSyncTest::testARecheckOfUnchangedOrderListsWritesNoRow` | a provider recheck of unchanged episode orders writes no row |
| `MetadataProviderTitleSyncTest::testARecheckCorrectsAStaleValueAndCountsIt` | a provider recheck writes a changed answer and counts its title as corrected |
| `NfoScanTest::testARecheckCorrectsAFileEditedInPlaceThatAScanMissed` | an NFO file edited with its size and modified time kept is missed by a scan and corrected by a recheck |
| `NfoScanTest::testARecheckOfUnchangedFilesWritesNothing` | an NFO recheck of unchanged files writes no row |
| `ScanProgressReporterTest::testARecheckedRowSaysWhatItCorrectedOnceEveryPassReported` | a rechecked source's checklist row says how many titles it corrected once every pass of it has reported |
| `ScanProgressReporterTest::testARecheckedSourceWithNothingToCheckSaysNothingOfCorrections` | a rechecked source with nothing to check says nothing of corrections |
| `ScanOutcomeSentenceTest::testARecheckSaysWhatEachSourceCheckedAndCorrected` | the closing line of a recheck says for each source how many it checked and corrected |
| `ScanOutcomeSentenceTest::testARecheckLeavesOutASourceThatHadNothingToCheck` | the closing line leaves out a source that checked nothing |
| `EnrichmentOutcomeTest::testAProviderLaneCountsEachTitleItCheckedOnce` | a provider counts each title it checked once |
| `ServarrPathMappingTest::testATitleRowThatHoldsTheAnswerIsNotWrittenAgain` | a Sonarr or Radarr title row that holds the answer is not written again |
| `MediaManagerSatelliteRepositoryTest::testAnUnchangedCustomFormatCatalogWritesNothing` | an unchanged catalog of custom formats and tags writes no row |
| `MediaIdentityRepositoryTest::testAnAbsoluteNumberTheEntryHoldsIsNotWrittenAgain` | an absolute episode number the entry holds is not written again |
| `AnotherWorkMergeTest::testAWalkWritesNoSeasonOrEpisodeOfAnItemSetAside` | a walk inserts no season or episode of an item set aside as another work |
| `MetadataProviderTitleSyncTest::testARecheckOfRowsWhoseFirstRowLeavesAValueEmptyWritesNoRow` | a recheck of rows whose first row leaves a column empty writes no row |
| `MetadataProviderTitleSyncTest::testARecheckThatTheProviderRateLimitsKeepsEveryStoredAnswer` | a recheck the provider rate-limits keeps every stored answer and records no failure |
| `ScanOutcomeSentenceTest::testARecheckSaysWhenAProviderStoppedBeforeItCheckedEveryTitle` | the closing line names a provider that stopped before it checked every title |
| `LibraryScanSystemTaskTest::testAnUnscopedScanThatChangedNothingLeavesTheFieldPopulationCache` | a whole-library scan that changed nothing writes no `cache_versions` row |
| `MediaManagerTitleAbsenceRepositoryTest::testRecordsDistinctPositiveIdsAndKeepsAnUnchangedProbe` | a media manager pass writes no absence row of a title it still does not hold |
| `PlexSyncServiceTest::testAPlainScopedPassReadsTheChangedAlbumsArtistFolderAndNeverPagesTheSection` | one changed album reads its artist, writes only that album, and never pages the section |
| `PlexSyncServiceTest::testAPlainPassLocatesAMovieWhoseStoredItemIsGone` | a gone movie is located without paging its section |
| `JellyfinFamilySyncServiceTest::testAPlainPassLocatesAMovieWhoseStoredItemIsGone` | a gone family movie joins the locate batch |
| `JellyfinFamilySyncServiceTest::testANewTitleIsLocatedWhileItsSyncedNeighborIsTargeted` | both titles are decorated through their targeted fetches |
| `MediaServerSyncPipelineTest::testAPlainPassLocatesANeverSyncedSeriesAndFetchesItWithoutAWalk` | an accepted locate reaches the targeted fetch in this pass |
| `MediaServerSyncPipelineTest::testASeriesAbsentFromItsFolderIsNeitherFetchedNorWalkedAndRecordsNoMiss` | an absent folder leaves owed reads and the match verdict alone |
| `MediaServerSyncPipelineTest::testAForcePassStillWalksANeverSyncedSeries` | a force pass retains its walk |
| `MediaServerSyncPipelineTest::testSearchesPricedAboveTheWalkKeepTheWalk` | searches that cost more than a walk of the library holding their folders keep the walk |
| `MediaServerSyncPipelineTest::testAPlainPassLocatesAGoneTargetedItemInsteadOfWalking` | a gone targeted item is located and fetched again |
| `MediaServerSyncPipelineTest::testAnIncompleteTitleKeepsTheWalkForItselfAndTheOthersAreSearchedFor` | a missing name, kind, or path keeps the walk for that title, and the others are searched for |
| `MediaServerSyncPipelineTest::testAFailedLocateDoesNotWalkOrRecordAMissOrClaimTheFolderIsAbsent` | a failed search gives no absence verdict |
| `MediaServerSyncPipelineTest::testGoneAndUnresolvedTitlesShareOneLocateBatch` | both sources share one batch |
| `MediaServerSyncPipelineTest::testGoneTitlesAreSearchedForInTheSameBatches` | a gone title is searched for with the unresolved ones, in as many batches as they need |
| `MediaServerSyncPipelineTest::testTheLocateCapItselfStillLocates` | a batch at the cap still locates |
| `MediaServerSyncPipelineTest::testLocatingAVideoLeavesTheMusicWalkInScope` | locating video preserves the music walk |
| `MediaServerTargetRepositoryTest::testResolveInScopeTitlesIncludesTheCanonicalNameAndKindWithoutASatellite` | the canonical name and kind survive the satellite join |
| `JellyfinFamilySyncServiceTest::testLocateSearchUsesOnlyTheMeasuredFamilyFilters` | the family search carries the bounded query and no ignored filter |
| `JellyfinFamilySyncServiceTest::testFamilySeriesNamesLocateByTheirMappedFolder` | both server names resolve through every mapped route |
| `JellyfinFamilySyncServiceTest::testLocateRejectsTheOldFolderAndTheOtherSeries` | the old HQ folder and the 2001 series are rejected |
| `JellyfinFamilySyncServiceTest::testLocateMovieUsesItsFilesFolder` | a movie matches its file's folder |
| `JellyfinFamilySyncServiceTest::testTwoAcceptedLocateCandidatesAreAmbiguous` | two accepted candidates locate nothing and log a notice |
| `JellyfinFamilySyncServiceTest::testAFailedLocateSearchCountsAsAFailedPage` | a search failure increments the connection's failure count |
| `PlexSyncServiceTest::testLocateUsesTheTitleFilterAndTheKindsFolderEvidence` | shows use metadata locations and movies use listing parts |
| `PlexSyncServiceTest::testLocateCapsShowMetadataAtFiveAndDeclinesAnIncompleteSearch` | the show metadata budget bounds the pass |
| `PlexSyncServiceTest::testLocateSharesOneLibraryListingAndRejectsDifferentFoldersAcrossLibraries` | the listing is shared, and candidates naming different folders are ambiguous across libraries |
| `PlexSyncServiceTest::testOneFolderPlexHoldsTwiceLocatesEveryItem` | one folder in two sections, or as two editions, locates every item |
| `PlexSyncServiceTest::testAPlainPassLocatesANewSeriesInBothSectionsAndWritesARowInEach` | a new series in two sections gets a row in each from a plain pass |
| `MediaServerSyncPipelineTest::testASeriesLocatedInTwoLibrariesIsFetchedFromBoth` | every located item goes to the targeted fetch |
| `PlexSyncServiceTest::testLocateFailuresCountAsFailedPages` | listing, search, and metadata failures count as failed pages |
| `ScanEnrichmentRunnerTest::testMovedScrubsFilesLocateOnAllThreeServersWithoutWalkingAndRemainPending` | twelve moved files cost no library walk and retain 36 pending rows |
| `MediaServerTitleLocationTest::testSearchTermsDropTheYearAndFallBackToTheNameBeforeItsPunctuationAndThenItsTwoLongestWords` | the search names a title the way the servers do, and then by its words |
| `MediaServerTitleLocationTest::testATitleWithNoNameIsSearchedForByItsFolderName` | a title with no stored name is searched for under its folder's name |
| `MediaServerSyncPipelineTest::testATitleWithNoNameIsSearchedForUnderItsFolderName` | a title with no stored name is searched for and not walked |
| `JellyfinFamilySyncServiceTest::testATitleWhoseFolderNameLostThePunctuationIsFoundByItsWordsAndOnlyAtItsFolder` | a word finds a title the folder name spells without the server's punctuation, and only its own folder counts |
| `JellyfinFamilySyncServiceTest::testAYearInTheTitleIsLeftOutOfTheSearch` | `Scrubs (2026)` is searched as `Scrubs` |
| `JellyfinFamilySyncServiceTest::testTheNameBeforeAColonOrDashIsSearchedWhenTheWholeNameFindsNoFolder` | a punctuation mismatch falls back to the shorter name |
| `JellyfinFamilySyncServiceTest::testAFullSearchPageLocatesOnlyTheFolderItShowsAndClaimsNoAbsence` | a full page proves no absence |
| `JellyfinFamilySyncServiceTest::testAFailedSearchInOneLibraryLocatesNothingFromAnother` | a failed library search blocks a match found in another |
| `JellyfinFamilySyncServiceTest::testASeriesListedBeforeItsEpisodesIsCompletedByTheNextRead` | a series read before its episodes leaves the reads pending, and the next read lists them |
| `PlexSyncServiceTest::testAShowTitleIsSearchedWithoutItsYearAndTheNearestNamesAreReadFirst` | the metadata budget reaches the nearest names first |
| `PlexSyncServiceTest::testAFullMovieSearchPageWithoutTheFolderLocatesNothing` | a full Plex page proves no absence |
| `MediaServerSyncPipelineTest::testARemainingTitleWithNoPathKeepsTheFullWalkScope` | locating never narrows the walk past a title with no path |
| `PlexSyncServiceTest::testAForcePassSweepsAGoneItemWithoutWalking` | …and swept, not walked, on a force pass |
| `ScanEnrichmentRunnerTest::testForceServarrStillCoversTheWholeScannedScope` | [Scan & Update](../site/content/manual/system-tasks/scan-update.md) keeps the wide scope |
| `ScanEnrichmentRunnerTest::testForcePlexStillCoversTheWholeScannedScope` | ditto for Plex |
| `ScanEnrichmentRunnerTest::testForceJellyfinOnlyContactsJellyfin` | a named Jellyfin force pass cannot refresh Plex or Emby rows |
| `ScanEnrichmentRunnerTest::testForceEmbyOnlyContactsEmby` | a named Emby force pass cannot refresh Plex or Jellyfin rows |
| `MediaInfoRepositoryTest::testATierBExtensionIsNotEvenACANDIDATEForTheGapFill` | an "index, never enrich" file leaves the mediainfo sweep's predicate, not just its work |
| `LidarrArtistResolverTest::testAPlainPassNeverReprobesAnArtistWithAFreshProbe` | a plain pass never asks again about an answered folder |
| `LidarrArtistResolverTest::testAPlainScanStillAnswersFromTheProbeCache` | the cache costs nothing in the steady state |
| `ServarrSyncServiceTest::testEveryFirstFillEntryPointReadsTheArtistFolderCache` | the *caller* half: all three first-fill entry points read the cache |
| `ServarrSyncServiceTest::testOnlyAScanAndUpdateBypassesTheArtistFolderCache` | …and both force entry points bypass it, so only a Scan & Update re-probes a fresh answer |
| `LidarrArtistResolverTest::testAPlainPassProbesOnAColdCache` | a first scan places its albums and writes the negatives a full sweep earned |
| `LidarrArtistResolverTest::testAPlainPassProbesOnlyTheArtistsWithoutAFreshProbe` | a new folder costs one probe per artist without a fresh probe, and no more |
| `LidarrArtistResolverTest::testAPlainPassProbesPastTheForceCapSoOneScanPlacesItsAlbums` | the force cap never spreads a first fill over several scans |
| `LidarrArtistResolverTest::testAnArtistTheWalkReadsIsNeverProbed` | T3 skips every artist the walk reads |
| `LidarrArtistResolverTest::testNoNegativeIsWrittenWhileAnArtistWithFilesIsUnanswered` | a negative needs every artist answered |
| `LidarrArtistResolverTest::testTheReleaseGroupTierPlacesATitleWithoutAProbe` | the release group tier places an album in one request |
| `LidarrArtistResolverTest::testAPlainPassWithEveryArtistFreshAnswersWithoutACall` | with every artist fresh, a folder no artist owns is answered without a call |
| `ServarrSyncServiceTest::testAnUnplacedTitleTheResolverAnswersAfterTheWalkIsRecorded` | the walk's answers reach the absence rows in the same scan |
| `ServarrSyncServiceTest::testALidarrAlbumNoAnswerPlacedLosesItsProbeRow` | an album no answer placed holds no absence row, and loses one an earlier pass wrote |
| `ScanChangeAbsorberTest::testTheChangedFoldersAreWalkedAsNamedAndJoinTheScan` | the watcher's folders and the gone files' folders are walked as named and join the scan, and the folders leave their watch scans after the walk |
| `ScanChangeAbsorberTest::testTheWalkReportsOnTheScansChangedFoldersRowAndInTheLog` | the walk moves the Changed Folders row's count, ends it with its totals, names its folders in the log before it starts, and reads only the NFO files owed since it began |
| `ScanProgressReporterChangedFoldersTest` | the row follows NFO files, counts, ends with its totals and time, and is absent without a walk, and media info and the waiting lanes wait for the changed folders while it runs |
| `NfoScanTest::testAPassOverWhatAWalkOwedSinceItBeganLeavesAFileThatFailedBeforeToTheNextScan` | the walk's NFO read leaves a file the scan's own pass could not read to the next scan |
| `ScanFoldersOwedRepositoryTest::testARunningScanTakesTheFoldersItWalked` | a watch scan the running scan emptied ends, and one with a folder outside keeps it |
| `WatchFoldersSurviveTheAbsorbTest` | a folder on a silent share, a folder the walk could not open, and a walk that dies all leave the watch scan queued with its folder |
| `ScanFoldersOwedRepositoryTest::testAFolderWrittenAgainAfterTheReadStaysOwed` | a folder the watcher wrote again after the read stays with its watch scan |
| `ScanFoldersOwedRepositoryTest::testAWaitingScanWrittenDuringTheWalkShowsOnlyAsItsOwnScan` | a watch scan queued during the absorber's walk shows once, as its own scan |
| `ScanEnrichmentRunnerTest::testAPlainScanWalksTheFoldersThatChangedAndReadsWhatTheWalkQueued` | the runner walks them after media info and reads what the walk queued |
| `ScanEnrichmentRunnerTest::testARunThatIsNotAScanLeavesTheQueuedWatchScansAlone` | a forced refresh leaves the queue alone |
| `ScanEnrichmentRunnerTest::testTheLedgerGrowthPassDoesNotReWalkTheMusicSectionsWaveTwoJustWalked` | wave 2's two passes cover the music sections once between them |
| `ScanEnrichmentRunnerTest::testTheLedgerGrowthPassStillCoversMusicWhenNoMusicPassRan` | …and that exclusion never applies when no earlier pass covered them |
| `ScanEnrichmentRunnerTest::testWaveTwoMediaServerWorkIsRecordedInTheJobLog` | wave 2 leaves a receipt outside the lane's task log and app.log's rotation |
| `MediaServerScopeDispatchTest::testTheReasonSeparatesNeverSyncedFromNonTargetableTypes` | "cannot be targeted" is not reported as "was never synced" |
| `ScanEnrichmentRunnerTest::testReportedPhasesMatchThePlanForTheSameGates` | skipping work never skips a phase bracket, as below |
| `ScanEnrichmentRunnerTest::testTheScanReconcilesTheInboundMappingsOfTheTitlesItChanged` | the tag-mapping sweep is scoped to the ledger's IDs |
| `ScanEnrichmentRunnerTest::testTheScanAppliesTheRulesToTheTitlesItChangedAfterTheInboundSweep` | the Auto Tagging rules run over the ledger's IDs, after the sweep |
| `TitleTagRuleServiceTest::testTheTitlesAScanChangedAreTaggedAtOnce` | the scan's titles are tagged and the full run stays queued |
| `ScanEnrichmentRunnerTest::testTheParallelArrangementReconcilesTheSameLedger` | …at BOTH enrichment arrangements, because the ledger lives in the parent |
| `ScanEnrichmentRunnerTest::testAnEmptyLedgerReconcilesNoMappingAtAll` | an empty ledger issues no mapping statement at all |
| `ScanEnrichmentRunnerTest::testAPlainScanStartsNoTagSync` | a plain scan queues no tag sync |
| `ScanEnrichmentRunnerTest::testAForceServarrPassInLanesStartsTheServarrTagSync` | a force pass queues it at the lanes arrangement too |
| `PlexSyncServiceTest::testAFailedEnrichmentBatchKeepsTheStoredLabelsAndCollections` | the walk never empties `labels_json` |
| `PlexSyncServiceTest::testAPlainWalkFillsItsScopeAndLeavesEveryOtherTitleToARefresh` | a plain walk updates and enriches only its scope, and a refresh updates the rest |
| `MediaServerSatelliteWriterTest::testAPlainPassUpdatesItsScopeAndHoldsEveryOtherStoredRow` | a held title's rows write nothing, and a new row is still inserted |
| `MediaServerSatelliteWriterTest::testANewSeasonOrEpisodeRowOfAHeldTitleSendsTheTitleToTheMerge` | a held title's new season or episode row sends the title to the merge |
| `MediaServerUpdateScopeTest::testALookupCostsNoMoreWithEveryTitleFolderInScope` | a scope of every title folder costs no more per title |
| `MediaServerTitleRepositoryTest::testAListingWriteKeepsTheProviderRatingsAndGenresAndFullMetadataReplacesThem` | a listing never writes its two genres over a fuller list |
| `UpsertChangeGuardTest::testAFalseConditionHoldsAStoredRowAndStillInsertsANewOne` | the `:updates` condition holds a stored row only |
| `LibraryScannerRootWaitTest::testALibraryWideScanAsksEveryLibraryPathBeforeOpeningOne` | a silent root becomes the job's message and the scan goes on when it answers |
| `LibraryRootWaitTest::testARootSilentForTheLimitIsGivenUpAndTheRestAreStillAsked` | a root still silent when the shared limit is spent is left out, and the roots after it are still asked |
| `DirectoryValidatorTest::testASilentLibraryPathIsSkippedWithOneWarningAndNotCheckedHere` | a boot never opens a silent root itself |
| `LibraryScannerRootWaitTest::testAScopeWithNothingToOpenFailsAsOneNotice` | nothing to open is one Events row, not three |
| `WatchDutyTest::testASilentTargetIsLeftOutWithOneNoticeAndOneQuestion` | the runner never asks a silent root itself, and asks it once |
| `TaskWorkerServiceCoverageTest::testATargetOnASilentShareIsWaitedForBeforeTheTaskTouchesIt` | a task waits before its first touch of a target |
| `DirectoryValidatorTest::testOneProcessOfAStartWarnsAndTheRestWriteANotice` | a start with a silent share is one Events row |
| `MediaInfoServiceBehaviorTest::testAShareSilentPastItsBudgetLeavesItsFilesUnreadWithoutWaitingAgain` | the media info pass waits on a share for its budget once, and leaves its files unread |
| `MediaInfoServiceBehaviorTest::testAStatHeldBeforeItFailedCountsTowardTheSharesBudget` | a stat Windows held before it failed counts toward the budget |
| `MediaInfoServiceBehaviorTest::testAForcedRefreshLeavesARootTheScanFoundLostUnread` | a forced refresh never reads under a lost root |
| `MediaInfoServiceBehaviorTest::testAFileSilentBeforeItsStatLeavesItsShareUnreadOnceTheBudgetIsSpent` | on Linux and a Mac the pass never stats a file its child found silent |
| `MediaInfoServiceBehaviorTest::testThePreparationAsksAboutEachFolderAndItsFilesInOneQuestionBeforeItStatsThem` | the child opens a file's folder before it stats the file, so a share already silent holds the child |
| `MediaInfoServiceBehaviorTest::testAFolderSilentBeforeItsFileLeavesItsFilesUnreadOnceTheBudgetIsSpent` | a file whose folder the child found silent is never stat'ed by the pass |
| `MediaInfoServiceBehaviorTest::testAFileSilentWhileItsFolderAnswersStillEndsWithinTheBudget` | asking about a file ends within its share's budget even while its folder answers |
| `MediaInfoReadPoolTest::testAQuietReadIsHandedToTheHookAndAHoldTheHookGrowsEndsIt` | a read that has not answered has its share asked |
| `MediaInfoReadPoolTest::testAReadOfAFileTheHoldComesToCoverIsEndedAndTheOtherFilesRead` | a read on a given-up share is ended unwaited, and the other files are read |
| `AbandonedChildrenTest::testAHeldChildIsReapedOnceItEnds` | a stopped child never stays a zombie |


The table above is the consumer half, meaning what the ledger is allowed to be used for. It was
the only half for a long time, and mutation testing found the cost of that in 2026-09. Each of
the four `noteChangedTitlePath()` calls that fill the ledger could be deleted individually with
the whole suite green. A deleted one has no symptom, because the scan still reports what it
found and still succeeds, while the title never gets its metadata on that run or any later one,
since the next scan finds nothing changed either. The producer half is therefore pinned too:

| Test | Pins |
|---|---|
| `ScannedFilePipelineTest::testANewFileEntersItsTitleInTheChangedTitleLedger` | a new file enters its title |
| `ScannedFilePipelineTest::testAMoveEntersTheDestinationTitleAndNotTheSource` | a move enters the destination, and the exclusion beside it |
| `ScannedFilePipelineTest::testARelinkEntersTheCorrectedTitleInTheChangedTitleLedger` | a relink enters the corrected title |
| `RenamedEpisodeScanTest` | a file renamed to another episode moves there with its choice, its subtitles, and its history |
| `SonarrPlacedFilesTest` | a sync puts each file on the episode Sonarr has it on, a replaced file stays there, and a second sync and scan move nothing |
| `ScannedFilePipelineTest::testATitleThatOnlyLostFilesIsNotEnteredInTheLedger` | the second deliberate exclusion |
| `ScannedFilePipelineTest::testAScanThatOnlyHitTheFastPathLeavesTheLedgerEmpty` | the steady state: a repeat scan fills nothing and updates no media entry |
| `ScannedFilePipelineTest::testAnUnchangedFilesEmptyEdgeHashIsFilledAndNothingElseHappens` | filling an empty edge hash writes nothing else and leaves the ledger empty |
| `FileChangeClassifierTest::testAFileThatChangesWhileItsHashIsReadClassifiesAsChanged` | a file replaced while its hash is read is a changed file |
| `ScopedRescanFastPathTest::testAScopedRescanFillsTheEmptyEdgeHashesOnce` | a scoped rescan fills the empty hashes of its scope and the next one reads none |
| `EdgeHashFillPassTest::testASilentShareIsGivenUpAndAnotherShareIsStillRead` | a share that stopped answering is not waited for once per file |
| `EdgeHashFillPassTest::testFilesThatAlwaysFailSlowlyDoNotKeepTheOthersEmpty` | slow unreadable files never keep the others on their share empty |
| `ScannedFilePipelineTest::testForceAbsoluteNumberGateReparsesAFastPathFile` | the explicit force gate may re-read an unchanged filename without widening the changed-title ledger |
| `ScanEnrichmentRunnerTest::testATitleThatJustGainedMediaInfoEntersTheChangedTitleLedger` | the populate phase's own entry, when it defers to a Servarr phase |
| `ScanEnrichmentRunnerTest::testWithNoServarrPhaseToDeferToThePopulatePhaseSyncsInlineInstead` | …and that it syncs inline when there is no phase to defer to |
| `ScanEnrichmentRunnerTest::testAForcePassDefersToItsOwnPhaseRatherThanSyncingInlineTwice` | a plain scan never runs a force Servarr sync from inside the mediainfo phase |
| `ScanEnrichmentRunnerTest::testAFileWithNoResolvableTitleNeitherSyncsNorEntersTheLedger` | an unresolvable path contributes neither a sync nor a ledger entry |

### One trap worth naming

A phase whose scope is empty still calls `beginPhase()` and `endPhase()`. The runtime
`ScanPlan` predicts the phase list from the gates plus usable connection availability, and the
progress bar divides 0 to 100 across exactly those phases. A connected phase the plan expected
but never saw strands the bar short of 100%. A provider with no usable connection is omitted
from the plan and does not open a bracket. Skip scoped work, never a planned bracket.

## Related

- [`LIBRARY_EXCLUSIONS.md`](./LIBRARY_EXCLUSIONS.md), the two exclusion tiers and why Tier B
  is a SQL predicate.
- [`TASK_ENGINE.md`](./TASK_ENGINE.md), the task engine and gate plumbing.
- [`SCAN_AND_REFRESH.md`](./SCAN_AND_REFRESH.md), the right-click "Scan & Update" UI action.
