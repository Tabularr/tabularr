---
covers:
  - setting:ui.path_display
  - src/Core/Files/DiskOps.php
  - task:f728f9a2
  - src/Core/Utils/PathNormalizer.php
  - src/Config/LibraryPathSpelling.php
  - src/Library/Files/MediaFileLifecycleRepository.php
  - src/Config/Model/PathMapper.php
  - src/Config/Loading/ConfigNormalizer.php
  - src/Connections/Registry/ConnectionPathMappingStore.php
  - src/Config/Model/MountMap.php
  - src/Config/Model/ClientFilesystem.php
  - src/Core/Utils/MountMapResolver.php
  - src/Web/Presenters/PathDisplay.php
  - src/Web/Api/CallerPathTranslator.php
  - web/assets/js/app/client-paths.js
  - src/Library/Libraries/Location
  - src/Web/Controllers/MediaLocationController.php
  - src/Core/Utils/NulByteSweep.php
  - src/Core/Http/InputNulByteRefusals.php
---

# Paths

The database stores every path in one form, forward slashes and the casing the library
configured, and every comparison, scope, and display starts from that form. Three tables
translate it: connection path mappings for what a service reports, the client mount map for
what a person reads or pastes, and a token's own rules for what an API caller sends. Change
Media Location rewrites the stored form in place when the files are reached by a new path.
This document is the reference for each.

## The stored form

`PathNormalizer::normalize()` is the one canonical form. It turns backslashes into forward
slashes on Windows, and anywhere for a path Windows roots, such as `C:\…` or `\\nas\media`,
drops a trailing slash, and keeps case. On Linux and macOS it keeps every other backslash,
because there a backslash is a legal character in a name, so `Back\Slash Show (2021)` stays one
folder. `segments()`, `baseName()`, and `holdsASeparator()` follow the same host rule, and
`holdsASeparator()` is what a rename or a new folder asks about a name a person typed. It never
trims, because a name may begin or end with a space, and a trimmed path names a file that does
not exist.

The host rule is about paths of this machine's disk. Text from elsewhere is read by where it comes
from:

- A whole path of another program on Windows starts with a drive or a share, so `toUnix()` turns its
  backslashes on every host, before `PathMapper` maps it.
- A path another program gives relative to a folder has no drive. `ServarrFilesClient` turns the
  backslashes of a file's `relativePath` when `ServarrContext::usesWindowsPaths()` says that Sonarr
  or Radarr runs on Windows, and `SeriesTextRepository::seriesOfFile()` turns those of the file a
  Plex server names when the path holds no slash, which a path from Linux or macOS always does.
- The name in a whole path of another program, such as the path a media server gives a file, is
  `serviceBaseName()`, which reads the path by its own start on every host.
- A URL Base is part of a web address, so `ConfigNormalizer::normalizeBaseUrlPath()` reads a
  backslash in it as a slash on every host.
- The browser asks `holdsASeparator()` of `app/rename-edits` about a typed name, which reads the
  host from `data-server-windows` and so answers as the server does. `pathBaseName()` and
  `pathSegments()` of `app/client-paths` split a path as `toUnix()` does on that host, and every
  name the browser cuts out of a path goes through them.

- `MediaFileLifecycleRepository::insertMediaFile()` and `replaceProcessedFile()` are the only
  statements that put a path into `media_files.file_path`, and both normalize it. A rename
  inserts a new row, so no statement sets `file_path` on an existing row except the location
  move below.
- `PathNormalizer::prefixRange()` builds every under-this-folder query as a half-open range on
  the `file_path` b-tree. A `LIKE` scope cannot use the index, because the column is `BINARY`,
  and measured about 23 ms a statement against 0.17 ms for the range on 138k rows.
- PHP on Windows accepts `/` in every filesystem call, a `//host/share` root included, so the
  stored form is passed to the filesystem as it is.

Native separators appear only in display, through `PathNormalizer::forDisplay()`. The path's
own root decides: a drive-rooted or backslash UNC path shows `\`, and every other path is left
alone, because `\` is a legal character in a POSIX name. A `//` path is the one case the host
decides: a Tabularr that runs on Windows stores a share entered as `\\nas\media` as `//nas/media`, so
it shows that path as `\\nas\media`, while on Linux and a Mac a `//` path is a path of its own and
keeps its slashes. The page publishes the host as `data-server-windows`, so `forDisplay()` of
`app/client-paths` decides as the server does. A message that names a library path,
such as a failed library save, a missing folder, or two library paths that overlap, spells it as
the Libraries page shows it, through `PathDisplay` in `App\Web`, which also follows Show Paths As.
A message written below the web layer cannot reach `PathDisplay`, so it keeps each path apart from
its words in a `PathMessage` that it carries on its `Result` with `withPathMessage()`, and the
answer spells each path through `ReaderMessage::of($result, $pathDisplay->display(...))`. The
message's own text, which the log reads, spells each path with `forDisplay()`.
`LibraryPathOverlap` owns the sentence that refuses two overlapping library paths, which says
which path holds which.

### Casing

`LibraryPathSpelling` decides the casing a scan stores: the configured casing down to the
library root, and the filesystem's casing below it. A path pasted from Explorer as
`\\VBOXSVR\Z_DRIVE\...` under a library configured `//Vboxsvr/z_drive/...` is respelled to the
configured root, so a scoped scan finds the rows already stored rather than inserting every
file again. A path reached through a link keeps the link's spelling unless a library owns the
target. `PathNormalizer::resolveReal()` never lets `realpath()` re-case a path, because
re-casing an install that has rows makes the scan see its whole library as unknown files.

A task run names its folders in the stored spelling first, before it walks them or reads the
library database, through `LibraryPathSpelling::storedFolder()`. Each component below the root
takes the entry its parent holds under that name, matched in any case on Windows and macOS and in
any Unicode form on macOS, so a folder typed another way lists the rows a walk of it finds. On
Linux a component whose parent holds no entry of its exact spelling takes the one entry that
matches it apart from letter case, because an ext4 casefold folder, a CIFS share, and an NTFS disk
mounted there find a folder in any case, and a walk of the typed spelling would give each file a
path no row holds. Two entries that match apart from case leave the spelling as typed.

### Names that are not UTF-8

A file name on Linux can hold any bytes, and one copied from an old system often holds Latin-1. The
stored path keeps them, and every task works on those bytes. The rules:

| Where the name goes | What happens |
|---|---|
| A JSON column, a file of the app's own, or a message to its own child | `Json::encodeStored()` keeps the bytes, and `json_each()` reads them in SQL. The child that asks a share gets each path in base64 |
| A page, an API answer, a live update, a notification, a CSV file, a downloaded file's name | Each byte is U+FFFD, through `ViewEscape::escape()`, `Json::encodeDisplayValue()`, or `VisibleText::validUtf8()` |
| A log line, an Events row, and the support export's logs | Each byte is its escape, such as `\xe9`, so the line still says which file it is |
| A path a page or the grid sends back | Empty, through `ViewEscape::path()` or `MediaGridRows`, so a request names no other file |
| A folder in Tree view | Its row ID is the path as a URL encodes it, which `MediaGridRows::listedPath()` reads to list the folder. Nothing else reads it, so a folder action that posts it is refused as outside every library |
| A Script target's `TABULARR_FILE_PATH` and `TABULARR_TITLE_PATH` | Left out when the envelope's path holds U+FFFD |

A file is selected by its ID, so every task, the rename dialog, Move to Trash, Restore, and Staged
Files work on such a file. An action on a folder, such as Rename Folder or Scan Folder, names it by
its path, so the pages offer none for a folder whose path is not UTF-8. Its files can be moved, and
a URL that encodes the bytes, such as `/media?path=/media/Am%E9lie`, opens it.

Bulk Rename counts such a byte as one character and keeps it, through `InvalidUtf8::hold()`. A name
submitted as it was shown leaves the file as it is. mediainfo opens no such file, so ffprobe supplies
its record. A path range uses `PathNormalizer::prefixRange()`, because the byte FF sorts after
every bound made of UTF-8 text.

### Names with a NUL byte

No filesystem allows a NUL byte in a name, so a path that holds one names no file. PHP throws a
`ValueError` for such a path, `realpath()`, `fopen()`, and `clearstatcache()` on every version and
`is_file()`, `stat()`, and the other stat calls since PHP 8.6, so such a path never reaches the disk.
`PathNormalizer::holdsNulByte()` is the one check, and `PathNormalizer::refuseNulByte()` turns it into
a failed Result at Warning that names where the path came from and shows the byte as `\0`.

Tabularr refuses such a path where it takes a path or a file name in from outside, and never where
it reads a stored one, so neither database holds one and no read of a stored path checks for it.
`NulByteSweep::of()` leaves out every text with the byte in a value taken in, a list keeping its
order and a map losing the key with it, and gives one refusal for each, which names where in the
value the text was, as `files[0][path]`. A reader then treats the text as not sent, so one bad path
is logged and skipped, and the rest of the request, the import, or the sync goes on.

| Where a path comes in | What happens |
|---|---|
| A request's query, form, JSON body, or route | `Request` and `RequestBody` leave the text out where the request is taken in, so the raw readers, such as `getBodyParams()` and `getInputParam()`, never see it either. `InputNulByteRefusals` holds each refusal, and the web kernel logs them at the end of the request under its log ID. A form or a JSON body is walked only when its bytes hold `%00` or `\u0000`, because a posted selection can carry the IDs of a whole library |
| JSON inside a request field, which is every Import from File: tag sets, presets, the tracks builder, task presets, and a settings file, the encrypted part of one included | `RequestJson` leaves the text out of what it decodes, as the request's own fields are, because JSON writes the byte as `\u0000`, which the request's sweep does not see. A caller that refuses the byte itself with a reason of its own passes `keepNulBytes: true`, as `RenameEditList` does for an edit whose insert holds one, because a field left out takes its default and would change what the value means, and `InputNulByteIntakeTest` lists every such caller |
| A trigger, a webhook, or a call to `/api/v1` | A request like any other, through the two rows above |
| `config.json` | `ConfigDocumentLoader` refuses the whole file as one it cannot read and names the setting, as for a file that is not JSON, because a setting left out takes its default, and a default database folder opens another database |
| A command line's `--option` | A command line cannot carry the byte, but its JSON can, so `TaskOptionArgParser` leaves out an option whose value holds one once read, whatever its shape, and the task runner logs the refusal |
| The answer of the online presets website | `OnlinePresetClient` leaves the text out, and the request that asked logs the refusal |
| A library scan's walk, the folder watcher, and a file's MediaInfo | The system names no file with the byte, and an NFO's XML cannot hold one, so nothing is checked |
| A database restore, from Settings → Backups, the recovery at startup, or an older version's restore offer | `BackupStaging::contentRefusal()` refuses the whole backup before it is swapped in, at Warning, and names each column that holds such a path and how many, because a restore cannot leave one row out. It reads every column of tabularr.db that `BackupStaging::nulByteColumns()` lists as holding a path or a file name as bytes, and the JSON columns that hold paths, the settings snapshot whose libraries a restore writes into config.json, and the settings for `\u0000`. `RestoreNulByteColumnsTest` fails on a path column of the current schema that the read leaves out |
| A connection's answer, through `PathMapper` | `localCandidatesOf()` refuses it, `toLocalCandidates()` answers an empty list, and `toLocal()` answers null. The Servarr file sync and the media server file writer log the refusal and leave the file out. Every other mapper Tabularr builds for a connection gets `withRefusalLog()` where it is built, so `toLocalCandidates()` and `toLocal()` log each refused path once at Warning, and `PathMapperRefusalLogTest` fails on a new mapper that maps a remote path without one |

`InputNulByteIntakeTest` fails on code that reads PHP's request input around `Request` and on a
listed intake that stops checking, and CODING_STANDARDS "A NUL byte is refused where a path comes
in" holds the rule for a new intake. A stored row from before these checks, or from a database
edited by hand, still meets the guards below.

| Where a stored path is read | What happens |
|---|---|
| A stored row asked about through `UnreachableRootGuard` | It gets a missing path's answer, false, and the refusal is logged once for each path |
| A stored path that the player, streaming, or a download opens | `PlayableFileLocator` and `DownloadFileLocator` refuse it as not on disk before the disk is asked, and log the refusal, so no later log line carries the raw byte |
| `DiskOps`, in a request or in the child that asks a share | Every question about it answers false |
| `realpathAnyLength()`, `resolveReal()`, and `landingPath()` | False, as for a path that is not on disk |
| A request's typed string read, from a request built in code | Read as not sent, as `Request` reads any text with a NUL byte |

### Comparison keys

The stored form compares byte for byte, which is right for a natural key. Questions about the
same file use a key, and no key is ever stored, because the case-fold is lossy.

Two folders whose names differ only in capital letters are two folders, and every list shows both.
The folder view's grouping index folds ASCII letters, so `FolderGroupQueryBuilder` counts the exact
names in each of its groups and reads the folders of a group with more than one.

| Key | Folds case | Use |
|---|---|---|
| `normalize()` | Never | Storage and the natural keys |
| `onDiskKey()` | On a Windows or macOS host | Whether two paths are one file on this machine, as the host usually compares names |
| `remoteMatchKey()` | Always, after composing to NFC | Matching a path a service reports, where a false match only defers a file |
| `servicePathKey()` | When the path is a Windows path, after composing to NFC | Comparing paths the way the reporting service's filesystem does |

The fold is `UnicodeLower::lower()`, because NTFS folds accented letters too. It does not always
keep the length, so prefix arithmetic measures offsets on the unfolded strings. A name that is not
UTF-8 folds its ASCII letters alone and keeps its other bytes, because `mb_strtolower()` reads each
of them as `?` and two files would compare as one.

On macOS `onDiskKey()` also composes the path to NFC before the fold. APFS and HFS+ name one
file by its decomposed and its composed spelling, and Finder writes the decomposed one, so a
name typed in a form and the same name read from a listing are one file there.

A folder can compare names otherwise than its host: an NFS share, a folder Windows was told to
compare exactly, a case-sensitive APFS volume. `SameFileOnDisk::isOne()` asks the disk where being
wrong loses work, which is a launch that joins another and the locks that keep two runs off one file.
Two paths with one key and two spellings are one file when their device and inode are equal, and two
when they differ or when only one of them is there. Names spelled the same and names with different
keys cost no read. A disk that gives no answer, a filesystem that numbers no files, and one that
numbers them afresh each time leave them one file. `UnreachableRootGuard` asks, so a silent share
holds nothing up. Every other use of `onDiskKey()` reads two names in such a folder as one.

`remoteMatchKey()` and `servicePathKey()` compose to NFC on every host. A service builds a
series folder from its title, which is composed, while the disk may hold the folder Finder
made, decomposed. Sonarr 4.0.20 on macOS 27 reported `Pokémon Concierge` composed for such a
folder, and the title matched nothing until the keys composed. A title then finds its files
through `TitleFileSpellings`, which composes as well.

Linux and Windows keep the two forms as two folders. A copy from a Mac in decomposed form can sit
beside the composed folder Sonarr makes for new episodes, and both match the series under the
composed keys. `ServarrTitlePath::otherSpellingsOf()` names the service's own spelling when a
title matches only in another, and a title that stands there keeps the item: the sync leaves the
other title unmatched, and `ServarrTitleRemovalProcessor` refuses to remove the series from the
copy.

### Where a link lands

A check that asks where a path leads reads `PathNormalizer::landingPath()`, or
`UnreachableRootGuard::landingPath()` for a request, and resolves the root it compares against
the same way. A path whose landing cannot be named fails the check.

| Host | Answer |
|---|---|
| Linux and macOS | `realpath()`, through `realpathAnyLength()` |
| Windows | The final path Windows opens, through `DiskOps::finalPath()` |

On Windows `realpath()` leaves a junction to a volume name, `\\?\Volume{...}\`, and every
junction on a share as written, so it can name the link instead of its target. `readlink()`
answers the final path for a path that is not itself a symbolic link, with every link in its
folders resolved. For a symbolic link it answers only the link's own target, one hop, and a
target spelled through a volume name comes back raw. `finalPath()` therefore asks again until the
path names itself, and stops after 63 links. A volume that has no drive letter or folder to name
it has no final path, so a link to one fails the check.

The final path names a mapped or substituted drive by what lies behind it, such as
`\\server\share` for a mapped drive. A check that then needs the library's own access finds it
by the configured spelling of the root that holds the landing.

The checks are the in-place edit check, the library containment of the folder picker and a copy,
move, import, or upload destination, the desktop opener's file type, NFO links, served files and staged
outputs, the app file boundary, the hand-filled folders, the trash, the log viewer, and the
upgrade cleanup. The scan's walk and the stored spelling keep `realpath()`, because they decide
where a file is indexed and a final path would respell a mapped drive's rows.

## Connection path mappings

A service in a container or on another machine reports paths as it sees them. Each connection
carries `path_mappings`, a list of `{remote, local}` prefix pairs under its own key in
config.json, and `PathMapper` applies them.

- The longest remote prefix wins.
- A remote prefix with a drive letter or a UNC share matches in any case, and any other remote
  prefix matches byte for byte.
- One remote prefix may have several local prefixes, for a tree this machine reaches by more
  than one route. `toLocal()` gives the first, and a question such as whether the app indexed a
  file uses `toLocalCandidates()` and accepts any of them.
- With no rules the mapper is the identity.
- A remote path that holds a NUL byte maps to no local path, as "Names with a NUL byte" says.
- A type with a fixed internet base URL, such as TMDB, reports no paths, so the normalizer
  keeps no rules for it and its row offers no Path Mappings dialog.

`ConfigNormalizer::normalizePathMappings()` canonicalizes the rules once: trimmed, forward
slashes, repeated separators collapsed, the trailing one dropped, and a leading `//` kept as a
UNC root. Duplicates are found after that, case-sensitively, because a remote path is often on
a Linux machine where two spellings are two folders.

A request that names a folder to a media server sends a drive-letter or UNC path with
backslashes, through `PathNormalizer::spelledForService()`, and any other path as the mapper gives
it, because a server on Windows matches a folder only in its own spelling. Emby for Windows 4.10.3.0
took `//nas/media/Shows/Show` for no folder it holds and scanned its whole library instead.

`ConnectionPathMappingStore` reads and writes the rules by the connection's key, never by the
integer ID of its `connections` row, which a new database can reassign. The rules are kept in the
connection's `settings_json`, and its write changes one connection's `path_mappings` in one
statement, `ConnectionRepository::replacePathMappings()`, so a save from another tab is never
reverted. The copy of the libraries and the connections is written after it. The Path Mappings dialog and its
Test Mappings report are described in [NETWORK_STORAGE.md](NETWORK_STORAGE.md).

## The client mount map

The client mount map, `path_mappings.client_mounts` in config.json, pairs a root as the
browsing machine sees it with the server path, such as `Z:` with `/srv/library/media`.
`ClientFilesystem` states that machine's filesystem, `windows` or `posix`, which decides root
syntax, case matching, and the separators shown. It is edited in Settings, Media Table, Client
Path Translation. `MountMap` is the validated value and `MountMapResolver` the service.

| Direction | Method | Use |
|---|---|---|
| Client to server | `mapClientToServer()`, and `resolveForMatch()` with normalization | A path a person pastes into a search, a path scan, or a dialog |
| Server to client | `mapServerToClient()` | A path shown in client form |

`ui.path_display`, labeled Show Paths As, picks Server Paths or Client Paths. `PathDisplay` is
the one authority for which form a person reads, and a view reaches it through `$showPath`
from `partials/_path-display.php`. `client-paths.js` mirrors it for the paths the browser builds. The translation
reaches visible text and tooltips alone. A `data-*` attribute, a form value, an `hx-vals`
payload, SQL, a sort key, and a filter term all stay in server form, because a translated value
that reaches a file operation targets the wrong path. A path on the app's own host, such as the
log folder, is never mount-translated, and a view renders it with `$showHostPath`.

A context menu's Copy submenu puts the server-form path rows among the name rows, with no
heading. The client-form rows, offered while client mounts are set, follow under a heading that
`clientPathHeading()` in `client-paths.js` gives: Client, the word Client Path Translation
uses, and the browser's system from its own platform, as "Client (Windows)". A browser the
platform does not name reads "Client" alone.

`forClientOs()` in `client-paths.js` gives the desktop window a path to open, drag, or copy, and
applies the mounts. The Linux window skips them, because it runs on the server's machine and
the mounts describe another computer. [DESKTOP.md](DESKTOP.md) "Open, Open With and reveal"
covers it.

## API callers

`CallerPathTranslator` converts the paths a token caller sends. The token's own rules run first,
because the path dialect belongs to the speaker, and the client mount map runs second. Paths in
an answer go back through both in reverse. A path no rule covers passes through unchanged.
A notification a webhook target receives carries its paths the same way, through the target's
own rules in place of a token's, and a Script target reads the server's paths.
[API.md](API.md) states the contract.

## Change Media Location

`AppFileBoundary::folderRefusal()` refuses a new location over the app's own files, as it does a
library path, so a move cannot put a library where a file task could change what the app runs.

[Change Media Location](../site/content/manual/system-tasks/change-media-location.md) rewrites every stored path under one prefix to another, for a library
whose files are reached by a new path, or a database copied to a machine that mounts the same
tree elsewhere. The rows, their IDs, and the side tables keyed by `media_file_id` stay, so no
file is hashed, read by mediainfo, or matched again.

It is the one place a stored `file_path` changes without a new row. A rename happened to the
file and earns a new row and an event. A location change happened to the mount, and every file
under it is the same file.

### The two entry points

| Entry point | Prefix pair |
|---|---|
| The Change Media Location dialog in Settings, Libraries | Suggests the deepest folder all library paths share as the old location, and takes the new one from the user |
| Saving a changed path in the library path modal | Asks whether the files moved, and if so uses the old and new path |

Both open on the same preview and launch the same system task. The task records the prefix
pair in its plan, so the Tasks page shows what moved.

### What moves

`MediaLocationMoveRepository` selects rows with `prefixRange()`, so a sibling such as
`/srv/library/media2` never matches `/srv/library/media`.

| Store | Action |
|---|---|
| `media_files.file_path`, `media_titles.title_path`, `plexmatch_files.folder_path`, `media_file_shortened_names.file_path`, `media_file_trash_entries.trashed_path`, the `task_trash_copies` paths and library root, `library_paths.path`, `staged_outputs.source_path` | Rewritten |
| `runtime.mediamanager_artist_folders` and `runtime.cache_mkvmerge_entries` | Rewritten after clearing any row already under the new prefix |
| Schedules, task presets, UI presets, staged outputs, tag definitions, tag groups, and tag sync filters | Path values inside their JSON rewritten |
| Library paths and work folders | Rewritten in `library_paths` |
| The folders in `global_config` | Rewritten in config.json |
| App settings that name a path, and the targets, options, and plan of queued jobs | Rewritten, because they decide what runs next |
| `runtime.directory_write_probes` under the old prefix | Deleted, because the new mount answers for itself |
| Jobs that ran or are running, their file lists, files and logs, events, and `media_file_events` | Left, because they record where something happened |

Each title whose folder the rewrite moves gets a Title History row from its trigger, and `rewrite()`
names the run on that row, the move's own run or, for a task that follows a folder it renamed, the
run of its process, so the row leads to that run's log, as docs/MEDIA_IDENTITY.md "Title History"
describes. A title that is merged into one that moves, and whose stored folder is the one the move
goes to, is the same title, so it does not refuse the move and gets the folder the move leaves, as
docs/MEDIA_IDENTITY.md "A folder that takes back a name its title left" says.

A title at the new location that holds no live file is no reason to refuse either, when the moving
library has a title whose folder goes to that title's folder and neither title is merged. The move
merges it into that title first, through `TitleMerge` with the evidence `location`, as a merge of a
moved folder does, so its history, its matches, and its choices go with it, its Title History says
why, and Split Apart takes it back. `MediaLocationMoveRepository::standingAtALocation()` decides it
for the preview and the move alike. A title there that holds a live file, a title with no file whose
folder no moving title takes, and a library path in use there still refuse the move.

A folder that a person removed from a library keeps a retired row in `library_paths`, which names
nothing, so `conflictsUnder()` counts only the library paths in use, and a library moves back to a
location it once had. The same count decides whether a title folder may take a new name, for Rename
Title Folders from Template, for a folder Sonarr or Radarr renamed, and for `MovedTitleClaims`. After
the rewrite, a retired row that names a moved path of the same library is folded into the moved row by
`RetiredPathRows::fold()`, as the library's dialog does when the folder is added there again. The moved
row keeps its media servers and its record of a first scan, and takes the start of a first scan from
the retired row only when it has none and a file row lies under the path. A retired row of another
library stays as it is.

Connection mappings follow. A mapping whose local side lies under the old prefix takes the new
prefix, a connection bound to a moved library path with no mapping for the old prefix gains one
from the old prefix to the new, and a mapping whose two sides end up equal is removed. The
client mount map follows the same rules on its server side. The preview lists each change as a
`MediaLocationSettingChange`, and the connections that gain one shared mapping share a row.

### Refusals and hazards

`MediaLocationMover::preview()` reports, and `move()` repeats the checks before it writes. A
refusal changes nothing.

| Check | Outcome |
|---|---|
| The old prefix splits a library path, or covers none | Refused |
| Live rows already exist under the new prefix | Refused, because one file would have two rows |
| The new prefix does not open | Refused, with the `PathReachability` diagnosis |
| Fewer than `SAMPLE_MATCH_PERCENT`, 90 percent, of sampled files exist under the new prefix with their stored size and mtime | Refused, with the misses listed |

The sample is `SAMPLE_PER_PATH` files from each library path up to `SAMPLE_TOTAL`, 400. A
preview on the request path samples `QUICK_SAMPLE_TOTAL`, 100, to stay inside PHP's time limit,
and the move still samples the full set. The match is the scan's fast-path test, so a file that
passes is one the next scan accepts without reading it.

The preview also warns, without refusing, about names that differ only in case within a folder
when the new filesystem folds case, paths of 260 characters or more and names Windows reserves
under a Windows prefix, and a drive letter or user-session mount while the app runs as a
service. Case sensitivity is probed by opening a sampled file under another case, because it
depends on the mount rather than the operating system.

### One unit

The database rewrite, the connection mappings, and the config.json write of the folders in
`global_config` form one unit. The mappings move first, because they are matched against the
library paths as they were, then the rows, then the app settings, all in one savepoint, which also
records the move's ID as `media_location.committed_move`. config.json is written while the savepoint
is open, and a failed write rolls it back. A failed commit writes the previous config.json back.

`MediaLocationMoveJournal` covers a process that dies between the two. It holds the config.json
being replaced, and the move's ID, under an exclusive lock for the whole move. A record whose lock
is free belongs to a move that stopped. The next start's
`MediaLocationMover::settleInterrupted()` keeps the config.json of a move whose ID the database
recorded as committed, and puts back the config.json of one that never committed, so config.json
and the database agree.

After the commit the move bumps the `VersionedCache` namespaces that hold library paths,
connections, and write probes, so every worker reads the new paths. A refreshed copy of a database from another machine needs the move run
again, and the app never detects or repeats it on its own.

## Reasons that hold

- Mappings live in their connection's row, keyed by the connection's key, and travel with it in a
  backup and in the copy of the libraries and the connections, so a new database that imports the
  copy keeps them.
- A settings bundle carries each connection's mappings with it, as it carries the client mount
  map, because a rule means something only beside its connection.
- Paths are stored absolute rather than relative to their library root, because a relative form
  touches every query, index, and range for one rare operation.
- The location move rewrites rows rather than translating at the filesystem boundary, because
  that translation would be needed in every filesystem call and every SQL scope.
