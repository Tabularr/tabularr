---
covers:
  - src/Tasks/Batch/Models/SearchMode.php
  - src/Tasks/Batch/Models/FileSource.php
  - src/Tasks/Batch/Contracts/ProcessorInterface.php
  - src/Tasks/Batch/Contracts/NarrowsFoundFilesInterface.php
  - src/Tasks/Batch/Contracts/OrdersFoundFilesInterface.php
  - src/Tasks/Batch/Contracts/ProvidesOwnFilesInterface.php
  - src/Tasks/Batch/Contracts/SettlesFoundPathsInterface.php
  - src/Tasks/Batch/Contracts/SettlesLibraryFilesInterface.php
  - src/Tasks/Batch/Processors/BatchFileDiscoverer.php
  - src/Library/Files/SearchQueryValidator.php
  - src/Library/Files/LiveFileSnapshotRepository.php
  - src/MediaProcessing/Pipeline/Utils/QueryPathFilter.php
  - src/Tasks/Facts/LiveFileQuery.php
  - src/MediaInfo/Filter/FilterSqlCompiler.php
  - src/MediaInfo/Filter/FilterCondition.php
---

# Search Mode

A run finds its files on disk or in the library database. The run's File List Source option
chooses between the two, and the task's search mode decides how the library is read. This
document is the reference for the three modes, the File List Source choices, the order they
resolve in, and the rules a custom query must satisfy.

## Modes

| Mode         | Description                                              |
|--------------|----------------------------------------------------------|
| `filesystem` | Walk the disk, the default                               |
| `database`   | Read the live `media_files` paths, `deleted_at IS NULL`  |
| `query`      | Run the task's own query, pre-filtered by domain logic   |

## File List Source

`file_source` is a master option, File List Source under Advanced on Run Task's Run Options tab, and
`--file-source` on the command line. A preset, a schedule, and a trigger's preset set it like
any other master option. `FileSource` holds the three choices.

| Choice | Value | The run reads |
|---|---|---|
| Automatic | `automatic`, the default | The disk for a run a trigger, an API call, or the app started, and the task's search mode for a run a person, a schedule, or the CLI started |
| Disk | `disk` | The disk, which finds a file no scan has read yet and is slower over a large library |
| Library Database | `database` | The library, through the task's query for a query-mode task and through `LiveFileQuery` for every other task |

`FileSource::effective()` answers Disk, Library Database, or Automatic when the task's mode
decides. It reads `RunOptions::isStartedByPersonOrSchedule()`, which `BatchTaskAdapter` sets
from `TaskExecutionContext::startedByPersonOrSchedule()`. That reads the job's origin, never its
trigger source. The origin is the trigger source for every launch the app makes, and the route's
own source for one whose caller picks the label: `external` for `POST /api/v1/jobs` and `script`
for a script trigger. So `jobs.origin` decides and `jobs.trigger_source` only labels the run. It
is true for the origins `TaskRunEventRecorder` counts as a person's, `manual`, `cli`,
`search-bar`, and `scan-all`, and for the three a schedule writes. Every other origin walks under
Automatic: the Servarr, Bazarr, and script triggers, `POST /api/v1/jobs` whatever its
`triggerSource`, and the app's own launches. A CLI run never passes through the adapter, so it
keeps the baseline, true. A value that names no choice reads as Automatic.

A launch of a user task never folds into a queued job of the same task started the other way.
`TaskHandler::launch()` passes `findQueuedDuplicateJob()` and `findQueuedJobForPath()` a test
of the queued job's origin, so a trigger's or an API call's launch never waits on a person's job
that reads the library, whatever label either carries. A library scan reads no File List Source and still folds into any repeat.

A Retry or Run for real of a whole run finds its files where the run it repeats did.
`runForReal()` and a Retry in the app launch with origin `manual`, so the new run records the
person who started it, and `POST /api/v1/jobs/{id}/retry` passes `retry()` the origin
`external`, as an API launch records. Each copies the run's options. When those options leave
File List Source at Automatic, the run's origin is not a person's or a schedule's and the new run's
is, the new run takes `file_source: disk`, because that run walked. A repeat that starts the
way the run did reads Automatic alike and takes nothing. A File List Source the run named is copied
as it is and wins. An API retry of a person's run on Automatic walks, as every API run does,
which reaches every file the library lists. The job's origin decides, and V191 gave every
earlier run its trigger source as its origin, so a run from before the rule is read the same
way. Disk travels in the new run's options, so a retry of the retry walks too. A task without
File List Source gets nothing. The new run's options differ from a person's run that left File
List Source at Automatic, so it never folds into such a queued run, and it folds into one that chose
Disk. An API retry never folds into a person's run. Retrying only the failed or deferred files
names them, and named files always walk. `TaskLifecycleFileSourceTest` runs each start, File
List Source, and repeat.

## Resolution

`SearchMode::resolve()` gives the mode for `BatchProcessor::run()` and for
`shouldSkipFiltering()` from the run's File List Source and the task's `getDefaultSearchMode()`.

| File List Source | Mode |
|---|---|
| Disk | `filesystem` |
| Library Database | `query` for a query-mode task, `database` for every other task |
| Automatic | The task's default, or `filesystem` when the task names none |

Automatic resolves through `FileSource::effective()` first, so it is Disk for a run a trigger
started. The task's default still decides between its query and the plain listing whenever
the library is read.

`BatchFileDiscoverer::discover()` then sources the files, or `listInto()` for a run that works a
page of titles at a time, which keeps each file in the run's working table with the same rules
and spellings, and these cases come before the mode:

- A task implementing `NarrowsFoundFilesInterface` takes fewer files than were found, such as one
  for each title, and the run counts those alone. It is asked in three steps, which a run that works a
  page of titles at a time takes a buffer of found files at a time and a run with the whole list takes
  at once: `beginNarrowing()` before the first buffer, `narrowBuffer()` for each buffer, and
  `filesAfterNarrowing()` for the files it takes after every file that was found, so it knows every
  file of the run before its first file. One that
  also implements `SettlesFoundPathsInterface` may add paths that are no media files, whose outcome
  it gives itself at their turn, with no row made for them.
- A task implementing `CarriesSidecarsInterface` renames or moves each video with its sidecars,
  such as its subtitles, its `.nfo`, and its pictures, so the files that were found lose every
  sidecar of a video in their folder, by `SidecarFiles::withoutSidecars()`, and every file in a
  video's `.trickplay` folder or its folder in `Subs`, which follow the video whole, and the run
  counts the rest. The video counts whether or not the run holds it, because a run that left the video
  out must not rename the sidecar away from it either, and a folder that cannot be listed keeps
  its files. `SidecarCarryingTaskInventoryTest` holds every task that takes sidecars along to the
  interface, except [Shorten Long Paths for Windows](../site/content/manual/rename-tasks/shorten-long-paths-for-windows.md),
  which lists them on purpose, as the next case says.
- A task implementing `OrdersFoundFilesInterface` takes the files that were found in an order of
  its own, and the batches follow that order. A run that works a page of titles at a time asks it
  about one folder at a time, a title folder or the folder that holds files that are titles of their
  own, such as a library's own folder, and puts a file it moves just before the file it goes ahead
  of, which gives the order it gives the whole list. [Shorten Long Paths for Windows](../site/content/manual/rename-tasks/shorten-long-paths-for-windows.md)
  uses it to reach each video before the subtitles and other sidecars that are renamed with it, so
  that a sidecar the run lists too reports that rename.
- A task implementing `RelocatesSourcesInterface` is asked about each named file that is not at
  its path, and one it says is somewhere else now stays an item under its own path instead of
  being reported as not found. [Accept Staged Output](../site/content/manual/manage-tasks/accept-staged-output.md)
  uses it for a split's original or a join's part 1 that a stopped install already sent to the
  trash, because the original's row is still live at its path and the install is booked on that
  row. [FILE_RESTORE.md](FILE_RESTORE.md#a-split-stopped-while-it-installs) describes the case.
- A task implementing `ProvidesOwnFilesInterface` is asked for its files, and nothing is
  searched. [Upload Files](../site/content/manual/manage-tasks/upload-files.md), [Upload Subtitles](../site/content/manual/subtitle-tasks/upload-subtitles.md) and [Rename Files](../site/content/manual/manage-tasks/rename-files.md) use it, because an upload's files
  arrive during the run and a plan keeps its own order and its missing files. The item loop
  asks the task's `settledOutcome()` for each path first. A path the task settled while
  providing it, such as an upload it could not place, gets that row with no library identity
  and never reaches `processItem()`, so a path that names no file is never registered.
- A task implementing `SettlesLibraryFilesInterface` settles each path as a library file it
  names through `settledFile()`, removed files included, so the row keeps that file's ID and
  the values the task gives it. [List Library File History](../site/content/manual/find-tasks/list-library-file-history.md) lists the library's history this
  way, and a removed file seeds under its own deleted ID, because the run names a path by its
  live row and a path with none by its newest gone row. Its results view lists the run's
  settled files whether or not they are live, which `#[Task(resultListsRemovedFiles: true)]`
  turns on for that task alone.
- Named files walk the disk whatever the mode and File List Source say.
- Named folders and `run_all` walk the disk in `filesystem` mode. In `query` mode with a
  query of its own, that query runs, and `discover()` keeps only the rows at or under the
  named folders, so a query that skips `QueryPathFilter` still never reaches a file outside
  them. In `database` mode, and in `query` mode with no query, `LiveFileQuery` lists the live
  rows under the folders. A file no scan has listed is not found until a scan lists it. The
  scope count is the live rows under those folders.
- A run names each folder in the spelling its rows carry, through
  `LibraryPathSpelling::storedFolder()`, before it walks the folder or reads the library, so a
  walk gives each file the path of its row. On Windows and macOS a folder typed in another case,
  or on macOS in another Unicode form, is the folder a walk reads, and the rows sort by bytes.
  On Linux a folder whose parent lists no entry of its exact spelling takes the one entry that
  matches it apart from letter case, because an ext4 casefold folder, a CIFS share, and an NTFS
  disk mounted there find a folder in any case too. An exact entry still wins, and a name two
  entries match apart from case keeps its spelling. A folder there that names the library's own
  folder in another case is the library's when the disk says that both spellings are one folder,
  which `storedFolderInOtherCase()` asks. Each directory is listed once however many
  of the run's folders sit in it. A report built
  from the library's history, such as List Library File History, reads its folders the same way.
- A `filesystem` run of named folders or `run_all` on Automatic, started by a person, a
  schedule, or the CLI, reads the library as `database` mode does when the run's MediaInfo
  filter compiles and every named folder is inside a library that has finished its first scan.
  Disk, and Automatic for a trigger's run, always walk.
  See [The run's MediaInfo filter](#the-runs-mediainfo-filter).
- A `database` or `query` run of named folders or `run_all` on Automatic walks instead of
  reading the library when a named folder is outside every library, such as a work folder, or
  when a library the run reaches has not finished its first scan, because the library database
  does not hold those files yet, and a failed read of the first scans walks too. The run records
  that it walks through `RunOptions::walksWhereTheLibraryLacksFiles()`, so
  `SearchMode::filesComeFromQuery()` answers false and a task that skips its own check of a file
  when its query chose the file checks every walked file, and the banner names the reason. A run
  with no folder that is not a run over every library has nothing to walk, so it reads the library
  as before. Library Database reads the library whatever the folders hold.
- A `database` run on Automatic that names a folder outside every library, such as a work folder
  no scan lists, walks for the same reason, so a task whose default is `database` finds the files
  of a work folder as a walk does. It also walks when it reaches a library whose first scan has
  not finished, which `LibraryFirstScans::pendingFor()` answers, because the database does not
  hold that library's files yet, and a user task there still works, as TASK_ENGINE.md "Before a
  library's first scan" promises.

`SearchMode::walksTargets()` decides by the mode, and `BatchFileDiscoverer::source()` adds the
filter and names the source the start banner prints. The banner's `File List Source:` line names
Disk or Library Database, adds "through the task's query" for a query, and says why: named
files, the File List Source a retry kept from the run it retries or a Run for real kept from its
dry run, a choice made for the run, or Automatic for the way the run started. A retry knows
the run it retries from the job's `retry_of_job_id`, which `BatchTaskAdapter` passes to
`RunOptions::setRetriedJobId()`. A Run for real knows its dry run from the job's
`real_run_of_job_id`, which V194 added and `BatchTaskAdapter` passes to
`RunOptions::setRealRunOfJobId()`, so a real run pinned to Disk reads `File List Source: Disk
(kept from dry run #812, which this run runs for real)` rather than "chosen for this run".

A worker run always names files or folders, because `BatchTaskAdapter` refuses one without
targets. That includes a script trigger that sends no `targetPaths`, so a query-mode task
uses its query in a worker run only through named folders. A walk hands the task every file
in the folders, and the task opens each one with mkvmerge or ffprobe, which costs hours on a
large library.

In `query` mode a task whose `getSearchQuery()` returns null reads the default live-file
paths, as `database` mode does.

## The run's MediaInfo filter

`--filters`, and the same filter from the UI, is tested on each file by `FilterEvaluator` in
`BatchItemProcessor`. `FilterSqlCompiler` also compiles it to a condition on `media_files mf`
over the stored MediaInfo tables, so a run that reads the library lists only the files that
can pass it. The per-file check stays and decides each file.

- The condition keeps every file the evaluator passes on the stored rows.
  `FilterSqlCompilerTest` runs both against the same rows on the migrated schema, for every
  field of every track type and every operator.
- The condition also keeps a file whose value of a condition's field waits, because Tabularr is
  working it out again by newer rules, since the per-file check reads the record as those rules
  work it out and may pass a file whose stored value would not. MEDIAINFO_READS.md "Values
  Tabularr works out" says which fields wait.
- A condition on a stored column compiles. One on a key held only in Misc or Extra, and a text
  test of a decimal column, are left to the per-file check, and the other conditions still
  narrow the files.
- A text column compared as a number also keeps a value such as `12abc`, because SQL cannot
  spell PHP's `is_numeric()`. A negated test swaps its bounds, so it never drops a file. Every
  other test is exact.
- A live file with no stored MediaInfo is kept, because the evaluator reads it from disk.
- A task's own query is narrowed to its rows that can pass the filter. When the task query
  names a placeholder like the filter's `:mif` ones, the filter is compiled again under a
  prefix none of the query's names start with.
- The evaluator and the compiler share `FilterCondition`: the parse, the presets, and the
  comparison, `FilterCondition::passes()`.
- `=`, `==`, `!=`, and `!==` on a `Language` key match by language through `LanguageMatcher`,
  as the tasks do. The evaluator asks `matches()` of the track's tag, and the compiler builds
  `sqlCondition()` over the trimmed `language` column and `language_normalized`, wrapped in
  `COALESCE(…, 0)` so a negation holds over a NULL twin. So `en`, `eng`, and `English` select
  every English tag, `en-US` and `Eng.` included, `no` selects `nb` and `nn` too, a regional code
  selects only itself and its other spellings, such as `pob` for `pt-BR`, and a blank value or `und` selects an untagged track. `~` and `!~` test the stored tag as text,
  with `und` read as blank. `FilterSqlCompilerTest` fills the `language` column with tags in
  every spelling and `language_normalized` as the parsers do, and runs every operator over
  them on both sides. The SQL side agrees with the per-file side only while
  `language_normalized` is `LanguageUtils::normalizeToIso2()` of the tag, as both parsers
  write it.

## Key files

| File                                                     | Role                                                     |
|----------------------------------------------------------|----------------------------------------------------------|
| `src/Tasks/Batch/Models/SearchMode.php`                  | The three mode constants, `normalize()` and `resolve()`  |
| `src/Tasks/Batch/Models/FileSource.php`                  | The File List Source choices and `effective()`                |
| `src/Tasks/Batch/Contracts/ProcessorInterface.php`       | `getDefaultSearchMode()` and `getSearchQuery()`          |
| `src/Tasks/Batch/Processors/BatchFileDiscoverer.php`     | Sources the files for the resolved mode                  |
| `src/Library/Files/LiveFileSnapshotRepository.php`       | `getLiveFilePathsFromQuery(?BuiltQuery $query)`          |
| `src/Library/Files/SearchQueryValidator.php`             | Refuses an unsafe custom query                           |
| `src/MediaProcessing/Pipeline/Utils/QueryPathFilter.php` | The run's folders as a WHERE fragment                    |
| `src/Tasks/Facts/LiveFileQuery.php`                      | A condition on `mf` scoped to the run's paths and types  |
| `src/MediaInfo/Filter/FilterSqlCompiler.php`             | The run's MediaInfo filter as a condition on `mf`        |
| `src/MediaInfo/Filter/FilterCondition.php`               | One filter condition, parsed and compared                |

## A query-mode task

A query-mode task builds its query with `LiveFileQuery::select()` from a condition on the live
file `mf`. `select()` adds `deleted_at IS NULL`, the run's include and exclude extensions, and
the run's folders through `QueryPathFilter` with the index hint, so a folder run seeks its
range of the path index. Required Paths and Excluded Paths are regular expressions or text
tested on the whole path, which no range can express, so `FileFilter` tests them on every
path the query lists, as it does on a walk. The test reads the stored path before the disk is
read for it, so a narrow Required Path over a whole library reads the disk only for the files
it keeps. The condition binds each run option through the
`SqlPlaceholderAllocator` it shares with `select()`, so no two values take one placeholder.
Identifiers cannot be bound, so column and table names stay inline.

```php
public function getDefaultSearchMode(): string
{
    return SearchMode::QUERY;
}

public function getSearchQuery(): ?BuiltQuery
{
    return $this->liveFileQuery->select(
        $this->liveFileQuery->hasTrack('mediainfo_general_tracks', 'mg', SqlFragment::raw('mg.is_streamable != 1')),
        new SqlPlaceholderAllocator(),
    );
}
```

The normalized MediaInfo tables a condition reads are `mediainfo_general_tracks`,
`mediainfo_video_tracks`, `mediainfo_audio_tracks`, and `mediainfo_text_tracks`. A language
option builds its condition through `LanguageMatcher::sqlCondition()`, so the query and the
per-file check agree. `LiveFileQuery` also holds the conditions several tasks share.

| Condition | What it tests |
|---|---|
| `hasTrack()` | A row of a track table that meets a condition, asked of each file on a folder run and listed once on any other, the faster form for each |
| `firstVideoTrack()` | The track the record reads as `videoTracks[0]`, the one with the lowest row ID |
| `trimmed()` | A stored string trimmed as the record trims it |
| `untaggedLanguage()` | A language a removal task reads as untagged: NULL, blank, `null`, or `und` |
| `audioMayStartAt()`, `videoMayStartAt()` | A stored track delay that may reach a start mkvmerge then reads |

`SearchMode`, `BuiltQuery`, `LiveFileQuery`, `SqlFragment`, and `SqlPlaceholderAllocator` are in
the script task public set, so a script task and a finder under `src/Tasks/User/Find` declare
query mode the same way. Every built-in query-mode task builds its query through
`LiveFileQuery`. `MediaFilesScopeQueryPlanTest` builds every task that names
`SearchMode::QUERY` for a folder run and checks that its query binds the folder under the
index hint.

A task's per-file check still runs on every file the query returns. The query may leave out
only the files the check would leave as they are for having nothing to do, and those the
check refuses before reading a track, such as a container it cannot rewrite. A
`*SearchQueryTest` beside a task proves that against the check itself, through
`Tests\Support\Tasks\SeedsAQueryPrefilterLibrary`. A file no scan has read has no MediaInfo
rows, so a query finds it once a scan reads it. A run that names the file, a trigger's run, and
a run on Disk walk the disk and check it at once. A task whose search reads a value Tabularr works out, as Find Low Bitrate for
Resolution and Rebuild Track Size Metadata read the video bitrate, also keeps a file whose value
waits, with `VideoBitrate::waitsSql()` or `MediaInfoDerivation::waitsSql()`.

## Validator rules

`SearchQueryValidator` refuses a custom query that breaks any of these rules.

- The query is a `SELECT` statement.
- It selects `file_path`.
- It includes `deleted_at IS NULL`.
- It holds no write or DDL keyword, no `attach`, `detach`, or `pragma`, and no second statement.
  A call to the `replace()` string function is allowed, because the regional form of
  `LanguageMatcher::sqlCondition()` writes one, and a `REPLACE` statement needs a second
  statement after the `SELECT`.

## Filtering in PHP

A task that checks each file in PHP as well asks `shouldSkipFiltering()` first. It answers
true when the task's own query selected the run's files, and the task then trusts the SQL.
`SearchMode::filesComeFromQuery()` decides it from the resolved mode, so a query-mode task
skips the check on Automatic for a person's run and on Library Database, over named folders,
`run_all`, or no target. Disk, and Automatic for a trigger's run, walk the disk, so the PHP
check runs there. Named files walk the disk, so the
PHP check runs there. A query-mode task whose `getSearchQuery()` returns null reads every live
file, so the PHP check runs there too.

A task that declares no search mode runs in `filesystem` mode, the default
`AbstractBatchProcessor` returns. The subtitle tasks that run on subtitle files or on the
subtitles of videos declare `database` or `query`, so a person's run of one on Automatic reads the
library rather than walk the disk before it starts: Clean Subtitle Files, Convert Subtitles,
Cover Burned-in Subtitles, Embed Subtitles, Extract Subtitles, Fix Subtitle Files, Remove ASS Tags
from SRT Files, Rename Subtitles, and Sync Subtitle Files declare `database`, and
`SubtitleTasksReadTheLibraryForAPersonTest` holds them to it. Upload Subtitles installs the files
of its plan through `ProvidesOwnFilesInterface`, so it neither walks nor reads the library.
