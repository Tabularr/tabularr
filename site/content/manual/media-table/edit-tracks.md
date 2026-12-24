---
title: The Edit Tracks dialog
description: The Edit Tracks dialog shows the tracks of one file or of many, lets you reorder, remove, retag, and reflag them by hand or with presets, and starts the Edit Tracks task on them.
order: 12
where:
  - Media Table, the Edit menu
  - Media Table, the media panel
covers:
  - src/Web/Views/partials/ctx-dialog-edit-tracks.php
  - web/assets/js/app/track-editor.js
  - web/assets/js/app/track-editor-filter.js
  - web/assets/js/app/track-editor-reload.js
  - web/assets/js/app/track-editor-drafts.js
  - web/assets/js/app/track-editor-presets.js
  - web/assets/js/app/track-editor-state.js
  - web/assets/js/app/track-editor-fast-read.js
---

*Tracks* under *Edit* in the right-click menu of a row in the {page:MediaTable}, or *Edit Tracks* in the *Tracks* section of the media panel, opens the dialog. It opens on one video, a selection of videos, or a folder. What you set in it is the plan, and *Apply Edits* starts {task:c89a360c} on the files with that plan. The task's page says what the task writes, which tool it uses, and how to undo it.

With {setting:tasks.default_finished_output} at *Always Wait*, the note beside *Apply Edits* says how each file you edited is written. A new video, which a removed or moved track, a conversion, or any edit of an MP4 makes, waits in [Staged Files](../tasks/staged-files.md). Edits that change only the titles, languages, or flags of an MKV are written into the file right away, and *File History* can restore the old ones. When you edited files of both kinds, the note says how many of each there are.

## Open on a file that waits in Staged Files

*Open in Edit Tracks*, in the *Outputs* of a {task:c89a360c} row in [Staged Files](../tasks/staged-files.md#adjust-a-tasks-output), opens the dialog on the original video with the presets of the run that staged it, and lays the edits the new file holds over them, so the tracks show what the waiting file has. Change a track and choose *Apply Edits*, and the new file waits in *Staged Files* in place of the one that waited, which goes to the trash once the new one exists. A preset the run used that was changed or deleted since is not chosen, and the line beside *Apply Edits* says so. *Reset* returns the tracks to the original as it is.

## Many files at once

The dialog opens at most 2,000 video files at once, which holds a whole long series, such as an anime with more than a thousand episodes. Other files in the selection do not count toward that, and a selected folder adds only its video files, so the subtitles, artwork, and NFO files beside the episodes stay out of the list. For a larger show, open the dialog on a few season folders at a time.

Opened on several files, the dialog has a search box and *Supported Files Only* to narrow the list, and a line says how many files they hide, with *Show All* to bring them back. A hidden file keeps your edits but sits out: the presets, *Apply Edits*, and the subtitle content check work on the files that show, and the footer counts the ones left out. Clicking the error or warning total in the footer shows only the files that have one. *Reset* clears hidden files too, and *Apply Edits* closes the dialog, so both ask first when a hidden file has edits you made by hand.

## Videos Edit Tracks cannot write

The task writes MKV, MP4, M4V, and MOV files. The dialog lists the tracks of other videos too, such as an AVI or a WebM, and you edit them like any other. A WMV, an ASF, and a DV file are listed with the reason that they cannot be edited, because they cannot be converted to MKV. Such a video can hold the edits only as an MKV, so while the list holds one, *Convert Unsupported Videos to MKV* stands above the tracks with the formats and how many videos there are of each. It also counts an MP4 whose edits leave it without a *Default* track of a kind, which an MP4 cannot hold, a MOV whose edits need a language or a flag a MOV cannot hold, such as Zulu or *Commentary*, and an MP4, an M4V, or a MOV whose edits turn on the *Original* flag, which none of them holds.

With the check on, *Apply Edits* converts each such video that you edited, with its edits, in one run. A video with no edit stays as it is. With the check off, *Apply Edits* asks first, and says what happens to the original:

- *Convert to MKV* goes on and converts them.
- *Edit Only the Other Files* leaves these videos out, when others have edits too.
- *Go Back* starts nothing and keeps your edits.

The picture and the sound are copied without encoding them again. [Convert Unsupported Videos to MKV](../edit-tasks/edit-tracks.md#convert-unsupported-videos-to-mkv) on the task's page says what else the conversion does.

## A notice that a codec can be wrong

A library scan that finds many new files reads them with a fast MediaInfo read, which can show DTS for a DTS-HD Master Audio track, or leave out the channels or a part of the HDR format. A file whose tracks can be wrong in this way says so above them, until its *Detailed MediaInfo* is read. *Read Detailed MediaInfo* beside the notice reads it for every file in the list that waits for it, and then only the codecs and the details of those tracks change. Your edits, the order of the tracks, and your selection stay, and the presets you chose are applied again. Nothing is read until you choose the button, and you can apply your edits without it. The edit names each track by its place in the file, so it changes the track you chose, whatever the notice says of its codec.

The run itself waits for the read as well. See [A file can wait for its Detailed MediaInfo](../edit-tasks/edit-tracks.md#a-file-can-wait-for-its-detailed-mediainfo).

## Removing tracks

A track you remove, or a preset removes, reads *Removed* on its row, and the foot of the dialog counts the removed tracks. *Apply Edits* then asks first. It says how many tracks of how many files go and of which kinds, such as "This removes 4 tracks of 2 files: 2 audio tracks and 2 subtitles." Edits that remove none start at once.

## Your edits and the presets

An edit you make to a track by hand stays when you choose a preset afterwards, so the preset changes the rest of the track and the other tracks. An edit you put back is no edit: clicking the trash twice, setting a flag and clearing it, or typing a title or a language and then the one the track had leaves the track to the presets again.

When your edit keeps a preset from changing a track, such as a track you kept that the preset removes, a notice above the file's tracks names each such track and what the preset would do to it. *Let the Preset Change It* drops those edits, and *Undo* brings them back. The *Result* in the *Tracks Preset Builder* shows your edits too, so it lists the tracks as *Apply to These Tracks* and *Apply Edits* leave them, in the order you dragged them to, and the tip of a track you kept, removed, or moved says it was your edit.

## A preset that is not saved stays applied

*Apply to These Tracks* in the *Tracks Preset Builder* runs the preset as its form holds it and saves nothing. The preset then shows *Modified* beside its name, on its chip and in the preset lists, and a preset that was never saved shows as *Unsaved Preset*. It stays applied while you choose or reorder other presets. *Save* stores it and brings the tracks up to date, and the × on its chip takes it away. The run the dialog starts names the version that was applied.

## A reload keeps your edits

Reloading the page opens the dialog again with its unsaved edits, its chosen presets, its selection, and a *Tracks Preset Builder* you had open. The *Undo* button starts with nothing to undo. *Cancel*, *Apply Edits*, and closing the tab drop the edits. A file whose tracks changed meanwhile comes back without them, and a message says so.
