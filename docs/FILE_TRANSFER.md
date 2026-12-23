---
covers:
  - setting:temp_placement
  - setting:temp_dir
  - setting:transfer.verify_full_hash
  - src/Core/Files/FileTransfer.php
  - src/Core/Files/DeviceIdentity.php
  - src/Core/Files/FileStamp.php
  - src/Core/Files/TransferOptions.php
  - src/Core/Files/TransferReport.php
  - src/Core/Files/TransferVerification.php
  - src/Core/Files/OutputTempPathProvider.php
  - src/Core/Files/TempDirectoryNames.php
  - src/Core/Files/TempFileRegistry.php
  - src/Core/Files/EndedOutputTemps.php
  - src/Core/Files/OwnFileReaders.php
  - src/Core/Files/PageReads.php
  - src/Streaming/TabularrFileReaders.php
  - src/Core/Files/OrphanedOutputTempSweeper.php
  - src/Core/Files/TempPlacement.php
  - src/MediaProcessing/Pipeline/Services/FileInstaller.php
  - src/MediaProcessing/Pipeline/Models/FileReplacement.php
  - src/Tasks/Batch/Processors/OutputFileReconciler.php
  - tools/case-rename-probe.php
---

# File transfer

Every media byte the app moves goes through `App\Core\Files\FileTransfer`, and every output a
task installs into the library goes through `FileInstaller`. The first owns the ladder of
rename, verified copy, and retry. The second records the identity transition the database
follows. Output temp files live beside their source by default, so an install is a rename
rather than a copy. This document is the reference for the engine, the temp placement, the
output identity contract, and the lab matrix that tests them on real mounts.

## The engine

| Method | Afterwards |
|---|---|
| `move()` | The source is gone and the destination is complete, or the `Result` says why neither happened. |
| `announceMove()` | Nothing changed. A task says that Sonarr or Radarr is about to move a file because it asked for it, and a library scan leaves both folders until its run is done with them, as [LIBRARY_SCAN_CONTRACT.md](LIBRARY_SCAN_CONTRACT.md) "A scan leaves a running move alone" says. The moves and folder renames of this class announce themselves. |
| `announceMovesAhead()` | Nothing changed. A task that knows where its files go says which files a batch is about to move, before the first of them moves, so the run writes their title folders down for the media servers on the disk, as TASK_ENGINE.md says. Each move still announces itself as it is made. |
| `copy()` | The source is untouched and the destination is complete. |
| `renameFolder()` | A same-device rename of a folder with everything in it. A change of letter case alone lands on a disk that ignores letter case as well, through the same waypoint a file takes. A link and another device are failures. |
| `mayRenameFolderInto()` | Nothing changed. Whether `renameFolder()` can take a folder into a destination on the same device, asked of the nearest folder of the destination that exists, so a task plans a folder's move only where it can be made. |
| `rename()` | A same-device rename and nothing else. A different device is a failure, for the version-tag bump, a sidecar rename, and the in-place-edit rename, where a silent copy would be the bug. |
| `moveLink()` | A symbolic link or junction is renamed itself, never replaced by what it points to. |
| `writeFile()` | Bytes the app produced land through a staging file that is flushed, synced, and renamed into place. |
| `rewriteInPlace()` | Bytes the app produced are in an existing file where it stands, so its other names, its link, and its permissions stay, or the file holds what it held and the `Result` says why. A process that ends during the write leaves part of each, so a caller uses `replaceContents()`. |
| `replaceContents()` | An existing file holds new bytes the app produced. A file with one name goes through `writeFile()`, so a stop leaves the old file whole, and a link or a file with other names through `rewriteInPlace()`. |
| `putBackPieces()` | An MKV that mkvpropedit edited where it stands gets back the pieces, the size, and the date it had before an edit that failed. |
| `syncToDisk()` | Waits until the disk holds what another program wrote into a file, as mkvpropedit's edit of an MKV. |
| `isStoppedMove()`, `finishStoppedMove()` | A move to another device that ended after its copy took the name, with the same size, time and bytes at both ends and two file numbers, is found and finished: the copy is synced, the source gives up its name, and it is removed once the copy still opens. |
| `putBackSetAsideSource()` | A source that a finish set aside under its `.move-finishing` name, in a process that ended before the delete, has its name again, so the caller's next step finds the file. |
| `settleSetAsideSource()` | The same file, for the sweep of abandoned temp files: it is removed when the copy the ledger names is whole, and has its old name again when that copy is not. |
| `isThere()` | Nothing changed. Whether a name is in its folder, read from the folder's listing as well, because an NFS client keeps finding a file at its old name for more than a minute after a process was killed in the middle of the rename. A name only the client still knows is renamed once, which the server refuses, so the client forgets it. |
| `forgetFormerName()` | Nothing changed. Two paths that show one file, as the two names of a killed rename do on such a share, are each asked through `isThere()`, so a caller that decides by the file at a path decides right. Two files, and a path with no file, are told apart by the file number alone, so no folder is listed. |
| `removeEmptyFile()` | A file the app emptied is gone, and one that holds anything stays. |
| `opensForRewrite()` | Nothing changed. A file that refuses the rewrite, or one library access does, is known before a copy of it goes to the trash. |
| `createDirectory()` | A folder and its missing parents, each taking its parent's group and mode, and the list of folders created so a failure can remove them. |
| `installNewVersion()` | The install swap, callable from `FileInstaller` alone. |
| `placeNewVersion()` | A new version is at its own free name beside the original, with the original's permissions, and the original stays where it is, so a join can send part 1 to the trash as its last move. It is callable from `FileInstaller` alone. |

Every method asks `WritePolicy::placementVerdictFor()` about each path it places, changes, or removes
before it touches the disk, and about the `.tmp/` folder a staging copy goes into, so nothing lands
through a linked folder in a Read Only library or out of every library.
[LIBRARY_ACCESS.md](LIBRARY_ACCESS.md#files-placed-through-a-linked-folder) has the rule.

While Allow Tabularr to Write NFO Files is off, every method that changes the bytes at a path asks
`NfoWriteGate` too and refuses a path that names an NFO file, or a link to one: `writeFile()`,
`rewriteInPlace()`, `opensForRewrite()`, `replaceContents()`, `removeEmptyFile()`, and
`installNewVersion()`. `move()`, `copy()`, and `copyAhead()` ask it only when they would write over
an NFO file that is there, because a move or a copy to a free name keeps the file's bytes, so a video
that moves still takes its NFO file along. `FileTransferNfoGateTest` lists every public method by
what it does to bytes and fails for one nobody judged.
[NFO_FILES.md "The write switch"](NFO_FILES.md#the-write-switch) has the rule.

`FileTransferMustBeUsedRule` makes `rename()` and `copy()` uncallable in `App\` outside an
allowlist in `phpstan.neon`, where each non-media caller, such as the database file swap, log
rotation, and backups, carries its reason.

### The ladder

1. `DeviceIdentity` decides whether the two ends share a filesystem before anything calls
   `rename()`. PHP's `rename()` hides `EXDEV` behind its own unverified copy, so trying it and
   seeing can never be the detector. A directory and its own `.tmp/` answer from the strings
   alone, and an undetermined device counts as a different one, because the copy is correct
   everywhere and only slower.
2. The same device renames. The hop is atomic and moves no bytes.
3. A different device streams a copy into the destination folder's `.tmp/`, flushes, syncs,
   closes, and verifies it, gives the staging file the real name, syncs it again, asks the source
   once more, and unlinks the source last. The real name never holds a partial file, so the
   watcher, Plex, and the media managers never index a half-written one.
4. A failed copy starts again, `TRANSFER_RETRY_ATTEMPTS` times with the backoff in
   `TRANSFER_RETRY_BACKOFF_SECONDS`. No space and permission denied are not retried, because a
   retry cannot change them. A Windows client of a share holds a write through a 25 second loss of the
   share and goes on, measured both ways. After a 90 second loss the attempts fail, the source
   stays whole, and a staging copy the share kept is in `temp_files` for the sweeper.

On Windows a move to another device first asks whether the source has the read-only attribute,
which PHP shows as a mode without its write bits, and refuses it before anything is copied with
`TransferFailure::ReadOnlyAttribute`. Windows does not let a program delete such a file, so the
copy would finish and the source could not be unlinked, which leaves the file whole in two places.
The refusal names the attribute and says how to clear it, in File Explorer or with `attrib -r`. A
rename on the same device moves a read-only file, so it is not asked there.

A task that moves files which belong together asks `FileTransfer::readOnlyGroupRefusal()` about
every one of them before any moves, and refuses the whole group with the sentence of the file that
has the attribute, because a refused file would otherwise stay behind while the rest moved. Move
Files asks it about a video, the sidecars that follow the video, and the video's sidecars that the
plan names as entries of their own, which `MoveGroupPartners` pairs. A move import asks it about a
file and its partners in the plan the same way. Restore File Version asks it about the copy that
comes back and every file the restore sets aside, and the restore of a backup copy about the copy
and the file at its destination. A destination folder that does not exist yet is asked about
through the nearest folder above it.

Before the ladder, `WritePolicy` answers for every path the hop touches, and a destination
name past the name limit of its folder is refused, so a refusal leaves the files as they were.
The limit is 255 UTF-16 units on a local Windows drive and 255 bytes on a network share and on
every other host, and a temp or staging name is fitted in bytes everywhere.
[LIBRARY_ACCESS.md](LIBRARY_ACCESS.md) and [NAME_AND_PATH_LIMITS.md](NAME_AND_PATH_LIMITS.md)
are those two contracts. Every PHP file call takes its path through
`WindowsLongPath::forPhp()`, so a share path past `MAX_PATH` opens.

`rewriteInPlace()` opens the file without emptying it, reads it, writes over it, and sets the length
last. A write that fails, as on a full disk or a locked file, is undone from what was read, unless
it changed nothing. Empty contents are refused. Clean Subtitle Files and Fix Subtitle Files write
through it, after `HardLinkGuard` and a copy of the original in the trash, and Retime Subtitle Files and
Remove ASS Tags from SRT Files do for a linked file. `SubtitleFileInstall` replaces any other file
through `writeFile()`, because another account's file can be replaced and not written. A process that
dies during the write leaves the copy to restore.

### The end of a copy

A destination the caller did not say to overwrite is never replaced, also by a file that arrived
during a copy of minutes. The staging file takes the real name by a hard link, which fails on
every platform when the name is taken, and the staging name is then removed. Where a filesystem
makes no links, as FAT, exFAT and a macOS SMB mount, the name is asked once more right before a
rename that would replace it. An NFS link whose answer was lost and sent again reports the name
taken by the same file, which counts as placed. A rename out of a `.tmp/` folder, which is how an
output beside its source installs, takes its name the same way.

The placed copy is synced, and on Linux and macOS its folder too, because the folder is what keeps
a rename after a power cut. A copy that will not sync is taken away again and the source stays.
A folder that will not sync is no failure, because some filesystems refuse to sync folders.

The source is then asked by its `FileStamp`, its size, modified time and identity, and one that
changed after its copy stays while the copy is taken away. A delete of the source that fails is
undone only while the source is provably there. A source that another program removed, or whose
delete answered after the share already did it, leaves the copy as the file, with a notice. A
source whose folder no longer answers leaves both, and the failure says so.

A process that ends between the placed copy and the delete of its source leaves both. A rerun of
Move Files or a moving Import Files finds the copy by `isStoppedMove()`, the same size, modified
time and bytes as the source, and finishes the move rather than skipping a taken name. A trash
move leaves an owed record for it, which TRASH_FILES_TRACKING.md settles.

Finishing such a move deletes the source, so the two paths must be two files. `isStoppedMove()`
finds a stopped move only between two devices, because a move on one device is a rename and leaves
no copy, and only where both files have a file number and the numbers differ. Two names on one
device can be one file: a CIFS share mounted from Linux gives a file another inode number under
each letter case of its folder, measured on Debian 13 against Samba, so a number that differs proves
nothing there. `finishStoppedMove()` then renames the source to `<name>.<id>.move-finishing` in its
own folder, opens the copy, and deletes the renamed source only when the copy still opens with the
same size. A copy that went with the name was the source itself, which takes its name back, and the
`Result` says the two paths are one file.

### What a stopped move leaves, and what removes it

A move to another disk that its process does not finish leaves one of three things, and the next
run on the same file settles each of them before it does anything else.

| The process ended | What is left | The next run on the same file | The sweep of abandoned temp files |
|---|---|---|---|
| During the copy, as Stop does when it ends the worker | The source, whole, and a partial copy under a staging name in the destination's `.tmp/` | `stageVerifiedCopy()` reads the ledger's rows for the source and removes the staging copies in that `.tmp/` whose process is gone, before it stages its own | Clean Up Tabularr Data removes it once its row is a day old and its process is gone, and the scan's backstop removes one that has no row |
| After the copy took its name and before the source went | The source and the copy, both whole, and the staging name as a second name of the copy when the process ended before it was removed | `isStoppedMove()` finds the pair and `finishStoppedMove()` finishes the move, and then removes the staging name | The staging name as in the row above, which takes no bytes from the copy because the copy keeps its own name |
| Between the rename aside of the source and its delete, inside `finishStoppedMove()` | The copy, whole, and the source under `<name>.<8 hex>.move-finishing` in its own folder | `putBackSetAsideSource()` gives the source its name back, which is the row above, and the move is then finished | `settleSetAsideSource()`, below |

The file under the `.move-finishing` name is a whole file of a person's in a library folder, so
nothing removes it by its name or by its row alone. `finishStoppedMove()` records it in the ledger
before the rename, and the row's `source_path` holds the copy at the destination, because that is
the file a sweep has to ask about. `OutputTempPathProvider` and the staging removal above both read
the ledger by `source_path` and both leave a `.move-finishing` name alone.

`settleSetAsideSource()` removes the file only when the copy opens under its own name with the
same size and holds the same bytes, read to the end. Any other copy, an empty one, and none give
the file its old name back while that name is free. A file whose old name is taken, or whose name
was cut to fit the name limit and no longer spells the old one, stays with its row, and Clean Up Tabularr Data
logs the failure at each run, so the Events page names the file until a person settles it.
`putBackSetAsideSource()` never removes anything. It puts nothing back while the source's name is
taken, because the file under that name is then the newer one, and two set-aside copies of one
name both stay, with a failure that names them.

Move Files, a moving Import Files, and Restore File Version call `putBackSetAsideSource()` before they look
for the source. A dry run does not, because it renames nothing. A batch run drops a planned file
that is not at its path before the task sees it, so Move Files and Import Files also implement
`RestoresPlannedSourcesInterface`, which `BatchTaskAdapter` calls once the plan is read and before
any path of the plan is asked on disk.

### A share that stops answering during a copy

A copy to a share whose server goes away can hold its worker for many minutes, and the wait is in
the Linux kernel, where no code of Tabularr's can end it. `copyBytes()` hands the bytes to the
kernel, which accepts them faster than it sends them, and the `fsync()` at the end of the copy
waits until every accepted byte is sent or given up. On a CIFS mount the kernel gives up one write
request at a time: each request of `wsize` bytes waits about 10 seconds for the server to come
back before it fails, so the wait grows with the bytes that were accepted and not yet sent. On
Debian 13 with kernel 6.12 and a share mounted with the defaults, which are `soft`,
`cache=strict`, and `wsize=4194304`, a copy that had about 200 MB accepted and not sent when the
server stopped sat in `fsync()` for about 600 seconds, and its kernel stack read
`cifs_strict_fsync`, `netfs_writepages`, `smb2_async_writev`, `smb2_reconnect`,
`cifs_wait_for_server_reconnect`. The `fsync()` then fails, and each later attempt fails at its
open with "Host is down" after a shorter wait of the same kind, so the file ends as a failure.
`PathReachability::isLostShareError()` reads "Host is down" and the other errors that only a network
filesystem gives as a share that stopped answering, so `failOnLostShare()` words the failure for a
person: its first line names the share and the folder on it, says that the original is untouched,
and says to check the share's server and run the task again, and the engine reports it as
`TransferFailure::ShareStoppedAnswering`. `createDirectory()` words a folder it cannot open or make
on such a share the same way, because each later file of a move to that share fails there. "Input/output
error" is not read that way, because a disk of the computer itself gives it too, and its failure
keeps the system's words. The words count only where the system said them, at the end of a
failure's message after a colon or an errno, because the message also names its file, and a file
or a folder can itself be named "Host is down".

Windows reports a share that went away with errors a local disk also gives: "Invalid argument" from
`mkdir()` and "No such file or directory" from `fopen()`. When an error is not one of the lost-share
errors and the path is on a share, `HoldingShare` asks the share's root through the
`PathAnswerProbe` child with a patience of 5 seconds, and a root that does not answer or does not
open words the failure as above, with the share named as `//server/share`, as its drive letter, or
as its Linux mount point. The system's own words stay on the technical line under it. On a Linux
CIFS mount the kernel holds the call instead, as the paragraph above says, so a move waits there
and finishes when the share comes back before the kernel gives up. A Samba server stopped for
5 minutes and one whose packets were dropped for 4 minutes both ended that way in the lab.

PHP runs one thread per worker and cannot interrupt its own system call, and a timer inside the
process would not run while the call waits. A signal from another process does end the wait,
which is why Stop still works on such a run: Stop ends the worker, and the next run removes the
partial copy as the table above says. `TaskStallDuty` puts "Waiting for <folder> to answer" on the
task meanwhile, so the Tasks page says what the run waits for.

Whether the wait ends at all is set where the share is mounted, not in Tabularr, and no setting
that was measured makes it short. Each row was measured on Debian 13 with kernel 6.12 against
Samba, with a move of three 250 MB files whose server stopped during the second file.

| Setting | What it does to the wait |
|---|---|
| `soft`, the default of a CIFS mount | Lets each request fail after its wait, so the file fails in the end, which took over 600 seconds. Keep it, because the mount's manual says that under `hard` the kernel waits for the server without end, and then only Stop or the server's return ends the copy |
| `cache=none` | The worker still waited when it was ended after 400 seconds, so it is no cure |
| `vm.dirty_bytes=16777216`, which limits the accepted bytes that the kernel holds | The worker waited 600 seconds without one failure, and a copy to the healthy share ran at about 1 MB a second, so it makes things worse |

A run that waits this way is ended with Stop, and the same plan run again once the share is back
removes the partial copy and moves the files that are left, which was measured after each row.

A sync of the staging copy every so many megabytes during the copy, rather than at its end alone,
would keep the bytes the kernel holds and has not sent small, and it does bound the wait, but it
costs a healthy copy more than a fifth of its speed at the sizes that bound it, so the copy syncs at
its end alone. PHP has no call that starts the kernel's writing without waiting for it, so each sync
waits until its bytes are on the disk or the share while the copy reads nothing. Each row was
measured on Debian 13 with kernel 6.12, 2 GB of memory, and the CIFS defaults above, with a copy of
one 1 GiB file through `FileTransfer::copy()` from the system disk, the page cache emptied before
each copy. The speeds are the median of 7 copies, and the wait is the time from the stop of the
share's server, once 400 MB of the copy had been written, to the end of the third attempt.

| Sync | A healthy copy to a second disk | A healthy copy to the share | The wait after the share's server stopped |
|---|---|---|---|
| At the end alone, as now | 719 MB a second | 724 MB a second | More than 1,500 seconds, when the copy was ended by hand |
| Every 8 MiB | 42% slower | 53% slower | 164 seconds |
| Every 32 MiB | 21% slower | 29% slower | 154 seconds |
| Every 128 MiB | 1% slower, and 4% in a second series | 14% slower, and 8% in a second series | 563 seconds |
| Every 256 MiB | 3% slower | 2% slower | Not measured |

At 8 and 32 MiB most of the wait is the two retries, which each wait about 50 seconds at their
open, so a smaller size bounds the wait no further. Only a size of 256 MiB or more keeps a copy to
the share within 5% of its speed, and the kernel's own limit on the bytes it holds unsent, about
300 MB with 2 GB of memory, bounds the wait about as much as such a size would. The share in these
copies was Samba on the same machine, so a share across a network was not measured.

The invariant: at no point are there two complete live copies under real names, and at no
point are there zero. A source stays the file of record until its bytes are verified
elsewhere, and every failure path leaves the source alone or removes what it created.

### Verification

Verification costs in proportion to the bytes the engine moved, so one rule serves a
one-second edit and an hour-long remux.

| Method | `TransferVerification` | Checks |
|---|---|---|
| Rename | `None` | The directory entry moved atomically. |
| Stream copy | `SizeAndWindows` | The source's size, modified time and identity did not change during the copy, read from an open handle because a Windows share can repeat an old `stat()`, the destination size matches, and `TRANSFER_VERIFY_WINDOW_COUNT` windows of `TRANSFER_VERIFY_WINDOW_BYTES`, the first, the last, and the rest spaced between, hashed with `xxh128` as they streamed, match a re-read of the destination. |
| Stream copy, `transfer.verify_full_hash` on | `FullHash` | The same, plus a full hash of the streamed source against a full re-read of the destination. |
| Write | `Size` | The staging file holds every byte the app handed over. |

The default re-reads at most 8 MiB of the destination whatever its size. A flipped byte outside
every window is caught only by the full hash, which is off by default.

### Case-only renames and caching clients

A rename that changes only letter case is the common rename, and on a case-insensitive
filesystem both spellings name one file, so the destination already exists and the source
still answers afterwards. `sameFileUnderAnotherCase()` recognizes it, and the rename goes
through a waypoint name. A caching network client can keep an entry for the new spelling that
points at the old file, and a rename onto a name the client believes is the same file is a
no-op it reports as success. The engine therefore waits, up to
`TRANSFER_CASE_RENAME_WAIT_SECONDS`, until the client stops answering for that spelling. The waypoint
is the new name with a unique segment and `.case-rename-in-progress` after it, so a run stopped between
the two renames leaves the file under a name `FileTransfer::caseRenameWaypointAmong()` finds again by the
new name its run's list gives, and Finish Stopped Renames gives the file that new name
(`StoppedRunLists::finishCaseRenames()`) before it moves the sidecars and has the library follow.

A task that has a title folder moved, by itself or through Sonarr or Radarr, asks
`isTakenByAnother()` first. The names alone do not tell, because on a file system that tells case
apart `Show` beside `show` is another title's folder, and a move onto it would merge the two.

`RemoteRenameWait` waits for a rename another host made. It opens the parent directory before
each probe, because an NFS client drops the names it cached in a directory when that
directory is opened.

### Options and progress

`TransferOptions` holds every knob a caller decides: overwrite, `preserveMtime`, a progress
callback, an override of `transfer.verify_full_hash`, the label the log uses, and the
permissions of a file being replaced. [Move Files](../site/content/manual/manage-tasks/move-files.md), [Copy Files](../site/content/manual/manage-tasks/copy-files.md), [Import Files](../site/content/manual/manage-tasks/import-files.md) and Restore preserve
the mtime, because they relocate a file rather than produce one, and the next scan then finds
its size and mtime unchanged. The engine preserves it by itself for every hop to or from a trash
copy, which it tells by the `.trashed` suffix of the name, because a file with no row of its own,
such as an NFO file or a picture, has nothing else that records its time, and a move to a trash on
another disk is a copy. So a copy in the trash keeps the time of the file it was made from, and a
file that comes back from the trash keeps the time of its copy, whatever options the caller passed.

A move that will not be made again leaves nothing to remove the staging copy of a run that ended
during the copy, so the caller asks with `removeAbandonedCopies()`, which removes the staging
copies the ledger names for that source in the `.tmp/` folder beside that destination. A copy
whose process is alive stays, unless the caller names the process as one it knows to have ended,
as a start mark tells. Reject of a staged output calls it for each file the install was sending to
the trash, and `OwedTrashRecordSettler` calls it for each owed record of an ended run it settles. A
run recording the files it moved with another, whose copies are already in the trash, does not.

Progress is reported only for a copy that has run `TRANSFER_PROGRESS_AFTER_SECONDS`, and then at
most once every `TRANSFER_PROGRESS_MIN_INTERVAL_SECONDS`. A two-second copy reports nothing, and
a long copy over SMB reports every two seconds. The task monitor shows it beside the file, and
the publisher sends only the newest progress event for a file, because frequent Mercure
updates slow task processing.

### Tabularr's own readers on Windows

Windows refuses to move, rename, or delete a file while a program reads it, and Tabularr itself
starts such programs for a page: the conversion of a player, and the runs that read a video's
subtitles, its waveform, and the speech in its sound. `FileTransfer` therefore asks `OwnFileReaders`
for a file just before it takes the file away, so every task that moves one gets the same answer and
no task asks by itself. A refused move, a skipped file, and a dry run never reach that line, so they
end nothing. A folder that moves whole asks for every file in it.

`App\Streaming\TabularrFileReaders` is the implementation. It stops the conversions of exactly that
file, and through `App\Core\Files\PageReads` it ends the other reads, each of which holds a lock in
the runtime directory while it runs, and waits up to 5 seconds for them. A read that ended this way
says that the file moved, not that the file is bad. On Linux and macOS it does nothing. A program of
another app keeps its hold, and the move then fails with what Windows says.

## Where output temp files live

`OutputTempPathProvider::forSource()` hands out the path a processor writes its output to.
`TempPathProvider` keeps the app's own scratch space, such as the mediainfo list files, in a
`scratch-<process>` folder under the data root, or of `temp_dir` where one is set.

| `temp_placement` | Output is written to | Install |
|---|---|---|
| `beside`, the default | `<source folder>/.tmp/.<stem>.<8 hex>.<ext>.tabularr-part` | A rename, because the folder is the source's own |
| `custom` | `<temp_dir>/.tmp/.<stem>.<8 hex>.<ext>.tabularr-part` | A rename when `temp_dir` shares the device, and a verified copy of the whole output otherwise |

A blank `temp_dir` with `custom` has no fallback. The provider refuses it, and the settings save
refuses to store it.

`beside` exists because on the `.deb`, the Docker image, and the Windows service the data root
and the media mount are different filesystems, so a temp file under the data root makes every
install a cross-device copy. It needs write access to the media folder, which the install
needs anyway.

- `TempDirectoryNames::OUTPUT` is the one spelling of `.tmp`. The disk walk, the scan
  exclusions, and the watcher skip it, so a temp file is never indexed or scanned. A `temp_dir`
  inside a library is skipped by its path, through `AppFolderRule`.
- Every name Tabularr gives a file before it is in its place starts with a dot and ends in
  `.tabularr-part`, after the file's own extension, because a hidden folder alone keeps no file out of
  Plex. Plex reads the files of `.tmp/` when a library scan names that folder, as a program that watches
  the library for Plex asks, and on 2026-12-22 it listed a waiting subtitle file whose name started with
  a dot. No media server, media manager, or player reads a file of an extension it does not know, and
  the dot hides the file in a person's file browser. `TempDirectoryNames::waitingName()` gives the name to
  an output, a copy staged on another disk, a file that waits while files trade names, a browser
  upload, and every other file that waits, with a hyphen after the dot where the stem starts with an
  underscore, because Samba refuses a name that starts with `._` where its support for Macs is on.
  `TempDirectoryNames::besideWaiting()` names what a tool writes beside a waiting output, such as the
  splitter's parts and list, the joiner's chapters, a picture taken out of an MKV, and a track wrapped
  for mkvmerge, with the ending last too. `WaitingNamesAreUnreadTest` holds every such name, and
  [MEDIA_SERVERS.md](MEDIA_SERVERS.md#what-each-app-reads-in-a-hidden-folder) has the measurements. A
  file browser does not open a waiting file with a double click, because no program reads the ending.
- `FileExtension::of()` reads a file's format from the extension before the ending, and the same of a
  trash copy before its `.trashed`, so every reader of what a file is takes its extension from it: the
  processors, Staged Files with its players, comparisons, and MediaInfo, the Edit, Clean, Convert, Fix,
  and Cover steps of View and Edit Subtitles on a staged output, the subtitle converter, a file's icon
  and category, and a run that edits a waiting copy. `FileExtensionMustBeReadThroughItsOwnerRule` keeps
  `pathinfo()` from reading an extension anywhere else, outside an allowlist of the readers that must
  see the ending itself, which are the library scan's filter and walk, the folder listings that find a
  library's own files, what a media server is asked to read, and the writers that build a name from a
  name.
  `ToolOutputFormats` tells FFmpeg and mkvmerge the format of every file they write under a waiting
  name, in the arguments `CommandLine::spawnArgv()` gives each run, because FFmpeg chooses a container,
  a segment's container, Blu-ray's form of a transport stream, and a picture's encoder by the last
  extension, and mkvmerge chooses WebM by it. Each is told what it would have chosen from the
  extension before the ending, so an output holds the same bytes under either name. An output whose
  command states its format keeps it.
- Each `.tmp/` and each `.trading-names` folder holds an empty `.ignore` file, because Emby on Windows reads
  a name with a dot as any other, and that file keeps Emby out of the folder. `FileTransfer::createDirectory()`
  writes it into such a folder as it makes the folder, and into one that is there without it before a file
  goes in, where Tabularr may write. `WaitingFolders` owns the file: `removeIfEmpty()` takes it and then the
  folder when it is the only entry, so every removal of an emptied waiting folder goes through it, and a
  folder that holds anything else, a person's file included, stays with its file.
  `WaitingFolderIgnoreDuty` gives the folders of the files that wait in Staged Files and of the unfinished
  trades of names their file once each time the background runner starts, and the scan's sweep of a
  `.tmp/` it walks does the same, so a folder an older version made gets one after an update. Each title
  whose folder got its first file from the duty is sent one library scan of its folder ten minutes later,
  to Emby on Windows alone, so Emby drops a copy it listed before the update, as
  [MEDIA_SERVERS.md](MEDIA_SERVERS.md#library-scans-and-metadata-refreshes) lists.
- An output that was waiting before an update keeps the name it had, which every row and ledger names
  in full, so nothing is renamed at an update. `TempDirectoryNames::sourcesOfAppOutput()` and
  `isStagingCopyName()` know the names of every version, so do the sweeps, and `FileExtension::of()`
  reads a name without the ending by its last extension. A browser upload that an earlier version began goes
  on into its file under the name it had.
- The real extension comes right before the ending. The eight random hex characters before it mark a
  file nobody meant to keep. At least one is a letter, so a date of
  eight digits is never read as one. `OutputTempPathProvider` draws the eight again while a file or
  folder of the drawn name is in the folder, because two outputs of one file that drew the same eight
  would otherwise share a path, and the later one would replace the earlier one that waits in Staged Files.
- Files that wait while files trade names have a waiting name too, in a hidden folder beside their video, whose name
  `TempDirectoryNames::tradingNamesFolder()` gives and `isInTradingNamesFolder()` knows, and which no
  scan enters. No sweep touches it, because each file in it is the only copy. Finish Stopped Renames
  gives the files their names back by itself after a run stopped, see [TASK_ENGINE.md](TASK_ENGINE.md).
- A sweep deletes a file only where the ledger records it or `TempDirectoryNames` knows its name.
  Clean Up Tabularr Data takes recorded outputs and the `scratch-*` and `scan-enrich-lanes-*` folders of
  `temp_dir`. The scan's backstop takes the unrecorded outputs of a `.tmp/`. Any other file or
  folder there is a person's, at any age.
- `forSource()` checks the free space of the chosen root against the source size plus
  `TEMP_FREE_SPACE_MARGIN_BYTES`, so a volume too small for the output fails before ffmpeg
  starts rather than after an hour of encoding. `forSources()` checks it against the sizes of
  every file one output is made from. `forSource()` given `$outputBytes` checks it against that
  size instead of the source's, for an output whose size is known before it is written, as the SRT
  file of Add SRT Files from Image-Based Subtitles and the ASS cover of Cover Burned-in
  Subtitles are. An output that holds more than its source is sized by all it holds: a music tag
  task gives `$outputBytes` as the file plus the most bytes its edit adds, a cover or tags, and
  an embedder gives `forSources()` the video and every file it adds. A task that writes pieces
  beside its output and joins the output from them gives `$pieceBytes` too, the most bytes of
  pieces that stand beside the output at once: an exact cut of Split Multi-Episode Files gives its
  largest part, and an exact trim of Join Video Parts the stretches it keeps. The pieces are gone
  when the output is installed, so only the folder the task writes in needs room for them.
  `RoomKind` sizes an output
  by its kind, read from its extension: a video, an audio file, or a disc image keeps the margin,
  because media is what fills a disk, and a subtitle, a text file such as an NFO file, or a
  picture needs only its own size free, because such a file cannot fill a disk, so it is written on
  a nearly full one. A file of no kind Tabularr knows keeps the margin when it is a hundredth of
  the margin or more. The refusal gives each size as a person reads it, such as 299 KB, and names
  the margin and the output's estimate.
- `OutputRoom` holds that rule and its refusal, so an output written without a temp asks the same
  question. `FileTransfer` asks it with the bytes a text write or a rewrite in place adds, as
  `SubtitleFileInstall` writes a changed subtitle over its original, and `roomToCopy()` asks it for
  the copy of an original a task keeps in the trash before it writes over the original, which
  Fix Subtitle Files, Edit Subtitle Files, the subtitle workflow, and `FileInstaller` keep. Such a
  copy is sized by the kind of the file it copies, as that file's output is, so the copy of a
  subtitle needs only its own size and the copy of a video keeps the margin. `TrashPathProvider`
  asks for the copy's room before it makes the copy's folder in the trash, so a refusal leaves no
  empty folder there. Convert
  Embedded Image-Based Subtitles to SRT Files and Set Languages of Undetermined Subtitle Tracks ask it
  for the temp folder's room by the track's stream size before they copy a VobSub or DVB track
  there, though not for the VobSub track of a DVD's VOB file, whose size nothing states, and record the copy, so Stop removes it at once. `TesseractReader` asks it for the folder
  of cue pictures, an `ocr-*` folder of `temp_dir` sized by its largest batch, before it draws them,
  and records the folder, so Stop deletes it at once too.
- `roomToCopyAll()` asks for one copy of several files, as Copy Files copies a video with its
  subtitles and NFO files and Upload Subtitles copies an upload, and `roomToMove()` asks for a move,
  which needs no room when its first source is renamed on its own device and the room of a copy of
  every source otherwise, as Move Files and Import Files move a video and what follows it. A copy a
  task keeps in the trash only for a person to read, as Check Actual Subtitle Language keeps a
  flagged track, is left out when the trash disk has no room, and the task goes on. A refusal names
  such a copy by its video's track, through `OutputRoom::trashCopyOfTrack()`, rather than by the
  temporary file it was extracted into, and gives the bytes where the free space and the size round
  to the same figure.
- A tool that names its own files beside an issued temp, as ffmpeg's segment muxer writes a split's
  segments and their list, writes names no `forSource()` handed out. `recordWritten()` records each
  of them against the source before the tool starts, so a stop or the next run on the file removes
  what the tool left, and the caller releases each one once it is renamed or deleted.
- `.tmp/` is created on demand and removed when it empties. `OutputTempPathProvider::release()` keeps an
  empty one while the ledger holds a name in it for a process that is alive, because a tool is given its
  name before it writes the file, and FFmpeg makes no folder. Several runs write into one folder at
  once, so a staging copy's prune can still remove it just before another run opens its staging file there,
  and `FileTransfer` then makes the folder again and opens the file. A `.tmp/` that is already there and
  leads into a Read Only library or out of every library takes no staging copy, and the write fails
  with the sentence.

### Abandoned temp files

`TempFileRegistry` writes a `runtime.db` row for each path it hands out, before any tool writes
the file, with the process it was handed to, and drops it when the file is consumed or removed.
`EndedOutputTemps` removes the recorded files whose process has ended, because a worker that Cancel,
a signal, or a crash ends leaves the output it was writing, as large as the file it was to replace.
Cancel asks it about the worker it found gone, the background runner asks about the worker of each
run it ends because the worker is gone, and the background runner's start asks about every recorded
process, so an output outlives its run by moments rather than a day. `TempDirectorySweeper`, the daily
sweep, removes through it a file whose process is dead and that is older than
`TEMP_SWEEP_MIN_AGE_SECONDS`, a day. Each of them removes only a file the ledger records, so a file a
person keeps in a `.tmp/` folder stays, and none removes the file of a live process, a staged output,
or a file in a library set to read only. Each file is asked about through `UnreachableRootGuard` first,
and a file on a share that gives no answer keeps its row for the next time, because the background
runner that ends a run on a silent share would otherwise wait in a read of a hard NFS mount until the
share answers. The ledger is a hint and never the
authority, because a crash can come between handing out the path and writing the row, and
`runtime.db` may be pruned. `OrphanedOutputTempSweeper` is the backstop: the scan's walk already
notes each `.tmp/` it prunes, and an entry there older than a day with no row is deleted when its
file name is the output name of a file in the folder that holds the `.tmp/`, as
`TempDirectoryNames::sourcesOfAppOutput()` reads it, so a person's file named with eight hex
characters the way an output is named stays when no file beside the folder has its name. A
browser upload's staging files, named `.upload-<16 hex>-<index>.tabularr-part`, or
`upload-<16 hex>-<index>.upload` where an earlier version began the upload, with a `.complete` marker
beside a finished one, are taken by that name instead, and only once every file of the same
upload is older than a day and the upload's task has ended, which `UnfinishedUploads` answers
from the queue. A running upload writes to one of its files at least once in its idle timeout,
but the browser sends every byte while the task still waits in the queue, so an upload that
fully arrived can sit unwritten for longer than a day, and a queue that cannot be read keeps
every upload. A row
and the walk both name a file by the path the app stores, so both sweepers ask about it through
`WindowsLongPath::forPhp()`, because Windows finds nothing at a share path past `MAX_PATH` in the
stored spelling and the sweeper would then drop the row and leave the file. A
`.tmp/` that is a link or a junction leads out of the library and is never swept, and
`DirectoryTools::deleteTree()` and `pruneEmptyParents()` stop at a linked folder for every sweep
that uses them. The
work is bounded by the number of `.tmp/` folders, which is zero on a healthy install, and never
by the size of the library. A staged output waits for the user, and `HeldOutputTemps` names it,
so no sweep deletes it.

## The install and the output identity contract

`FileInstaller` is the one class that installs a processed output into the library or renames
a library file as part of processing. `FileMutationMustUseInstallerRule` holds the other side,
by restricting `FileTransfer::installNewVersion()` and `FileTransfer::placeNewVersion()` to it.

| Method | Use |
|---|---|
| `planNewVersionPath()` | The output's final name, fitted to the name limits, before a tool runs |
| `installNewVersion()` | The swap of a processed output for the original |
| `placeJoined()`, `finishJoined()` | A join's joined file placed beside part 1 under the joined name, and, once the later parts and the subtitles are in the trash, part 1 sent to the trash and the joined file recorded as its new version. `StagedOutputInstaller` makes the moves between the two |
| `installInPlaceEdit()` | A sidecar rewritten in place, keeping its name |
| `recordInPlaceEdit()` | The record of an edit a tool made in place, with no rename |
| `renameInPlace()` | The version-tag rename after an in-place metadata edit |
| `installBeside()` | An output that lands beside the source under its own name |
| `breakHardLink()` | A private copy of a hard-linked file before an in-place edit |

`installNewVersion()` takes one order whether the output keeps the original's name or takes a
new one, under version tagging or a container change. An output in a Temp Folder on another
disk is first copied and verified into the original's `.tmp/`, so the library holds the original
for the whole copy and the swap is two renames. The original leaves first and the output takes
its name or the new one. A second hop that fails puts the original back from the trash, and a new
name a file already holds stops the install before either hop. A process that ends between the
hops leaves neither name holding the file and never both. The original's owed trash record names
the role `replaced` and the path the output takes, so Record Trash Moves puts the original back at
the next start, and the next run installs again. Both files left in place would stop every later
install under the new name. With `custom` placement, `forSource()` asks for room for the output in the original's
folder as well as in `temp_dir`.

`FileInstaller` refuses an output that is missing or empty, script tasks included. It also
refuses one whose original is no longer the file the task's tool read. The claim
(`AbstractBatchProcessor::claimFileForMutation()`) notes the original's `FileStamp` on the
`TaskRunFile`, and the install compares it, so a media manager's upgrade under the same name or a
restore during a long encode stays. A stamp read on a Linux CIFS or SMB 3 mount without the
server's inode numbers has no identity, so only the size and the modified time are compared there.
Such a mount, one mounted with `noserverino` or one whose server numbers the kernel turned off,
which `/proc/self/mounts` shows by the missing `serverino` option, numbers each file itself and gives
an unchanged file a new number when the file drops out of the cache. Measured on Debian 13 against
Samba, one file took 80 numbers during a run of Fix Audio Sync Delay, and every fixed file was
refused before the stamp left the identity out there. A FUSE mount, of type `fuse` or `fuse.<name>`
such as sshfs, rclone, or a desktop's gvfs, numbers each file itself in the same way unless the
file system passes numbers through, so a stamp read there has no identity either: over sshfs on
Debian 13 one unchanged file took 90 numbers during a run, and all four fixed files were refused.
A FUSE driver of a disk, `fuseblk`, such as NTFS-3G, keeps its numbers. Where a stamp has no
identity, it holds the file's edge hash instead, the `xxh3` of its first and last 64 KB that
`EdgeHash` reads and `media_files.edge_hash` keeps, so another file that takes the name with
the same size and the same modified time to the second is told apart by its bytes. The change
time a CIFS mount reports follows the modified time and moved with neither on Debian 13, so
nothing else could tell them apart. The edge hash costs two reads of 64 KB on such a mount only,
and a stamp in a Staged Files entry keeps it as `source_edges`. A Linux CIFS client read about
740 KB ahead for those two reads, 0.31 s a stamp at 20 Mbit/s and 3 s at 2 Mbit/s, measured on
Debian 13 on 2026-12-03, so a check that compares only the size, the modified time, or whether the
file is there reads `FileStamp::ofWithoutEdges()`, which skips them. A check of a file another
computer may just have deleted or replaced reads `FileStamp::ofOpened()`, which opens the file and
stamps the open handle, because a network mount answers `stat()` from its attribute cache and an
open from the server. A staged output's own columns
hold only the original's size and modified time, so where the original's mount numbers no files
that last, the original's edge hash rides on the output's entries that replace it, as their
`source_edges`, and Accept Staged Output compares it there too. The output is kept beside the original under a name of its
own, or at its temp path for a caller that installs again, and the item fails with both paths
named. An install, an in-place edit and the app's own date fix note the file again, so a second
pass of the same item compares with what the first one left. Staged Files and Join Video Parts
ask the same `FileStamp` rule before they put anything in place. A failed install deletes
the output, except one Staged Files holds and a joined file. A held version goes back to its
temp path through `installHeldVersion()`, and `JoinedInstallUndo` puts back every move of a join,
so Accept can install them again.

Each install records a `FileReplacement` of the original path, the installed path, the trash
path, and whether the name changed on the item with `TaskRunFile::recordReplacement()`. A
second record is accepted only when it continues from the installed path, as a remux followed
by a subtitle embed does, and it collapses to the first origin and the latest path. Any other
second record is two installs clobbering each other and fails.

`OutputFileReconciler` applies the transitions after the task runs.

- Replace is derived from the recorded `FileReplacement`, never declared, so a rename cannot
  be lost between the processor and the database. A replacement at another path also has
  `KeptFileRecords::keepReplaced()` write down what Sonarr, Radarr, or Lidarr records for the
  original, so the new file gets that record after the manager's library scan, as
  [MEDIA_MANAGERS.md](MEDIA_MANAGERS.md) "Files Tabularr renames keep their records" says. A
  joined file names every part, which its `TrashJoined` outputs list, so it gets the record of the
  first part the manager lists on an episode, a movie, or tracks, even where it keeps the first part's
  own name.
- Move, Trash, Add, and their kin are declared by the task as `OutputKind` outputs, because the
  destination is something the task knows. A declared Move or Add path missing from disk fails
  the item.
- A row read the database did not answer, for a consumed file, a file a rename took along,
  or the path a move went to, fails the item with "The database did not answer about the file
  NAME, so Tabularr still lists it where it was.", because the row it could not read stays live
  and a later scan or task settles it.

| `OutputKind` | Means |
|---|---|
| `Move` | The file took a new path within the library. The old row is soft-deleted and a new row appended. A new name in the same folder records a rename, and a new folder a move. |
| `Trash` | The file went to the trash. |
| `TrashConsumed` | An auxiliary file the item's change absorbed, such as a sidecar embedded into its video. Its trash path is recorded, so it can be restored. |
| `TrashJoined` | A file whose content went into the item's new version, such as a later part or a part's subtitle in Join Video Parts. Its trash path is recorded, so it can be restored. |
| `MoveAuxiliary` | An auxiliary file the item's rename took along |
| `Add` | A new file of the source's identity: a subtitle a task extracts gets a line that names the source's video, and an audio track Extract Audio writes beside its video gets a line of its own on the same episodes |
| `AddIndependent` | A new file with its own identity, such as one episode split out of a multi-episode file. One that names the file it was cut from in `fromPath`, such as a part's subtitle cut from the original's, is no part of the split, and its fact carries the ID of that file. |
| `AddUntracked` | A file written outside every library, which no row records |

The contract: an item marked `changed` carries evidence, a recorded replacement, a declared
output, or a `MetadataChangeFact`. Otherwise it is marked errored with "output-identity contract
violated", which turns a silent downstream no-op into a failure at the task that caused it. A
replacement recorded on an item not marked `changed` proceeds and logs a warning, because the
install is physical evidence.

[MEDIA_IDENTITY.md](MEDIA_IDENTITY.md) states what each transition does to the identity chain,
and [TRASH_FILES_TRACKING.md](TRASH_FILES_TRACKING.md) where the original goes.

## The lab transfer matrix

The maintainer runs the engine against real shares and real failures on virtual machines, one
cell per run. A run configures the machine, launches the cell's task, waits for a terminal state,
and makes the six assertions below on the machine. A Windows cell runs in the machine's console
logon session, because a mapped drive and a stored share credential belong to that session. The
runner is not part of this repository, and this section is the reference for what its cells show.

The placement column is `temp_placement`: `beside`, or `custom-other` with `temp_dir` on another
device. The runner turns the debug log level on, which is what makes a rename log its
`TransferReport`, and scans the library first, so the identity counts it takes before the task
include every file the scan found.

| Condition | What happens | When |
|---|---|---|
| `baseline` | Nothing | |
| `rate5` | The node caps the guest's network at 5 MB/s | Before the launch |
| `netem-delay`, `netem-loss`, `netem-both` | `tc netem` on the guest's network card: 60 ms delay with 10 ms jitter, 1 % loss, or both with 5 % reordering | Before the launch |
| `linkcut50` | The node takes the guest's link down for 20 seconds | Half the source size staged |
| `serverblink50` | The node withdraws the NFS export for 30 seconds | Half staged |
| `enospc80` | A balloon file fills the staging filesystem | 80 % staged |
| `kill50` | `kill -9` of the worker holding the copy | Half staged |
| `grow` | 1 MiB appended to the source | Half staged |

A mid-copy condition watches the largest file in the staging directory and fires when it reaches
the fraction. The result line's `fired=` says whether the condition landed, and `offset=` how far
into the copy.

| Operation | Task | Launched through |
|---|---|---|
| `install` | `remux`, installed as a new version through `FileInstaller` | `POST /api/v1/jobs` |
| `rename-inplace` | `remove-words-from-track-titles`, an in-place edit | `POST /api/v1/jobs` |
| `case-rename` | `rename-from-mediainfo` | `POST /api/v1/jobs` |
| `trash` | `move-to-trash` | `POST /api/v1/jobs` |
| `edit-tracks` | `edit-tracks`, with a plan built from the file's own streams | The dialog route the browser posts to |
| `move`, `copy`, `import` | `move-files`, `copy-files`, `import-files` | The dialog route, with a destination |

### The cells

Each row is the shape a cell runs with and what its result shows beyond the six assertions.

| # | OS | Placement | Transport | Condition | Op | Size | What it shows |
|---|---|---|---|---|---|---|---|
| 1 | Debian | beside | local | baseline | install | 50M | The rename rung, with `secs=` as the fast task's time |
| 2 | Debian | beside | smb | baseline | install | 2G | `.tmp/` on a share is created, renamed from, and removed |
| 3 | Debian | beside | nfs | baseline | install | 2G | The same on NFS with the watcher on, and `watch=` carries its `MOVED_TO` or targeted scan line. |
| 4 | Debian | custom-other | smb | baseline | install | 2G | The stream copy rung with `size+windows` verification |
| 5 | Debian | custom-other | smb | rate5 | install | 2G | The stream copy at 5 MB/s |
| 6a | Debian | custom-other | smb | netem-delay | install | 2G | `attempts=` says whether CIFS absorbed the delay or the retry rung fired. The node samples the staging file, and the record holds the mount options before and after the qdisc. |
| 6b | Debian | custom-other | smb | netem-loss | install | 2G | The same under loss |
| 6c | Debian | custom-other | smb | netem-both | install | 2G | The same under delay, loss, and reordering, where `staged=` tells a slow copy from a wedged one |
| 7 | Debian | custom-other | smb | linkcut50 | install | 2G | The retry rung after a carrier loss, ending with one complete file |
| 8 | Debian | custom-other | nfs | serverblink50 | install | 2G | Whether a withdrawn export on a hard mount wedges the job. The record holds the worker's thread states at 360 seconds. |
| 9 | Debian | custom-other | smb-small | enospc80 | install | 2G | `temp_dir` on a 1 GB quota dataset: `attempts=` after no space mid-copy, and the source survives |
| 10 | Debian | custom-other | smb | baseline | install | 2G | `temp_dir` on a 1 GB quota dataset: the free-space check refuses before the encode, and a clean completion fails the cell |
| 11 | Debian | beside | smb | kill50 | install | 2G | The runner backdates the `temp_files` rows and runs `clean-up-tabularr-data` before the residue check, and `swept=` reports the ledger count |
| 12 | Debian | beside | smb | grow | install | 2G | `trash_dir` on another device, and the condition on its `.tmp/`: the source size check fails the trash hop's copy, and the runner reads the identity counts across the failed attempt |
| 13 | Debian | beside | smb | baseline | edit-tracks | 50M | A language edit, with the version tag on, applied in place, then renamed through `FileTransfer::rename()` for the version-tag bump |
| 14 | Debian | beside | smb | baseline | trash | 2G | `trash_dir` on another device: the trash hop takes the copy rung |
| 15 | Debian | beside | smb-nfs | baseline | move | 2G | A move across two mounts stages in the destination's `.tmp/` and unlinks the source |
| 16 | Debian | beside | smb | linkcut50 | move | 2G | An interrupted move leaves the source |
| 17 | Debian | beside | smb | baseline | copy | 2G | A copy through the dialog route, held to the six assertions alone |
| 18 | Debian | beside | smb-import | baseline | import | 2G | An import registers the file, so the identity counts change |
| 19 | Windows | beside | unc | baseline | install | 2G | The rename rung on a UNC share |
| 20 | Windows | beside | mapped | baseline | install | 2G | The same on a mapped drive, and removing `.tmp/` on a Samba share that hides it |
| 21 | Windows | custom-other | unc | rate5 | install | 2G | The copy rung from a share to the local disk |
| 22 | Windows | custom-other | unc | linkcut50 | install | 2G | The retry rung on Windows |
| 23 | Windows | beside | unc | baseline | trash | 50M | A read-only source: whether the unlink fails after a verified copy, and whether the copy is undone |
| 23b | Windows | beside | mapped | baseline | trash | 50M | The same with `trash_dir` on the local disk, so the trash hop is a copy |
| 24 | Docker | beside | bind | baseline | install | 2G | `method=` says whether an install inside the container, with `/data` on its own volume, renames |
| 25 | Docker | custom-other | bind | baseline | install | 20G | The free-space check refuses an output larger than `/data` before the encode |
| 26 | Debian | beside | smb | baseline | install | 2G | Whether Plex, Jellyfin, Emby, Sonarr, or Radarr lists an output that waits in `.tmp/`, with each server's own watching on and a library scan that names the folder, as `m8_plex=` and one more for each of the others. A listed output fails the cell. |
| 27 | Debian | beside | smb | baseline | case-rename | 50M | A case-only rename over CIFS from Linux, with its sidecars |
| 28 | Windows | beside | unc | baseline | case-rename | 50M | The same over a UNC path |
| 29 | Docker | beside | bind | baseline | install | 2G | Two bind mounts of one host filesystem share `st_dev`. The result line carries the install hop, and the trash hop's `TransferReport` in the job log reads `stream-copy` when `DeviceIdentity` vetoes the rename. |
| 30 | Windows | beside | unc | baseline | rename-inplace | 50M | A track title clean, with the version tag on, over a UNC path from a session that holds the credential renames the file and its sidecars |

`tools/case-rename-probe.php` calls `FileTransfer::rename()` and
`DeviceIdentity::sameDevice()` with no task around them, which is cells 27, 28, and 30 at engine
level.

### What every cell asserts

The runner makes them after the job ends, and the first that fails becomes the `FAIL`
reason. Every database read runs `sqlite3` on the guest against the guest's own file, read-only,
and the development machine never opens a guest's database.

1. Exactly one complete file under a real name. An install leaves one media file in the folder,
   `.srt` and `.nfo` aside, that is not empty and not byte-identical to the source. A move
   leaves no source. A baseline cell that ends `completed_with_errors` fails with the item's
   own error. A cell whose condition breaks the transfer and that ends with errors must leave
   the source whole, at its path or in the trash, at its original size.
2. No staging residue. A file anywhere under the library root whose name ends in eight hex
   characters, with or without an extension and the `.tabularr-part` ending after them, fails the cell, and so does a `.tmp/`
   that holds anything but its `.ignore` file. A `.tmp/` that holds only that file is reported as
   `residue=empty-.tmp` and passes.
3. The identity chain is unchanged. The counts of `media_titles`, `media_volumes`,
   `media_entries`, and `media_items` match the counts taken before the task. An import must
   change them. Cell 12 also reads them when the first byte is staged and
   when the task log records a failed copy attempt.
4. The log says what happened. The task log's `TransferReport` line gives `method=`,
   `attempts=`, `verify=`, the hop time, and `device=`. A `kill50` cell and a cell that expects
   a refusal have no report and say so, and any other cell without one fails.
5. The job reached a terminal state: `completed`, `completed_with_errors`, `failed`, or
   `canceled`. The runner checks it first. A job still running at the time limit fails as
   `WEDGED` when the staging file stopped growing, and as throughput collapse when it grew.
6. Time. `secs=` is the cell's wall clock and `hop=` the transfer's own duration. A hop within
   30 seconds of the time limit is marked void, because the copy finished when the condition was
   lifted at the deadline.
