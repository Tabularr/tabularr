---
covers:
  - src/Core/Cache
  - src/Core/Database/Schema/CacheSchema.php
  - src/Library/Libraries/FolderGroupCountCacheRepository.php
  - src/Library/Statistics/LibraryStatisticsCache.php
  - src/ImageCache/ArtworkCacheStore.php
  - src/ImageCache/ImageValidator.php
  - src/ImageCache/OversizedPoster.php
  - src/ImageCache/ArtworkAsk.php
  - src/Library/Artwork/RefreshedTitlePictures.php
  - src/Library/Artwork/CachedTitleArtwork.php
---

# Caching

A cache in this app is one of the kinds in the table below, and each has one owner. Pick the kind by what the
data is and how it goes stale, never by convenience.

| Kind | Owner | Lives | Goes stale by |
|---|---|---|---|
| Configuration read on every request | `App\Core\Cache\VersionedCache` | Each process's memory | A version bump from the writer, or a TTL |
| A response fetched while walking a library | `App\Core\Cache\LruMemoryCache` | One object's memory | Eviction by size |
| A count a page repeats | `FolderGroupCountCacheRepository` | `cache_folder_counts` in the main database | A generation stamp the schema's triggers advance |
| A Folder view's files and folders while a task run writes | `App\Web\Query\KeptFolderViews` | `cache_folder_views` and its two tables in `runtime.db` | Nothing: the files the change journal names are run through the view's filter again |
| The library's file count and size | `App\Library\Statistics\LibraryTotalsCache` | `cache_library_totals` in the main database | The same stamp, summed over every library |
| The group of each series in Metadata Matches' Episode Matching area | `App\MetadataProvider\EpisodeOrders\EpisodeOrderGroupStore` | `cache_episode_order_groups` in the main database | Triggers that mark a series as owed, which the background runner groups again |
| A picture a source gave | `ArtworkCacheStore` | Files in `cache/artwork` under the data root | A question to its source, its origin, or a limit on size |
| A computation a task warms | A dedicated `*Cache` class such as `LibraryStatisticsCache` | `runtime.db` | Rules in that class, with the TTL passed per call |

CODING_STANDARDS "Caching & cross-worker invalidation" holds the rules a change must
follow. This document says how the pieces work.

## Why worker mode needs this

Production runs FrankenPHP in worker mode. Each worker is a long-lived PHP thread with its
own container, and the container's services live as long as the worker. A value one worker
caches in a property is invisible to its siblings, and a write in one worker leaves the
others serving the old value until they restart. The CLI processes, the background runner,
and the task workers are separate processes with the same problem.

## `VersionedCache`

`VersionedCache` keeps two things in memory: the cached entries, keyed by namespace and key,
and a memo of each namespace's version. The versions live in the `cache_versions` table, one
row per namespace, so every process sees the same numbers.

- `get($namespace, $key, $loader)` serves the entry when its stored version equals the
  namespace's current version and it has not aged out. Otherwise it runs the loader and
  stores the result.
- `bump($namespace)` increments the namespace's row, updates this process's memo, and drops
  this process's entries in the namespace, so the writer reads fresh data in the same
  request. A bump returns a `Result`. A failed bump is logged and never fails the write it
  follows.
- `beginRequest()` clears the version memo, so the next `get()` reads the versions once. The
  web kernel calls it at the start of every request. Every long-running loop calls it once
  per iteration: the background runner per tick, the task worker per job, the scan CLI
  runner, and each enrichment lane. A task that has to see a setting changed while it runs
  calls it before each such check, as the metadata lock, Set Episode Order, and watch history
  restore tasks do, and a database restore calls it once the restored file is open.

`CacheVersionRepository` bumps with one statement,
`INSERT … ON CONFLICT DO UPDATE SET version = version + 1 … RETURNING version`, run through
`SqliteStatementRunner::executeReturning()`. Two processes bumping at once each get their own
new number, because SQLite serializes the writes.

A namespace is a constant in `CacheNamespace`, and each one invalidates alone, so a settings
save does not drop the library path cache. The payloads stay in memory and are never written
to the database. Loaders return typed objects, a memory hit is faster than any read, and a
reload happens once per worker per bump.

### Version counters cannot see a restore

A restore swaps the whole database file. The restored file carries its own `cache_versions`
rows, which can sit at the numbers a worker's entries were stored under, and a stale entry
would then compare equal and be served as fresh. `beginRequest()` therefore also reads the
`DatabaseEpoch` token and drops every entry when it changed. The epoch read is one small
file that the operating system has cached.
[DATABASE_RESTORE.md](DATABASE_RESTORE.md#a-version-counter-cannot-express-different-file)
covers the restore side.

### A bump is a write on the shared database

A bump is an upsert on the main database, so it costs a write and the writer lock. A bump
per scanned file contends with the scan for that lock, which is why a bump happens at a
coarse boundary, such as a settings save or a finished whole-library scan that changed
something, which `ScanStats::changedAnything()` answers. A namespace that
changes a little all the time carries a TTL instead, declared by
`CacheNamespace::ttlSeconds()`. `FIELD_POPULATION` and `APP_FOLDER_PLACES` have one. A caller caching a
`Result` under a TTL passes `$shouldStore`, so a transient failure is not pinned for the
whole window.

A namespace whose inputs are all cheap to read needs no bump. `WRITE_BOUNDARY` keys each entry
by `AppFileBoundary::writeBoundaryKey()`, which names the data root, the program folder, what
each resolves to, the temp folder, and `tools.trusted_folders`. A change to any of them reads a
new entry, so nothing older is ever served.

### An answer that several namespaces shape

`getWhileUnchanged($namespaces, $key, $state, $loader)` serves an answer that more than one namespace
goes into, and that something outside the database can change as well. The entry stands while every
namespace it names keeps its version and `$state` stays the same text, and a changed one takes its
place, so one entry is held per key. `$state` is worked out at every read, so it holds only what is
cheap to ask.

The list of Run Task that the Media Table, a title page, and the Tasks page carry is kept this way, by
`TaskDefinitionPresenter::pageSummaries()`. It names `APP_SETTINGS`, `CONFIG_GLOBAL`,
`CONFIG_CONNECTIONS`, and `SCRIPT_TASKS`, and its state is `TaskNeeds::state()`, which says which tools
and models are missing, because one of them can be installed or removed without any write of Tabularr's.
The list names no preset, so no save of a preset drops it. The options of the tasks, which name the
presets, are read again each time Run Task first opens in a tab. A new input of the list, such as
another setting in `TaskDefinitionPresenter::standing()`, is covered by these four namespaces or by the
state, or it is added to one of them.

## `LruMemoryCache`

A client walking a library asks for one record per series, movie, or album. An unbounded
array keyed by what it walks becomes a copy of the remote API held until the process dies.
`LruMemoryCache` holds a fixed number of entries. Its PHP array's insertion order is the
recency order, so a read re-appends its key and eviction takes `array_key_first()` in
constant time.

Size it to how many distinct keys are in flight at once, declared in `SettingsRegistry`,
and not to the size of the walk. A walk that visits each key once hits every time with a
capacity of one. `null` cannot be stored, because a miss returns `null`.

## Cache tables

`App\Core\Database\Schema\CacheSchema` owns the DDL of the three cache tables in the main
database, `cache_versions`, `cache_folder_counts`, and `cache_library_totals`. It creates them
with `CREATE TABLE IF NOT EXISTS` on every boot, with no `SCHEMA_VERSION` bump, because a
cache table has no data to migrate. All three are safe to empty at any time.

They stay in the main database, beside the data they describe.

- A `cache_versions` row that reset while a worker held an entry could reuse a version
  number, and the stale entry would then be served.
- A `cache_folder_counts` row is stamped with the library's file generation. A backup or a
  restore carries counts and stamps that match.

`FolderGroupCountCacheRepository` stores the media table's totals for states whose filter
reads only files, paths, libraries, and the identity chain. Each row carries the stamp read
before the count ran. A new file raises the stamp of every row, so after a scan that added files
the first page of a view counted it again, about 300 ms for every library on a library of more
than 500,000 files. The task run that wrote counts the default Folder view again as it ends, through
`DefaultFolderViewCount` and `SharedCountRefresher::refreshAfterRun()`, so that page reads the
stored count. The default view is every library with no filter and no search, as the Media Table
first opens, and it is counted only when a page counted it before, so its row is in the table. A
web request never runs it, because the count is too long to add to a person's own action, and
every other view is still counted by the page that opens it, because its key follows what a person
chose.

A filtered total is kept by each worker's `TransientCountMemo` while the change counts of
`app_table_changes` that cover what it read stay where they were. Such a count holds for every
worker, so the memo also stores it in `cache_folder_counts`, under a stamp that is a hash of
those counts, and another worker finds it there under the counts it reads now. The browser asks
for a view's next block of rows beside its folder values, so the next block often reaches the
other worker, which no longer counts the view again. When neither worker has a count yet, as
after a library change, both would count it at once, so `FolderCountLock` lets one count while
the other waits on a file lock in the runtime directory and then reads the stored count. The
Folder view's group count and the Flat view's count both take the lock. The
lock is taken only after a lookup missed, so a kept count is never held up, and a request waits
for it at most `FolderCountLock::WAIT_SECONDS`, 5 seconds, after which it counts by itself, so a
count that hangs never holds the page. The operating system releases the lock of a worker that
died. A count that reads
something no change count covers stays in the one worker's memo, because its connection's marks
say only that nothing was written since that connection read them, which tells another
connection nothing. Such a count reads a TEMP table a request filled for itself, such as a filter
set whose reads no count covers, or a table without the triggers of `app_table_changes`. A filter on a time from now, such as 90 minutes ago
or today, names a different time each second, so the memo and the stored row key its count by
`MediaQueryState::keptKey()`, which adds the times its rules name now, and the count is read again
once that time has moved. `cache_folder_counts` keeps its newest 5,000 rows,
`SettingsRegistry::CACHED_COUNT_ROWS`, and each store removes the older ones, so a table that took
one row for every search and filter stays at about a megabyte. The schema's triggers advance a library's generation in the same
transaction as any change that could alter which files a count includes, so a row whose
stamp no longer matches is ignored and overwritten. A writer makes no invalidation call,
and a write from outside the app cannot leave a stale count.

### Kept Folder views

Each commit of a library scan moves the stamp and the change counts above, so without more, every
Folder view page opened while a scan runs counted its view again, about 2 seconds for a filter on a
library of more than 500,000 files. `KeptFolderViews` keeps such a view instead: `runtime.db` holds the
number of the view's files in each folder, spelled byte for byte, and the folder each of its files
was counted in. A page reads the files that changed since the view was last read from the change
journal, which DATABASE.md "Change journal" describes, and from the `media_files` IDs above the
highest the view saw, runs only those files through the view's filter again with
`FolderGroupQueryBuilder::buildMembershipQuery()`, and moves each file that left the view, joined
it, or moved to another folder, so the totals equal those of a full count. A row of a title or a
media item stands for every file of it, so the changed files are counted, not the journal's rows,
and a view whose changed files number more than `SettingsRegistry::KEPT_FOLDER_VIEW_MAX_CHANGES`,
100,000, is built again rather than brought up to date. The initial scan after a purge fills in
thousands of new titles whose rows stand for hundreds of thousands of files. The changed files are
compared and moved by statements over TEMP tables, so they never pass through PHP and the memory
a page takes for them does not grow with their number. The page then reads its
folders from the kept view as well, so it reads none of the view's other files. A page whose count
the kept view could not answer, such as while another process held `runtime.db` and the view's
update was left out, counts its folders itself and reads none from the view, because the view
still holds the folders from before the writes it missed, and a file that moved to another folder
leaves the number of files the same.

A view is built as a task run starts, before the run's first write, when a page read it in the
last day, the first time it is counted while a task run is running otherwise, and as a run ends for
the default Folder view, because a build reads every file of the view once, about 1 to 5 seconds on
a library of more than 500,000 files, and with no run writing, the stored counts answer as fast. A page
writes down that it read a view, at most once an hour for each worker, in
`cache_folder_view_reads` with the two membership queries, and
`KeptFolderViews::buildBeforeRun()` builds or brings up to date each view read within a day, the
newest first and at most as many as are kept, while holding the view's lock as a page does. A
view whose filter the journal cannot keep is forgotten there, so no later run tries it. A build
fills TEMP tables in one read, so its files and its journal mark agree, and copies them to
`runtime.db` in a short write. The view's `FolderCountLock` lets one worker build or update a view
at a time. A view is also built again after a restore, because the restored change journal has
a token other than the one the view keeps.

A view is kept only when its filter reads the journaled tables once each, for the file's own row,
its general MediaInfo row, its video, audio, and text tracks, its media item, its title, and its
entry link, and reads only the columns the journal watches. The
clause that leaves out hidden work folders is the one second read of `media_files` that is allowed,
because it tests only the file's own row. Any other table the filter reads, such as a file's music
tags, is followed by its change count, and a write to it marks the view stale, so pages
count it the usual way until the next build. The view's files are read with each rule in its own
form, never through a set `FilterSetMaterializer` stored for the request, because such a set is
kept on change counts, which every write of a scan moves, and the journal keeps the view across
those writes. A Folder view with a search, a path, a sort by folder,
a task result, or files that were removed is not kept.

`KeptFolderViews` runs at the end of each task run after the default view's count, and then
removes the views, and the reads written down, that nobody read for
`SettingsRegistry::KEPT_FOLDER_VIEW_KEEP_DAYS`, 7 days, and the
views more than `SettingsRegistry::KEPT_FOLDER_VIEW_MAX_CHANGES`, 100,000 rows, behind the journal,
which bounds the journal's size,
and deletes the journal rows every kept view has applied, or all of them when none is kept. At most
`SettingsRegistry::KEPT_FOLDER_VIEWS_MAX`, 12 views, are kept, and a build past that removes the
view read longest ago.

`LibraryTotalsCache` keeps one row, the file count, the total size, and the titles of each kind
that `GET /api/v1/system/summary` answers. Its stamp is the sum of every library's file
generation plus the highest `media_files` ID ever issued. A `media_files` row is never
updated in place for a new size, since a changed file is a new row, so an added, changed, or
removed file moves the stamp. A title outlives its files until a purge, so a read also
compares the stored title count with a live `COUNT(*)` of `media_titles`. A live count over
138,000 files takes about 30 ms, and the stamp, the title count, and the stored row together
about 0.03 ms.

`cache_episode_order_groups` is the one cache table a schema step creates, because its triggers
and its first fill belong to a migration, and it is not safe to empty, because an empty table
counts no series under Episode Matching until a schema step marks every series as owed again. Its
triggers mark a series in the same transaction as any write that can move it to another group,
and the background runner stores the owed series again, as
[METADATA_PROVIDERS.md "Stored groups"](METADATA_PROVIDERS.md#stored-groups) says.

### Kept Flat view orders

A Flat view that no index of `media_files` pages, such as one filtered to series or sorted by Audio
Bit Depth, sorted every file it shows again for each block of 200 the grid read, 0.8 to 1.9 seconds
for the series files of a library of more than 500,000 files and 1.2 to 11 seconds for that
library by Audio Bit Depth. `KeptFlatOrders` keeps the order instead: `cache_flat_orders` and
`cache_flat_order_files` in `runtime.db` hold each view's file IDs by position, with the journal
mark the order was built at, so a later block reads its 200 IDs by position and their rows by ID,
in about 2 ms. `RuntimeSchema` creates the tables, and R98 adds them to an existing `runtime.db`.
They are safe to empty, because a view with no kept order builds one at its next block.

A first block, the block at the top of the view, is read from a kept order when one is current and
otherwise from the view's own sorted query, as it was before orders were kept, so it never waits for
a build. `MediaTableRepository::keptFlatBlock()` leaves the build in
`MediaQueryState::$afterAnswer`, and `MediaTableController` runs it through `Response::afterSend()`
once the answer is sent, so the order is usually ready before the grid asks for the second block. A
later block that finds no current order builds it before it answers, because reading it from the
view's own query at a deep offset costs more than the build. The build is one read into a TEMP table
that is then copied in a short write, so it costs about what sorting the view once costs plus the
write. A first block asked again while the order is being built reads the view's own query once
more, because waiting for the order would cost it the first block's answer and the build together. A block reads the files that
changed since the order was built from the change journal, which DATABASE.md "Change journal"
describes, and the `media_files` IDs above the highest the order saw. When none of those files is
in the order or shown by the view now, the order stays and only its mark moves. When one is, the
order is built again, because putting a file in its place needs its sort value compared with its
neighbors', which a build does for every file at once. The order is also built again when the
changed files, counted as a kept Folder view counts them, number more than
`SettingsRegistry::KEPT_FOLDER_VIEW_MAX_CHANGES`. The order is read with each rule in its own
form, as a kept Folder view is, and the rows of a block are read by ID without the rules, because
every file of the order passes them. `FolderCountLock` lets one worker build or update an order at
a time.

A Flat view whose filter or sort reads a calculated field reads its rollup, which
`SharedQuerySets` stores, so its order reads the rollup and is kept on the counts the rollup was
built at, and a write to a table the rollup read builds the order again. The same holds for a view
whose own query reads what the journal does not cover: its order reads the request's stored filter
sets. A Flat view with a search, a path, a task result, Also Show mode, or removed files is not
kept, and neither is one that an index of `media_files` already pages, such as every file by name. At most `SettingsRegistry::KEPT_FLAT_ORDERS_MAX`, 6, orders are kept, and a build
past that removes the order read longest ago. `KeptFolderViews` removes, at the end of each task
run, the orders nobody read for 7 days and those more than 100,000 journal rows behind, and keeps
every journal row an order has not applied yet.

### Shared Media table sets

FrankenPHP runs two web workers, and each has its own SQLite connection, so a set kept in a TEMP
table of one connection is cold on the other. The browser asks for a view's first two blocks at
once, one on each worker, so both would build the same set at the same moment, which on the large
library's copy costs each worker 576 ms for the rollup of Duplicate Files and 402 ms for the No
Subtitles rule. `SharedQuerySets` keeps what the Media table builds for a filter in `runtime.db`,
so a set either worker built is warm on both:

- the filter sets of `FilterSetMaterializer`, and a rule that came back over its key cap, which
  holds no keys but is remembered as over it, so the other worker does not read it again to find out,
- the rollups of calculated fields that `CalculatedRollupMaterializer` reads,
- the folders of a filtered Folder view by name that `FolderStructureKeeper` keeps, and one in 200 of
  a view with no filter once a block far down it is read, stored after that block's answer is sent when
  the kept Folder view gave its folders,
- the order of a Folder view by a column that `FolderSetMaterializer` keeps,
- the matches of a filter whose other files Additional Files shows, which
  `AdditionalFilesMaterializer` keeps,
- and the titles a Posters view's filter matches with how many files of each match, and the value
  of each title in a column the Posters view sorts by, which `TitleSetMaterializer` reads before
  it orders them.

A set is a row of `cache_query_sets` with its kind, its key, the change counts of
`app_table_changes` it was built at, and the change journal's token, and its rows are in
`cache_query_set_keys`, `cache_query_set_groups`, or `cache_query_set_folders` under the set's ID.
A rollup is a table of its own in `runtime.db`, because each rollup has its own columns, and so is
a column's Posters view sort values. A rollup's table is keyed on its join columns without a rowid,
because a rollup groups by exactly those columns, so its rows are written once, in the B-tree the
joins seek, rather than as a table and an index of it, and no index is built for its TEMP table,
which the request reads only when the rollup cannot be stored. A group whose key is empty is left
out, because a join on it matches no file. On a large library the build and the store of Duplicate
Group Size take about 40 percent less time than a TEMP table with its index, a copy, and an index
of the copy took. A request
reads a set through a TEMP view on its own connection, named with the set's ID, so the statements
that read a set are the ones that read a TEMP table, and `ConnectionChangeProbe` counts a
read through the view as a read of the counts the set was built at. A rollup's view keeps the
rollup's own name, because the columns of the calculated fields name it.

A set is read while none of the counts it was built at moved, so a scan's or a
task's write to a table the set did not read keeps it, and a write to one it read builds it again.
A set stored before a restore is never read, because the restore gives the change journal a new
token. A set is built under its key's `FolderCountLock`, in the `shared-sets` folder of the runtime
directory, so when both workers need it at once one builds it while the other waits, and finds it
stored when the lock is free. A request that waits past `FolderCountLock::WAIT_SECONDS` reads its
rule without the set and stores nothing, so the two never both build it. A build fills a TEMP table
in the one long read, as before, and copies its rows to `runtime.db` in a short write, so a scan's
writes to `runtime.db` wait at most for that copy. A set whose reads no count covers stays a TEMP
table of the request, which drops it when it ends.

The caps are 8 filter sets and 32 rules over their cap, 4 rollups, 2
folder structures, 4 Folder view orders, 4 Additional Files match sets, 8 Posters view matches, and
4 columns of Posters view sort values. A newer build of a key,
and a set past its kind's cap that was read longest ago, are removed once nobody read them for
`SharedQuerySets::GRACE_SECONDS`, 120 seconds, because a request of the other worker may still be
reading their rows. A request that needs several filter sets or several rollups looks each one up
just before it reads it, because storing one of them removes the builds past the cap, which can be
the next one. A worker
writes that it read a set at most every 30 seconds. Every row of these
tables can be lost, because a request that finds no set builds it.

The values a Folder view by a column is ordered by stay a TEMP table of each worker, because only
an order in the other direction reads them again, and the order both workers read is stored. A set
that a worker keeps only by its connection's marks, as a Folder view keeps its order for its open
blocks across a write it did not read, stays that worker's. The Posters view keeps its ordered
titles in `SharedTitleSets`, which DATABASE.md describes, and builds them under its filter's lock in
`SharedQuerySets::alone()`, so the worker that finds the other building a set waits and reads the
set the other stored.

## Materialized results

A result a system task computes in a subprocess, which has to survive restarts and be shared
across processes, is not a `VersionedCache` entry. `LibraryStatisticsCache` owns the
per-library statistics in `runtime.cache_library_statistics`: how they are read, written,
invalidated, and judged stale. Its TTL arrives as an argument on each call, because a TTL held
on a long-lived object would let one request decide for every later one.

## The artwork cache

`ArtworkCacheStore` keeps each poster, backdrop, banner, still, and photo a source gave as one file,
and remembers for six hours that no source has one. `CachedTitleArtwork` is the read every page and
message goes through for a title's images, and `PersonPhotoController` is the read of a cast photo.

A file's first line holds its content type, its origin, and its validator. Its modification time is
when its source last gave or confirmed it, and its access time is when it was last looked at, which a
read records once a day.

| Image | Served | Then | Deleted |
|---|---|---|---|
| A metadata provider's | 179 days | It is fetched again | After 179 days, and with its connection |
| An album's cover from its own folder | 180 days | It is read again from the file | 180 days after it was last read |
| Any other | 7 days | It is served on, and its source is asked whether it changed | 180 days after its source last answered for it |

A provider's image is never asked about, because its path never changes its picture. The limit is a
browser's day short of the 180 days METADATA_PROVIDERS.md "How long provider data is kept" allows.

**What says a picture changed.** The origin is what a title's image would come from now: its sources
in order, each with its connection and remote ID, and the date Plex and Emby give for their last
change of the item, as of the last sync. An image of another origin is asked about at the next look,
so a new match, another source order, and a poster changed in Plex show without waiting. A provider's origin is
its path. A season's poster and an episode's still have their title's origin, or their provider path's.
A miss records its origin too, so a title matched to another item is asked at once. The question itself is each source's own, as measured on 2026-11-25:

| Source | What it says about a picture | What the app sends |
|---|---|---|
| Sonarr, Radarr, Lidarr | `Last-Modified`, the file's date. The item's address also carries `lastWrite` or `h` | `If-Modified-Since`, answered with 304 |
| Jellyfin 12 | `Last-Modified`. The item's `ImageTags` also change | `If-Modified-Since`, answered with 304 |
| Emby | `ETag`, the image's tag | `If-None-Match`, answered with 304 |
| Plex 1.43 | Neither. The item's `thumb` path carries a version | A read of the item's metadata, whose path is compared |
| TMDB, TheTVDB | The path | Nothing |

Plex's photo transcoder goes on serving the old picture for a path without its version, so every
resized picture is asked for by the versioned path.

**Nobody waits for the answer.** A page has the held image at once. The question is put once the page
has it, through `Response::afterSend()`, and the next look shows what it brought. It takes
`PosterFetchLane`, so one worker at most is asking, and a question that finds the lane taken is left
for the next look. A picture the cache does not hold yet, for a card, the detail panel, or a cast
photo, waits for the same lane, and a request that finds it taken is answered 503. The cards ask again through `PosterQueue`, and
every other picture through `app/picture-retry`, which hides it until a try loads, so its frame never shows the
browser's broken picture icon. Both ask again for as long as the server is busy, one picture at a time and later
each time, and fall back at once on a 404. The server also answers 404 when a source that may hold the picture did
not answer it, and remembers that for an hour, for a cast photo as for a title's image, because asking
it again at every look would hold the lane. A request
that got no answer from the server, as while Tabularr starts again, says nothing about the picture, so the page then
asks for none until a wait is over, and goes on with all of them once the server answers. A chat message takes the held image and asks nothing. An image of another item,
which a new match makes, is the one exception. It may be another work's, so its source is waited for,
and it is not served when the source does not answer.

**A title's poster is saved before a page asks for it.** The final merge of a library scan, and of a
Get Latest run, names the titles it merged in a file under `runtime/poster-saves-owed/`, through
`PosterSavesOwed`, which took 8 ms for every title of a large library, so no scan waits for a poster.
`SavePostersDuty` in the background runner reads the files every 15 seconds and starts Save Posters,
a system task, once one of the titles has a poster a page would wait for. The file says whether a person
started the run that wrote it, because the posters of a person's run wait for no startup wait. A title whose poster the
cache holds is passed over, also one whose source is asked at the next look, because the page shows
the held one at once. The task saves one poster at a time, newest title first, which `TitleAgeRepository` reads
in the order of the Recently Added strip and never by the title's ID, from the source
`CachedTitleArtwork::pageSource()` names, which is also the source a card's address names, and takes
no turn of `PosterFetchLane`, so no page waits for it. A poster of a metadata provider or of an album's
folder is saved only when every media manager and media server answered that it holds none.

A poster is saved while there is free room, which ends at the size a trim leaves, 90 percent of
`SettingsRegistry::MEDIA_ARTWORK_CACHE_MAX_BYTES`, about 1.8 GiB. After that only the posters of the
newest `SettingsRegistry::SAVE_POSTERS_ALWAYS_TITLES` titles of the library are saved, and as many older
images as each one needs are dropped for it, because a library that filled the cache once would
otherwise never have a new title's poster saved. An image the task saved has the access time
`ArtworkCacheStore::NEVER_OPENED` until a page reads it. Images are dropped in one order, for a new
title's poster and by a trim alike: the posters that still have that time, from the oldest title to
the newest, and then the images looked at longest ago. The poster of one of the newest titles is never
dropped for another one's, and a trim never drops it while nobody opened it, because its title is no
longer owed a save, so the poster would load only when a page first shows it. Those posters take about
75 MB, so a trim still ends at its size by dropping images looked at longest ago. Once a person opened
such a poster, a trim treats it as any other image looked at. When the titles' ages cannot be read, a
trim keeps no poster for its age and drops the unopened ones first, a lower title ID before a higher
one. A nearly full disk ends all saving, and nothing is dropped for it.

No run starts for titles without room, and they are no longer owed, because every later run would find the same
full cache, and neither are the titles of a run a person stopped, nor those of a connection that did
not answer. A page fetches the posters of all of these when it first shows them. A run that a library scan, its
time limit, or a restart ended leaves its files, and the next run goes on with them. On a large library
every poster would take about 5 GB, so about the newest 25,000 are saved.

A Get Latest run over particular folders marks their titles with a `.due` file each. The images and
misses of a marked title are asked about at their next look, whatever their age. `RefreshedTitlePictures`
marks at most 2,000 titles a run, and a run over a library marks none.

A browser keeps an image for a day only under an address with a version, which the Posters view's
cards have. Any other address is asked for at every look and answered 304 while the browser's copy is
the picture. A card's version is the image's date, or `n` and the date of a recorded miss, both of the
title's origin now. A title to be asked about has an address with no version, and a 404 for such an
address of a card is kept by no browser. A card's poster of another item has none either, and waits for
its source.

A miss of every media manager and media server is not the end of a title's image. The artwork route
answers a plain address they gave no image for with the metadata provider's image, read under the
provider's own key, or else with an album's cover from its own folder, read under `folder_`, and
while the miss is recorded `TitleArtworkUrls` gives that source's address in its place, so a card's
version names the picture it shows. The plain key keeps the miss, and a chat message's poster, which
reads that key, never gets a provider's image. An album folder's cover is named by its file and that
file's edge hash, size, and modified time, so a changed cover is read again at the next look and an
unchanged one is not read again while it is kept. Its folder may be on a share, so the route asks
about the file through `UnreachableRootGuard`, and a folder that does not answer is an unanswered
source: a cover read before goes on being served, and a first read is asked about again an hour
later, as any source's that did not answer. The keys of
the media sources carry `CachedTitleArtwork::SOURCE_POLICY_VERSION`, which went to 4 when the route
began to answer that way, so a browser that kept the 404 of a recorded miss asks again.

A miss lasts six hours when every source answered that it holds no image. When no source answered,
it ends an hour later, as a held image whose source did not answer is asked about again then, so a
picture shows an hour after a source that was down answers again rather than six. A metadata
provider's path that fetches no image counts as one that did not answer, because the provider named
the path.

The poster of a candidate on Title Matching, `ProviderMatchReview::poster()`, is one address of one
provider, so there the two are told apart. A provider that answers that it has no such image, or
answers something that is no image, is a miss of six hours, which a browser keeps for one. A provider
that did not answer, that answered 408, 425, or 429, or that failed itself with 500 or higher says nothing of
the poster, so no miss is kept, the browser keeps nothing, and the poster is asked for again at the
first look after `METADATA_PROVIDER_IMAGE_PAUSE_SECONDS`, one minute. A second request with no answer
at all within that minute holds back the provider's other candidates' posters for a minute too, so a
provider that is away costs a page two waits and not one for each poster. For
`METADATA_PROVIDER_IMAGE_AWAY_SECONDS` after that, 15 minutes, one request alone asks at the end of each
minute whether the provider is back, while every other poster goes on waiting, so a page of many posters
does not hold a thread of the web server for each of them. The first answer ends both.

A 404 whose address names the miss is kept by a browser for six hours, the longest the server
remembers a miss, because that address changes when the miss ends. A 404 for any other address without a
version, as a detail panel's backdrop, a file's cover, or a cast photo, is kept for
`SettingsRegistry::MEDIA_ARTWORK_MISS_BROWSER_SECONDS`, one minute. Get Latest clears the server's
record of a miss and cannot clear a browser's, so a longer time hid artwork that had just arrived.

An image whose source did not answer is served for another hour before it is asked about again. One
whose source says it is gone goes.

**Untrusted answers.** One answer of a media manager or a media server for a picture brings at most
`MEDIA_ARTWORK_FETCH_MAX_BYTES`, 32 MiB, and Plex's description of an item 1 MiB, past which it is
abandoned. A cover's ID is a number and its file one name, so a request stays in its MediaCover folder.

**Sizes.** A source with sizes is asked for a poster 500 px wide and a backdrop 1,280 px wide. An
export asks for the whole image. `OversizedPoster` writes a poster wider than 500 px again at 500 px,
where GD is there and the result is smaller. TheTVDB serves one size, 680 by 1,000, and Lidarr often
only the whole cover. It takes about 15 ms, and 60 of TheTVDB's went from 239 KB to 75 KB on average. A picture is decoded
only where the process has the memory for it, 5 bytes a pixel for a JPEG and 12 for any other format,
because a PNG of 100 KB can hold 25 million pixels. One that does not fit is kept as it came.

**The limit.** Past `MEDIA_ARTWORK_CACHE_MAX_BYTES`, 2 GiB, images are dropped in the order given above,
down to nine tenths of it. It holds about 27,000 posters of 78 KB. One write in 200 checks, and so does File
Cleanup every day. It has no setting, because a dropped image only costs one more request when a page
shows it. Two trims can run at once, such as the sweep beside a write's, and list the same images.
Each counts an image the other deleted as gone, so together they stop where one trim alone does.

**A full disk.** The cache leaves 5 GiB free on its disk, or a tenth of one under 50 GB. Past that it
stores nothing that would make it larger, and an image it cannot replace goes.

**A clock that jumps.** A file dated more than five minutes in the future counts as past every
lifetime, so it is neither served nor kept, and a Get Latest mark from the future is made again now.
The temporary file of a write a kill interrupted is deleted by the sweep after an hour.

## Invariants

| Invariant | Failure it prevents |
|---|---|
| Every request and every loop iteration calls `beginRequest()` | A worker serves a value another worker changed, until it restarts. |
| A writer bumps its namespace after every successful write | Every other worker keeps the old value. |
| No bump per row | A scan fights its own cache for the writer lock. |
| A per-item cache on a walk is an `LruMemoryCache` | A full refresh holds the remote catalog in memory and reaches the worker's memory limit. |
| Payloads are never persisted | A serialization layer per namespace for no measurable gain. |

`ConfigWriteMustBumpCacheRule` fails a writer class that writes without a bump, and
`NoInstanceConfigCacheRule` refuses a `$cached*` or `$*Cache` property on a service or a
repository.
