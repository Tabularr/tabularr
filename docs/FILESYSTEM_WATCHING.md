---
covers:
  - setting:library.watch_debounce_seconds
  - src/Library/Watch
  - src/Library/Scanner/FollowedLinkRecord.php
---

# Filesystem watching

A library path with "Monitor for Changes" on is watched for changes. A change under it
enqueues a discovery-only scan of the title folder that changed, once the quiet period has
passed with no further change there. The background runner does the watching, beside
scheduling and connection monitoring, so watching adds no standing process. Linux reads
changes from `inotifywait`, and Windows reads them itself through `ReadDirectoryChangesW`.
This document states the contract both backends keep.

## Where it runs

`WatchDuty` is a `BackgroundDuty` that `BackgroundRunner` ticks every pass. It reads the paths
with `inotify_enabled` from `LibraryRegistry::getInotifyEnabledPaths()`, asks
`WatchBackendFactory` for a backend over the paths that answer, and reads its lines for up to
`SettingsRegistry::WATCHER_READ_TIMEOUT_SECONDS` each pass. That read is the only wait the
duty adds to the loop.

`WatcherCapability` answers whether the host can watch at all, and the duty and the
Libraries settings page both read it.

| Host | Backend | Watches when | Reason shown when it cannot |
|---|---|---|---|
| Linux | `InotifyWaitProcess`, a long-lived `inotifywait -m -r` child | `inotifywait` is on `PATH` | The inotify-tools package is missing, with this host's install command |
| Windows | `DirectoryChangeWatch`, in the runner through FFI | FFI loads the `kernel32` binding | The FFI extension cannot reach kernel32, with the `php.ini` lines to check |
| macOS | `FsWatchProcess`, a long-lived `fswatch -r` child reading FSEvents | `fswatch` is on `PATH` | fswatch is missing, with `brew install fswatch` |
| Any other | None | Never | The platform cannot monitor folders |

A missing tool is looked for again every `WatcherCapability::MISSING_TOOL_SECONDS`, a minute, by the
duty and by a page that shows the reason, so watching starts by itself once the person ran the
install command. A tool that was found is remembered for as long as the process runs.

The config key stays `inotify_enabled` on every host. The words on screen are "Monitor for
changes".

## The line vocabulary

Every backend hands the duty lines in the `inotifywait` shape, `<events>|<path>`. The events
half is a comma-separated list of tokens, split at the first pipe, so a pipe in a path stays
part of the path. The duty reads three tokens and ignores the rest.

| Token | Meaning | Written by |
|---|---|---|
| `ISDIR` | The path is a directory | Every backend |
| `KIND_UNKNOWN` | The kind is not known, because the root reads without extended information | The Windows backend, for share roots |
| `OVERFLOW` | Changes were lost under the path, which is a watched root, or under every root when the path is empty | Every backend |

The Windows backend names its actions after the inotify events, so logs read the same on
both hosts.

| Windows action | Line on a local root | Line on a share root |
|---|---|---|
| `FILE_ACTION_ADDED` | `CREATE`, with `ISDIR` for a directory | `CREATE,KIND_UNKNOWN` |
| `FILE_ACTION_MODIFIED` on a file | `CLOSE_WRITE` | `CLOSE_WRITE,KIND_UNKNOWN` |
| `FILE_ACTION_MODIFIED` on a directory | Dropped, because the change inside it reports itself | `CLOSE_WRITE,KIND_UNKNOWN` |
| `FILE_ACTION_RENAMED_NEW_NAME` | `MOVED_TO`, with `ISDIR` for a directory | `MOVED_TO,KIND_UNKNOWN` |
| `FILE_ACTION_RENAMED_OLD_NAME` | `MOVED_FROM`, with `ISDIR` for a directory | `MOVED_FROM,KIND_UNKNOWN` |
| `FILE_ACTION_REMOVED` | `DELETE`, with `ISDIR` for a directory | `DELETE,KIND_UNKNOWN` |
| A read that returns zero bytes, or `ERROR_NOTIFY_ENUM_DIR` | `OVERFLOW|<root>` | `OVERFLOW|<root>` |

The macOS backend translates fswatch's flags, read with `--format=%f|%p`. FSEvents coalesces,
so one line carries every flag a path collected within the one-second latency, and it reports
both ends of a rename with one flag. The mapping follows lines measured on macOS 27 on APFS,
case-sensitive APFS, and exFAT.

| fswatch flag | Line |
|---|---|
| `Created` | `CREATE`, with `ISDIR` for a directory |
| `Updated` | `CLOSE_WRITE` |
| `Removed` | `DELETE`, with `ISDIR` for a directory |
| `Renamed` | `MOVED_TO` when the path exists, else `MOVED_FROM` |
| `Overflow`, or `PlatformSpecific` with no `IsFile`, `IsDir`, `IsSymLink`, or `Link`, which is FSEvents' must-scan and dropped signal | `OVERFLOW|<root>` on a watched root, else `CREATE,ISDIR|<folder>` |
| `PlatformSpecific` beside an item flag, from a clone on the copy and its source | Ignored, and the rest of the line is read |
| Only `OwnerModified`, `AttributeModified`, or `IsFile` | Dropped, as inotifywait never reports a chmod |

A flood of 3,000 new files in one folder on APFS printed `PlatformSpecific` on the folder, so
the folder is scanned rather than its root. A copy made with `cp -c`, as Finder copies on APFS,
printed `Created,IsFile,PlatformSpecific` on the new file. FSEvents follows folders created
after the start and has no watch limit, so the macOS backend, like the Linux one, is never
restarted to find new folders, and it needs no check of the inotify watch limit.

FSEvents names a path as the disk stores it: a link resolved, the stored case, and the stored
Unicode form, which is decomposed for a folder Finder created. A root typed composed in the
browser, in another case or through a link would match no line byte for byte. The backend
finds each line's root by its on-disk key, which folds case and composes to NFC, and writes the
root back as configured. The names below the root keep the disk's bytes, as the scan reads them.

On Linux `InotifyWaitProcess` asks for `q_overflow` and turns the `Q_OVERFLOW|` line, whose
path is empty, into `OVERFLOW|`.

## What the duty does with a line

1. It drops the app's own write probe, anything inside a library's `.trash`, and anything inside a trash or temp folder
   chosen in Settings that lies in a library.
2. It drops a path that the Tier A exclusions ignore, but for an NFO file under a library path that reads them, see [NFO_FILES.md](NFO_FILES.md#what-a-scan-reads). A line with `ISDIR` or `KIND_UNKNOWN`
   gets the directory question, `isIgnoredDirectory()`, and any other line the file
   question. A removed season folder on a share therefore survives an extension only-list.
3. `WatchEventMapper` maps the path to its title folder, `title_depth` levels below the
   watched root that owns it. A path outside every root is dropped. A file at title depth,
   such as a film saved straight into a movie library's root, is its own title path, and the
   Library Scan takes a target that is a file on disk as that one file. Mapping it to the
   folder holding it would walk the whole library for one film.
4. It drops a `CLOSE_WRITE,KIND_UNKNOWN` line whose path an earlier line under the same title
   folder named a file below, which the folder's look after a watch scan still holds. Windows
   reports a folder on a share as modified when a scan opens it after a file was added inside,
   and a share line carries no kind, so without this a new title folder made with its file in
   one step, or a season folder that took a new episode, was scanned a second time one quiet
   period after its first scan. The path is a folder, so its change reports nothing new, as a
   modified folder on a local disk reports nothing new and the backend drops it there. The duty
   never asks the disk for the kind, and a line no event showed to be a folder still scans.
5. `WatchDebouncer` arms the title folder's quiet period, `library.watch_debounce_seconds`,
   15 s by default. Each later change re-arms it.
6. When a folder's quiet period ends, the duty enqueues a [Library Scan](../site/content/manual/system-tasks/library-scan.md) with that folder as
   its only `target_paths` entry, `scan_gates` set to `scan`, and `trigger_source` set to
   `watch`. A folder a running task is writing waits until the task ends. A folder whose
   watched root does not answer `PathAnswerPoller` waits until it answers, and the poller is
   never asked about the folder itself. A folder is added to a waiting scan of the same kind
   rather than queueing a second one, as a row of the main database's table `scan_owed_folders`,
   which [TASK_ENGINE.md "One waiting scan of each kind"](TASK_ENGINE.md#one-waiting-scan-of-each-kind)
   describes. A folder of a library whose first scan has not started
   is dropped before either, so it queues nothing and joins nothing, as
   [LIBRARY_SCAN_CONTRACT.md "First scan"](LIBRARY_SCAN_CONTRACT.md#first-scan) describes.
7. The scan also names the files the folder's lines named, the latest
   `SettingsRegistry::WATCHER_SETTLE_PATHS_PER_FOLDER`, 64, in `watched_files`, as
   [A file replaced in place](#a-file-replaced-in-place) describes.

### A file replaced in place

A file replaced by one of the same size within the same modified second keeps its row's size
and time, so a scan's fast path takes it as unchanged. A watch scan reads the edge hash of each
file its lines named that kept them, through `FileChangeClassifier::classify()`'s
`$eventNamed`, and a hash that differs from the row's makes the file a new version, as a file
of another size is. A row with no edge hash is filled as before, because nothing tells it apart.

The job holds the files in its `watched_files` option. A launch that adds its folder to a waiting
scan adds its files to the job's, and a running scan that takes a waiting scan's folders takes its
files with them. An overflow or a storm names no file, so its root scan reads no edge hash. A plain
or a targeted scan reads none either, as rsync and most scanners do, and
`ScanConvergencePropertyTest` replaces files this way in its watch mode alone.

Three rules turn many folders into one scan of the root.

| Rule | When | What follows |
|---|---|---|
| Storm | More than `SettingsRegistry::WATCHER_STORM_THRESHOLD`, 25, folders are pending under one root | The pending folders are dropped and the root is debounced |
| Overflow | An `OVERFLOW` line names a root, or names no path | The pending folders under each such root are dropped, the root is debounced, and one verbose line names it. An overflow is not a warning, because the scan that follows recovers what was lost. |
| Pending root | A folder becomes pending under a root that is already pending | The folder folds into the root's scan and re-arms its quiet period |

The scan planner drops a target nested inside another, so a root scan never walks a title
twice.

### A running scan takes the queued folders

A scan waiting behind a running Library Scan waits for it, and a first scan of a large library
runs for most of a day. So a running scan that does what a plain scan does reads the folders the
waiting plain scan owes inside its own scope at the end of its media info pass, walks them in its
own process, and then ends the rows of `scan_owed_folders` it walked. A waiting scan left with no
folder ends completed, its line naming the running job, and one with a folder outside that scope
keeps only that folder and runs after. The folders the watcher, [Get Recent Changes from Managers and Servers](../site/content/manual/system-tasks/get-recent-changes-from-managers-and-servers.md),
and the triggers ask for wait in that one scan, so the running scan takes them all the same way.
A scan that carries the IDs a media server's change gave its folders is not taken in, because the
running scan has read its feeds already, and it runs after, fetching the titles by those IDs. A
person's scan and a scan of every library are left as they are. The look after a watch
scan still comes for a folder the running scan took, because the duty arms it when it
enqueues. [LIBRARY_SCAN_CONTRACT.md](LIBRARY_SCAN_CONTRACT.md) "A full scan takes in the
folders that changed while it ran" covers the walk.

### The look after a watch scan

Every watch scan, launched or absorbed into a queued one, is followed by a look at the files
whose lines led to it, so a file read mid-write is scanned again once it stops changing.
`WatchSettleCheck` holds the checks and `WatchDuty` reads the files.

- The look reads at most `SettingsRegistry::WATCHER_SETTLE_PATHS_PER_FOLDER`, 64, paths per
  folder, the latest ones. A storm or an overflow moves the folders' paths to the root.
- A look comes one look gap after the scan, where the gap is the quiet period with a floor of
  `SettingsRegistry::WATCHER_SETTLE_MIN_GAP_SECONDS`, 15 s.
- It opens each file and reads its size and modification time from the handle, because the
  Windows SMB client answers `stat()` on a growing file from a cache that can be a minute old.
  A file that refuses the open is read with `stat()`.
- A changed file is looked at again one gap later. A file unchanged since a look that found it
  changing scans its folder again, and that scan gets its own look. A look that finds nothing
  changed at first ends the check.
- The check after a rescan of settled files has a tail of
  `SettingsRegistry::WATCHER_SETTLE_TAIL_LOOKS`, 4, more looks, each one gap twice the last.
  With the 15 s gap its looks come 15, 45, 105, 225, and 465 s after the rescan. A write
  through Samba that resumes within that time is seen by the next look and is scanned again
  once it stops.
- A change in the tail returns the check to the ordinary gap, and the rescan that follows its
  settle gets a tail of its own. A storm or an overflow carries a folder's owed tail to the
  root.
- A new line on the folder ends its check, and the folder's next scan looks at its files. That
  scan's check has no tail.
- Before reading, the duty asks `PathAnswerPoller` about the watched root that owns the
  folder, never the folder itself. A silent root stops the look, which comes back after the
  check's current gap, keeps its place in a tail, and never ends a check or fires a scan. A root
  whose question ended only after an earlier pass stopped waiting stops the look the same way,
  because that end may be a stat that failed after 10.24 s on a share a Linux CIFS client has
  marked down, and reading the folder would wait as long again in the runner. A read slower than
  3 s stops the rest of the folder's list the same way.

Each of these writes a debug line: a look that found a change, a look that waits for a silent
share, a read slower than the patience, the scan that follows a settled file, and the end of a
tail whose files stayed unchanged.

On local NTFS, a Windows share and Linux the write's close raises a line, which ends the check
before it settles, so those hosts never reach a tail. A file that never changes again after its
rescan costs four more opens over about eight minutes.

## Which paths are watched

The duty never touches a library folder before `PathAnswerPoller` has heard it answer,
because a call on a share that stops answering would hold the runner, and scheduling with it.

- Presence is checked every 30 s, every 5 s while a path is silent, and at once when the
  backend ends.
- A path that has not answered for `SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS`, 3 s, after
  its child started is left out with one notice. The child has
  `SettingsRegistry::CHILD_START_SECONDS`, 30 s, to start, and a start that takes longer leaves
  no path out. A path left out is added back with one notice when it answers in time, and a
  path whose question ended only after an earlier pass stopped waiting keeps what the last check
  knew about it until a later question answers in time, for the reason the look above gives.
  The backend restarts over the paths that remain. On a Mac, the notice for a share or a
  protected folder adds that macOS may be asking on the Mac's screen, because a waiting privacy
  prompt is silent too, and that a share that is not answering looks the same.
- A path that answers but does not exist is left out with one warning. Under the service's
  built-in account a share reads as absent, so its paths are left out and the local ones are watched. On a Mac, a
  share's mount point that stays behind while the share unmounts counts as absent too, because
  `PathReachability::isEmptyMacMountPoint()` finds nothing mounted on it. Measured on macOS 27,
  it is a folder of mode 0111 owned by the account and group wheel that refuses a listing, for
  under 0.1 s, and a presence check that lands then called it a permissions problem.
- A path that comes back, because it exists again, the app can read it again, it answers
  again, or another filesystem is mounted on it, queues one watch scan of itself through
  `WatchDuty::scanWhatCameBack()`, added to the waiting scan like any other folder. A change made
  while it was away raised no line, so nothing else would scan it before the schedule.
- A path the app cannot read is left out with one warning, and added back when it can. On a
  Mac, a share or a protected folder that macOS has not allowed Tabularr to read gets the
  warning that names the Files & Folders switch, from `PathReachability::privacyAdvice()`.
  Turning the switch on needs no restart. Measured on macOS 27, the watcher added the share
  back 16 s later.
- A backend that fails to start, or ends within a minute, is started again after a backoff
  that doubles up to 15 min.
- `shutdown()` stops the backend when the runner recycles, and the successor watches again
  within its first pass.

### Linked folders

A folder a scan entered through a symbolic link or a junction is watched as an extra backend
root, because a recursive watch on the library reports nothing behind a link. A watch rooted at
the link's own path reports every change behind it in the link's spelling, on both backends.

- `WatchDuty` reads the links under its watched paths from `FollowedLinkRecord::linksUnder()`
  every 30 s and whenever the watched paths change. A link a scan records is watched within
  30 s of that scan.
- The backend receives the link roots after the watched paths. `WatchEventMapper` keeps the
  watched paths alone as targets, so an event below a link maps through its library with the
  library's title depth. An overflow that names a link root scans the folder the link maps to.
- The scope signature includes the link roots, so a new link restarts the backend once. The
  scope line names them, as "Watching 1 path and 1 linked folder".
- Each link root passes the presence check a watched path passes. A link whose target is gone
  or silent leaves the roots with one notice and rejoins with one info line, without a scan.
  A link whose target changes device or inode restarts the backend.
- The Linux watch count runs `find -H`, which follows a root that is a link and no link below a
  root, so the count includes each linked folder.
- A link created after the last scan reaches the watcher as a change in its parent folder, and
  the scan that change starts records it. Changes behind the new link before that are missed.
- The folder rename dialog moves a renamed link's row, and the rows of the links below it, with
  `FollowedLinkRecord::renameLink()`. A scan of the old name finds nothing on disk to walk, so
  without it the old row would stay until a scan of the library.

## The Linux backend

`InotifyWaitProcess` runs `inotifywait -m -r` with `--exclude` for the same paths the duty
drops, and the duty drops them again as the guarantee.

- `inotifywait -m -r` adds a watch for each folder created or moved in under a watched one,
  so the child runs until the scope changes and is never restarted to find new folders. A
  restart watches nothing until its watches are set up again, which took 5.7 s for 12,000
  folders read cold on Debian 13, and a change in that time is never reported.
- `inotifywait` writes its startup notices to standard error, and 4.26, which Arch Linux ships,
  also writes a line there for each new folder it adds a watch for. The duty logs these at debug,
  and every other line at warning.
- Each directory costs one watch from `fs.inotify.max_user_watches`, and one `inotifywait`
  that meets the limit watches nothing. So the duty fills the limit path by path, in the order
  the libraries list them, before it starts the child, and hands it only the paths that fit.
  `WatchLimitFill` decides, and a path that does not fit is skipped while a smaller one after
  it may still fit.
- Each path is counted with its linked folders in a `find` child, stopping just past the limit.
  A count is reused until the path's scope or the limit changes, and the limit is read on every
  pass, so a raised limit fits the path within half a minute and a scope change counts only
  the new paths.
- Every fill is written to `runtime.watch_scope_paths` through `WatchScopeRecord`, one row per
  path with its folder count, the limit, and its state: watched, limit reached, or off once it
  leaves the fill. `WatchLimitHealthCheck` reads it for an error on Settings → Status when a
  path is left out and a warning at 80% of the limit, with the commands from
  `WatchLimitAdvice`. The Libraries list's Watch column and the path dialog's folder count
  read it too.
- The kernel counts every watch the account holds, so a refusal can still come after a fill
  that fit. The duty then leaves out the last path it kept and fills again, and the paths it
  left out are tried again after the long backoff or when the limit changes.
- A change made on another machine to an NFS or SMB mount is not reported. A change made on
  this host to the mount is.

## The Windows backend

`DirectoryChangeWatch` keeps one overlapped read armed on each root with `bWatchSubtree`, so
folders created later are covered and no restart is needed. It reads through
`Kernel32DirectoryChanges`, the only class that binds `kernel32` for watching, through the
`DirectoryChangeBinding` interface.

- The backend never opens a root in the runner and never asks the filesystem for a path's
  kind, because `CreateFileW` on a silent share blocks for 33 s to 63 s and `is_dir()` for
  82 s. `ChildProcessDirectoryHandleOpener` opens every root in a short-lived PHP child,
  which duplicates each handle into the runner and prints one line per root. The runner
  adopts each handle in the pass its line arrives. The child prints a space once it has
  started, and has `SettingsRegistry::CHILD_START_SECONDS`, 30 s, to do so, then 10 s for each
  line. One that does not start in time fails the backend with one warning that names the
  start, not a root, because a PHP start under load passed 10 s on 2026-11-12.
- A root reads first with `ReadDirectoryChangesExW` and extended information, whose entries
  carry the kind, removed paths included. A root that refuses it, which every network share
  does, reads with `ReadDirectoryChangesW` and its lines carry `KIND_UNKNOWN`.
- Each read has a 64 KB buffer, the most a network path accepts.
- `WaitForMultipleObjects` waits on the first 64 roots. Later roots are polled without a wait
  every pass.
- A root longer than 259 characters is opened in the `\\?\` form, so it works with
  `LongPathsEnabled` at 0.
- The backend drops `.tmp`, `.trash`, the write probe, and names starting with `.::TMPNAME:`,
  the folder Samba creates and renames at once.
- A close cancels the read and closes the handle without waiting, because a wait for the
  canceled read blocked 17 s on a silent share. The read's buffer stays allocated until the
  read completes or the process exits.
- A root that fails to open, or whose read completes with an error, ends the backend with one
  line naming the root and the Windows error. Under the Windows service an access-denied share
  root names the service account and `install-service.ps1 -ServiceAccount`. Under Tabularr
  Desktop or a command line it gets `PathReachability::shareAccountAdvice()`'s sentence for
  that shape instead.

The service account must be able to open a share and read the runtime's `php.ini` under the
data root, or the opener child loads no FFI. NETWORK_STORAGE.md covers the account.

## What each filesystem reports

| Where the library is | What is reported |
|---|---|
| Linux, local disk | Every change |
| Linux, an NFS or SMB mount | Changes made on this host only |
| Windows, local NTFS | Every change. A copy reports at its start and once when it closes. |
| Windows, a share served by Windows | Every change, from the server or any client, within about 0.2 s. A copy reports at its start and at its close. |
| Windows, a share served by Samba | Every change made through SMB, from any client. A change a process makes on the server itself only when it is directly in the share's top folder. A write reports at its start and nothing at its close. |
| macOS, APFS or an exFAT disk | Every change made on this Mac |
| macOS, an NFS or SMB mount | Changes made on this Mac only |

A watch scan that lands while a file is still being written reads it as it is then. Where the
close reports itself, the scan after the close reads it again. Through Samba nothing follows
the close, so the duty looks at the file again after every watch scan, as "The look after a
watch scan" says, and scans the folder again once the file stops changing. A write that
pauses for more than about two look gaps can still end the look early and keep the size read
in the pause until the next scan. Keep a scheduled scan for every share.

On Windows a file its writer holds without read sharing, as Explorer and `Copy-Item` hold a
copy, cannot be read at all. The scan skips it with one verbose line, stores no media details,
and no unreadable verdict, and reads it at the next scan, which on local NTFS is the scan the
close sets off.

Changes made while the app is stopped are not replayed. The next scheduled scan finds them.

## What it costs

| Host | Measured |
|---|---|
| Windows, 10 roots on local NTFS, Samba, and a Windows share | 0.5 MB of private memory, 1.9 MB of working set, and 17 handles more than the same runner with monitoring off, and an opener child of about 250 ms at each backend start |
| Windows, 64 local roots | 2.05 MB of private memory |
| Linux | One `inotifywait` child, and one kernel watch per directory |
| macOS | One `fswatch` child, and one FSEvents stream over every root |

## Reasons that hold

- Watching adds no standing process. A PHP child holds about 70 MB of private memory on
  Windows for as long as it lives, so the Windows backend reads inside the background runner.
  A child that lives for one short operation, such as the root opener, is allowed.
- Windows reads `ReadDirectoryChangesW`, which reports local NTFS, a share served by Windows,
  and a share served by Samba, as "What each filesystem reports" lists, with no helper binary
  to build and ship.
- Linux keeps `inotifywait`, because the packages load FFI into the web server alone and the
  background runner is a `php-cli` process without it.
- Nothing in the runner opens a root or asks a path's kind, because a call on a silent share
  holds the runner for up to 82 s, and scheduling with it.
- A path of unknown kind is judged as a directory. A file a path glob would ignore then costs
  one scan that finds nothing, while judging a removed season folder as a file would lose it
  under an extension only-list.
- An overflow scans the root instead of warning, because the scan recovers what was lost.
- The config key stays `inotify_enabled`, because renaming it rewrites every install's
  config.json and changes nothing a person sees.

## Code

| Class | Role |
|---|---|
| [`WatchDuty`](../src/Library/Watch/WatchDuty.php) | Presence, the backend's lifecycle, the line rules, and the debounce |
| [`WatchBackend`](../src/Library/Watch/WatchBackend.php) | The seam every backend implements, with `watchesNewDirectories()` and `hasWatchLimit()` for the parts only inotify needs |
| [`WatchBackendFactory`](../src/Library/Watch/WatchBackendFactory.php) | The backend for this host |
| [`InotifyWaitProcess`](../src/Library/Watch/InotifyWaitProcess.php) | The Linux backend |
| [`FsWatchProcess`](../src/Library/Watch/FsWatchProcess.php) | The macOS backend |
| [`DirectoryChangeWatch`](../src/Library/Watch/DirectoryChangeWatch.php) | The Windows backend |
| [`Kernel32DirectoryChanges`](../src/Library/Watch/Kernel32DirectoryChanges.php) | The FFI binding, with `HANDLE` declared as `intptr_t` |
| [`ChildProcessDirectoryHandleOpener`](../src/Library/Watch/ChildProcessDirectoryHandleOpener.php) | The child that opens Windows roots |
| [`WatcherCapability`](../src/Library/Watch/WatcherCapability.php) | Whether this host can watch, and why not |
| [`WatchEventMapper`](../src/Library/Watch/WatchEventMapper.php) | A path to its title folder |
| [`WatchDebouncer`](../src/Library/Watch/WatchDebouncer.php) | The trailing quiet period |
| [`WatchSettleCheck`](../src/Library/Watch/WatchSettleCheck.php) | The looks after each watch scan, with [`WatchSettleOutcome`](../src/Library/Watch/WatchSettleOutcome.php) naming what one found |

`WatchDutyTest` fakes `inotifywait` through the namespace stand-ins in
`tests/Support/Watch/InotifyProcessBoundary.php`. `DirectoryChangeWatchTest` runs the Windows
backend on every host with `FakeDirectoryChangeBinding` and `FakeDirectoryHandleOpener`.
`Kernel32DirectoryChangesTest`, the opener's child case, and
`tests/Integration/Library/Watch/DirectoryChangeWatchTest.php` run the real binding and
skip on any host but Windows.
