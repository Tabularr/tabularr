---
covers:
  - task:b985d9d8
  - src/Web/Controllers/UploadController.php
  - src/Web/Services/UploadPlanBuilder.php
  - src/Web/Services/Files/DownloadFileLocator.php
  - src/Core/Files/UploadStaging.php
  - src/Tasks/User/Manage/UploadFiles.php
  - src/Web/Views/partials/ctx-dialog-upload.php
  - web/assets/js/app/file-upload.js
---

# Browser upload

A browser uploads files into one library folder as an `upload-files` task. The task starts
when the upload does, waits for each file's bytes, and gives every file a history row once it
is in place. The desktop shell imports instead, by path, which needs no upload.

## Flow

| Step | Where | What happens |
|---|---|---|
| Choose | `ctx-dialog-upload.php`, `app/file-upload` | Upload Files… under a folder row's File submenu, or Upload Files Here… under a file row's, which uploads into the file's folder, [Upload Files](../site/content/manual/manage-tasks/upload-files.md). Each picker choice or drop adds to the list. A repeated name updates its existing row, and each row has a remove button. A drop holding a folder is refused. A dropped file reported as 0 B is held until removed or chosen again from an extracted folder. The dialog offers Ask Connections to Rescan as Copy does. A folder outside every library is refused by its spelling before the disk is asked about it, so a link that names a share on another computer makes no connection. A folder inside a library is then asked about on the disk, so one that a link leads into a folder SECURITY.md "Folders that run programs at sign-in" lists is refused with the reason before anything is staged. Each file's own path is then read the same way, so a file whose name is one that list holds, such as `.zshrc`, is refused before its bytes are sent rather than at the move into place. |
| Check | `POST /ui/upload/conflicts`, `UploadPlanBuilder::conflicts()` | Names the chosen files already in the folder. The dialog marks each one in its list. |
| Launch | `POST /ui/upload`, `UploadPlanBuilder` | Validates the folder, the names, the names already present under the chosen policy and the free space. Creates one empty staging file per file, then queues the task. |
| Send | `PUT /ui/upload/{id}/{index}?offset=N` | The browser sends each file in order, one 4 MiB chunk per request, with the chunk's CRC-32 in `X-Upload-Checksum`. |
| Receive | `UploadStaging::append()` | Writes the chunk at the offset where the staging file ends and keeps it only when the checksum matches. The last chunk is fsynced and then marked complete. |
| Install | `UploadFiles::provideFiles()` | Waits for each file's completion marker, renames it onto its real name, and registers it through `LiveFileRegistrar`. |
| Record | the batch pipeline | Each installed file is processed like a discovered one, declared `AddIndependent`, and gets its history row and its Media Table row. |

## Names already in the folder

The dialog offers Replace Existing Files and Keep Both Files, and neither opens checked.
Checking one clears the other. The policy travels in the plan as `on_conflict`. Under
Replace sits Move Replaced Files to Trash, which also opens clear and travels as
`trash_replaced`.

| Policy | Box | At the launch | At the install |
|---|---|---|---|
| `stop` | neither | refused with a count, and the dialog holds Upload | a name taken since the launch discards the upload of that file |
| `replace` | Replace existing files | a folder under the name is refused | once no task is changing the file, the upload overwrites it, and its row is soft-deleted as `upload_replaced` before the upload registers |
| `replace` with `trash_replaced` | Move replaced files to trash | a file the trash would refuse refuses the upload | the file goes to the trash first, then the upload is renamed into place, and the row records the trash path. A rename that fails moves the file back |
| `keep_both` | Keep both files | the entry takes the first free `Name (n).ext`, skipping names on disk and names in the upload, and a subtitle uploaded without its video takes `Name.n.en.srt`, with the number before its language and flags as Upload Subtitles places it, because a number after them hides the language | as for a new name |

A title tag safety policy that protects a file the upload would replace refuses it at the launch,
and at the install it discards that upload.

Without the trash box the replaced file is not kept. Either way its row stays in the file's
history, and the upload gets a new row, because the old row's size, mtime, and edge hash
describe bytes that are no longer at that path. The old row keeps its MediaInfo as a
snapshot in `media_file_snapshots`, taken when it is retired, because the next scan of the
folder deletes the MediaInfo of every retired row there.

The trash box is off by default because the reader chose each replaced file in the dialog
and saw its name, which is not true of a bulk task working through a library root. It is
disabled, with the reason in a line under it, when the folder's trash is unavailable or its
library path is not a Movie, Series, or Music path. `TrashFileMover::refusalFor()`
answers both without creating anything. A trashed replacement is listed under Settings, Trash as Deleted by
user, and a restore there moves the upload aside to the trash and puts the original back.

## A file another task is changing

A replace waits for any task that is changing the file, and then replaces it. Without the
wait, a conversion or remux running on the file would finish afterwards and install its
output of the old bytes over the upload.

- Before the trash hop and the overwrite, the install takes the run's `FileMutationClaim`
  on the replaced file's `media_file_id`. That is the claim a mutating task takes at
  mutation time, so a folder-wide or filter-driven conversion is covered as well as one
  launched on the file.
- The wait lasts up to `tasks.file_lock_timeout_seconds`. A file still held after that is
  left alone, and the upload of it is discarded and counted failed.
- The name is checked again under the claim. A file the holder renamed away leaves the name
  free, and the upload lands as a new file.
- The claim covers only a file the upload replaces. A new name has nothing to claim.

`upload-files` stays `mutatesFiles: false`. That flag is per task, so it would run every
entry through the launch path checks and the title-tag guard, and most entries are new
names. The title-tag guard takes 27 s for 500 paths on a 700k-file library, and past about
500 paths SQLite refuses the query as too deep.

## Staging

A file stays under a staging name until every byte has arrived and been verified.

- The staging file is `<folder>/.tmp/.upload-<staging id>-<index>.tabularr-part`, a
  `TempDirectoryNames::waitingName()` as every file that waits has. The walk, the scan exclusions, and
  the watcher never see `.tmp/`. A library scan that names `.tmp/` itself has Plex read it, but no
  server lists the file, because `.tabularr-part` is the ending of no media file. See
  [MEDIA_SERVERS.md](MEDIA_SERVERS.md#what-each-app-reads-in-a-hidden-folder). An upload that an earlier
  version began goes on into its file under the name it had, `upload-<staging id>-<index>.upload`.
- Beside the destination, the install is a same-device rename through
  `FileTransfer::rename()`, so a finished upload costs no second copy.
- The staging path is derived from the plan's staging ID and the entry's index. A plan never
  names it, because the chunk endpoint writes wherever it points.
- The completion marker `<staging file>.complete` is the only signal the task trusts. A
  staging file of the expected size can still hold an unverified last chunk.

## Integrity

Every chunk is verified before the next one is sent.

| Check | Catches | Answer |
|---|---|---|
| CRC-32 of the chunk | a damaged chunk | 422, the chunk is cut back off and sent again |
| Content-Length | a chunk cut short in transit | 422, the same |
| Offset equals the staging file's size | a lost answer, a retry that overtook its original | 409 with the byte to continue from |
| Chunk fits in the declared size | a sender that overruns the file | 400, the upload stops |

CRC-32 rather than SHA-256, because `crypto.subtle` exists only in a secure context. A LAN
install served over plain HTTP has none, and the check guards against transmission damage
rather than an adversary. The browser's `crc32Hex()` and PHP's `hash('crc32b')` are pinned
to the same test vector.

A chunk is retried six times with a doubling pause. A 502, 503, or 504 from a reverse proxy
is retried the same way.

## Cleanup

A file that has not finished arriving is deleted on every path that ends the upload.

| How the upload ends | Who deletes the staging files |
|---|---|
| Cancel in the upload panel | `POST /ui/upload/{id}/cancel` stops the task, then deletes them |
| Cancel in the task monitor | the next chunk finds the task ended, answers 410, and deletes them |
| Tab closed or connection lost | the task gives up after `UPLOAD_IDLE_TIMEOUT_SECONDS` of silence and deletes them |
| A chunk refused outright | the browser cancels, as for the upload panel |
| Worker or server crash | `OrphanedOutputTempSweeper` removes them when a scan walks the folder a day or more after the upload last wrote to any of them, once the next start has ended its task |

The browser sends every byte while the task still waits in the queue, so an upload that fully
arrived can wait unwritten behind other runs for longer than a day. The sweeper keeps the files
of every upload whose task has not ended, whatever their age, because they hold the only copy of
what the person was told had arrived.

A file that finished arriving before the upload ended is kept. A name that appeared in the
folder during the upload is replaced only under `replace`. Otherwise the upload of that file
is discarded.

## Progress

The run's bar follows bytes rather than files, through
`BatchProgressListener::onBytesReceived()`. A single large file would otherwise read as file
1 of 1 for the whole upload. The browser's upload panel shows the same upload from the
sending side, and says the tab has to stay open.

## Limits

- `UPLOAD_MAX_FILES` files per upload, and no size limit beyond the destination's free space.
- Files land directly in the chosen folder. A folder upload is not supported.
- While script tasks are off, an upload that holds a program, such as a `.exe`, `.cmd`, `.ps1`,
  or `.sh` file, is refused before a byte is sent. `App\Core\Files\ProgramFiles` holds the list.
- The chunk endpoint releases the PHP session lock before it reads the body, so a slow
  chunk does not stall the browser's other requests.
- `Request::fromGlobals()` never reads an `application/octet-stream` body, which is left in
  `php://input` for the chunk endpoint to stream.

## Download

Download File, under a file row's File submenu, is the way back, a library file saved through the browser's own
downloads. It reaches the folders an upload reaches, because `DownloadFileLocator` and
`UploadPlanBuilder` ask `LibraryPathGuard::spellsLibraryFolder()` and
`reachesLibraryFolder()` the same questions. [SECURITY.md](SECURITY.md#download-file-reaches-what-upload-reaches)
has the rule. The menu asks with a HEAD before it hands the link to the browser, so a refusal
shows the server's sentence rather than a failed download. It asks as JSON and follows no
redirect, because a sign-in that expired answers a page with a redirect to the sign-in page,
which the browser would save as the file. The desktop shell offers neither row and imports into the folder instead, because it reaches a file by its path.

## Related

- [FILE_TRANSFER.md](FILE_TRANSFER.md) for `.tmp/` and the rename rules.
- [TASK_ENGINE.md](TASK_ENGINE.md) for the task lifecycle and cancel.
- [LIBRARY_ACCESS.md](LIBRARY_ACCESS.md) for the read-only check the launch applies.
