---
covers:
  - src/Web/Controllers/LibraryMaintenanceController.php
  - src/Web/Services/LibraryScanService.php
  - src/Library/Scanner/MercureRowUpdatePublisher.php
  - src/MediaServer/Notify/LibraryChangeBroadcaster.php
  - src/Connections/Servarr/Updates/ServarrSyncCoordinator.php
  - src/Connections/Servarr/Updates/ServarrRefreshPassGuard.php
  - src/Tasks/Batch/Processors/GroupCompletionTracker.php
  - web/assets/js/app/context-menus.js
---

# Scan & Refresh

[Scan & Update](../site/content/manual/system-tasks/scan-update.md) in the Media Table's context menus queues a [Library Scan](../site/content/manual/system-tasks/library-scan.md) of the chosen folders
alone, and the table updates its rows as the scan finds changes, with no reload. The
filesystem watcher queues the same path-scoped scan for a title folder that changed. A move,
copy, or rename the app makes does not go through a scan, and tells Sonarr, Radarr, and Lidarr
itself. A scan that runs during such a move leaves the folders the move works in to a scan after it,
as [LIBRARY_SCAN_CONTRACT.md](LIBRARY_SCAN_CONTRACT.md) "A scan leaves a running move alone" says.
This document is the reference for those three paths.

## Scan & Update

The Run Task submenu of a file's or a mixed selection's context menu carries Scan Folder, the plain
scan, and [Scan & Update](../site/content/manual/system-tasks/scan-update.md) Folder after Choose Task. A folder's
context menu holds them in its Scan submenu instead, which starts with Scan, as the path bar's scan
menu does. `quickScanOptions()` adds the plain Scan when its caller passes `plainScan`, and the
library-wide menu beside Scan Libraries leaves it out, because that button is the plain scan.

| Menu | Scans |
|---|---|
| A folder, or several selected folders | Each selected folder |
| A file selection | The distinct folders holding the selected files |
| A mixed selection | The selected folders |

`launchFolderScan()` posts the paths to `POST /ui/libraries/scan-folders`.
`LibraryMaintenanceController::scanFolders()` trims them, drops blanks and duplicates, and
calls `LibraryScanService::launchForFolders()`, which launches one scan whose `target_paths`
are the folders and whose gates are `scan-and-update` unless the request names others, such as
`scan` for the plain scan. A scan
already holding those paths answers 409. The search bar's scan of the path it shows posts to
`POST /ui/media/scan-path`, which launches the same scan for one library folder.

Scan Libraries, a library's own scan, and the API's library scan resolve their paths from the
libraries instead, through `LibraryScanService::queueScansForPaths()` or `launchForLibraries()`.
Before either launches, `LibraryAffinityRefresh` points each file at its library again
only when the active library paths changed since its last pass, because that pass costs about
0.3 s on a 138,000-file library and a folder scan skips it.

Scan & Update stays available while library access is read only, because a scan writes no
file. What a path-scoped scan reads, and the gates that widen it, are in
[LIBRARY_SCAN_CONTRACT.md](LIBRARY_SCAN_CONTRACT.md).

## Live rows

The scan publishes per-file events on `/media/rows` through `MercureRowUpdatePublisher`, with
its job ID in each payload. [LIVE_ROW_UPDATES.md](LIVE_ROW_UPDATES.md) and
[MERCURE_HTMX.md](MERCURE_HTMX.md) hold the topic and event map.

- A changed row on screen is fetched again from `/ui/media/rows/{id}` and replaced in the
  grid.
- A row whose file left the live set comes back as `row: null`, and the grid reloads the rows
  on screen without it.
- A new file's row is inserted at its sorted position when it belongs to the folders in view.
- Past `SettingsRegistry::MERCURE_ROW_UPDATE_PER_FILE_THRESHOLD`, 5,000 per-file updates,
  the publisher batches the rest into `row.mutation` events of many files, which flush on an
  interval, or at once when a batch holds 5,000 files.
- The walk announces the files it added every `SettingsRegistry::SCAN_WALK_ROW_ANNOUNCE_FILES`,
  2,000, as one event while it still walks, so an open Media Table fills in steps during a first
  scan rather than when the walk ends.
- A pass announces the rows whose stored values changed, and none it only read again.

## Watch scans

`WatchDuty` launches the scan with `scan_gates` set to `scan` and `trigger_source` set to
`watch`, for the title folder a change mapped to. [FILESYSTEM_WATCHING.md](FILESYSTEM_WATCHING.md)
is the contract.

[Get Recent Changes from Managers and Servers](../site/content/manual/system-tasks/get-recent-changes-from-managers-and-servers.md) queues the same
plain scan for a title folder a connection reported a file in that the library has not walked,
with `trigger_source` set to `recent-changes`. A plain scan waiting in the queue takes its folders in,
whoever queued it, and a running full scan takes it in as it takes in a watch scan. It is the change feed a network share
has. [LIBRARY_SCAN_CONTRACT.md](LIBRARY_SCAN_CONTRACT.md) "Get Recent Changes from Managers and Servers reads what a
service says changed" is its contract.

## Media managers after a move, copy, or rename

[Move Files](../site/content/manual/manage-tasks/move-files.md), [Rename Files](../site/content/manual/manage-tasks/rename-files.md), and [Rename Subtitle Files](../site/content/manual/subtitle-tasks/rename-subtitle-files.md) move bytes without a scan, so they tell the
media managers themselves, through `LibraryChangeBroadcaster`. Each call carries the run's
own choice to update the media managers and to notify the media servers, and neither flag
has a default, so no call site can push an update the user did not choose.
`ServarrSyncCoordinator` routes each changed path:

| Change | Servarr action |
|---|---|
| A title folder moved or renamed | `ServarrProcessor::syncTitleFolderPath()`. Sonarr and Radarr take the new path with `moveFiles=false`, because the files are already there, then rescan. Lidarr rescans both ends. |
| A file or a folder below a title, renamed, moved, or changed in place | `ServarrProcessor::rescan()` of the new location. When the path belongs to a title Tabularr holds, the rescan is waited for and that title is read again through `ServarrSyncService::syncChangedTitles()`, so Release Info shows the new file ID and quality at once. |
| A copy | A rescan of the destination. The source is untouched. |

Each title is rescanned once for each call, at its own folder, however many of its files or folders
changed and however many pages they come in, because Sonarr and Radarr rescan a whole series or movie for each `RescanSeries` or
`RescanMovie` they are sent, and Lidarr each folder it is named. `ServarrProcessor::rescanScope()`
names the title folder that holds a path, the folder moves are handled first, and a title whose
folder move already rescanned it is not asked again for the files that moved with it. A path no
title holds is rescanned on its own, once for each folder. The end of a large move gives the changes as
`PathChanges`, the folders it moved whole and then its files a page at a time, and the rescans already
sent for one page are not sent again for the next. A track that lies loose in a Lidarr root
folder makes Lidarr rescan that whole root folder, so `LidarrUpdateProcessor` holds that rescan for
the end of the run, which `LibraryChangeBroadcaster::beginRun()` opens through
`MediaManagerChangeSink::beginRun()`, and sends it once however many loose tracks the run changed.
A call made outside a run is a run of its own.

A plain rescan cannot follow a title folder move, because Servarr looks only inside the
folder it knows and would call every file missing. `ServarrContextProcessor::extractExternalId()`
reads the tvdb or tmdb ID anywhere in a path, so a rescan of a file below a title finds its
title.

A scheduled RefreshSeries or RefreshMovie loads every title when it starts and rescans each
from that copy, so a title moved during the pass is rescanned at its old folder and loses its
file records. `ServarrRefreshPassGuard` closes the race. Before the first byte moves it waits
while a pass runs on a connection that tracks a moving title, up to
`SERVARR_REFRESH_PASS_WAIT_SECONDS`. After the path update it rescans each moved title once a
pass that began during the move has ended, up to `SERVARR_REFRESH_PASS_REPAIR_WAIT_SECONDS`.

Every call is best effort. A Servarr failure is logged and never fails the file operation,
which has already completed on disk and in the database.

## Media managers after a file-changing task

A batch task that renames or replaces a file in place, such as [Replace Special Characters in Filenames](../site/content/manual/rename-tasks/replace-special-characters-in-filenames.md),
[Shorten Long Paths for Windows](../site/content/manual/rename-tasks/shorten-long-paths-for-windows.md) or [Convert to MKV](../site/content/manual/convert-tasks/convert-to-mkv.md), rides on the `needsUpdate` disposition instead.

1. The task returns a `ProcessOutcome` built with `markNeedsUpdate()`, beside a `Move` or
   `Replace` output or a recorded `FileReplacement`.
2. `GroupCompletionTracker::onGroupComplete()` runs when every file of a title group is done.
   When any of them needs an update, it calls `ServarrProcessor::rescan()` for the title, a
   disk-only `RescanSeries` or `RescanMovie`.
3. A run that stops before a title is done, as one stopped between two seasons of a series,
   asks about the title at its end with the files it changed, through
   `GroupCompletionTracker::askAboutUnfinishedTitles()`, and a run that Cancel ends with its
   process leaves the title in its ledger for `OwedScanDuty`, which sends the same rescan and the
   media servers' library scan of the title folder. MEDIA_SERVERS.md "Library scans and metadata
   refreshes" says how the ledger holds it.

The same wiring runs whoever launched the task, a webhook trigger at `/hooks/triggers/{uid}`
included. Servarr has no call that sets a file's path, so a scoped rescan is the supported
way to show it a rename.

- The loop settles. The rescan can make Sonarr or Radarr fire the webhook again, and a rename
  task answers `Result::noOp()` when the name is already clean, so the second run asks for no
  rescan.
- The media manager columns survive the rename. A rename gives the file a new
  `media_file_id`, and `OutputFileReconciler` carries the old `mediamanager_files` row onto
  it with `MediaManagerSatelliteRepository::carryOverFile()`, so the row does not show blank
  until the next sync. That sync matches by path and overwrites the carried row once Servarr
  has finished its rescan.
