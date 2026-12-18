---
covers:
  - setting:library.bulk_delete_guard_percent
  - src/Library/Cleanup/BulkDeletionAssessment.php
  - src/Library/Cleanup/BulkDeletionGuard.php
  - src/Library/Cleanup/HeldAnswer.php
  - src/Library/Cleanup/HeldConfigRemoval.php
  - src/Library/Cleanup/HeldLibraries.php
  - src/Library/Cleanup/HeldRemoval.php
  - src/Library/Services/LibraryWriteOrigin.php
  - src/Web/Services/HeldLibrariesAnswers.php
  - src/Library/Cleanup/MissingFilesGuard.php
  - src/Library/Cleanup/MissingFilesConfirmation.php
  - src/Library/Cleanup/MissingFilesGuardState.php
  - src/Library/Cleanup/MissingFilesRefusal.php
  - src/Library/Cleanup/MissingFilesJudgment.php
  - src/Library/Files/RecentlyMissingFileRepository.php
  - src/Library/ValueObjects/ScanStart.php
  - src/Library/Health/BulkDeletionGuardHealthCheck.php
  - src/Library/Health/RefusedScanHealthCheck.php
  - src/Library/Services/LibraryConfigSyncService.php
  - src/Library/Scanner/ScanScopeResolver.php
  - src/Library/Scanner/ScanOutcomeSentence.php
  - src/Library/Files/MediaFileRemovalRepository.php
---

# The bulk-deletion guard

An unattended pass that would soft-delete more than `library.bulk_delete_guard_percent` of the
live library, half by default, stops before it writes, records what it would have done, and says so. Two passes can mark files gone with
nobody present: the boot-time config sync and a scan's missing-file reconcile. Both are
correct on the inputs they get, and both are destructive on inputs that are wrong in a way
neither can recognize. This document is the reference for anyone changing a pass that
soft-deletes library rows.

## The failure it prevents

Measured on a Debian 13 guest, with a `.deb` from master and a byte copy of the production
library holding about 138,000 `media_files` rows, 136,000 of them live. The counts here are rounded. A fresh install ships a
`config.json` whose `libraries` array is `[]`. Starting the service over that database with no
guard:

```
[INFO] [LibraryPathDeletionCleaner] Path cleanup complete for "/srv/library/media/Music":
       soft_deleted=63400 mediainfo=182000 servarr=53000 mediaserver=177800 (identity rows kept).
```

Nineteen of those lines, all at INFO, in about 7 seconds. Afterwards:

| | before | after |
|---|---|---|
| live `media_files` | 136,000 | 200 |
| `mediainfo_general_tracks` | 136,000 | 2 |
| `mediamanager_files` | 126,000 | 0 |
| `mediaserver_files` | 340,000 | 1 |
| `media_titles` / `media_volumes` / `media_entries` / `media_items` | unchanged | unchanged |

Nothing failed, nothing warned, and every page still rendered, over 200 rows instead of
136,000, which is also why every timing on that guest came back plausible and meaningless.

`/media` on that machine was an empty directory. The paths the cleaner named had never
existed there, and nothing in the code looked, because this reconciliation reads
`config.json` and the `libraries` table and nothing else.

## Why filesystem checks cannot fix it

The obvious rule, that files under a root the app could not read are not marked missing, is
a rule about the scan, and the scan already has it. Measured one shape at a time on a
12-file library:

| Library root | Result | What handles it |
|---|---|---|
| does not exist | `live=12 missing=0`, the scan refuses and names the path | `ScanScopeResolver`, `ScanScope::isFullyUnavailable()` |
| exists, unreadable | `live=12 missing=0` | the walk's `unreadableDirectories`, `ScannedFilePipeline::finalizeMissingFiles()` |
| exists, empty | `live=0 missing=12` before the empty-root rule | the empty-root rule of `ScanScopeResolver` |
| stops answering or empties during the scan, before or after the walk reaches it | 978 to 1,642 of 2,008 read as missing before the lost-root rule, and this guard stops only those above its 50% | the lost-root rule of `ScannedFilePipeline::finalizeMissingFiles()`, which judges each missing row by the library path that owns it |
| an fstab share unmounted, with a folder written into its bare mount point | 1,000 of 3,000 read as missing before the fstab rule, under this guard's 50% | `ConfiguredMounts`, asked by `ScanScopeResolver` and `ScannedFilePipeline::finalizeMissingFiles()` |
| a share mounted by hand, by a mount unit, or by an automount inside a library or on its path, unmounted or failing | 20 of 75 read as missing before the recorded-mount rule, under this guard's 50% | `ShareMountPoints`, asked by `ScanScopeResolver` and `ScannedFilePipeline::finalizeMissingFiles()` |

The third is the one a NAS produces, because a mount point whose mount is gone is an
ordinary empty directory. `is_dir()` says yes, the walk offers no files, and every row
indexed beneath it would reconcile as missing. The empty-root rule below closes that gap.
The fourth is a share that drops partway through a walk, measured on macOS 27 over SMB, and
[LIBRARY_SCAN_CONTRACT.md](LIBRARY_SCAN_CONTRACT.md#a-root-that-goes-away-during-the-scan)
says how its rows are kept.

None of it reaches the config sync, which never asks the filesystem anything. Nothing in its
input separates the user having removed these libraries from this config never having met
this database, so the size of the removal is the signal.

## The rule

`library.bulk_delete_guard_percent` lives in `SettingsRegistry`, defaults to 50, and is
disabled at `100`.

An unattended pass that would soft-delete more than that share of the live library stops
before writing, records what it would have done, and says so. Exceeding is strictly greater,
so the setting reads as up to this much being fine.

The default is 50 because removing one whole library is a routine, legitimate edit that must
not need confirming, and on the reference library the largest single library is 63,400 of
136,000 live files, which is about 46%. The failure this guards against does not sit near that
line, because it takes 99.85%. The distance between 46 and 99.85 is what makes a fixed
fraction work, and it is deliberately not tuned finer than that.

For a sync from config.json, the files counted are those under the paths the config stops
covering, which `LibraryRepository::capturePathsForRemovedLibraries()` lists. A path that a
library already in the database still configures, itself or through a folder above it, is left
out, because the sync keeps its files live, and that is a path moved to another library. A path
only a library the config adds configures still counts, so a config.json that gives every
library a new ID is held and asked about, and the held removal then says that its files stay.

`App\Library\Cleanup\BulkDeletionAssessment` is the arithmetic, over counts and no database.
`BulkDeletionGuard` reads the threshold, and is the only thing that does.
`MissingFilesGuard` asks it about a scan's missing files.

## What in one go means

A scan nobody asked for is judged by its missing files together with the files such scans marked
missing in the last 24 hours that are still missing, against the live count from before them all.
A scan a person asked for is judged by its own files alone.

Several small scans could otherwise take what one scan may not. Measured on 2026-11-23 on a
60-file library with 42 files deleted: Check Files on Disk queued five scans of two or three
folders each, none near 50%, and they marked all 42 missing. A scan of the whole library would have
met 70% and stopped.

### Which scans count

Every scan walks under an origin, which `jobs.origin` records and
`TaskExecutionContext::startedByPerson()` reads. `LibraryScanSystemTask` passes it to the scanner
as a `ScanStart`, and a caller that says nothing is automatic.

| How a scan starts | Origin | Judged |
|---|---|---|
| Scan Libraries, and the first scan guided setup starts | `scan-all` | alone |
| Scan buttons, a path's menu, Scan Folders, Run Task, Retry on the Tasks page, and the scan after Split Apart or Merge Again | `manual` | alone |
| The search bar's scan | `search-bar` | alone |
| Run Now on a schedule | `schedule-manual` | alone |
| `bin/library-scan.php` and `bin/run.php`, a cron job's included | `cli` | alone |
| A schedule, and its catch-up run | `schedule`, `schedule-catchup` | with the sum |
| The filesystem watcher | `watch` | with the sum |
| Check Files on Disk, on the media table | `auto-missing` | with the sum |
| Get Recent Changes from Managers and Servers, for a folder a connection says changed | `recent-changes` | with the sum |
| A trigger's webhook, from a media manager or Bazarr | the app's name | with the sum |
| A script trigger | `script` | with the sum |
| An API call, its retry included | `external` | with the sum |
| The app itself, such as the scan after a restored copy | `auto` | with the sum |
| Folders a running scan takes in | the watcher's, whoever started the scan | with the sum |

The Get Latest tasks and the Get Latest from All Libraries tasks walk no folder, so they mark nothing missing whoever starts
them. A person's scan that folds into a queued one takes it over, so that run is judged as theirs.
It queues its own beside a watch scan or a Get Recent Changes from Managers and Servers scan, because folders nobody asked
for may join those while they wait.

### Which files count

`RecentlyMissingFileRepository::countStillMissing()` counts the `media_files` rows with the reason
`missing` and a `deleted_at` in the last 24 hours. Nothing else writes that reason, so a file a
task, the trash, or a purge removed has another reason or no row. A file that a scan hides because
an exclusion rule now covers it has the reason `excluded`, which is `DeleteReason::EXCLUDED`, so the
guard does not count it however many files one rule hides, because a person wrote the rule and
removing the rule brings every such file back on the next scan. These rows are left out:

| Row | Why |
|---|---|
| A live row has its path | The file came back, or changed at its own path |
| A newer live row has its content, or a row a scan restored does | It was moved or renamed, by the rule `FileChangeClassifier` reads a move with, or moved back |
| A newer live file of its kind holds its episode, film, or extra, on its own item or the item of another copy | It was replaced, as a media manager's upgrade does |
| It has a trash copy, or an event of that day names its replacement | A task removed it while the scan ran |
| A person's scan marked it | It is that person's to answer for |
| A person's scan read its folder while a refusal stood | They confirmed it |

A newer live row arrived at most a day before the file went, and stands in for one missing file. A
subtitle never stands in for a video. On a production library 81% of the files marked missing were
upgrades, so a day of upgrades must not add up.

### Where the limit falls

`BulkDeletionAssessment` stops a scan whose own files are past the percentage, as it did, and a
scan whose sum is past it once the sum is more than `SettingsRegistry::BULK_DELETE_GUARD_SUM_MIN_FILES`,
which is 25. At 50%, with files that go one at a time:

| Library | Automatic scans may take in a day | Before the sum |
|---|---|---|
| 10 files | 9, because the last file is the whole library to the scan that meets it | 9 |
| One show of 24 episodes | 23, for the same reason | 23 |
| 60 files | 30 | 59 |
| 1,000 files | 500 | 999 |

### Where the sum is kept

In the rows themselves, so a restart and a restored backup carry it. A person's scan marks its rows
at a `deleted_at` no other scan uses, and `library.missing_files_guard`, an internal setting in the
same database, lists those times for a day. It also holds the standing refusal, what a person
confirmed, and the refused scans Settings, Status reports.

A scan is judged before its write transaction. Inside it, the files other scans marked since are
added, and past the limit the scan is judged again outside, so of two scans at once the second counts
the first one's files and nothing is counted under the write lock. The earlier files are counted one
by one only when every row deleted in the last day, whatever the reason, would be past the limit
together with the scan's own. An ordinary scan pays two index reads.

## Where it applies, and where it must not

| Pass | Guarded | Confirmation |
|---|---|---|
| Boot-time config sync (`syncFromConfigIfNeeded()`, `$force = false`) | yes | Remove Held Libraries or Keep Held Libraries, on Settings, Status and in Restore Complete |
| A write that starts from config.json, as "While a removal is held" lists | yes | the same |
| A save on the Libraries page | refused while a removal is held | the save is its own confirmation otherwise |
| An automatic scan's missing-file reconcile | yes, with the automatic scans before it | scan the libraries yourself, or raise the setting when that scan is refused too |
| A person's scan's missing-file reconcile | yes, by its own files | raise the setting and scan again |
| Purge Orphaned Files | not stopped, but the dialog states the share | the dialog's checkbox |

A person who removes a library on the Libraries page has already stated the intent the guard
exists to ask for, so no save there is measured.

### While a removal is held

Settings, Libraries lists the libraries of the database, and config.json names others, as after a
restore of a backup with no settings. Neither store is right by itself, so one answer ends the hold.
`LibraryConfigSyncService::settleHeldRemoval()` makes both. `HeldAnswer::does()` says what each button does,
which the buttons carry as their tooltip, and `HeldAnswer::when()` says when to press each one, which the
help beside the two lists and `HeldLibrariesPanel::choiceHtml()` joins into the sentence Restore Complete
shows with the two names marked. The Status row's message names the two buttons and leaves the cases to
the help beside them: Remove when the libraries were taken out of config.json on purpose, and Keep when config.json
is wrong, as it can be after a restore, which writes every library of the database in place of config.json's
own, so a library that only config.json names leaves it.

| Answer | The tables | config.json |
|---|---|---|
| Remove Held Libraries | Take config.json's libraries. The held ones and their files are soft-deleted, as a deleted library's are | Unchanged |
| Keep Held Libraries | Unchanged | Takes the tables' libraries and work folders in place of its own. A path both name keeps the settings only config.json has. Any other path starts with Monitoring off, Access at Read Only, and the other settings at their defaults, and the answer names those paths. A library keeps the Default View of the library config.json gives its ID, or else of the one that holds one of its paths, and any other starts on Last Used |

An answer names the state it was shown through `HeldRemoval::$fingerprint`, which covers the
libraries of both stores and the files that leave. The service reads the state again under the claim
a start's sync takes and refuses the answer when it differs, so an answer acts once. The guard's
percentage plays no part, and neither answer needs a restart. `HeldLibraries` reads config.json itself
rather than the registry, because a worker's registry answers with what it read before a hand edit.
The files are those that leave: a file under a path config.json names stays, whichever library
names it.

Neither answer is taken on a start that opens another data root's shared database copy, because Remove
would write that copy's libraries and Keep would write this root's config.json from them, so
`settleHeldRemoval()` refuses both first with the line every other refused save there shows, as
`SharedCopyHold::refusesSaves()` decides. A worktree on the main root and every install take both.

Every other write of the libraries is refused until then with `HeldLibraries::REFUSAL`, by
`LibraryConfigSyncService::heldRefusal()`. `LibraryWriteOrigin` says what a write starts from.

| Write | Starts from | What it would do |
|---|---|---|
| A work folder added or removed, libraries of guided setup, a media server added to paths, Monitoring in guided setup, a settings file's libraries | config.json | Remove the held libraries without asking |
| A save, a removal, or a purge with a removal on the Libraries page | the tables | Take config.json's libraries out without naming them |
| Change Media Location | both | Mark config.json as synced, so no start would look at it again. It syncs an edit no start has read first, so a removal in it is held as a start holds it |
| A restore's libraries, and the two answers | neither | Allowed, because each writes both stores on purpose |

A write that starts from config.json is measured even when no start has met the file, so a config.json
replaced while the app runs is held there as a start holds it. A route that queues a purge with a
removal asks before it queues the purge, and the purge's job asks again before its removal. A hold that config.json no longer makes refuses nothing, and the next start
retires its record. `HeldLibraryWritesTest` runs each refused write, and `HeldRemovalSettlementTest`
each answer.

### Two things the refusal deliberately does not do

- It does not persist the sync metadata. The `config.json` mtime and hash pair is the
  already-synced guard, so writing it would mark a config that never applied as applied, and
  the next boot would skip the only check telling the user anything is wrong. Left
  unwritten, every boot re-assesses, so correcting `config.json` and restarting syncs it
  with no state to clear by hand.
- It does not half-apply the libraries. A config this far from the database is not one to partly
  obey, because adding its libraries while refusing to remove the others would leave a state
  neither the file nor the database describes.

### The connections beside it

The guard counts files and measures nothing of a connection. A sync reads the connections before
the guard, and a refusal does not stop that half, because it removes nothing: a connection missing
from `config.json` stops being used, and its data stays until someone chooses Clear Data or adds it
again. Settings → Connections and a health issue name it. A `config.json` that lost just its
connections still loads its libraries, whose paths go on naming them, so the guard has nothing to
stop. CONNECTIONS.md
[A connection missing from config.json](CONNECTIONS.md#a-connection-missing-from-configjson) lists
every path that removes one.

## The orphan purge, the last member of the family

"Purge Orphaned Files" on Settings, Database hard-deletes every `media_files` row whose
path falls under no configured library path. It is defined entirely by subtraction, so an
empty `library_paths` makes the whole table orphaned by the same arithmetic that makes a
genuine leftover orphaned, and an empty `library_paths` is what the accident above leaves
behind.

`MediaFileRemovalRepository::stageOrphanedFiles()` and `collectOrphanedFileIds()` therefore
ask whether any active library path exists before they ask which rows are orphaned. With
none, they collect nothing and return `NO_ORPHAN_SCOPE` as their message, because there is no
basis for calling anything orphaned and nothing is offered. The dialog shows that sentence in
place of the confirmation, and a Purge Scanned Data run that was queued anyway closes with it
rather than with a count of nothing purged. A read that fails is not permission either, and the failure
travels to the caller, which is the rule the four pre-flights follow.

The purge is not stopped by the threshold. The user is present, and a person may remove any
share of their own library. What the threshold decides is whether they are told which share.
`LibraryDataPurger::previewOrphanedFiles()` counts the same predicate the purge runs, and
the dialog leads with "N of M indexed files (X%) will be removed", in the danger color with
the threshold named when the share exceeds it. The count and the live total are fired by the
click rather than by the page load. The count reads only the byte ranges between library
paths, at 20 ms on a 710,000-row library, where the walk it replaced took 6.5 s.

`orphaned` counts soft-deleted rows too, because that is what the purge removes, while
`live_total` is the live library. The share therefore errs high, which is the direction a
warning errs in.

The purge also removes every title whose `title_path` is empty, with every file on it. The
preview counts those titles, and counts apart the files on them that a library claims, and
the share includes them. The refusal covers them as well, so an install with no library path
keeps its misfiled titles.

## The empty-root rule

`ScanScopeResolver` classifies a root as unavailable when two things are true together: the
directory holds no entries, and this database has live rows under it. Both halves are
needed, because empty alone is legitimate for a library nobody has filled yet, so it becomes
evidence only when the ledger disagrees with it.

The reason the rule gives depends on what is mounted there. A root on a network share that is
still mounted is named as a share that lists nothing, which is what a Linux SMB mount shows for
minutes after its server stops answering, and any other root as a folder that is there but empty.
`ShareMountPoints::isOnMountedShare()` reads the mount table for it.

The pairing is also what keeps it affordable, which the
[library scan contract](LIBRARY_SCAN_CONTRACT.md) requires. The ledger is asked only about a
root that already came back empty, so a root holding files pays one `readdir` that stops at
the first entry and nothing else. In the steady state the query never runs.

A root holding only the hidden `.tmp/` scratch reads as non-empty and is waved through. That
is the conservative direction, where the rule declines to fire, and it is the right one,
because a false positive here is a scan that stops reconciling real deletions.

On Windows PHP lists the root of an empty volume, a drive or a disk mounted in a folder, as one
empty name. Read as an entry, it made an empty disk at a library root read as holding files, so
its rows reconciled as missing where an emptied folder kept them. Every listing goes through
`App\Core\Files\FolderListing`, which leaves that name out, and `FolderListingTest` keeps
`scandir()` and `readdir()` out of every other file.

The rule is about roots. An empty folder strictly beneath a configured library path that is on
disk and holds entries is a folder the user emptied, as a right drag's Move here leaves a title
folder, so it is scanned and its rows reconcile as missing. A configured library path never
vouches for itself. A separate mount nested under a live library path leaves the same empty
folder when it unmounts, so the folder alone cannot tell the two apart. A mount point listed in
`/etc/fstab` with nothing mounted on it keeps its rows while its indexed files are not there,
as [LIBRARY_SCAN_CONTRACT.md](LIBRARY_SCAN_CONTRACT.md#a-root-that-goes-away-during-the-scan) says.
A systemd mount unit's point is read from its unit file and keeps its rows the same way. A
mount made by hand is not listed anywhere, so a scan records each mount it reaches inside a
library path, and an empty folder at a recorded mount point keeps its rows too. A systemd
automount that cannot mount its share keeps its rows the same way. A hand mount no scan has
yet seen mounted is not recorded, and there its rows are marked missing until a scan with the
mount back restores them.

The table's automatic scan of folders with missing or changed files leaves out a folder whose
last automatic scan ended until something in it changes on disk, so a refused folder or a refused
deletion does not queue one scan after another. The rule lasts an hour after a failed scan and a
day after any other. [VIRTUAL_SCROLL.md](VIRTUAL_SCROLL.md#files-on-disk) has it in full.

## What is surfaced

- The config sync writes a warning log line and raises `BulkDeletionGuardHealthCheck`, a
  sticky issue in the topbar and on Settings, Status naming both counts and the share. One
  statement writes the two counts and the time, and one query reads the counts, so the share is
  always one the sync measured. The check never re-assesses, because it runs on the request path
  and two `COUNT(*)` queries over `media_files` per page render is the topbar paying for an
  answered question. A completed sync retires the rows, so fixing `config.json` clears it.
  When a row does not read, `HeldLibraries` answers with a failure rather than no hold, so the
  libraries stay on hold, the held panel says the hold could not be read, and the check shows
  its Not checked row, because a hold read as no hold would let a scan remove what it held back.
  `HeldConfigRemoval` reads a record that holds the count of files the removal affects but no
  live total as a `HeldRecord` with no live total, so it holds the libraries as a whole record
  does, and Settings, Status offers the same two answers for it, because the removal they act on
  is measured again from `config.json` and the tables. Its row gives the count it has without a
  share, and either answer ends the hold, because answering it retires the record.
- A record whose removal `config.json` no longer makes holds nothing, and the held panel says that
  the hold ends when Tabularr restarts. A start whose `config.json` matches the copy it last
  synced skips the sync, so that start asks `HeldLibraries::isStale()` and retires such a record
  itself, whole or without its live total.
- A scan writes a warning log line, which is an Events row, and adds a clause to
  `ScanOutcomeSentence`, the one line a user reads on the job's history entry. It is first among
  the clauses, because it is the only one describing work the scan refused to do rather than work
  it could not do. It gives the scan's own count and the earlier one.
- A refused scan raises `RefusedScanHealthCheck`, a sticky issue like the config sync's, whoever
  started the scan. It names the folders that hold the files, both counts, and both ways out, and
  several refused scans are one issue. It reads the one settings row the guard wrote, counts
  nothing, and leaves out a folder no library holds.
- A refused scan is settled by a later scan that reads its folders and is not refused, whoever
  started that one. Reading some of several folders settles those. A folder the later scan could
  not read stands for the rest, unless the refused scan could not read it either, because then none
  of its files are there. A day passing settles nothing, because the files are still listed and not
  there. The 50 latest are kept, and the ones past them wait for a scan of every library.
- A refusal over earlier scans is warned about once. While it stands, the scans after it say so in
  their own closing sentence and log at info. It stands for a day, until a person's scan has read
  every library, or until an automatic scan passes that the refused files would have fitted beside,
  which is what follows when the files come back. A scan past the percentage by itself always warns.
- A person's scan that reads a folder while a refusal stands confirms the files already missing there
  when its walk began, and they stop counting. A folder inside it that could not be opened, a share
  that went away, and a library path that lists nothing are left out, and the refusal stands for them.
  A scan of single files confirms nothing.

## What a rescan restores, and what it does not

Measured end to end on the guest with the files untouched throughout: remove the library
from `config.json`, boot, which marks all 12 rows `library_deleted` and takes
`mediainfo_general_tracks` from 12 to 0, re-add the library and rescan.

A rescan restores it in full. All 12 rows revived at their original `media_files.id`, at
`new=0`, with no duplicates, with `media_item_id` preserved and `mediainfo_general_tracks` back to
12. The identity chain is never touched at any point, which is `LibraryPathDeletionCleaner`'s
contract and [MEDIA_IDENTITY.md](MEDIA_IDENTITY.md)'s.

Two things follow:

- Revival is exact, or it does not happen.
  `MediaFileLifecycleRepository::tryRestoreDeletedFile()` matches on path, size, mtime, and
  `edge_hash` together. A file that changed while the rows were soft-deleted is a different
  file and is inserted as new, leaving the old row soft-deleted beside it. This is correct,
  and it is easy to mistake for a restore defect when reproducing by hand with recreated
  files.
- Restoring `config.json` alone restores nothing. It revives `libraries` and
  `library_paths`, while `media_files` stay soft-deleted and the regenerable tables stay
  empty. Only a scan revives rows, and the regenerable data is re-derived rather than
  restored. For `mediainfo` that means re-probing every file, which on a 137k-file library
  is the whole cost of the accident.

## Related

- [LIBRARY_SCAN_CONTRACT.md](LIBRARY_SCAN_CONTRACT.md), what a scan may and may not do.
- [MEDIA_IDENTITY.md](MEDIA_IDENTITY.md), why identity survives all of this.
