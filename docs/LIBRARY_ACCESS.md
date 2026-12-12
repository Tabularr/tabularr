---
covers:
  - setting:library_read_only
  - setting:tasks_outside_libraries
  - src/Library/Access
  - src/Core/Files/WritePolicy.php
  - src/Library/Services/WorkFolderService.php
  - src/Config/Registry/LibraryRegistry.php
  - src/Config/Migration/LibraryReadOnlyMigration.php
  - src/Tasks/Cli/CliTaskRunner.php
  - tests/Unit/Tasks/TaskWritesFilesInventoryTest.php
---

# Library access

Library access decides whether the app may create, change, move, or delete the files in a
library, and a second setting decides whether a task may run on a folder outside every
library. Library access has two options, "Read and write" and "Read Only", and exists for the
user who wants the tables, the metadata, and the playback and none of the file changes.

## The two settings

| Where | Key | Scope |
|---|---|---|
| Settings, General, Safety, "Library Access" | `library_read_only` in config.json | The whole install |
| Settings, Libraries, a path's Access field | `read_only` on that path definition | One library path |

Both live in config.json, because both say how the app may treat the files on this
deployment rather than what somebody prefers to look at. `library_read_only` is read with
`Config::fileSettingBool()`, never `settingBool()`, which on a `store=file` key hands back
the registry default forever.

A new install is read only. An install that predates the key is read and write, stamped into
the document once by `LibraryReadOnlyMigration`, so an upgrade never stops a schedule that
has been renaming files every night.

## The decision order

`App\Library\Access\LibraryWriteAccess` is the only place that answers this, and every
layer asks it through the `App\Core\Files\WritePolicy` contract:

1. The path is inside one of the app's own directories: allowed. `AppDirectories` is the one
   list of those, and it is the data root's named subdirectories plus the configured log,
   database, backup, temp, and transcode directories.
2. The general setting is "Read Only": refused, `GlobalReadOnly`, "Library access is read
   only. Change it in Settings, General to allow file changes."
3. The path is under a library path whose own access is "Read Only": refused,
   `LibraryReadOnly`, naming that path.
4. The last write probe of that library path found it unwritable: refused,
   `LibraryNotWritable`, "The app cannot write to `<path>`: `<what the OS said>`. Fix the
   ownership and permissions, or mark this library read only in Settings, Libraries."
5. Otherwise: allowed.

`AppFileBoundary` answers before all five. A path that is one of the files deciding what the
install runs is refused, `AppFiles`, and no setting allows it: config.json, the tasks, scripts, and
tools folders, the rendered Caddyfile, the program folder, any folder that holds the data root, a
folder on PATH, a folder listed under `tools.trusted_folders`, and on Windows or under root the
system folders and the folders of installed programs. A path is compared by its spelling, where it
resolves and its device and inode, so a share, a junction, or a `subst` drive reaches none of them.
[SECURITY.md](SECURITY.md#the-script-task-master-switch) lists the checks. A folder the system
runs programs from at sign-in, such as a Startup folder or an `.ssh` folder, is refused the same
way, and a library there stays readable.
[SECURITY.md](SECURITY.md#folders-that-run-programs-at-sign-in) lists them.

The general setting wins, so a path's own access matters only while the install is "Read and
write". The path dialog says so under the field rather than disabling it, because the
path's choice is still stored and becomes live again the moment the install is writable.

The two library steps are in that order because one is a choice and the other is a fault. A
user who set a library to read only has nothing to fix, so a share that refuses writes is
never reported under it.

The trash directory is not an app directory. It holds the user's files, so read only must
not delete them on a retention timer and must not move more of the user's files into them.

## The fourth rule is measured, not chosen

Step 4 is the only rule in the list that nobody set. A share can be readable and not
writable, and `is_writable()` does not say so reliably: it answers from the mode bits, so it
says yes for an NFS export that squashes the app's uid, yes for a Windows folder whose ACL
denies the service account, and whatever the mount reports for an SMB share mounted read
only. So the app writes a small file into a library root, reads it back, deletes it, and
records what happened in `runtime.db`. It does this when a path is saved on Settings,
Libraries, and the path dialog reports the answer as you type.

Nothing else writes that file without a person asking. A scan, a settings import, and a backup
restore never do, because a file created in a library folder wakes every watcher on it, and a
watcher such as Plex Autoscan then queues a scan of the folder. An import and a restore
ask only whether each folder exists, through `LibraryPathPresence`, and still name the paths
this machine lacks.

No test file is written while the general setting is "Read Only", or into a library marked
read only, because the app writes nothing there. A save records only whether such a folder
exists, the path dialog gives no write answer, and the 10-minute recheck of a refused root
idles. Turning the general setting to "Read and write" writes and deletes a test file in each
writable library root once, as a save on Settings, Libraries does, so Status is current from that
moment. A watcher on a root sees the file, so one such as Plex Autoscan may queue a scan of each
library.

The step reads that record and never probes, because it runs on the request path and once
per item in a batch. A root with no record is allowed, and so is one whose probe was skipped
because the storage was not answering, because blocking a feature on a root nobody has
measured would make a fresh install refuse everything until its first scan.

A refused root also raises a Warning on Settings, Status naming the path and offering both
fixes. The row clears when a later save or the 10-minute recheck writes successfully, and it
clears at once when the user marks the library read only or sets the general setting to
"Read Only", because a library the user chose to leave alone is not a fault. A missing
folder is still reported whatever the access, because it is a fault either way.
[NETWORK_STORAGE.md](NETWORK_STORAGE.md) is where a user meets this.

## The three layers

Launch is not the only door. `bin/run.php --run <slug>` never sees `TaskHandler`, and a
scheduled run resolves its targets long after it launched.

1. The launch. `TaskHandler::launch()` refuses a writing task by name, before a job
   exists. A launch that names its files, by ID, path, or plan, is refused when any of them
   is under a read-only library, because a user who picked files should hear no rather than
   get a partial.
2. The loop. `AbstractBatchProcessor::processBatch()` skips a refused item before
   `processItem()` and before the claim, counts it, and the run's closing sentence says how
   many and why. A filter-driven run discovers its files after it started, so this is the
   only place that can see them. It judges the item's folder where it leads.
3. `FileTransfer`. Every media byte the app moves passes one check that cannot be routed
   around. `move()` and `rename()` ask about both ends, `copy()` about the destination
   alone, and `installNewVersion()` about all four of its paths before its first hop.
   `writeFile()`, `createDirectory()`, and the in-place writes ask about their path, and every
   staging copy asks about the `.tmp/` folder it goes into. Each asks
   `WritePolicy::placementVerdictFor()`, which judges the folder where it leads.

The loop exists because the launch cannot see every target: a scheduled run resolves its
files long after it launched. `FileTransfer` exists because a task can choose a destination
the loop never asked about, such as a copy from a writable library into a read-only one. One
authority with three doors stays complete only while new code has one obvious place to ask,
and `WritePolicy` is that place.

`FileRestoreService`, `TrashRetentionSweeper`, `TempDirectorySweeper`, and
`OrphanedOutputTempSweeper` write outside any task loop and ask the policy themselves.

## Files placed through a linked folder

A file placed in a folder, moved out of it, or removed from it changes the folder the link leads to.
A title folder inside a writable library may be a symbolic link or a junction into a Read Only library,
or out of every library and work folder. `WritePolicy::placementVerdictFor()` answers for such a path:

1. The path's own verdict, by the decision order above.
2. The deepest folder of the path that exists is resolved to where it lands. A folder that lands on its
   own spelling keeps that verdict, which is every folder without a link in it.
3. A landing inside an app directory, by its spelling or by where it lands, is allowed. One inside a
   library or work folder takes that library's verdict under its configured spelling, so a link into a
   Read Only library is refused `LibraryReadOnly`.
4. A landing outside every library is refused `OutsideLibraries` when the path's own spelling is inside a
   library, and keeps the path's verdict when it is not, as for a trash folder outside every library.
5. A folder whose landing the disk cannot name is refused, as [Edits in place](#edits-in-place) does.

The library whose root holds the path is asked first, because every path of a mapped drive lands
somewhere else than it is spelled. A disk mounted in a folder lands on its own spelling. A link on the
computer that serves a share is invisible to the share's clients, and the server follows it.

`FileTransfer` asks it of every path a placement names, and of the `.tmp/` folder each staging copy goes
into, because a `.tmp/` that is a link takes the copy where the link leads. The batch loop asks it of each
item, and Write NFO Files of each `tvshow.nfo` and `album.nfo`, so a refused item is skipped with the
sentence rather than failed.

## Edits in place

A tool that changes a file where it stands writes wherever the file's links lead. mkvpropedit
editing track properties and a cleaner rewriting a subtitle sidecar are two such tools. The three
layers judge the path the library holds, so every edit in place also passes
`HardLinkGuard::beforeInPlaceEdit()` just before it starts, which asks
`WritePolicy::inPlaceVerdictFor()`.

That check resolves the real path. It refuses the edit, `OutsideLibraries`, unless a library, a
work folder, or the temp or transcode directory holds the real path, and it then asks the
decision order about both names, so a link cannot reach into a read-only library either. The
real path of each library root and of those two directories counts too, so a folder configured
as a link still holds its files. The temp and transcode directories hold the copies a tool
edits. No other app directory, such as the databases, logs, backups, or runtime folder, takes an
edit in place, because each holds the app's own state.
A dry run that reaches the check is refused as well. A task whose dry run stops before the edit,
such as Remove Words from Track Titles, still reports the change, and its real run is refused.

On Windows the real path is the final path the system opens, which
[PATHS.md](PATHS.md#where-a-link-lands) "Where a link lands" defines. PHP's `realpath()` leaves a
junction to a volume name, and every junction on a share, as it is written, so its answer can
name the link instead of its target. An existing file whose final path Windows cannot name is
refused too. The library that holds the landing is found by the landing of its root, and its
access is then read under its configured spelling.

Two smaller writes follow the same rule. Reading a file's tracks sets a modified date that lies
in the future to now only when `inPlaceVerdictFor()` allows it, because `touch()` reaches the
file a link names. Embed Subtitles never writes into the subtitles it embeds: an empty SRT
embeds from placeholder cues in the app's temp directory, and a failed embed deletes only the
temps the embedder made.

A move, a rename, or an installed new version changes the link itself and leaves its target
alone, so those keep the checks above, which judge the folder the link stands in. The trash keeps a
replaced link as a link.

## The declaration

`#[Task(writesFiles: …)]` is required and has no default. It is true when the task can
create, change, move, or delete a file that is not inside an app directory, whatever the file
concurrency classification says. `mutatesFiles` cannot carry this meaning: it is the
per-file concurrency classification and is false for [Copy Files](../site/content/manual/manage-tasks/copy-files.md), [Extract Audio](../site/content/manual/audio-tasks/extract-audio.md), [Extract Video](../site/content/manual/convert-tasks/extract-video.md),
[Extract Subtitles](../site/content/manual/subtitle-tasks/extract-subtitles.md) and Create MediaInfo Files, all of which write beside the user's media.
`TaskWritesFilesInventoryTest` refuses a task that leaves it out.

## What the user sees

Nothing is hidden. A disabled menu item, task tile, or button stays where it was and carries
the reason as its tooltip, in the shape a deleted file already used.

- Both settings sit in the Safety section that heads Settings, General, drawn apart in the
  `card--accent` card with no status tone, because the normal state is not a warning. Each is
  a `SettingsChoice`, a large two-choice control with a sentence under it that states the
  chosen effect and follows the choice before it is saved.
- The topbar carries a lock while the install is read only, linking to
  `/settings/general?setting=library_read_only#safety`. It is not a health row, because a
  chosen state is not a fault and a warning that never clears teaches the reader to ignore
  the list.
- A control the general setting turned off says so where the user meets it and links to the
  switch. `LibraryAccessLink` draws the notice in a view and `app/library-access` in a
  script, and both build the same address. A toast that reports the refusal gets the
  *Open Library Access* button without its caller asking, and a menu ends with the same
  link. A library's own read only links nowhere, because it is set on Settings, Libraries.
- `<body data-library-read-only>` publishes the install's answer once per request, and a row
  under a read-only library carries `data-read-only="1"`. A row under a library the app
  cannot write carries `data-not-writable="1"` beside it, so the reason reads "Tabularr
  cannot write to this library" rather than the chosen one. `app/library-access` is the one
  reader of all three.
- Settings, Libraries marks a path beside its text: a lock for a path set to read only, and a
  warning for one the last write test was refused, with the operating system's own words in its
  tooltip. No path has a warning while the install is read only, and the top bar's lock stands for
  every path. A folder the app cannot open is named above the list, with the reason.
- The context menus disable what would change the selected files, and leave reading, copying
  a name, and copying into another folder alone. A copy out of a read-only library into a
  writable one is allowed all the way down, and taking it away would take away what a
  read-only library is for.
- The task picker disables a writing task's tile, the dashboard disables Retry on a writing
  job, a schedule of a writing task says it will not run, and an import into a read-only
  destination is refused before anything is previewed.
- A run that skipped every file because Tabularr may not write to it says so in its closing
  sentence and its Events row, followed by the reason the files report, such as the Library
  Access setting, a library set to read only, or a library folder Tabularr cannot write to with
  the operating system's own words, because the setting alone would send a person after the wrong
  fix. Files that report several reasons send the reader to each file's row in the run.

## Tasks outside libraries

A task can run on a folder outside every library once the user allows it. The folder becomes
a work folder, a library entry the app creates with its own kind, so its files have an
identity and the task monitor, file reports, staged output, and restore all work. Everything
that treats a library as part of the collection leaves a work folder out.

| Door | Allowed by |
|---|---|
| The browser, the external API, and webhook triggers | `tasks_outside_libraries`, "Tasks Outside Libraries" in the Safety section of Settings, General, in config.json and off by default |
| `bin/run.php` | `--outside-library` on that run, `CliTaskRunner::OUTSIDE_LIBRARY_FLAG`, which ignores the setting |

The setting governs creating a work folder. A work folder that exists keeps its tasks and its
staged Accept while the setting is Refused, until the user removes it. The setting records
intent rather than drawing a security boundary, because the library path field already
accepts any path. It keeps an API token or a webhook from reaching outside the libraries on an
install that never asked for it. The CLI flag guards against a mistyped path, because a shell
user already has everything the process can do.

### The rules

1. A file is registered only under a library or a work folder. An empty title path is refused
   wherever identity is resolved, because every file outside every library would otherwise
   join the one title whose path is empty.
2. A target outside every library and every work folder is refused at every door unless the
   setting or the flag allows it and `TaskTargetRefusalList` passes it.
3. An allowed target becomes a work folder before the job exists. `WorkFolderService`
   answers `foldersToCreate()` while the launch can still refuse and calls `create()` once
   nothing will, so a refused launch leaves no work folder behind. A dry run creates one too,
   because every job file needs a `media_file_id`. While a removal of libraries is held, none is
   created or removed, as [LIBRARY_BULK_DELETION_GUARD.md](LIBRARY_BULK_DELETION_GUARD.md#while-a-removal-is-held) says.
4. A work folder is never scanned on a schedule, watched, write-probed, matched against
   Sonarr, Radarr, Lidarr, Plex, Jellyfin, or Emby, or refreshed on a media server, and its
   disappearance raises no health row.
5. Its files are hidden from the media table, the tree, path navigation, filter vocabularies,
   and library statistics. `/media?work_folder_id=<id>` shows one work folder's files, and a
   task's results show every file the task produced.
6. Read only still wins, so "Library access: Read only" refuses a writing task in a work
   folder.
7. Removing a work folder on Settings, Libraries queues Purge Scanned Data, which purges its
   rows through `LibraryDataPurger::purgeByPath()`, the user-confirmed purge
   [MEDIA_IDENTITY.md](MEDIA_IDENTITY.md) allows, and removes the work folder once the purge
   succeeds. Removing a library only soft-deletes its files, and that is the one difference
   between the two.

### The entry

A work folder is an entry in config.json's `libraries` list with `"kind": "work_folder"`, and
the `libraries` table carries the same `kind`. It lives in config.json because
`TitlePathResolver`, `MediaItemIdentityResolver`, `TrashFileMover`, and `LibraryWriteAccess`
read `LibraryRegistry`, and because the config sync soft-deletes every table row config.json
does not name.

| Field | Value |
|---|---|
| `name` | The folder name, and the `id` derives from it |
| `paths` | One path, the folder the task was pointed at, or a file target's parent |
| `media_type` | `unknown`, so no episode, track, or Servarr reading applies |
| `title_depth` | 1, so a subfolder is a title and a loose file is its own |
| `inotify_enabled` | false |

`LibraryRegistry::getLibraries()` returns libraries only, `getWorkFolders()` the work folders
and `getLibrariesAndWorkFolders()` both, for the identity readers. The default leaves work
folders out, so a reader that was missed treats a work folder as outside every library, and
rule 1 skips the file rather than misfiling it. `saveLibraries()` keeps the work folders the
libraries form did not submit.

| Nesting | Rule |
|---|---|
| Target inside a library | Not a work folder. The library owns it. |
| Target inside a work folder | That work folder is reused. |
| Target containing a work folder or a library | Refused, naming it |
| A library saved inside or around a work folder | Refused, because the work folder's title paths were measured from another root |

### The refusal list

`TaskTargetRefusalList` refuses these whatever the setting or the flag says. It compares paths
without touching the disk, case-folded on every host, so an error refuses rather than allows.

| Target | Why |
|---|---|
| A filesystem root, `/` or a drive root | A walk of the whole disk |
| The operating system's directories, such as the Windows directory, Program Files, `/etc`, `/usr`, `/boot`, `/proc`, `/sys`, and `/dev` | The service account may have more rights than the user |
| Every directory in `AppDirectories` | A task there rewrites the app's own files |
| The trash directory | It holds the user's files under the app's custody |

## What read only does not stop

Scanning, metadata enrichment, mediainfo, playback and previews, title tags, database
purges, settings writes, and the pushes to Sonarr, Radarr, Lidarr, Plex, Jellyfin, and Emby.
Metadata is not a file. Those keep their own gates.

The app also keeps writing inside its own directories: logs, databases, backups, the temp
directory, and the transcode directory. Read only is about the user's files.

## See also

- [TASK_ENGINE.md](TASK_ENGINE.md) for the declaration beside a task's other metadata.
- [FILE_TRANSFER.md](FILE_TRANSFER.md) for the byte mover the last layer lives in.
- [NETWORK_STORAGE.md](NETWORK_STORAGE.md) for the read-only share, which is where most
  users meet this first.
