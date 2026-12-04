---
title: The Edit Subtitles dialog
description: Edit Subtitles shows every subtitle of a video, external or embedded, and applies one action to the ones you select.
order: 7
where:
  - Media Table, the Edit menu
covers:
  - src/Web/Views/partials/subtitle-manager.php
  - src/Web/Views/partials/subtitle-manager-tree.php
  - src/Web/Views/partials/subtitle-step.php
  - web/assets/js/app/subtitle-manager.js
  - web/assets/js/app/subtitle-tree.js
  - web/assets/js/app/subtitle-filters.js
  - src/Web/Services/SubtitleManager/SubtitleAction.php
  - src/Web/Services/SubtitleManager/SubtitleSyncStep.php
  - src/Web/Views/partials/_subtitle-step-sync.php
  - web/assets/js/app/subtitle-step-sync.js
  - web/assets/js/app/subtitle-audio.js
help:
  - dialog:edit-subtitles
---

It opens on one video, a selection of videos, a title folder, or a subtitle file. Opening a subtitle file shows its whole folder, so the video and its subtitles appear together, with that file checked, previewed, and scrolled into view. Open several subtitle files and they are all checked. Nothing is written until you apply an action, and each action runs as a task.

*Review* on {page:NewSubtitles} opens the dialog on the subtitle with a strip at the bottom, in place of the *Close* button. The strip shows only what asks for a look, as the short alert labels of that page with each whole sentence in its tooltip, and the sentence of why a checked subtitle waits again, followed by the question *Why does a checked subtitle wait again?*, which opens the help at the answer. Below it, a row of buttons holds *Back to New Subtitles* at the far left, and *Ignore* and then *Checked* at the far right. *Checked* and *Ignore* move on to the next subtitle in the dialog that still waits on that page, and close the dialog only when none is left, and a count beside *Checked*, such as "2 of 3 still wait", says how many still wait, and it follows a subtitle you check in another tab. Each subtitle you check shows a green *Checked* label in the list. The *X* at the top closes the dialog and leaves the rest waiting. Every step that fixes one of the subtitle's alerts is highlighted in the bar under the list, such as *Clean* for *Ads found* and *Fix* for *Long lines* or *Text errors*, and *More* is highlighted too when *Basic Sync*, which sits in it, is one of them. The tooltip of a highlighted step names the alerts it answers. Pressing an alert, on a row of that page or in the strip, opens the step that fixes it. A *Speed* alert opens *Basic Sync* with that speed chosen, and an alert that compares the timing with another subtitle of the video, such as "Runs 1.4 s late", opens it with that offset, and any speed, filled in. The strip then holds a *Basic Sync* button that fills them in again. For a subtitle file Bazarr downloaded, the strip also holds *Ask Bazarr to Sync* and *Delete and Blacklist*, which [Asking Bazarr about a subtitle](new-subtitles.md#asking-bazarr-about-a-subtitle) describes. Each time the list refreshes after a step, the preview of the subtitle you are looking at is loaded again, so the cue list and the player's subtitle show the file as the step left it while the video stays where you were watching, and the strip is drawn again, so once *Clean* or *Basic Sync* has run, it no longer shows the alert that step answered. [New subtitles](new-subtitles.md) describes the page.

## Choose subtitles

The list groups the subtitles under each video, with their *Name*, *Language*, *Flags*, *Format*, *Cues*, and *Status*. *Flags* shows whether the subtitle is forced, the video's default, for the hearing impaired, or a commentary, in that order, as {page:NewSubtitles} does. A flag that is on is teal, except the forced flag, which is gold, and a flag that is off is a faint gray. *Columns* picks what the list shows.

Check a subtitle, check a language chip beside a video, or Ctrl-click a row. *Clear* empties the selection. The panel beside the list previews one subtitle, as its raw file or over the video. In a narrow window it becomes a strip that opens over the list.

Dropping subtitle files on the dialog, or choosing *browse*, matches them to the video and runs {task:8dd9d4f9}.

### Filter the list

Three toggles above the list show or hide subtitles, each with a count:

| Toggle | What it covers |
|---|---|
| *External* | The subtitle files beside each video |
| *Embedded* | The subtitle tracks inside each video |
| *Image-based* | The external and embedded subtitles whose cues are pictures, such as PGS and VobSub |

An image-based subtitle belongs to two toggles, so a PGS track shows only while both *Embedded* and *Image-based* are on. A language and a search narrow the list further.

While anything is hidden, the bar says how many subtitles are hidden and by which filters, and a video shows, for example, 1 of 7 subtitles. *Show All* shows everything until you close the dialog. Your toggles and language are remembered for next time, and *Show All* doesn't change them.

A dimmed language chip belongs to a hidden subtitle. Click it to show that subtitle, without checking it.

A checked subtitle that a filter hides stays checked, but actions skip it. The line under the title says how many are left out.

## Apply an action

The bar above the list has the actions. Each opens a second step that shows the result before anything changes.

In the second step, the chips above a result show or hide kinds of cues, and *Only with changes* hides the subtitles that won't change. Both only change what you see: a line says how many are hidden, and a hidden change still applies.

| Action | What it does |
|---|---|
| *Label* | Sets the language, role, and flags, the title of an embedded track, and renames an external file to match |
| *Clean* | Removes the advertisements and credits that subtitle sites add, and you can choose which cues go |
| *Fix* | Repairs the timing, line breaks, and placement |
| *Basic Sync* | Moves every cue earlier or later, and changes the speed for a subtitle timed to another frame rate |
| *Convert* | Changes the subtitle to another format |
| *Cover Burned-in Subtitles* | Writes a file of opaque boxes beside an SRT subtitle, so a player hides the burned-in text and shows the SRT over it |
| *Extract* | Saves an embedded subtitle as a file beside the video |
| *Embed into the Video* | Puts an external subtitle inside the video |
| *Move to Trash* | Moves an external subtitle file to the trash, or removes an embedded track |

The last six are under *More*. A selection that mixes external files and embedded tracks starts two runs, one for each kind. *Save As* beside the options saves them as a preset, and only shows when the action starts a single run.

The options of *Clean* and *Fix* are those of their tasks, and the result updates as you change one, while the options panel stays scrolled where it was. An option under a master switch, such as *Merge Fast Cues* under *Merge and Split Cues*, is folded away while its master switch is off, and so is *More Options* when every option in it is, as for *Clean* while *Advertisements* is off. A button that would do nothing is turned off, with the reason when you point at it: *Apply* while no checked subtitle would change, as for a subtitle that needs no cleaning, and a chip whose kind of cue has none to show.

With {setting:tasks.default_auto_accept} off, a note beside *Apply* says each new file will wait in [Staged Files](/manual/tasks/staged-files). An action that writes no new file, such as a *Label* change in an MKV, takes effect at once.

### Watch the result

*Clean*, *Fix*, *Basic Sync*, *Convert*, and *Cover Burned-in Subtitles* can play the video beside the result. *Video*, at the end of the title row, has three sizes:

| Size | What it shows |
|---|---|
| *Hidden* | Only the cues |
| *Small* | The video in a column at the right, with its controls and the options under it |
| *Large* | The video above the cues, with its controls beside it |

When fewer than four cues would fit, the video starts *Hidden* until you choose a size, and the counts fit on one scrolling line. *Cover Burned-in Subtitles* always keeps its video. The size is remembered, and *Cover Burned-in Subtitles* remembers its own, because you drag its box on the video. *Convert* shows a sample cue until you press its play button.

A video with more than one audio track has an *Audio* menu under the player, here and in the preview panel beside the list, which names each track by its language, format, and channels, as the player of the {page:MediaTable} does. It starts on the audio in the subtitle's language, because you check the timing of a subtitle against the speech it writes down, and on the video's default audio when no track has that language. Choosing another track keeps playing from the same moment. The track you choose stays chosen for that video while the dialog is open, in every step and for every subtitle of the video, and a new dialog starts over.

With one subtitle selected, or in a narrow window, the list on the left starts folded to a narrow strip. The arrow on the strip opens it.

### Basic Sync

*Basic Sync* fixes a subtitle that is early or late, either by the same amount all the way through or by more and more as the video plays. The second step shows every cue with its current time and its new time, which updates as you type, before anything is written.

With one subtitle file checked, *Basic Sync* compares its timing with another subtitle of the same video, as [Comparing the timing with another subtitle](new-subtitles.md#comparing-the-timing-with-another-subtitle) describes, whether you opened the dialog from {page:NewSubtitles} or from the {page:MediaTable}. When the comparison is sure, a note above the cues says what it found, such as "This subtitle is about 1.4 seconds late against the English subtitle in track 4 inside the video.", and Tabularr fills in that offset and speed once, while both are still at zero and *No Change*. When the comparison is unclear, has too few lines, or finds nothing to compare with, the step says nothing and fills in nothing. When the other subtitle is a track inside the video that Tabularr has not read yet, the note says that Tabularr is reading it, and the offset and speed are filled in when it is done.

1. Set *Subtitle Time Offset* in milliseconds. A negative number shows the subtitles earlier. The minus and plus buttons change it by the step size beside them, 10 ms, 100 ms, or 1 s, and Shift-click changes it by ten steps.
2. Pick a *Subtitle Speed Change* when the subtitle drifts, such as *25 to 23.976* for a subtitle timed for a 25 fps release. *Custom* takes a factor of your own.
3. Set *Video* to *Small* or *Large* to watch the subtitle with its new timing, and click a cue to play the video from its new start.
4. Apply. The same offset and speed apply to every subtitle checked on the left, files and tracks alike.

A cue that the change would move to before the video starts is removed, and its row says so. A track inside a video that would lose every cue is left as it is, and the list on the left says so. A file is synced by {task:e4fe9391} and an SRT track inside a video by {task:b3fc5052}, and both keep the original as the other actions do.

## Pitfalls and quirks

A file name can't hold every flag. Anything a change sets that the subtitle can't hold is left out, and a note beside *Apply* names it with a count.

When a folder can't be read, the list comes from the last scan, and the dialog says so above the list. While a run you started is still going, a blue bar at the bottom of the dialog says which task runs and that the list updates when it finishes, and its *Refresh* button at the right end of the bar updates the list sooner. The bar goes when the run ends.
