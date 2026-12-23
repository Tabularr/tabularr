---
covers:
  - src/Library/Scanner/FileChangeClassifier.php
  - src/Library/Files/MediaFileLifecycleRepository.php
  - src/Library/Files/DeleteReason.php
  - src/Library/Cleanup/RegenerableFileDataCleaner.php
  - src/Library/Scanner/EdgeHashFiller.php
---

# File Restoration from Deleted State

A library scan revives a soft-deleted `media_files` row when it finds the same file again,
instead of writing a second row for it. The file keeps its ID, its media item, its mediainfo,
and its history. This document is the reference for when a scan revives a row and when it
registers the file as new.

## What a revival needs

A deleted row is revived when the scanned file matches it on four columns and nothing else
claims the path.

| Check | Why |
|---|---|
| `file_path`, `file_size`, `file_mtime`, and `edge_hash` all equal the deleted row's | A path alone does not identify a file, and a different file at the same path with the same size and mtime differs in its hash. |
| No live row has the path | Reviving beside a live row would leave two live rows for one path. |
| No `media_file_events` row names the deleted row with a `new_media_file_id` of another file | A task replaced that file on purpose, and its successor holds the identity now. A row that names the file as its own new file is an edit in place or the note that Tabularr placed the file, which replaced nothing. |

The newest matching deleted row wins. The revived row gets `deleted_at = NULL` and
`deleted_reason = 'restored_from_missing'`, `DeleteReason::RESTORED_FROM_MISSING`. Its
`library_id` is resolved again from its path, because the library affinity recompute passes
over deleted rows and a library path may have moved while the row was deleted.

## Where it runs in the scan

`FileChangeClassifier::classify()` decides what one scanned file is, in this order.

1. A fast path hit, the same path, size, mtime, and title path as a live row, is unchanged. An
   empty edge hash on that row is filled, as
   [LIBRARY_SCAN_CONTRACT.md](LIBRARY_SCAN_CONTRACT.md#an-empty-edge-hash-is-filled) describes.
2. A file in a folder that a running task holds is `held`, and a file of a trade of names that a
   stopped run left is `inTrade`, and the scan leaves the rows of both as they are, as
   [A scan leaves a running move alone](LIBRARY_SCAN_CONTRACT.md#a-scan-leaves-a-running-move-alone)
   and [Files that trade names are left as they are](LIBRARY_SCAN_CONTRACT.md#files-that-trade-names-are-left-as-they-are)
   say. A file that cannot be read is asked the same two questions before it is unreadable.
3. A live row at the path makes the file relinked, at the same size and mtime, or changed.
4. The edge hash is computed for a changed file and for a file with no live row at its path.
5. A move or rename is looked for among live rows with the same hash and size.
6. When none is found, or the one found was replaced at its path, `tryRestoreDeleted()` asks
   `MediaFileLifecycleRepository::tryRestoreDeletedFile()` for a revival, because a file renamed
   away and back is the same file, whose newest row says where it was last.
7. Anything else is a new file.

A task that writes a file no scan has met yet, such as the new name of a file renamed outside
Tabularr before the next scan, asks `FileChangeClassifier::goneSourceOf()` the same move and rename
question of step 5 before `LiveFileRegistrar::register()` takes the file as new. When the file it
was is gone, its row is set aside as renamed or moved and the new row continues its line, with its
release facts and its MediaInfo, as a library scan would have done.

`tryRestoreDeletedFile()` runs its three reads and the update in one media write
transaction, so a concurrent writer cannot create the live row between the check and the
revival. It and `MediaFileRepository::findLiveFileCandidatesByEdgeHashAndSize()` answer a
`Result`, and when the database does not answer one of the reads of steps 3, 5, or 6, the
file is `FileClass::Unanswered` and the scan writes nothing for it, because a moved or returned
file that registered as new would lose its history. The next scan classifies it again. A side
file of a film kept loose is `FileClass::Unanswered` too when the database does not answer which
films its folder holds, because the folder's own title path would take it off its film.

## A row with no edge hash

Every row gets an edge hash, and no setting turns it off. A row is without one only when its
file could not be read, such as a Google Drive shortcut, or a file whose folder or permissions
refused the app's account at the time.

| The row | What happens |
|---|---|
| Live, and the file can be read now | The next scan that finds the file unchanged fills the hash. |
| Live, and the file still cannot be read | The row stays empty, and each scan tries again. |
| Deleted | It stays empty, because its bytes are gone from the path, and no scan revives it. |

A file with no hash and no live row at its path registers as new. No revival is attempted for
it and no move or rename is looked for, because nothing can confirm one. `withEdgeHash()` logs the unreadable file at
notice, so a file that comes back as new has a log line saying why. A fill that cannot read its
file logs at debug, because it happens at every scan.

A row a task, an upload, a rename, or a restore writes gets its hash in the same step. A move
keeps the source row's hash while the size and the modification time both agree, and reads the
file at its new path otherwise.

## Satellite data of a revived row

Scan cleanup hard-deletes the regenerable data of soft-deleted rows in its scope:
mediainfo, the media manager's files, release facts nobody edited, and the media server's files.
`RegenerableFileDataCleaner::purgeByScope()` and each repository it calls skip rows whose
`deleted_reason` is `restored_from_missing`, so a revived file keeps the mediainfo and
satellite rows it had before it went missing. Each finds the deleted rows of a chunk of 200 folders
through the paths of those folders, `PathScopeCondition::DELETED_SCOPE_INDEX_HINT`, because the
purges run in the transaction that marks the files deleted, and through the index of the deleted
rows each chunk read every deleted row of the library: on a copy of a library with many deleted rows each of
a chunk's eight statements took 4.8 s that way and 6.5 ms through the paths. A library scan marks
and purges a chunk at a time through `MissingFilesMarkedInTurns`, as LIBRARY_SCAN_CONTRACT.md
[A scan marks its gone files a chunk of folders at a time](LIBRARY_SCAN_CONTRACT.md#a-scan-marks-its-gone-files-a-chunk-of-folders-at-a-time)
says, so a folder's files are marked and their data purged in one transaction.

Two kinds of release rows stay with a removed file:

- One a person edited or overrode. Only a confirmed purge, which deletes the file's own row, takes
  it. Deleting a library or a path and excluding a file are no purge.
- One whose facts could not be carried to the row that replaced the file, which the log names. A
  carry that worked purges the old row at once, so the cleanup leaves what it still finds on a row
  that was renamed, moved, changed, rolled back, or replaced by a task's recorded output.

A row whose release facts are gone gets them back as it is revived, in the same transaction,
through `MediaFileReleaseRepository::carryBackOrStoreMissing()`. A later scan takes its fast path
over the file, so nothing else fills them.

| The row comes back | Its release facts |
|---|---|
| A restore that displaces a file made from it | That file's facts, edits and notes included, merged as a rename merges them. The row's own edits stay when that file was never edited, or was before them |
| A scan, or a restore that displaces nothing | The ones a person edited, as the row kept them. Otherwise every name the app recorded for the file, merged in the order the file had them, so what a rename carried is there |

The scan asks the other sources again. A sidecar a restore renames back keeps its facts, as any
other rename does.

## Outcomes

| Scenario | Outcome |
|---|---|
| A file went missing with an unmounted drive or a network drop, and comes back unchanged | Revived on its old row |
| A task replaced or trashed the file, and a copy appears at the old path | New row |
| A different file at the same path, with the same size and mtime | New row, because the hash differs |
| The file changed at its path while its row is live | New row, and the old row is `changed` |
| The file was replaced at its path with the same size and modified second while its row is live | New row from a watch scan whose event named the file, because it reads the edge hash. A plain scan keeps the old row. See [FILESYSTEM_WATCHING.md](FILESYSTEM_WATCHING.md#a-file-replaced-in-place) |
| The file cannot be read | New row with no edge hash, filled by a later scan |
| A deleted row and a live row share the path | No revival |

A file the app trashed on purpose comes back through Restore, which
[FILE_RESTORE.md](FILE_RESTORE.md) describes, and not through a scan.
