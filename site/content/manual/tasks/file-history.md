---
title: File History
description: File History lists every version of a file Tabularr has seen, newest first, with the task that made each one. Restore puts back any version whose copy Tabularr kept, and writes back a track edit made in place.
order: 6
where:
  - File History
covers:
  - task:5819ec84
  - src/Web/Views/partials/history-modal.php
  - src/Web/Views/partials/history-file-table.php
  - src/Web/Views/partials/history-file-tasks.php
  - src/Web/Views/partials/history-folder-chart.php
  - src/Web/Presenters/GrowthChart.php
  - src/Web/Presenters/FolderEventsPresenter.php
  - src/Web/Controllers/FolderEventsController.php
  - src/Web/Services/FolderEvents
  - src/Web/Repositories/FolderEventsRepository.php
  - src/Web/Views/partials/history-folder-events.php
  - src/Web/Repositories/FolderGrowthRepository.php
  - web/assets/js/app/history-modal.js
  - web/assets/js/app/restore-job.js
  - src/Web/Controllers/MediaDetailController.php
  - src/Web/Presenters/MediaHistoryPresenter.php
  - src/Web/Repositories/FileHistoryRepository.php
  - src/Web/Repositories/FileHistoryIdentities.php
  - src/Web/Presenters/DeleteReasonVocabulary.php
  - src/Web/Views/partials/compare-modal.php
  - src/Web/Views/partials/_subtitle-compare.php
  - src/Web/Views/partials/_mediainfo-compare.php
  - src/Web/Views/partials/_track-diff.php
  - src/Web/Services/Files/MediaInfoVersionReader.php
  - src/Web/Presenters/MediaInfoCompare
  - src/MediaInfo/Compare
  - src/Web/Controllers/FileCompareController.php
  - src/Web/Services/Files/SubtitleCompareReader.php
  - src/Web/Presenters/Diff/SubtitleCompareDiff.php
  - src/MediaProcessing/Subtitles/Cues/CueAligner.php
  - src/Library/Restore
  - src/Tasks/TrackEdit/TrackPropertyReverter.php
  - src/Tasks/System/FileVersionRestorer.php
  - src/Tasks/TrackEdit/TrackPropertyRecorder.php
  - src/Library/Files/DeleteReason.php
  - src/Library/Scanner/FileChangeClassifier.php
  - setting:library_read_only
  - setting:tasks.prune.age_days
  - task:397a792f
  - task:8e1ef84d
  - route:/files/{id}/history
  - route:/files/{id}/restore
help:
  - dialog:history
  - dialog:compare
---

## Open it

Right-click a file in the *Media Table*, choose *View*, and then *History*. The dialog opens as *File History*, with *Versions and task history* beside its title.

![File History of an episode that a task renamed](shot:file-history "An episode after and before a rename, newest first, with the task that renamed it in between. Both rows show v1, because a rename makes no new version.")

A folder's right-click menu has *History* too, which opens *Folder History*. For a title's folder and the folders inside it, such as a season, it is under *View*, as it is for a file. *Title History*, beside *History* under *View*, lists what happened to the show, film, or album itself, as [Title History](title-history.md) describes.

## Folder History

*Folder History* charts a folder over time, the way *History* in the library panel charts a library, with each period's figures in a table below.

| Switch | Chooses |
|---|---|
| *Titles*, *Files*, or *Storage* | What the line counts. A music library says *Albums* instead of *Titles* |
| *Day*, *Week*, *Month*, or *Year* | The length of each period: the last 30 days, 12 weeks, or 12 months, or every year |
| *File Date* or *Date Found* | The date each file counts from: when the file was last modified, or when a library scan first found it |

Point at the line to see a period's total, and what was added and removed in it. A title counts as long as any of its files is in the folder.

### Events

A title's folder and a season's folder have a second tab, *Events*, listing what happened to their files, newest first. Events of the same kind from the same scan or task run share one row, and a row covering several files opens to list them. *View More* loads older rows.

| Event | Means |
|---|---|
| *Added to library* | The files that were in the folder when a scan first found it. The date is the scan's, not the download's |
| *Found* | A scan found a new file |
| *Came back* | A scan found a file at a path that had gone missing |
| *Missing* | A scan found the file gone, and nothing in Tabularr removed it |
| *Replaced* | Another version took the file's place, such as an upgrade |
| *Changed on disk* | The file changed at its own path, outside Tabularr |
| *Renamed* or *Moved* | The old name and the new one, as one row |
| *Changed* | The task that changed the files |
| *Tagged* | The tags a task added in Sonarr or Radarr |
| *Trashed*, *Restored*, or *Consumed* | A file went to the trash, came back from it, or became part of other files |

*View Log* on a row opens the run's log, as long as it is kept.

Events come from Tabularr's own records, so they don't name an indexer, a release, or a download client. A file that comes back unchanged carries on as its old version and adds no row. Tabularr doesn't record which scan found each file, so files found within a minute of each other show as one scan.

## Read the timeline

The top line shows the file's folders, the number of versions, and the order, *Newest first*. Each version shows its number, such as v3, its name, size, and type, and on the right, when it became the version on disk or when it stopped being one. A file that was only moved or renamed is the same version at its new path, so both rows show the same number, and a version that a restore brought back keeps the number it had. That holds for a file renamed or moved outside Tabularr too, whether a library scan or a task finds it first at its new path, because both know it by its size and contents. The number of versions at the top is the one *File Versions* shows in the [Media Table](../media-table/columns.md#what-a-file-holds).

Between two versions is the task that made the newer one, with its result and its one-line note about the file, such as {task:3bb18fdb}, *Changed*, and "Removed 1 audio track".

Each version's badge says what became of it.

| Badge | Means |
|---|---|
| *Live* | The version on disk now |
| A task's own word, such as Edited | A task changed the file, and this version went to the trash unless the row reads *No copy was kept* |
| *Replaced* | A rewritten copy took this version's place |
| *Moved* or *Renamed* | The file moved or took a new name, and the row above it, with the same version number, is the file at its new path |
| *Changed* | The file changed on disk at the same path, outside Tabularr |
| *Missing* | A library scan found the path gone, and nothing in Tabularr removed it |
| *Hidden by an exclusion rule* | A library scan hid the file because an exclusion rule now covers its path, and the file on disk was not touched |
| *Trashed* | Moved to the trash with nothing in its place |
| *Joined* | {task:5819ec84} joined this part with the others into one file |
| *Rolled back* | A restore put an earlier version back, so this one was set aside |
| *Replaced by an upgrade* | Sonarr or Radarr upgraded the file after a task renamed it |

### Other files of the same episode

An episode, a song, a film, or an extra is one thing however many files hold it, and the timeline lists only the versions of the file you opened. Below them, each other file of the same episode, film, or extra has a section of its own, headed Other Files of and the episode, such as Other Files of Episode S01E02, or Other Files of This Movie for a film. A copy of the episode at another quality is one such file. The episode's subtitle and NFO file are others, with versions of their own, and so is the double episode that this file was cut from. These files have no version number, because they are not versions of this file, and the top line counts them apart from the versions. A section with the note "An earlier version of this file was on this episode." is about an episode the file left when it was renamed to another one.

Runs that skipped the file or changed nothing are hidden until you choose *Skipped*, and a line above the timeline says how many there are. A run that moved the file, renamed it, moved it to the trash, or brought it back changed it, so it shows as *Changed* with the other changes, as it does in the task monitor. *Details* adds the IDs, the run numbers, each task's description, the release tags in each name, and why each version ended.

## Compare two versions

*Compare* shows what changed between two versions of a file, side by side. It is on a task's line, after the result, and compares the version the task replaced with the one it made. A version that changed outside Tabularr, such as a subtitle Bazarr replaced or a movie Radarr upgraded, has its own *Compare*, which compares that version with the next one. A version that was renamed or moved later compares as before, and the dialog names the file by its new name.

The top of the dialog names each version, says whether it is the current file or the copy in the trash, and names the task that made the newer one. A subtitle file shows its cues, and a video or audio file shows its tracks.

### Compare a subtitle file

Each row pairs a cue of the older version with what became of it.

| Kind | Means |
|---|---|
| *Removed* | The cue is only in the older version |
| *Added* | The cue is only in the newer version |
| *Text changed* | The words differ, and the words that changed are marked on each side |
| *Retimed* | The cue starts or ends at another time, and the shift shows under its time |
| *Restyled* | The words are the same, but the tags, such as italics, or the line breaks differ |
| *Split* | One cue became several |
| *Merged* | Several cues became one |

The chips above the rows show or hide each kind, and *Unchanged* shows every cue. While a kind is off, a line says how many cues it hides, with *Show All*. *Changes only* folds away the cues that didn't change, and the arrows on a fold show one more of them. *Surrounding cues* shows the cue before and after each change. The rows say what changed but not why, because the reasons were part of the run's preview, which isn't kept.

*Compare* shows on an external subtitle file, `.srt`, `.ass`, `.ssa`, or `.vtt`, as long as the trash still has the older version's copy. Once the copy is gone, for example after the trash was emptied or the copy expired, the button disappears. A subtitle track inside a video file shows as a track of that file, not cue by cue.

### Compare a video or audio file

The dialog answers three questions, and you can stop after any one.

1. What changed? The summary under the file names lists the same things [Staged Files](staged-files.md) does: the container, the tracks removed, added, or changed, and the size.
2. How do the tracks line up? The track map shows General, then *Tags* for a music file, then every track, with the older version on the left and the newer on the right. Each track is named the way the media panel names it, with its language, format, and flags.
3. What changed on this track? Click a track to open its fields, with the older value beside the newer and the changed ones marked. *All fields* adds every field MediaInfo stored, not only the key ones.

<!-- fold What is MediaInfo? -->
MediaInfo is the tool that reads a video or audio file and reports what is inside it: the container, each video, audio, and subtitle track, their formats, languages, and flags. Tabularr runs it on every file it scans and keeps the answer, which the media panel's *Tracks* tab shows.
<!-- /fold -->

| Kind | Means |
|---|---|
| *Removed* | The track is only in the older version |
| *Added* | The track is only in the newer version |
| *Changed* | A key field differs. A track in the same language and position but a different format, such as DTS-HD turned into E-AC-3, counts as one changed track |
| *Moved* | The same track has a different track number, for example because a track before it was removed |

The chips above the rows show or hide each kind, and a line counts the rows, General and Tags included, that a kind you turned off hides. *Changes only* folds away the rows that didn't change. A fold counts its tracks, and names General and Tags when it covers them. A field one file's container can't store, such as the Default flag in an MP4, shows in the fields but doesn't make the track count as changed.

The older version is read from its copy in the trash. Once that copy is gone, the dialog uses the MediaInfo kept when the version was replaced, which [MediaInfo History](../settings/tasks.md#task-history) on {page:Settings.Tasks} keeps for 90 days by default. A note at the top says so, and *All fields* stays off, because only the key fields were kept. With neither the copy nor the kept MediaInfo, there is no *Compare*.

A file split into several, such as a double episode split in two, shows each part against the whole original, with a picker to choose the part. A part is meant to be shorter, so its length, size, and bit rates don't count as changes. A split keeps no MediaInfo of the original, so it can only be compared while the trash still has the original's copy.

The same comparison is on the file's row in [the task monitor](task-monitor.md). [Staged Files](staged-files.md) shows the changes in a subtitle waiting for approval the same way, and *Compare in Full* in a video's *Changes* panel opens this dialog for the original and the waiting output.

## Restore a version

*Restore* on a version asks first, then moves that version back to its path. The version that replaced it moves to the trash, even if it is at a different path, and so does anything now at the path, so nothing is overwritten. After a split, every part still in the library moves to the trash, under whatever name it has now and even when Sonarr replaced it with another release, with the subtitle files, NFO file, and thumbnail named for it, and the subtitle files and other files that went to the trash with the original come back with it, each subtitle listed on {page:NewSubtitles} as it was before the split. The dialog of a split's original says so before you choose *Restore*. A video {task:cb0081ea} trashed brings back the NFO files that went to the trash with it, each to a path no other file holds now. The restore runs as {task:397a792f}, and the timeline reloads when it finishes, with the restored version *Live* and the one it replaced *Rolled back*. The version it set aside keeps its copy in the trash, so a restore can be undone the same way. Subtitles and other sidecars the task renamed along with the video get their old names back. A sidecar added later keeps its name.

{task:8e1ef84d} follows. It tells Sonarr, Radarr, Lidarr, and your media servers that the file is back, and turns monitoring on again where moving the file to the trash had turned it off.

*Restore* shows on a version a task replaced or trashed, one a restore set aside, and one an upgrade replaced. It stays visible but dimmed when the copy is gone, for example after the trash was emptied or the copy expired, or while {setting:library_read_only} stops writes at the file's path. Its tooltip says why. A restore is also refused if a [safety policy](../settings/title-tags.md#safety-policies) protects a file it would move to the trash, or if a new file made from one of them waits in [Staged Files](staged-files.md), until you accept or reject that new file. On Windows, a copy in the trash that has the read-only attribute is not moved back to another drive, because Windows does not let Tabularr delete it after the copy, and the restore's sentence says how to clear the attribute in File Explorer or with `attrib -r`. The same holds for the file the restore would move into a trash on another drive to make room, and the restore checks both before it moves either one. A moved or renamed version has no *Restore*, because the next version is the same file.

### Write a track edit back

{task:c89a360c} changes an MKV's languages, titles, and flags inside the file itself, and {task:247a092a} changes its titles, so no copy goes to the trash. Instead the run stores the values it changed, and *Restore* on the version before the edit writes them back with mkvpropedit. The file keeps its current name, so sidecars and media managers still find it. The result is a new *Live* version, the edit's version shows *Rolled back*, and {task:8e1ef84d} follows as usual.

*Restore* stays visible but dimmed when the file has changed since the edit, or when a later version replaced the one the edit made. Its tooltip says which, and *Restore Original* in the task monitor says the same. The stored values are kept in the library database for as long as the edit's version is the live file, even past {setting:tasks.prune.age_days}. {task:748b6b6d} drops them once a later version replaces it, and purging the file drops them too.

### No copy was kept

A task that edits a file in place without keeping a copy, such as {task:aaaae92c}, leaves nothing to put back. That version has no *Restore* and says *No copy was kept*. So does a version a track edit's write-back skipped.

The preview button on a version plays or opens the file on disk, or the copy the trash keeps of an earlier version.

> [!NOTE]
> **Three places restore the same way.** *Restore Original* in [the task monitor](task-monitor.md), *Restore* on [Settings → Trash](trash.md) and *Restore* here all put a kept copy back and move the current file to the trash.

---

## What the history keeps

Versions and the changes between them are kept for good, and a scan never deletes them. A task's one-line note about a change stays after {setting:tasks.prune.age_days} clears its run's file list. A run that changed nothing shows here only while its file list is kept.

A file that comes back unchanged to the same path, such as after a network share was unmounted for a while, carries on as its old version instead of starting a new one.

From a script, [Get a file's history](/api/files/get-file-history) reads the same timeline and [Restore a file](/api/files/restore-file) puts a version back.
