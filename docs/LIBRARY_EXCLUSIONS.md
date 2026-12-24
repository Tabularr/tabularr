---
covers:
  - setting:library.index.only_extensions
  - setting:library.enrich.only_extensions
  - setting:library.exclude.ignore_extensions
  - setting:library.exclude.ignore_patterns
  - setting:library.exclude.no_enrich_extensions
  - setting:library.exclude.no_enrich_patterns
  - src/Library/Exclusions
  - src/Library/Extensions
  - src/Tasks/Execution/Support/TaskOptionApplier.php
  - src/Web/Services/MediaFilterRuleResolver.php
---

# Library filters — two decisions, one pattern dialect

Tier A decides whether the file exists here. Tier B decides whether it is worth work. Both
are configured on Settings, Scanning, directly under "Skip Hidden Paths", and
this document is the reference for the two tiers and the pattern dialect they share.

Some files sit in a media folder without being media: `.nfo` sidecars, scraper `.xml`,
`Thumbs.db`. Others are media you want to see but never want a mediainfo probe or a Sonarr
lookup spent on: samples, extras, artwork folders. Those are two different decisions, so
there are two tiers. Each tier is settled the same way: an only-list of extensions narrows
first, then the exclusions apply on top.

|  | Tier A, Indexing Scope | Tier B, MediaInfo and Matching |
|---|---|---|
| Only-list key | `library.index.only_extensions` | `library.enrich.only_extensions` |
| Exclude keys | `library.exclude.ignore_extensions`, `library.exclude.ignore_patterns` | `library.exclude.no_enrich_extensions`, `library.exclude.no_enrich_patterns` |
| The file | never enters `media_files` | a normal, visible row |
| mediainfo, Servarr, and media server rows | not applicable | never written |
| Enforced at | the disk walk (`FileFilter`) | every point that would write a satellite row |
| Predicate | `ScanExclusionPolicy::isIgnored()` | `ScanExclusionPolicy::suppressesEnrichment()` |

All six keys are `store=db` (`app_settings`). Five are empty by default, and Tier B's only-list
is `@audio, @video, @disc`, so a fresh install enriches media files and leaves the rest indexed
and unprobed. An install with every key empty pays nothing: every call site short-circuits on
`hasIgnoreRules()` / `hasEnrichmentRules()`, which are plain array-empty tests.

The storage keys say `exclude` where the UI does not. Renaming a stored key costs a data
migration, because a read-both alias is forbidden, and a label and a key do not have to
match.

## Why an only-list, and why it is extensions only

A blacklist cannot express "everything except audio and video". Any extension nobody
anticipated, such as `iso`, `exe`, `zip`, or `part`, passes it, and the user finds out when
it turns up in the library. Only a whitelist can say it, and the `@group` mechanism makes
saying it short: `@video, @audio`.

- An NFO file that Files to Skip names is still read for its values under a library path that reads
  NFO files, and gets no row. See [NFO_FILES.md](NFO_FILES.md#which-files-are-read).
- Empty means all. An unset only-list costs one array-empty test, so an install that
  configures nothing still pays nothing.
- Composition is AND. A file passes a tier when its extension is in that tier's only-list
  and no exclude rule catches it. An extension listed in both is excluded, because "only
  these" answers which extensions are eligible, not which are exempt.
- There is no path-glob only-list. The wish is type-shaped ("only audio and video"), a
  path whitelist is a different and much rarer one, and it is not built.
- A file with no extension falls outside a non-empty only-list. A dot-file, an
  extensionless name, and a trailing-dot name all have `''` as their extension
  (`ScanExclusionPolicy::extensionOf()`), which is never in an only-list. That is the
  correct reading of "only index audio and video", and the field's hint says so rather than
  the code special-casing it.
- A directory is a different question, and gets a different method. A folder name has no
  extension either, so `isIgnored()` would call every directory ignored once an only-list
  is set. The disk walk never asks, because `FileSearch` skips directories before
  `FileFilter` sees them, but the watcher does: an atomic `mv` of a season folder into the
  library raises one inotify event, `ISDIR` on the folder, with no per-file events behind
  it. `WatchDuty` reads that flag off the event line and asks `isIgnoredDirectory()`, which
  applies Tier A's path globs and neither extension list. Judging it any other way loses
  the whole show.
- `@subtitle` is easy to forget. A Tier-A only-list of `@video, @audio` drops every `.srt`
  and `.ass` sidecar, and subtitle processing is a core feature here, so the field's
  placeholder is `@video, @audio, @subtitle`. Steer in the hint rather than guessing behind
  the user's back.

### An unknown `@group` is refused on save, and fails open afterwards

`SettingsSaveController::firstUnknownExtensionGroupProblem()` rejects a `@name` that matches no
extension group in any of the four extension fields, before anything persists. It matters
most in an only-list, where an unknown group resolves to an empty only-list, which means
index everything: the rule reads as configured, narrows nothing, and raises no error. In an
exclude field the same typo excludes nothing, which is annoying rather than invisible.

`ScanExclusionPolicyFactory` keeps its warn-and-carry-on backstop for values that arrive by
another route, such as a hand-edited `app_settings` row or a restored bundle, and it
degrades in one direction only, which is open. An only-list that resolved to nothing stays
off. A scan never dies on a settings value and never fails closed, because a typo must
never hide a whole library.

## Built in: hidden names and system folders

Three rules apply before either tier and need no configuration.

"Skip Hidden Paths" judges a path below its library root, as Sonarr and Radarr do.
A dot file is hidden anywhere below the root, and a dot folder is hidden inside a title. A
dot folder at the title level, or at a grouping level above it under a `title_depth` past 1,
is a title, so `.hack SIGN` and `...And Justice for All (1979)` are indexed. A root under a
dot folder, such as `/home/me/.media/TV`, is indexed too. A path no library owns is judged
whole. `HiddenPathRule` holds the rule, and the walk refuses the descent into a hidden folder.
It also leaves out the files a task wrote hidden, as Extract Audio and Extract Subtitles do with
Hide Output Files on and Extract Video does beside its source. Such a task declares its output as
`OutputKind::AddUntracked`, because a row would be one the walk never offers. Turning the setting
on retires no row. Reconciliation finds the file on disk, `isIgnored()` does not cover it, and the
row stays live.

The app's own files never enter a Tabularr library, whatever the toggle says.
`ScanExclusionPolicy::isAppFile()` covers them. Other apps have rules of their own, which
[MEDIA_SERVERS.md](MEDIA_SERVERS.md#what-each-app-reads-in-a-hidden-folder) measures.

| The app's file | Told by |
|---|---|
| Anything in a `.tmp` or a `.trash` folder | The folder's name |
| A trashed copy, in a Trash Folder of any name and in one the setting no longer names | The name's end, `.trashed` |
| A write probe's file, which a crash can leave behind | The name's start, `.write-probe-` |
| Anything in a Trash, Temp, or Transcode Folder inside a library or a work folder | The folder's path, through `AppFolderRule` |

`AppFolderPlaces` says where each of the three lies. It compares a path as it is spelled, and a
folder that exists by what the disk says too, so a share path, a drive letter, and a second mount of
one folder are one folder. Two folders are one when both land at one path, or share a device and
inode. A folder is inside a library only when the library's own spelling of it is that folder too,
because a filesystem can number the root of every drive alike. `UnreachableRootGuard` asks, so a
share that does not answer holds nothing up, and the answers are kept for
`APP_FOLDER_PLACE_TTL_SECONDS`. A folder left at its default is never asked about.

A library or work folder at or below such a folder keeps its files, so a wrong setting hides no
library. Where the Temp Folder is a library's own folder, its `scratch-*` and
`scan-enrich-lanes-*` folders are left out, and its outputs are in `.tmp`. Where the Transcode
Directory is one, `transcode/hls` is. The walk prunes such a folder before the descent, Tier A's
built-in branch retires a row indexed inside one, and the watcher drops its events.

Settings refuses a Temp, Trash, or Transcode Folder that is a library's or a work folder's own
folder or holds one, and a library path at or in one. One set that way before keeps running, a save
of the same value included, and `AppFolderInLibraryHealthCheck` warns of it on Settings, Status.

A NAS recycle bin or snapshot, and the folders a filesystem or an operating system keeps
beside the media, are never walked, whatever the toggle says: `#recycle`, `#snapshot`,
`@Recycle`, `@eaDir`, `$RECYCLE.BIN`, `System Volume Information`, `lost+found`, `.zfs`,
`.snapshot`, `.Trash-1000`, and the others `SystemFolderNames` lists. A library rooted at a
share or a drive root holds them at the title level, where most carry no leading dot. The
list is built in, as Jellyfin's is, and matches in any letter case. The walk prunes them
before the descent, Tier A's built-in branch retires a row indexed inside one, and the
watcher drops their events. A folder the list misses goes in "Exclude Path Patterns".

## Nothing is stored per file

A file's tier is a pure function of its path, recomputed wherever it is needed. That keeps
it cheap and correct at the same time:

- no column on `media_files` (which never gets new columns) and no side table;
- a rule edited in Settings takes effect on the next read, with no reconciliation pass and
  no window where a stored verdict and the configured rule disagree;
- per-file cost is a hash lookup plus, only when path rules exist, a few anchored
  `preg_match` calls with no user-controlled quantifiers.

The compiled policy is memoized in `VersionedCache` under `CacheNamespace::APP_SETTINGS`,
the namespace `AppSettingsRepository` bumps on every write, so a save refreshes every
FrankenPHP worker on its next request with no invalidation code of its own.

## The pattern language is glob, not regex

The pattern language is a glob, specifically SQLite's `GLOB` dialect (`*` crossing `/`,
`?`, `[abc]`, `[a-z]`, `[^abc]`, anchored at both ends), for three reasons that are all
about where the pattern runs:

1. It runs per file, every scan, over every path of the library. A user-supplied regex can backtrack
   catastrophically, and the only symptom would be a scan that never finishes. A glob has
   no user-controlled quantifiers, so its compiled form is linear by construction.
2. It has to mean the same thing in PHP and in SQL, which the section below covers. SQLite
   has `GLOB` and no regex, so choosing SQLite's own dialect is what makes one written rule
   enforceable on both sides. `GlobPatternSqliteEquivalenceTest` runs both engines over the
   cross product of patterns and paths and fails on the first disagreement.
3. It is the vocabulary the use case already speaks, because `.gitignore`, rsync, Plex, and
   Sonarr all exclude by glob.

Patterns are validated on save (`SettingsSaveController::firstExclusionPatternProblem()`), so a
malformed one is refused while the user is looking at the field. A pattern that reaches a
scan anyway, from a hand-edited `app_settings` row or a restored bundle, is dropped with a
warning by `ScanExclusionPolicyFactory`. A scan never dies on a settings value.

The per-run task option `--exclude-paths` still accepts a raw regex. That one is typed by
whoever launches the run and dies with it. This is standing policy every future scan
inherits, which is why it is the one with guard rails.

## Why Tier B is enforced in SQL as well as in memory

This is the part that matters for [`LIBRARY_SCAN_CONTRACT.md`](./LIBRARY_SCAN_CONTRACT.md).

The scan's mediainfo gap-fill (`getLiveMediaFileIdsWithoutMediaInfo()`) is the sanctioned
absence-driven sweep. It is legal only because doing the work writes the fact
that retires the row: a probe leaves either a real mediainfo row or an unreadable marker,
the marker also for a read that timed out, and the file is not asked about again until it
changes.

A Tier-B file is never probed, so it writes neither and would answer that query identically
on every scan, for ever. Skipping the probe after the query would suppress the work but not
the candidacy, giving correct results that cost more every run. The predicate itself
therefore carries the exclusion:

```sql
AND lower(COALESCE(mf.file_extension, '')) IN (…)       -- Tier-B only-list, when set
AND lower(COALESCE(mf.file_extension, '')) NOT IN (…)   -- Tier-B excluded extensions
AND lower(mf.file_path) NOT GLOB :pattern               -- one per Tier-B glob
```

The only-list needs its twin for the same reason as the exclude list, with the polarity
flipped: a file outside a Tier-B only-list is never probed, so it would answer this query
identically on every run, for ever. `COALESCE(…, '')` under an `IN` clause also means a
NULL or empty stored extension is never selected once an only-list is set, which is the SQL
half of the rule the in-memory policy applies to an extensionless file.

Two consequences worth keeping in mind if you touch this:

- `ScanExclusionPolicy::extensionOf()` keeps mirroring `media_files.file_extension`. The
  SQL clause compares against the column the scanner wrote, and an in-memory rule that
  drifted from it would leave a file skipped in memory and still selected by the query
  every scan.
- `MediaInfoService::dropEnrichmentSuppressed()` is not redundant with it. The SQL half
  makes the gap-fill's candidates retire, and the in-memory half covers every other
  populate route, such as a force pass or a per-file refresh, that never asks that
  question.

The same predicate, `EnrichmentScopePredicate::covers()`, scopes every count of the gap. The
library statistics count a file as missing mediainfo only when the rules cover it, so the No
MediaInfo tile on Settings → Libraries never holds a skipped sidecar, and the library band's
MediaInfo row measures the covered files alone. The media table's MediaInfo filter reads it
too, so Missing lists the files that row counts, and a skipped file with no row is neither
Analyzed nor Missing. The statistics are stored, so saving a changed rule marks them stale
through `LibraryStatisticsCache::markAllStale()` and starts nothing. The library panel serves
the old numbers as stale and recalculates them on its next visit.

Servarr and the media servers need no SQL twin. They are driven by remote records, and both
resolve a local file through one choke point (`ServarrFileSync::syncFiles()` and
`MediaServerTargetRepository::resolveFileTarget()`), where the check costs one in-memory
string test per remote file.

## What happens to files indexed before a rule existed

This is also the half that makes a new only-list retroactive. Do not configure a whitelist
experimentally against a production library, because the next scan retires every
non-matching row at once. The retirement is a reversible soft delete, but at library scale
it is hundreds of thousands of rows.

The Bulk Delete Guard does not judge a retirement. So a save on Settings, Scanning that changes a
Tier A field first asks `ExclusionPreviewController` how many live files of the configured
libraries the new rules cover. When they cover one the stored rules do not, the dialog shows the
count, with what the scan takes, before the save. It is a warning rather than a danger question,
because removing the rule and scanning brings the files back. Any other save goes through at once.
`ExcludedFileCountRepository` counts in SQL through `ExclusionScopeSql`, the clauses Tier B's
predicate uses. A saved extension group asks the same question through
`ExclusionPreviewController::previewGroup()`, because the rules name groups. Delete and Reset of a
group have a question of their own, and `previewGroupRemoval()` adds the count to it through
`data-confirm-preview`, which `htmx-confirm.js` reads. A count of none adds nothing. A settings
import and a hand-edited row change the rules with no count.

The Auto Tagging rules name groups too, so both group questions also name the rules a change
reaches. `ExtensionGroupUsageFinder::titleTagRulesNaming()` lists the rules whose File Extensions
name the group, and the controller compares the merged groups before and after the change. A
narrowed group names the rules that no longer look at the extensions it loses, because a rule set
to Maintain takes its tag off such a title at the next Sync Title Tags run. A deleted group names
the rules that then leave every title they look at undecided, because a rule keeps refusing to
guess at a group the install does not have. A change that only reaches rules asks a warning
question of its own, and one that also takes files out of the library adds the rules to the count's
question.

Tier A hides such a file on the next scan rather than deleting it. A file already in
`media_files` stops being walked, and because it is still on disk the reconcile phase's
false-positive guard would otherwise leave the row live for ever and log the whole set as
"still exists on disk" on every future scan. The row is soft-deleted with
`deleted_reason = 'excluded'`, which is `DeleteReason::EXCLUDED`
(`ScannedFilePipeline::retireExcludedPaths()`), and that soft delete:

- keeps the media-identity chain untouched, because this is not the user-confirmed purge,
  the only thing in this app that deletes identity;
- is reversible: remove the rule, rescan, and each row returns through the normal restore
  path with its `media_item`, its history, and its ID intact;
- is reported at info with a count, so the task log answers "where did my files go?" next
  to the event itself.

The regenerable `mediainfo_*` / `mediamanager_files` rows go with them, via the same scoped cleanup
that runs for missing files. Those tables are regenerable by definition.

Tier B removes nothing. Rows written before the rule existed stay as they are, and the file
stops being re-examined. Removing stale satellite rows is a separate act, and the purge is
what does it.

## A disc image is enriched, and a disc folder's metadata is not

The `disc` group is `img` and `iso`, and the Tier B default names it beside `@audio` and
`@video`. Radarr, Sonarr, Jellyfin, and Emby hold a disc image as the movie or episode file and
report it at its exact path. Outside Tier B such a file gets no media manager or media server
data, as a DVD image in the lab's `Videos/Documentary` showed.

| Extensions | Group | Enriched by default | Why |
|---|---|---|---|
| `mkv`, `mp4`, `m2ts`, and the rest of the video list | `video` | yes | a conversion task reads them, and every service lists them |
| `img`, `iso` | `disc` | yes | every media manager and media server lists them, and no conversion task reads one |
| `bdmv` | none | no | it describes a disc folder whose video sits in `.m2ts` files, which `video` names |

A disc image stays out of `video`, because `@video` also chooses the files the conversion
tasks offer to convert, and none of them can read a disc image. Schema V125 rewrites a stored
only-list that holds the previous default, `@audio` and `@video` alone, to the new one, and
keeps every other value as the user wrote it.

The data arrives at the next [Scan & Update](../site/content/manual/system-tasks/scan-update.md). A media manager's comes from its forced read. A
media server's incremental walk returns only items saved since its last walk, and a disc image
indexed before V125 maps to an item saved long before. So where V125 enriches disc images and
the library holds one, it clears the incremental baseline of every Jellyfin and Emby library
other than music, and that walk reads every item once. Music libraries keep theirs, because a
disc image is never a track and their full walk is the longest.

## Extension groups are the vocabulary

Every extension field, the two only-lists and the two exclude lists, accepts `@groupname`,
resolved against the extension groups on the same page. `@image, nfo, .txt` is 14
extensions, and `@video, @audio, @subtitle` is the whole answer to "index only media", in
three tokens.

The exclusion lists are what consumes the groups, which is why the groups live in
`App\Library\Extensions` rather than in `App\Web`, and why the section sits on
Settings, Scanning rather than on a nav entry of its own. Giving the exclusion lists a
private second list of extension names would leave two half-overlapping concepts.

`ExtensionGroupDefaults::BUILT_IN_GROUPS` holds the built-in groups, `video`, `audio`,
`subtitle`, `image`, `disc`, and `text`, and `ExtensionGroupService::getMergedGroups()`
lays the user's edits from the `extensions.groups` key over them. The merged map is the
membership authority for every user-facing surface.

| Reader | Use |
|---|---|
| The four library extension fields | `@group` in an only-list or an exclude list |
| A task's `include_extensions` and `exclude_extensions`, and the CLI `--include-extensions` | `TaskOptionApplier` expands the tokens at launch. Most video tasks default to `@video`, and the convert tasks drop their target extension from it in `prepareDiscovery()`. |
| The Media Table's `file_extension` filters and its chips | `MediaFilterRuleResolver` and `panelCategoryOf()` |
| An Auto Tagging rule's File Extensions | `TitleTagFileScope`, which `MediaTableTitleTagRuleMatcher` reads through `MediaFilterRuleResolver::extensionGroups()`. A new rule starts with `@video`, and the starters about a video's tracks look at `@video, @disc`. Narrowing or deleting a group a rule names asks first and names the rule. |

The rules that keep a group a name rather than a copy:

- `ExtensionListParser::parse()` is the one expander. Each caller keeps its own policy for an
  unknown group: the library fields refuse it on save and fail open afterwards, a task
  launch fails, a saved filter treats it as no match and logs it, and an Auto Tagging rule
  refuses it on save and afterwards leaves every title it looks at undecided, with the reason.
- A preset, a filter, and a task option store `@video` unexpanded and expand it at use time,
  so adding `webm` to `video` reaches every place that names the group.
- Identity does not follow the groups. `FileTypeService::isPrimaryMediaExtension()` stays in
  code, so removing `mkv` from `video` changes the chips and `@video` and not which files earn
  a title. `ExtensionGroupDefaultsTest` holds the built-in `video` list equal to
  `FileTypeService`'s video set, so the two cannot drift.
- The File Type column does not follow the groups either. `FileTypeName` names a file's type
  from `FileTypeService`'s video, audio, subtitle, and image sets, so an edited group changes
  no file's MKV Video or SRT Subtitle.
- `text` is skip-list vocabulary for sidecars and scraper leftovers, and excludes nothing
  until a field names it.
- No group drives the preview buttons. `PreviewableMedia` says what a browser can play, which
  is a different list.
- A task default never names a group wider than what the task handles. `@subtitle` holds
  bitmap formats a text subtitle cleaner cannot read.

## Where the code lives

| Piece | Class |
|---|---|
| Compiled policy, both predicates | `App\Library\Exclusions\ScanExclusionPolicy` |
| Glob to anchored PCRE, validation, SQLite form | `App\Library\Exclusions\GlobPattern` |
| Field parsing + `@group` expansion | `App\Library\Exclusions\ExtensionListParser` |
| Settings to policy, memoized, failure-safe | `App\Library\Exclusions\ScanExclusionPolicyFactory` |
| Save-time refusal of a bad glob / unknown `@group` | `SettingsSaveController::firstExclusionPatternProblem()`, `::firstUnknownExtensionGroupProblem()` |
| Tier A at the walk | `App\Library\Exclusions\FileFilter::accepts()` |
| Hidden names, judged below the root | `App\Library\Exclusions\HiddenPathRule` |
| System folders, never walked | `App\Library\Exclusions\SystemFolderNames` |
| The app's own files, never indexed | `ScanExclusionPolicy::isAppFile()`, `App\Library\Exclusions\AppFolderRule` |
| Tier A count before a save | `App\Library\Exclusions\ExcludedFileCountRepository`, `App\Web\Controllers\ExclusionPreviewController` |
| One tier's clauses in SQL | `App\Library\Exclusions\ExclusionScopeSql` |
| Tier A on a watch event, file or `ISDIR` | `App\Library\Watch\WatchDuty::eventIsIgnored()` |
| Tier A retirement of indexed rows | `App\Library\Scanner\ScannedFilePipeline::retireExcludedPaths()` |
| Tier B in SQL, for the gap fill, the statistics, and the MediaInfo filter | `App\Library\Exclusions\EnrichmentScopePredicate` |
| Tier B on every populate route | `App\MediaInfo\Services\MediaInfoService::dropEnrichmentSuppressed()` |
| Tier B for Servarr / media servers | `ServarrFileSync::syncFiles()`, `MediaServerTargetRepository::resolveFileTarget()` |
| Extension groups | `App\Library\Extensions\ExtensionGroupDefaults`, `ExtensionGroupService` |

## Enforced by

| Test | Pins |
|---|---|
| `GlobPatternSqliteEquivalenceTest` | PHP and SQLite agree on every pattern and path pair |
| `GlobPatternTest` | the dialect; an empty field is not a wildcard; no catastrophic backtracking |
| `ScanExclusionPolicyTest` | the tiers are independent; `extensionOf()` mirrors the stored column |
| `ExtensionListParserTest` | `@group` expansion, unknown groups reported, CRLF-safe patterns |
| `ScanExclusionPolicyFactoryTest` | empty settings cost nothing; a bad glob degrades, never throws; an only-list that resolves to nothing fails OPEN |
| `ScanExclusionPolicyTest` (only-list group) | empty = all; AND with the exclude lists; an extensionless file is outside any only-list; normalization |
| `MediaInfoRepositoryTest::testATierBOnlyListNarrowsTheGapFillToTheListedExtensions` | the only-list has a SQL twin, so its files leave the candidate set |
| `SettingsSaveControllerStoreRoutingTest::testAnUnknownExtensionGroupIsRefusedBeforeTheOnlyListIsSaved` | a typo'd `@group` is refused on save, before anything persists |
| `MediaInfoRepositoryTest::testATierBExtensionIsNotEvenACANDIDATEForTheGapFill` | Tier B narrows the query, not the result |
| `MediaInfoRepositoryTest::testTheExclusionPredicateSurvivesAScopedQuery` | scope bindings and exclusion bindings are unioned, not overwritten |
| `LibraryStatisticsCalculatorTest::testASkippedSidecarIsNotMissingMediaInfo` | the missing count and its total leave out what the rules skip |
| `FilterConditionExecutionTest::testMediaInfoMissingListsOnlyTheFilesTheEnrichmentRulesCover` | the MediaInfo filter lists the files the statistics count |
| `SettingsSaveControllerStoreRoutingTest::testChangingAnEnrichmentRuleMarksTheStatisticsStaleAndStartsNothing` | a changed rule marks the statistics stale and launches no run |
| `ContainerDefinitionsResolveTest::testEveryFilterCompilerHolderGetsTheOneThatReadsTheEnrichmentRules` | the media table's filter compiler is wired with the rules |
| `ScannedFilePipelineTest::testAnAlreadyIndexedFileCoveredByANewTierARuleIsRetiredNotLeftLive` | the `excluded` soft-delete, and that it is a soft delete |
| `ScannedFilePipelineTest::testATierBFileIsIndexedButNeverQueuedForMediaInfo` | Tier B still indexes |
| `FileFilterTest` (Tier A group) | standing policy beats a per-run `--include-extensions` |
| `WatchDutyTest::testADirectoryEventSurvivesATierAOnlyList` | an `ISDIR` event is judged by the path globs, not the extension lists |
| `HiddenPathRuleTest` | a dot-named title is kept; a dot name inside a title is hidden; the root's own path is not judged |
| `AppFolderRuleTest` | a chosen trash, temp, or transcode folder is left out by its path, and a library at or below it is not |
| `AppFolderPlacesTest` | a folder is found under another spelling, and two drives that number their roots alike are not one |
| `OutputTempIsInvisibleTest::testTheAppsOwnFilesStayOutWhileHiddenPathsAreRead` | with Skip Hidden Paths off, the app's own files still never enter the library |
| `WatchDutyTest::testAnEventInsideAChosenTrashOrTempFolderSchedulesNoScan` | the watcher agrees with the walk |
| `FileSearchTest::testASystemFolderIsNeverWalked` | each listed folder is pruned before the descent |
| `WatchDutyTest::testAnEventInsideASystemFolderSchedulesNoScan` | the watcher agrees with the walk |
