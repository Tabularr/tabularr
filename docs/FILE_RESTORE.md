---
covers:
  - src/Library/Restore
  - src/Tasks/TrackEdit/TrackPropertyReverter.php
  - src/MediaProcessing/Pipeline/Services/MatroskaHeaderKeeper.php
  - src/Tasks/System/FileVersionRestorer.php
  - src/Tasks/System/FinishRestoresLauncher.php
  - src/Tasks/System/BackupCopyActions.php
  - src/Tasks/System/BackupCopyRestoreSystemTask.php
  - src/Tasks/Staging/StagedOutputReturner.php
  - src/Web/Presenters/MediaHistoryPresenter.php
  - src/Web/Views/partials/task-monitor-row.php
  - src/Web/Views/partials/trash-table.php
  - src/Web/Routing/FileRoutes.php
---

# Restoring a file the app changed

Restore puts back a version of a file the app replaced or trashed, and makes its
`media_files` row live again. A task that installs a new file keeps the one it replaced, because
the install swap moves the original into the trash before the new version lands. A task that
edits a file where it stands keeps no copy. This document is the reference for how a restore finds those bytes and undoes the change without losing data.

`App\Library\Restore\FileRestoreService::restore()` is the single authority. The task
monitor's Restore, the file-history timeline's Restore, the trash page's Restore, and
`POST /ui/files/{mediaFileId}/restore` call it. `FileVersionRestorer` sends a version with a
stored track edit to `TrackPropertyReverter` instead, as "A track edit made in place" describes.

## The recorded trash path

A row soft-deleted because its bytes moved to the trash records the absolute destination in
its `media_file_trash_entries` row, which `MediaFileLifecycleRepository::softDeleteFile()`
writes when it is given a trashed path. Reads join that entry in as `trashed_path` while the
entry is not marked removed, and [TRASH_FILES_TRACKING.md](TRASH_FILES_TRACKING.md) describes
the ledger. The recorded path is what makes a restore reliable.

- It survives a change of the `trash_dir` setting. The bytes do not move when the setting
  changes, so a path relative to the setting would go stale while an absolute one does not.
- It is unambiguous. Two titles can trash files of the same name, and `TrashPathProvider`
  renames a collision, so a trashed copy is not reliably named after its original.

`TrashSourceResolver::resolve()` reads the recorded path and answers a `RestoreSource`. A row with no
recorded path falls back to the `original` copy its run recorded in `task_trash_copies`, which
only a version older than `media_file_trash_entries` has. A path there is resolved exactly.
With no recorded copy, the version's own file name is searched for in the configured trash
directory, up to a bounded number of entries. A search answer carries
`RestoreSource::$recorded = false`, so the UI says the copy was found by name. The resolver
moves and writes nothing.

## The sequence

1. Refuse early. The version must be soft-deleted and have a path, its name must pass
   `LongNamePolicy::exactNameRefusal()`, and `WritePolicy::verdictFor()` must allow a write at
   its path. A dry run stops here with the destination it would use.
2. Resolve the source through `TrashSourceResolver`.
3. Clear the way by moving two things into the trash, never deleting them.
   - The live successor, found by walking `media_file_events` forward with
     `findForwardReplacement()`, up to 64 hops. It is found by lineage rather than by path,
     because an install often renames, so the original `a.mkv` is now `a [CMv1].mkv`. A row a
     scan ended as `changed` has no event, and the walk goes on from the newest row at its path.
     A hop or a row the database does not answer about ends the restore with that failure
     before any file moves, because reading it as no successor would put the version back
     beside the live file that replaced it.
   - For a subtitle Join Video Parts joined, the joined subtitle, found by
     `RestoredSidecars::joinedFrom()` beside the files that followed part 1 in the lineage. A join
     records no lineage event for a subtitle, so its name and the time its row was made say which
     one it is.
   - For a file Split Multi-Episode Files split, the parts and the files named for them, when no
     successor stands in its place. `MediaFileEventRepository::findSplit()` reads the newest
     `split` event, which `TaskRunHistory::recordSplit()` writes when the parts are installed and
     which names the parts, the subtitle files cut for them, and the original's subtitle files
     and other files, such as its NFO file and thumbnail, that went to the trash. Each part and
     each cut subtitle is followed through its own lineage, so one renamed since goes too and one
     already deleted is passed over. A part a media manager replaced at the same name, whose row a
     scan ended as `changed`, is followed to the newest row at its path. Then
     `RestoredSidecars::sidecarsNamedFor()` adds every live file with a row named for a part, such
     as a subtitle Bazarr wrote for an episode since or an NFO file Sonarr wrote, so none is left
     beside no video. A file named for a part that has no row yet, such as a subtitle downloaded
     since the last scan, gets one first through `ProcessedFileLineageService::recordAddedFile()`, so it
     goes to the trash with the part rather than stay behind. Each one retires
     with `rolled_back` and its trash path, as a successor does, and can be restored on its own.
   - Anything else at the destination path, tracked or not. A file the app did not put there
     is never overwritten.

   Every row these steps read, the successor's, a joined or a split part's subtitle's, and the
   live row at the destination, which `findLiveFileByPath()` reads before anything moves, is a
   `Result`, and a read the database does not answer ends the restore with that failure before
   any file moves. Reading it as no row would set a file aside and leave its row live, or put
   the version back beside a file that should have gone. A restore that a stopped run finished
   moving reads the same rows before it finishes the record change, and a failure there is the
   database's, never the copy's being gone.

   A title tag safety policy that protects either one refuses the restore before anything moves,
   as [TASK_ENGINE.md "Safety policies in a run"](TASK_ENGINE.md#safety-policies-in-a-run)
   describes, and so does an output that waits in Staged Files for one of them, through the
   `WaitingOutputs` port, because the restore would leave that output with no original to replace.
   Restore File Version asks the same of the version's own path before it writes back a track
   edit, which the restore service never sees.
4. Move the bytes back with `FileTransfer::move()` and `preserveMtime`, and give a file whose
   size and edge hash match its row the row's mtime, so the next scan does not read the file
   again. `FileInstaller` dates the copy it trashes to the install. On Windows a trash copy with
   the read-only attribute on another drive than the library, or a file the restore would set
   aside to a trash on another drive that has the attribute, is refused at step 2, before any
   file is moved aside or copied, and the restore fails with the engine's sentence, which says
   how to clear the attribute, as [FILE_TRANSFER.md](FILE_TRANSFER.md) "The ladder" says.
5. Retire a tracked file that stood at the destination with `rolled_back` and its own
   recorded trash path.
6. Apply the database change in one transaction,
   `MediaFileLifecycleRepository::restoreTrashedVersion()`. The successor is soft-deleted
   first, with `rolled_back` and a recorded trash path of its own, so the path never has two
   live rows and the restore is itself undoable. The restored row goes live with no
   `deleted_reason`, and its trash entry is marked removed with `TrashRemovalReason::RESTORED`.
   The row keeps the size and mtime it recorded, because a version's stats are written once,
   and a restored file whose stats differ is a changed file to the next scan. An empty edge hash
   on a row whose stats agree is then filled from the file.
   The successor hands its release facts back, which
   [FILE_RESTORATION.md](FILE_RESTORATION.md#satellite-data-of-a-revived-row) tabulates.
7. Rename back the sidecars of a video whose successor had another name, through
   `RestoredSidecars::renameBack()`. Only a sidecar whose old path has a row last deleted as
   `renamed` follows, because the install that made the successor renamed it. A sidecar added
   since then belongs to the successor and stays, and so does one whose old name is taken.
   Each keeps its release facts, and the row New Subtitles holds of a subtitle follows it. The rows
   of the sidecars are read before any of them moves, and when the database does not answer, every
   sidecar keeps the name the replacement gave it, because a sidecar renamed with its row left at the
   old name would be listed where no file is.
   A split's original brings back the subtitle files and the other files its `split` event
   says went to the trash with it, each through the same restore, so its own row goes live again and its New Subtitles
   row lists again in the state it had before the split, because the split left that row as it
   was. A file already live, or deleted since for another reason, is passed over, and one
   whose name another file holds now stays in the trash rather than set that file aside. A
   file restored this way queues no completion of its own, and the result's `subtitles`
   sentence, which Restore File Version adds to its message, says which came back and which
   stayed. A restore that stopped after its move and before its record change brings them back
   when the next restore finishes it.
   A video, a disc image, or an audio file brings back the NFO files a trash move took with it.
   Move to Trash takes what `VideoNfoFiles` decides, which is an NFO file named for the video, and
   the folder's `movie.nfo` when the video was the last video or disc image in its folder. Delete
   Title takes what `TitleNfoFiles` decides once the title's files stayed in the trash, which is
   every NFO file of a folder in which no video, disc image, or audio file stays, in it or below it,
   or in a linked folder below it, each with the first file the run moved from that folder or below
   it, and from a folder that holds another title's files, or from a library's own folder, only the
   NFO files named for a video it moved. A library that lists NFO files as files of their own hands
   Delete Title each of the title's NFO files as an item of the run, which goes to the trash with
   the file `TitleNfoFiles::ownerAmong()` chooses among the run's files, the same way, and Move to
   Trash hands each one to the video `VideoNfoFiles::ownerIn()` chooses among the run's videos in its
   folder, whichever of the two the run reaches first. The row of such an item counts it changed and
   says "Moved to the trash with" and the video's file name, and a dry run's says "Would move to the
   trash with" it, in both tasks. Each is a
   `task_trash_copies` row of role `trashed_with` with the file's `media_file_id` and its
   `original_path`, which the batch that moved it writes from the owed record through
   `TrashedWithMoves` once it recorded its own files, so a run that ends normally leaves no such
   move to Record Trash Moves. A move Delete Title holds for a title until the title leaves its
   media manager waits for that release, and a run that stops first leaves the move to Record
   Trash Moves, which writes the same row. That holds where the library lists the NFO file too: `OutputFileReconciler`
   soft-deletes the NFO file's own row with no trash entry when the item carries
   `OutputFileReconciler::TRASHED_WITH_ITEM`, and `OwedTrashRecordSettler` soft-deletes it the same
   way when the row is still live, so the Trash page lists the copy once, as trashed with its video,
   and `RestoredNfoFiles` makes the row live again through
   `MediaFileLifecycleRepository::restoreTrashedWithAt()` once the file is back. The restore records the owed moves of the file it
   restores first, through `OwedTrashMovesOfFile`, as Record Trash Moves would, each move whose run
   ended and that no Staged Files row holds, so a restore in those seconds finds them too. Settings,
   Trash names such a copy "Trashed with" and the video's file name, where a copy of another role says
   "Copy of". `TrashCopyRepository::trashedWith()` reads them, and `RestoredNfoFiles::putBackWith()` moves each
   copy back itself when nothing stands at its path, because `BackupCopyRestorer` restores through this
   service. One whose path another file took stays in the trash, where Restore on the Trash page puts
   it back on its own. A restore that stopped after its move puts them back when the next restore
   finishes it, as `finishStoppedRestore()` does.
   A part put back on its own after its original's restore set it aside brings back the files set
   aside with it the same way. No event names them, so `RestoredSidecars::setAsideWith()` reads
   them from the rows that retired as `rolled_back` within a minute of the part, either beside it
   and named for it or in its own folder of a `Subs` folder, through
   `MediaFileRepository::findDeletedBetween()`. Only a video that retired as `rolled_back` and
   comes back alone reads them.
8. Do the bookkeeping, each part best effort. Snapshot the successor's MediaInfo into
   `media_file_snapshots` and then purge its regenerable data, drop the restored row's own
   snapshot because its stored MediaInfo is current again, refresh mediainfo for the restored
   row and the sidecars renamed back, give a restored subtitle file and the tracks of a restored
   video the rows New Subtitles holds of the version they took the place of, each checked only where
   a check stands on it, as [SUBTITLE_MANAGER.md](SUBTITLE_MANAGER.md) "How a check is kept" says,
   have each checked subtitle file that stays beside a restored video wait where no check stands
   with that video,
   record a `media_file_events` row with
   `kind = 'restored'`, and queue the completion through `RestoreCompletionQueue`, which
   `FinishRestoresLauncher` implements as a task that tells Sonarr, Radarr, Lidarr, and the
   media servers the file is back.

The event points from the successor to the restored row, like every other lineage edge, so
the file-history modal keeps both in one chain. A restore with no successor records the
restored row as its own subject.

## Failure modes

| Fails at | State left behind |
|---|---|
| Clearing the way | Every file already moved is moved back, and nothing in the database changed. |
| Moving the bytes back | `undoDisplacement()` puts each displaced file back. A file that cannot go back is logged with both paths, and stays in the trash. |
| The database change | The bytes stay restored, because they are where the user asked for them and a scan adopts them. The failure is reported as a database failure. |
| The bookkeeping | Logged. The restore has committed and is reported as done. |
| A process that ends after a copy to another disk took the path and before the trash copy went | The next restore finds the same size, time, and bytes at the path with `FileTransfer::isStoppedMove()`, which answers only for a trash on another disk whose files have numbers, and finishes that move, rather than setting the copy aside. A process that ends inside that finish leaves the trash copy under a `.move-finishing` name, which the next restore gives its name back with `FileTransfer::putBackSetAsideSource()` before it looks for the copy. One that ends after the move and before the record finds the version at its path and finishes the record. |
| A process that ends between clearing the way and moving the bytes back | The displaced file's owed trash record names the role `replaced` and the restored path, so Record Trash Moves puts it back while the path is empty, and the restore can run again. TRASH_FILES_TRACKING.md covers the record. |

Media identity is untouched throughout. The restored row is the `media_files` row it always
was, on the same `media_items` chain, which [MEDIA_IDENTITY.md](MEDIA_IDENTITY.md) describes.

## A join stopped while it installs

Join Video Parts replaces part 1 with the joined file under another name, so its install takes a
file out of the folder and puts a different one in its place. A run can stop at any point of that
install, from a kill, a power cut, or a run time limit, so the moves are ordered so that every
point a run can stop at leaves a folder that Accept can finish and Reject can put back whole. The
join's row on the Staged Files page is the record of what is left to do.

The row exists before the first move. A join that waits for review has had its row since the
parts were joined, and a join that Finished Output installs at once writes its row through
`StagedOutputHolder::recordBeforeInstall()` before the install, as a split does, and deletes it
once the install is done. The row names every move with both of its paths:

| Entry | Moves from | Moves to |
|---|---|---|
| `JoinedSidecar` | A joined subtitle in `.tmp/` | Its name beside the joined file |
| `Joined` | The joined file in `.tmp/` | Its name in the folder |
| `Archive` of kind `TrashJoined` | Each later part, and each part's subtitle | Its trash path |
| `FollowingSidecar` | Each other file named after part 1, such as its NFO file and its thumbnail | The same name after the joined file |
| `ReplacedPart` | Part 1 | Its trash path |

Join Video Parts chooses every trash path when it joins the parts. The files named after part 1
are listed just before the install, because a media manager may write one while the join waits,
so Accept lists them again, adds the ones the row does not name yet, and writes the row before it
moves anything. A trash path that another file took while the join waited is chosen again at the
same time, so a path the row names is always the path the file goes to.

The install makes the moves in the order of the table. Before the first one, each file that goes
to a trash on another disk is copied there, so its later move into the trash is the delete of the
file in the folder, which a stop cannot leave half done. The joined subtitles and the joined file
then take their names beside part 1, which is still in the folder. The later parts and the
subtitles go to the trash, the other files named after part 1 take the joined file's name, and
part 1 goes to the trash last. The joined file becomes part 1's new version only in the database
change after the last move, so until then part 1's row stays where it was, and the joined file is
a file the database does not know yet.

A move is done when its source is gone and its destination holds a file, and the install asks
that before each move, so an install that runs again passes over every move a stopped one made. A
file in the trash is told by its size, because a move between disks dates the trash copy to the
move. A copy made ahead whose source is still in the folder is finished rather than made again.

Accept puts the rest in place from any of these states. Part 1 is then either still in the folder
as it was joined, or already at its trash path with the joined file at its name. In the second
case Accept looks at the joined file in part 1's place, because part 1's path holds nothing, but
the run keeps part 1's path as its item, so the install it runs makes only the database change
that is left and makes it on part 1's own row. "A split stopped while it installs" says how the run
keeps such a path.

Reject puts every part back, and undoes the moves in the reverse order of the table, each one only
when it was made. Part 1 comes back from the trash with the modified time its row records, the
files named after part 1 take part 1's name again, the later parts and the subtitles come back
from the trash with their times, a copy made ahead that was never finished is deleted from the
trash, and the joined file and the joined subtitles go back to `.tmp/`. From there Reject moves
them to the trash as it moves any rejected output. A move Reject cannot undo keeps the row, with
the moves it already undid undone, and its message names the file, so Reject can run again.

A file that a stopped install left in the trash has an owed trash record, which Record Trash Moves
settles once the run has ended, as [TRASH_FILES_TRACKING.md](TRASH_FILES_TRACKING.md) describes.
Record Trash Moves leaves a record alone while a Staged Files row names its trash path, because
that row's Accept or Reject settles the move. Without that, it would record part 1 as a file
deleted to the trash while Accept is still to make the joined file part 1's new version. The
same holds for a split, whose original and the files that go to the trash with it are moves its
row names.

One moment is left that no row covers, the same one every install has. A run deletes the row as
soon as the install returns and makes the database change a moment later, so a run that stops
between the two leaves the files as Accept would have and no row. Record Trash Moves then records
part 1 as a file in the trash, which Restore can bring back, and the next Library Scan finds the
joined file as a new file.

## A split stopped while it installs

Split Multi-Episode Files puts its parts into the folder beside the original and then sends the
original to the trash, so a run that stops in between leaves a folder that holds some parts, and
perhaps no original. A split that waits for review has its Staged Files row since the cut, and one
that Finished Output installs at once writes its row through
`StagedOutputHolder::recordBeforeInstall()` before the install, so the row is there after any stop.
A run that replaces a split that waits in Staged Files writes no row, because the waiting row
stays until the new parts are in place, as docs/TASK_ENGINE.md "Staged output" gives.

`StagedOutputInstaller` makes the moves in this order:

| Entry | Moves from | Moves to |
|---|---|---|
| `Part` | Each part in `.tmp/` | Its name in the folder |
| `PartSidecar` | Each part's subtitle in `.tmp/` | Its name beside the part |
| `Archive` of kind `Trash` | The original | Its trash path |
| `Archive` of kind `TrashConsumed` | Each file that goes with the original: the subtitles the split cut, the NFO file, the thumbnail, and the pictures of the `.trickplay` folder named after it | Its trash path |

Accept puts the rest in place from any of these states, because a part already at its name and a
file already at its trash path count as done.

Once the original has gone to the trash, its row is still live at the path it left, because the
database learns of the install only when it ends, and that path holds nothing. Accept then takes
the original at its trash path, through `AcceptStagedOutput::relocatedSource()`, as it takes a
join's part 1 at the joined file. The run keeps the original's path as its item for three reasons
that each lose the split otherwise: file discovery leaves out a named file that is not at its
path, unless the task says where it is now; the launch trades such a path for another live file of
the same item through `StaleTargetResolver`, which is often the original's NFO file, unless the
task says where it is now; and the run books its result on the item's row. So the files that were
still in the folder go to the trash after the original, the original's own row ends as `trashed`
with the trash path, where Restore finds it, each part gets a row, and the Staged Files row is
deleted.

The file at the trash path is the original only when it has the size and the modified time the
split read, which a move to the trash keeps, also to another disk. Its identity is not asked,
because a copy on another disk is another file. A file there of another size or time fails the
run with "The original changed after its output was staged. Reject the output and run the task
again.", moves nothing, and leaves the row for Reject. An original that is in neither place is a
file the run does not find, as it is for any task.

While the original is at its trash path and its own path holds nothing, *Original* on the Staged
Files page plays the copy at the trash path, as the trash page plays a trashed version.
`SplitOriginalInTrash` names the `Archive` entry of kind `Trash` that holds that path, the page
passes its index, and `StagedOutputLocator` serves that entry's trash path only while the
original's path holds no file, through the guard that answers for a silent share, so the request
never names a path.

Reject puts the folder back as it was before the split, through `SplitInstallUndo`, before it
deletes the outputs as it deletes any rejected output. It brings the files of the original back
from the trash in the reverse order of the table, each one only when it was moved, and makes the
`.trickplay` folder again when the install had removed it. Every file comes back with the modified
time it had before the split, because the engine keeps a file's time in its trash copy and on the
way back, also on another disk, and the original and each subtitle the split cut also get the time
the row records. A run that was ended while it copied one of these files to a trash on another disk
left the part-made copy in the `.tmp/` folder of the trash, which Reject removes through
`FileTransfer::removeAbandonedCopies()`. Only once every one of them is back does it move the parts and
their subtitles from the folder back to `.tmp/`, so a Reject that fails partway never leaves a
folder with neither the original nor the parts. From `.tmp/` the parts go to the trash as
rejected outputs.

A part's name is an episode's name, and a media manager may put another file under it while the
row waits, so Reject takes a part out of the folder only while the parts, in the folder and in
`.tmp/`, hold together the bytes the row recorded when the split was made. When they do not,
Reject moves nothing, the row stays, and its message names the parts in the folder. A move Reject
cannot undo keeps the row too, with the moves it already undid undone, and its message names the
file, so Reject can run again.

Until the install ends, the database knows nothing of it: the original's row stays live and the
parts have none, because the outputs are recorded once the install returns. Record Trash Moves
leaves the trash paths the row names alone, as "A join stopped while it installs" says, so once
Reject has brought a file back, the record its move owed finds nothing at the trash path and is
dropped.

## A track edit made in place

mkvpropedit changes an MKV where it stands, so an in-place edit parks no bytes and there is
nothing for `restore()` to move back. `TrackEditApplier` and `CleanTrackTitles` read the tracks
and the segment title with mkvmerge before the edit, and `TrackPropertyRecorder` reads them again
after it. The difference, with the file's size and modification time, goes in
`task_track_reverts` in the main database, keyed by the old version's `media_file_id`, with the
edit's version in `output_media_file_id`. A newer edit of the same version replaces the record.
The record names a track by its UID, or by its position, as `#N`, when it had no UID before the
edit. mkvpropedit gives such a track a UID when it edits the file, so the read after the edit and
both reads of the write back key a track by its position wherever the record does.

`TrackPropertyReverter::check()` answers whether that record can be written back. It refuses
when the edit's version is no longer live, when library access refuses a write, when a safety
policy blocks changes to the file, and when the size or modification time differs. `revert()` also refuses when the tracks no longer hold the
values the edit gave them, because a date can be set back. It writes the old values with
mkvpropedit, reads them back, and calls `replaceProcessedFile()` with `rolled_back`, because a
file changed at its own path gets a new `media_files` row and no row of the table is rewritten.
The file keeps its current name. The record is then deleted, and `finishRestore()` runs the
same steps as a restore, except that a checked subtitle beside the video stays checked, because the
picture and the sound are the same. The write runs with the shared `MkvPropEditProcessor`'s dry run and
finalize settings off, and puts them back after it, so the next edit reads the settings it was
given.

An edit that fails leaves the file as it was, whichever task made it. mkvpropedit voids the old
tracks before it writes the new ones, so an edit that a full disk, a time limit, or a Cancel ends
between the two leaves an MKV with no track. `MkvPropEditProcessor` therefore runs its commands
inside `MatroskaHeaderKeeper::edit()`. It asks `MatroskaLayout` which bytes the edit can change,
which is everything outside the clusters that hold the picture and the sound, reads them into a
`KeptMatroskaHeader`, and puts them back when a command fails or the file afterwards holds fewer
tracks. The date goes back too when every byte did.

They go back only into the file they were read from, because Sonarr or a person can replace a file, or
another program can go on writing it, while mkvpropedit runs, and the old header would damage the new
file. The keeper knows the file by a little of its picture and sound, which
`MatroskaLayout::contentPlaces()` names and no edit of the header changes. A file that holds other bytes
there is left alone, and the row says so. A file that cannot be read, as on a network share that drops
for a moment, is tried again for up to ten seconds, and its bytes go back once it answers. When it still
cannot be read then, its row names the file and says that it is damaged, because it may stand there with
no track. What another program added at the end of a file that is still being written stays there.

`StopHold` holds a stop that arrives during the edit until the file is whole, and the stop then takes
effect. Whoever stops a worker ends it two seconds after asking, so the edit runs inside
`InPlaceEdit::during()`, whose lock on `runtime/in-place-edit.lock` gives the worker up to a minute, as
TASK_ENGINE.md describes. The bytes are kept in memory up to 16 MB and read from a file past that,
because a task worker has 128 MB and the fonts of one anime episode can take more. A
btrfs disk that is full refuses to cut off what the edit wrote at the end of the file, so the file
keeps those bytes after its last element, where a player ignores them, and the row says how many. The file under
`runtime/mkv-edits/` that the next paragraph describes then holds those bytes alone, as `KeptHeaderFile::owe()` writes it, and
`StoppedMkvEditsDuty` cuts them off once the disk has room. It cuts only a file of the same size and date, with the same
picture and sound, whose end holds those bytes and no other, and forgets any other. It writes nothing on the Events page, because
nothing was wrong with the file. Another edit that fails on the full disk owes what both edits left.

A power cut, or a system that kills the worker, leaves nobody to put the bytes back, so they are on the disk
before the edit starts. `KeptHeaderFiles` keeps one `KeptHeaderFile` for each video that is edited, under
`runtime/mkv-edits/` in the data root, with the video's path, size, date, and layout, the picture and sound it is known by, the
bytes themselves, and a checksum that is written last. The file is synced before mkvpropedit runs, the video is synced
after it, and then the file is deleted. The process that edits holds a lock on it, which the system gives back when
the process ends in any way.

`StoppedMkvEditsDuty` looks for such files when the background runner starts and every minute after, and the next edit of the
same video looks for its own, under another name of the video too. `MatroskaHeaderKeeper::settle()` puts the bytes back only into the
file they were read from, and only where `MatroskaEditCheck` says that the edit stopped halfway. mkvpropedit takes a part out,
writes it again, and only then has the SeekHead name its new place, so a kill between two of its writes leaves a SeekHead that names
a place where the part no longer stands, a part that no SeekHead names, a file without its title part or its tracks, or bytes that
are no element. An edit that takes a part out for good leaves a header that holds together. So an edit that had finished when the
power went stays, and so does what a person took out of the file or changed in it since, as with MKVToolNix, and only the kept file
is deleted. Two cases are left. A file that a stopped edit damaged and another program changed since, in a part the edit does not
write, is left alone, and a warning names it. And where only the tags are gone and no SeekHead ever named them, a stopped edit and
their removal leave the same bytes, so they go back only when the video was last written within ten seconds of the kept file.

A worker that is killed leaves its mkvpropedit running, so the duty and the next edit wait until neither the video nor the kept file
was written for a minute. A video that is no longer where it was edited is looked for where the library has it now, through
`LiveFileFinder::placeOf()`: under the name that Sonarr, Radarr, or a person gave it, or in the trash. What was put back is one warning, which
the Events page shows with the video's path. A video that cannot be read or written, as while its share is not
mounted yet, is tried again after a minute and then after twice as long each time, up to an hour, and is forgotten once
it has not been there for 30 days. An edit whose own process could not put the bytes back leaves its file too, so the
video is put back once its share answers. Where the data root has no room for the file, the edit runs without it.

Only the newest edit of a file can be written back, because each record names the version it
made and that version stops being live once anything replaces it. The record does not age
with the run's history. `TaskHistoryPruner` deletes it once its output is no longer live, and a
purge deletes it with either file it names.

## A backup copy on the Trash page

A row of `task_trash_copies` has no `media_files` row of its own to make live, so
`FileRestoreService` does not apply. `BackupCopyActions::fromRecord()` decides what the row's
button does from the copy's record alone, through `BackupCopyRestorer::checkRecord()`, because a
web request must not open a path on a share that may be silent. The launch asks the record
again, and the task's `BackupCopyRestorer::restore()` runs `check()`, which asks the disk too,
so a state that moved on is refused when the job runs.

| Copy | Button | Where it goes |
|---|---|---|
| Any copy with an `original_path` | Restore | That path |
| A subtitle track a task took out of a container, roles `extracted_subtitle`, `cleaned_subtitle`, and `converted_subtitle` | Restore | A sidecar beside its video. `ExtractedSubtitlePathPlanner` names it from `track_json`, as Extract Subtitles names one, with the extension the copy has. A copy with no `track_json` is named from its own name, without its variant marker |
| `fixed_audio` | Restore, grayed out | Nowhere. The reason names the file's original copy, which undoes the fix |
| `failed_output` | Restore, grayed out | Nowhere. The output never had a place in the library |
| `original` with no `original_path`, older than the media ledger | Restore | Through `FileRestoreLauncher`, because a version restore makes its row live again |
| `rejected` | Return to Staged Files | Back to Staged Files, never over the live file |

A run records the file it started from, and installing its result ends that row, so a track
follows `FileRestoreService::liveSuccessorOf()` to the video that stands there now.

`BackupCopyRestorer::check()` refuses a name past the limit, a path `WritePolicy` refuses, an
unreachable library, a copy gone from the trash, a track whose video is gone, a destination
holding a file a safety policy protects, and a copy whose file a purge removed, because the app no longer tracks that title.
`BackupCopyRestoreSystemTask` also refuses, before it calls `restore()`, when an output waits in
Staged Files for the file at the destination, and names the task whose output waits. `restore()` moves a file at
the destination to the trash first and records it as a `replaced` copy, so a restore never
overwrites a file and can itself be undone. If the move fails, that file returns, and a file that cannot return stays in the trash as a recorded `replaced` copy. The copy's row
is then deleted, and `BackupCopyRestoreSystemTask` queues a Library Scan of the folder, which
updates the index.

`StagedOutputReturner` handles a rejected output, and [TASK_ENGINE.md](TASK_ENGINE.md#staged-output)
states its rules.

## Where it is offered

| Surface | Subject | Enabled when |
|---|---|---|
| Task monitor row | The run's input file | The task is not [Move Files](../site/content/manual/manage-tasks/move-files.md), the original is soft-deleted, and the run kept something: a stored track edit or a recorded trash path that still exists. A stored track edit is enabled when `TrackRevertCheck::blocker()` raises no refusal, the same check the file history modal runs. |
| File history modal, per version | That version | Its `deleted_reason` is `processed`, `trashed`, `folder_trashed`, `rolled_back`, or `media_manager_upgraded`, the resolver finds its bytes, and library access allows a write at its path. A stored track edit is enabled when `TrackPropertyReverter::check()` raises no refusal. |
| Trash page row | The trashed file | The ledger entry is not removed, `is_file()` finds the copy, and library access allows a write at its path. |

A version with no trash entry and no stored track edit never had a copy, so it shows no control
and reads "No copy was kept", and so does a task monitor row in that state. A version that kept
a copy which is gone, or one library access refuses, still shows the control, inert, with the
reason as its tooltip. It uses `aria-disabled` rather than
`disabled`, because Chrome suppresses pointer events on a disabled control and with them the
tooltip that carries the reason. A moved or renamed version shows no control, because its
successor holds the same bytes.

Restorability is a fact about the row. No task-level flag gates the button.

## Why restore is a service and not a task

The batch engine cannot carry a restore, for two reasons.

- The engine registers every input it touches. `BatchItemProcessor::resolveIdentityRow()` and
  `LiveFileRegistrar::register()` create a full identity chain for any path they do not
  track, and a restore's input is a path inside the trash, so the engine would create a title
  named after the trash folder.
- The engine sees only live rows. `register()` looks an input up with
  `findLiveFileByPath()`, and the row a restore revives is soft-deleted, so the engine would
  write a second row for the same bytes and cut the version chain the timeline is built on.

A restore is a sub-second click with inline feedback, so it needs no run to monitor. It
reaches the file's history through its `restored` event.

## Previewing a trashed copy

`GET /ui/files/{mediaFileId}/trashed-serve` and `/ui/files/{mediaFileId}/trashed-mediainfo`
address a superseded version by its row, and `TrashSourceResolver` finds its copy.

A companion file uses `GET /ui/trash-copies/{id}/serve` and `/ui/trash-copies/{id}/mediainfo`,
addressed by its `task_trash_copies` row. `TrashCompanionLocator` reads the row and
`TrashLocations` resolves its path, which must sit inside a recognized trash root. A missing
row or copy answers 404. The request carries no file name or path, and a bare-basename entry
has no preview.

Both play as a library file plays. A trashed version converts and reads its embedded
subtitles through its row's own routes, and a companion file through
`/ui/trash-copies/{id}/hls/…` and `/ui/trash-copies/{id}/embedded-subtitle`, which read the
same resolved path. [VIDEO_PREVIEW_PLAYBACK.md](VIDEO_PREVIEW_PLAYBACK.md#files-without-a-library-row)
describes them.

The compare, `GET /partials/files/{beforeId}/compare/{afterId}`, reads a subtitle's two
versions through `PlayableFileLocator`, so a replaced version is read from the copy
`TrashSourceResolver` finds and a live one only inside a library root. File History and the
task monitor draw a subtitle's Compare only while that copy is still there. A video or audio
file's MediaInfo compare reads a live version's stored record, probes a replaced version's
copy through `MediaInfoVersionReader`, the same `TrashSourceResolver` lookup, and falls back
to its MediaInfo History snapshot once the copy is gone. Its Compare shows while either is
there. `ComparableVersions` decides which two versions File History compares. The newer one is the next
version of the line with other content, by size and edge hash, and each side is read from whichever row
of its content still has the file, its copy, or its snapshot, because a rename or a move leaves a row
nothing is kept for. Where the next version cannot be read, no Compare shows, and never one against a
later version. The dialog reads both sides by the same rule, so a link to the row a rename left, as the
task monitor draws it, opens the file at its new name, and names the task that made the version. A split's parts are accepted only as the outputs its run recorded. A subtitle file that
waits in Staged Files is compared by `GET /partials/staged/{id}/compare`, which shows the diff its
Changes panel shows, between the library file and the output that waits, read through
`StagedChangesPresenter`, so the task monitor offers it while the row waits.

A subtitle track a run wrote into a video is compared with the track it was made from by
`GET /partials/files/{mediaFileId}/subtitle-tracks/compare` and
`GET /partials/staged/{id}/outputs/{index}/subtitle-tracks/compare`, which find the video as its
player does through `PlaybackSubjects` and read both tracks out of it with ffmpeg in
`SubtitleOutputCompareReader`, on the clock the file holds, and then move both by the start the
player takes off. Each starts a process, so each takes the page's token.
