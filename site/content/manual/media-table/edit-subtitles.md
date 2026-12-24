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
  - src/Web/Services/SubtitleManager/SubtitleEditStep.php
  - src/Web/Views/partials/_subtitle-step-edit.php
  - web/assets/js/app/subtitle-step-edit.js
help:
  - dialog:edit-subtitles
---

*Subtitles* under *Edit* in the right-click menu of a row in the {page:MediaTable} opens the dialog. It opens on one video, a selection of videos, a title folder, or a subtitle file. Opening a subtitle file shows its whole folder, so the video and its subtitles appear together, with that file checked, previewed, and scrolled into view. Open several subtitle files and they are all checked. Nothing is written until you apply an action, and each action runs as a task.

On a Mac, hold Cmd where this page says Ctrl.

## Opened from New Subtitles

*Review* on {page:NewSubtitles} opens the dialog with a strip at the bottom, in place of the *Close* button. The subtitles *Review* named are selected, and no other subtitle of their videos, so a step acts on all of them, and the preview opens on the first of them. The strip shows what asks for a look, with *Back to New Subtitles*, *Ignore*, and *Checked*, and every step that fixes an alert of a selected subtitle is highlighted in the bar under the list. Pressing an alert opens the step that fixes it. *Text errors* opens *Fix* with only the options that repair text errors turned on, so the result shows no retiming, wrapping, or other change, and you can turn other options on in *Fix Options*. A language alert, such as English, no tag, opens *Label* with the subtitle's language set to that language, and *May be forced* opens it with the role set to *Forced*. You can still change them, and nothing is written until you apply. [Checking a subtitle](new-subtitles.md#checking-a-subtitle) describes the strip and its buttons.

## Choose subtitles

The list groups the subtitles under each video, with their *Name*, *Language*, *Flags*, *Format*, *Cues*, and *Status*. *Flags* shows whether the subtitle is forced, the video's default, for the hearing impaired, or a commentary, in that order, as {page:NewSubtitles} does. A flag that is on is teal, except the forced flag, which is gold, and a flag that is off is a faint gray. A VobSub file that holds several languages is one subtitle that names each of them, and the language filter finds it by any of them. *Columns* picks what the list shows.

Check a subtitle, check a language chip beside a video, or Ctrl+click a row. *Clear* empties the selection. The panel beside the list previews one subtitle, as its raw file or over the video. *Follow video* keeps the cue that is playing in view, and scrolling the cue list yourself turns it off, so the list stays where you put it. Turning it on again jumps back to the cue that is playing. In a narrow window the panel becomes a strip that opens over the list.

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

In the second step, a click anywhere on a subtitle in the list on the left shows its result in the panel beside it, except a click on its checkbox, which only includes the subtitle in the action or leaves it out. A subtitle you left out shows no result. The chips after *Show* above a result show or hide kinds of cues, each with an eye that is open while its cues show and crossed while they are hidden, and *Only with changes* hides the subtitles that won't change. Both only change what you see: a line says how many are hidden, and a hidden change still applies. When a result has more than 100 cues, your browser's own search finds only the cues near the ones on the screen.

| Action | What it does |
|---|---|
| *Label* | Sets the language, role, and flags, the title of an embedded track, and renames an external file to match |
| *Clean* | Removes the advertisements and credits that subtitle sites add, and you can choose which cues go |
| *Fix* | Repairs the timing, line breaks, and placement of an SRT or WebVTT file or an SRT track |
| *Edit* | Changes the text and times of cues by hand, and splits, merges, inserts, and deletes them, in an SRT, ASS, SSA, or WebVTT subtitle |
| *Spelling* | Shows the image each cue was read from over its text, so you can correct what Tesseract misread, in an SRT subtitle made from an image-based track of its video |
| *Basic Sync* | Moves every cue earlier or later, and changes the speed for a subtitle timed to another frame rate |
| *Convert* | Changes the subtitle to another format |
| *Cover Burned-in Subtitles* | Writes a file of opaque boxes beside an SRT subtitle, so a player hides the burned-in text and shows the SRT over it |
| *Extract* | Saves an embedded subtitle as a file beside the video |
| *Embed into the Video* | Puts an external subtitle inside the video |
| *Move to Trash* | Moves an external subtitle file to the trash, or removes an embedded track. A file that a program wrote less than 2 minutes before stays where it is, in case it is still being written, and once the run ends a note names each such file with the time from which it can move, so you can apply *Move to Trash* to it again then |

The last six are under *More*. A selection that mixes external files and embedded tracks starts two runs, one for each kind. *Save As* beside the options saves them as a preset, and only shows when the action starts a single run.

### A video that becomes an MKV

Some videos cannot hold what an action does to them. An M4V, a MOV, an AVI, or a WebM takes no subtitle file, an MP4 takes no image-based one, and the subtitle tracks inside a MOV, an AVI, or a WebM cannot be labeled or removed. *Embed into the Video*, *Label*, and *Move to Trash* work on such a video by converting it to MKV, and they ask first. A WMV, an ASF, and a DV file cannot be converted, so these actions refuse them. The question names the formats, how many videos there are of each, and what happens to the originals. *Convert to MKV* goes on, and *Go Back* changes nothing and keeps your selection.

The picture and the sound are copied without encoding them again, and only the videos that need it are converted, so an MP4 that gets a text subtitle in the same run stays an MP4. The dialog then shows each video under its new filename, which ends in `.mkv`. For *Embed into the Video*, *Convert Video to MKV* is on among the options, and changing it yourself applies it to every video of the run.

Each change label of a row in *Fix*, such as *Rewritten* or *Removed*, has a tooltip that says what each repair did to that cue, such as "Repair Text Errors closed an italic tag the cue opened and never closed." Point at the label, or move to it with the Tab key. A cue that shows no words, because it holds nothing or only tags a player hides, writes *Empty* on its *Before* side, and on its *After* side too when the fix keeps it. The two sides hide the tags a player hides, the italic, bold, underline, strikethrough, and font tags and the `{...}` blocks of ASS, and show any other text between angle brackets as written, such as `5 < 6 and 7 > 3`.

### Change a result by hand

The *Clean* and *Fix* steps show each change, and you can take one back or make your own:

- *Undo* on a change of *Fix*, such as a merge, a split, a wrap, a move, a retime, a rewrite, or a removal, leaves that one change out. The preview runs again without it, so you see what that does to the cues beside it, and the row shows *Undone* with *Redo* to bring the change back.
- The pencil on a cue of the *After* side edits its text in place. It shows when you point at the row or move to it with the Tab key. Ctrl+Enter saves the text, and Esc cancels. The row then shows *Edited*, and neither a rerun with other options nor the run itself changes the cue again. *Undo* on it gives the cue back to the clean or the fix. A cue that a change made from several cues has no pencil, so undo the change first.
- *Always Keep* on a cue *Clean* removes adds its text to *Strings to Keep* on [Settings → Subtitles](../settings/subtitles.md), and *Always Remove* on a cue you removed adds it to *Strings to Remove* there, so every task that cleans subtitles keeps or removes such a cue in every run. The preview runs again with the string, and the button's tooltip names the text it adds.

The run takes every one of these choices with the step's options. *Clear the Choices and Edits* in the *Clean* step takes them all back for the subtitle shown.

### Close with unsaved edits

Your choices and edits, and the cues you change in *Edit* or *Spelling*, wait until you apply them. Esc or *Close* on a step that holds any asks first: *Discard Edits* closes the dialog and drops them, and *Keep Editing* takes you back to where you were. *Back* asks the same before it returns to the list of subtitles. Esc in a text box only leaves the box, and in a cue's box of *Edit* or a text of *Spelling* it also puts back what the text was.

When a run that saves your cues fails or is stopped, a message says so, and *Edit* shows your edits again when you open the same subtitle. They are kept until you reload or leave the page.

### When a file changes while the dialog is open

A task, Sonarr, Radarr, or another program can replace a video or a subtitle file while you work on it. The dialog then goes on with the new file by itself, and each subtitle keeps your choices. A video that plays goes on from the same moment.

Your edits are kept too, and *Save* writes them into the new file, as long as the subtitle still holds the text you edited. When it holds other text, or is gone, Tabularr never saves your edits over it. The step then shows them in a box that says why. *Copy Edits* copies them, so you can make them again in the subtitle as it is now, and *Discard Edits* removes the box.

### Save again soon after

A save writes a file only while its size and modified time are what the dialog read, so you can save a second edit of the same file a moment after the first. A file that another program changed after the dialog read it is left as it is, and the task monitor and the toast name it and tell you to open it in *Edit Subtitles* again, so your edits never land on text you did not see.

### Edit cues

*Edit* opens a table of the cues of one subtitle at a time, beside the video. It opens SRT, ASS, SSA, and WebVTT subtitles, both the files beside a video and the tracks inside an MKV, MP4, M4V, or MOV video. The first time you open a track of a video, Tabularr reads the video's subtitles, and the cues appear by themselves when they are ready. Change a cue's start, end, or text in its box. *Save* counts what you type at once, so you can save without leaving the box, and everything you type in a box before you leave it, or press Enter in a time, is one change for *Undo*. In a start or an end, the up and down arrow keys change the hours, minutes, seconds, or milliseconds the cursor is on by one, or by ten while you hold Shift, carrying over as a clock does, and the left and right arrow keys move the cursor to the unit before or after it.

Click a row to select it, Ctrl+click a row to add it or take it away, and Shift+click a row to select every row from the last one you clicked, as in the other tables of this dialog. A selected row is a checked row, so its checkbox selects it too, and typing in a row's boxes selects nothing. Double-click a row, outside its boxes, to play the video from the start of its cue, as a click on the cue's number does.

Beside the times, *Duration* is how long the cue shows, *Gap* is the time until the next cue starts, and *Chars/sec* is the cue's reading speed, its characters with the spaces divided by its seconds on screen. Each changes as you type, and each is tinted past a limit of [Netflix's Timed Text Style Guide](https://partnerhelp.netflixstudios.com/hc/en-us/articles/215758617-Timed-Text-Style-Guide-General-Requirements): a cue that shows for less than five sixths of a second or for more than 7 seconds, a gap shorter than two frames of a video at 24 frames a second, 0.083 seconds, or a cue that asks for more than 20 characters a second. Point at a tinted value to see which limit it passes.

The buttons are beside the video, so the cues and the waveform keep the height of the dialog: under a *Small* video, and from the upper edge of a *Large* one. With the video *Hidden* they are above the cues. They stand in groups: *Undo*, *Redo*, and *Download*, then *Cues*, *Times*, *Find and Replace*, and *View*. They act on the selected cues, or on the cue you are in:

| Button | What it does |
|---|---|
| *Undo* and *Redo* | Take back or make again the last change, as Ctrl+Z and Ctrl+Y do outside a text box. On a Mac, they are Cmd+Z and Cmd+Shift+Z |
| *Set In* and *Set Out* | Set the start or the end of the selected cue to the video's time, as Alt+I and Alt+O do. They work while one cue is selected and the video shows |
| *Insert Cue* | Adds a cue at the video's time, or after the cue you are in when the video is not shown |
| *Split at Cursor* | Splits the cue at the cursor in its text, at the video's time when it falls inside the cue |
| *Merge with Next* | Joins the cue with the cue after it, each text on its own line |
| *Delete* | Deletes the checked cues, or the cue you are in when none is checked |
| *Shift Checked Cues* | Moves the checked cues later by the seconds you type, or earlier with a minus sign |
| *Find Next* and *Replace All* | Find the next cue that holds the text, and replace it in every cue. With *Whole Words* checked, both leave the text alone where it is part of a longer word, so `can` is not found in `cannot` or `can't`. Your browser's own search finds only the cues near the ones on the screen |
| *Download* | Downloads the file as it was last saved, under the name the list shows, a file that waits in [Staged Files](/manual/tasks/staged-files) included. Edits you have not saved are not in it |
| *Show Waveform* and *Hide Waveform* | Show or hide the waveform of the video above the table, described below |
| *Auto Scroll* | Scrolls the waveform and the cues to the cue you click, and along with the video while it plays, described below. It is on until you turn it off, and Tabularr remembers it |

#### The waveform

*Show Waveform* draws the sound of the video as a strip above the table, with a box for each cue at its times, so you can see where speech starts and stops. The first time for a video, Tabularr reads its sound, which takes a few seconds for an episode and up to a minute and a half for a long film with lossless sound, and keeps it, so it shows at once the next time. It reads the audio track in the subtitle's language, or the video's default audio track when none is in that language, or its first. While it reads, the strip says how many of the video's minutes it has read. *Stop*, *Hide Waveform*, closing the dialog, or leaving the page stops the read and keeps nothing of it, but a read that another tab waits for goes on for that tab. It keeps it under {setting:speech_profiles.keep_days} and {setting:speech_profiles.max_mb}, with the speech it reads for [Sync to Audio](#sync-to-audio). The strip stays shown for every file until you press *Hide Waveform* or close the page.

- Drag the left or right edge of a cue's box to change its start or end, or drag its middle to move the whole cue. The row's times change as you drag, and each drag is one change for *Undo*. Press Escape before you let go to leave the cue as it was.
- Click a box to select its row, with Ctrl and Shift as in the table, and click the sound to move the video there. A blue line shows the video's time.
- Drag past the left or right edge of the strip to reach a time that is out of view. The strip scrolls under the box while you hold it there, faster the further out the pointer is, and stops when you bring the pointer back or let go.
- The boxes are on one row. In a subtitle with cues that overlap, a cue that starts before the one before it ends sits on a second row, so both boxes stay whole and you can drag either.
- Scroll the strip with the mouse wheel, zoom it with Ctrl and the mouse wheel or its *Zoom in* and *Zoom out* buttons, from 3 to 60 seconds, or drag the frame on the line under it, which shows the whole video.
- With the strip focused, the left and right arrow keys scroll it and the plus and minus keys zoom it. With one cue selected, Shift and an arrow key moves the cue, Ctrl and an arrow key moves its start, and Ctrl, Shift, and an arrow key move its end, each by a tenth of a second.

#### Follow the video

While the video plays, the number of the cue being spoken is blue and its box on the waveform has a blue line under it. When several cues are spoken at once, each has the mark. It says only where the video is, and never changes which rows are selected. The preview panel and the lines of *Sync to Audio* mark the place of the video in the same blue.

With *Auto Scroll* on, the waveform and the table follow the video while it plays. The blue line stays at the center of the waveform and the sound moves under it, and the table keeps the cue being spoken at its center. When you scroll the waveform or the table yourself, or click a cue whose row or box is out of view, they stop following, so you can look at another place while the video plays on. They follow again when you press *Play* or move the video. Nothing scrolls while you drag a box or while the cursor is in a box of a row.

*Auto Scroll* also brings a cue you click into view. A click on a row centers its box on the waveform, and a click on a box centers its row in the table, when it is out of view or partly out of view.

With *Auto Scroll* off, the waveform moves only when you move it, and a click on a box scrolls the table only as far as its row needs.

A line above the table counts the cues that overlap the next one, end before they start, or hold no text, and each such cue has a warning sign left of its number. An MP4, M4V, or MOV video shows one cue at a time, so for a track inside one the line and the warning say what saving does to such a cue: a cue that overlaps the next one ends where the next one starts, and cues that start at the same time become one cue. In a track inside any video, a cue that ends before it starts ends where it starts when you save. When no cue has text anymore, the list marks the subtitle *No Cue Left* and *Save* leaves it out, and *Move to Trash* removes the whole subtitle.

*Save*, or Ctrl+S, writes each file you changed with [Edit Subtitle Files](/manual/subtitle-tasks/edit-subtitle-files), and each track inside a video with [Edit Embedded Subtitles](/manual/subtitle-tasks/edit-embedded-subtitles). Both keep the original in the trash, and you can save files and tracks together. Each subtitle keeps its format, and everything you did not change stays as it was. An image-based track, such as PGS, holds no text to edit, and the list says so beside it. A track a task wrote into a copy of the video that waits in [Staged Files](/manual/tasks/staged-files) is listed with the video, and only the *Edit* and *Spelling* steps change it: *Save* writes your cues into the waiting copy with [Edit Subtitle Tracks in Staged Files](/manual/subtitle-tasks/edit-subtitle-tracks-in-staged-files), and the other steps say they work on it once you accept the output.

### Check the spelling

*Spelling* is for an SRT subtitle that Tesseract read from an image-based track, as {task:38fe7369} and its kin make them. Tesseract misreads some words as other real words, such as `bod` for `bed`, which only a person who sees the image notices. The step shows every cue in the subtitle's own order, with each line of its image right over the same line of its text. Read down the page, and where the two differ, click the text and type.

- The cue you are in shows its image larger at the right.
- Enter makes a line break, Ctrl+Enter keeps what you typed and leaves the text, and Esc puts the text back as it was when you clicked it. What you type in one visit to a text is one change for *Undo*.
- *Edit Cues* opens the same cues in the *Edit* step, and *Check Spelling* there brings you back. Both keep the changes you have not saved, and *Undo* in one takes back what you did in the other.
- *Save* writes the file or the track as it does in *Edit*.

Tabularr corrects nothing here by itself, and it does not know when a subtitle is right. The images come from the image-based track, so *Spelling* opens only while the video still holds one in the subtitle's language. The first time you open a subtitle of a video that is not an MKV, such as a TS, Tabularr copies the track out of the video first. The text is there to read meanwhile, and the images appear by themselves.

Under its rows, *Label* lists the number, start time, and text of each cue of the first subtitle, or of the subtitle you click, so you can read a subtitle before you set its language. The list changes nothing.

The options of *Clean* and *Fix* are those of their tasks, and the result updates as you change one, while the options panel stays scrolled where it was. An option under a master switch, such as *Merge Fast Cues* under *Merge and Split Cues*, is folded away while its master switch is off, and so is *More Options* when every option in it is, as for *Clean* while *Advertisements* is off. A button that would do nothing is turned off, with the reason when you point at it: *Apply* while no checked subtitle would change, as for a subtitle that needs no cleaning, and a chip whose kind of cue has none to show.

With {setting:tasks.default_finished_output} at *Always Wait*, a note beside *Apply* says each new file will wait in [Staged Files](/manual/tasks/staged-files). *Open in Edit Subtitles*, on a row in [Staged Files](/manual/tasks/staged-files#adjust-a-tasks-output) of a task that cleans, fixes, retimes, or covers subtitles, opens this dialog on the row's original, on that task's step with the options of its run. Its *Apply* runs the task again, and the note beside *Apply* says the new file takes the place of the output that waits in *Staged Files*. An action that writes no new file, such as a rename of a subtitle file, takes effect at once.

A *Label* change in an MKV does not wait either, and the note says so before you apply it: edits that change only the titles, languages, or flags of an MKV are written into the file right away, and *File History* can restore the old ones. When the change covers both an MKV and an MP4, the note says how many videos wait and how many MKVs are written at once.

An SRT file that {task:38fe7369} read from pictures waits in [Staged Files](/manual/tasks/staged-files) beside its video, and *Edit Cues*, in the file's row under *Outputs* there, opens this dialog on the *Edit* step with the file chosen and marked *Waiting in Staged Files*. *Check Spelling* beside it opens the same file on the *Spelling* step. *Save* writes your corrections into the waiting file, which keeps waiting until you accept it there, and every other action leaves a waiting file alone until you accept it.

### Watch the result

*Clean*, *Fix*, *Edit*, *Basic Sync*, *Convert*, and *Cover Burned-in Subtitles* can play the video beside the result. *Video*, at the end of the title row, has three sizes:

| Size | What it shows |
|---|---|
| *Hidden* | Only the cues |
| *Small* | The video in a column at the right, with its controls and the options under it |
| *Large* | The video above the cues, with its controls beside it |

When fewer than four cues would fit, the video starts *Hidden* until you choose a size, and the counts fit on one scrolling line. *Cover Burned-in Subtitles* always keeps its video. The size is remembered, and *Cover Burned-in Subtitles* remembers its own, because you drag its box on the video. *Convert* shows a sample cue until you press its play button. The text of the subtitle on the video grows with the video, so choose *Large* when you want it bigger.

A video with more than one audio track has an *Audio* menu right below the video, here and in the preview panel beside the list, which names each track by its language, format, and channels, as the player of the {page:MediaTable} does. It starts on the audio in the subtitle's language, because you check the timing of a subtitle against the speech it writes down, and on the video's default audio when no track has that language. For a received file, that is the language its row says while you upload it. In the *Sync to Audio* step it starts on the track the check listened to instead, so you hear the speech the lines were compared with. Choosing another track keeps playing from the same moment. The track you choose stays chosen for that video while the dialog is open, in every step and for every subtitle of the video, and a new dialog starts over.

When you choose another subtitle of the same video in the list on the left, the video stays where it is and shows that subtitle, and it plays on if it was playing, so you can compare two subtitles at the same moment. When the video is playing and *Auto Scroll* is on, the cues in *Edit* go to that moment too. Otherwise each subtitle's cues stay where you left them.

Double-clicking a cue plays the video from the start of that cue. Some files, such as a TS or an FLV, hold no list of the points their picture can start at. The video then usually plays from the cue as well. When it cannot, it goes on from a later or an earlier moment, and the player names both times for a few seconds. [File Preview](the-detail-panel.md) says which files those are.

With one subtitle selected, or in a narrow window, the list on the left starts folded to a narrow strip. The arrow on the strip opens it.

### Basic Sync

*Basic Sync* fixes a subtitle that is early or late, either by the same amount all the way through or by more and more as the video plays. The second step shows every cue with its current time and its new time, which updates as you type, before anything is written.

With one subtitle file checked, *Basic Sync* compares its timing with a subtitle track inside the video that the check against the audio found in sync, as [Comparing the timing with a track inside the video](new-subtitles.md#comparing-the-timing-with-a-track-inside-the-video) describes, whether you opened the dialog from {page:NewSubtitles} or from the {page:MediaTable}. When the comparison is sure, a note above the cues says what it found, such as "This subtitle is about 1.4 seconds late against the English subtitle in track 4 inside the video.", and Tabularr fills in that offset and speed once, while both are still at zero and *No Change*. When the comparison is unclear, has too few lines, or finds nothing to compare with, the step says nothing and fills in nothing. When Tabularr has not read that track yet, the note says that Tabularr is reading it, and the offset and speed are filled in when it is done.

1. Set *Subtitle Time Offset* in milliseconds. A negative number shows the subtitles earlier. The minus and plus buttons change it by the step size beside them, 10 ms, 100 ms, or 1 s, and Shift+click changes it by ten steps.
2. Pick a *Subtitle Speed Change* when the subtitle drifts, such as *25 to 23.976* for a subtitle timed for a 25 fps release. *Custom* takes a factor of your own.
3. Set *Video* to *Small* or *Large* to watch the subtitle with its new timing, and click a cue to play the video from its new start.
4. Apply. The same offset and speed apply to every subtitle checked on the left, files and tracks alike.

A cue that the change would move to before the video starts is removed, and its row says so. A track inside a video that would lose every cue is left as it is, and the list on the left says so. A file is synced by {task:e4fe9391} and an SRT track inside a video by {task:b3fc5052}, and both keep the original as the other actions do. A synced subtitle that waits on {page:NewSubtitles} keeps waiting until you mark it as checked, and one you had checked stays checked.

### Sync to Audio

*Sync to Audio* lines a text subtitle up with the audio of its video. Tabularr listens to the video and compares when people speak with when the lines show, so it needs no speech recognition. The first time, it reads the whole video file once in the background, which can take a few minutes for a long video and keeps the processor and the drive busy while it runs. Tabularr reads the audio of one video at a time and never during a library scan, so until the read begins, the step says that the check waits for its turn. While the read runs, the step says that Tabularr is reading the audio, with how far the read has got, such as "It has read 12 of the video's 43 minutes."

The step shows:

- what *Sync* writes, such as "Moves every line 2.7 seconds later.", or why it did not sync, which is the alert's sentence on {page:NewSubtitles}, such as Lines 2.7 s late
- the facts of the check, among them *How Sure*, which is *Sure* when the lines fit where the sync puts them at least 5 times better than anywhere else, *Fairly sure* when Tabularr moves them but you should check a few lines first, and *Not sure* when it found no place to move them to, or found one only in parts that cross one another, which it does not trust. Its tooltip gives the figure, such as "The lines fit here 3.6 times better than anywhere else, and Tabularr needs 1.4 times."
- a strip with three rows over the length of the video: *Speech*, when people speak on the audio track the check listened to, a row the strip leaves out while Tabularr holds only the speech of another track, *Before the Sync*, where the lines are now, and *After the Sync*, where the sync puts them. Click a point of a row to play the video from there and show the line there in the list of lines. *Before the Sync* plays a line from the time it has now and *After the Sync* from the time the sync gives it, so you hear both. While the video is hidden, a click only shows the line. With the keyboard, the arrow keys move from line to line along a row, and *Home* and *End* go to the first and the last line
- the parts, when a cut or an ad break moved part of the lines, each with a *Check* button that plays the video from 5 seconds before the part's first line
- the lines it takes out, by their numbers, such as the lines of a scene the video does not have
- every line with its time before and after the sync, the lines at a join between two parts marked, and a *Keep* button on a line taken out, which keeps that line and moves it with the lines around it. *Take Out* puts it back as the check had it. A kept line of a scene the video does not have is marked with an orange bar, and its tooltip says that it had no place in the video

*The Video Shows* plays the subtitle as it is *Before the Sync* or *After the Sync*, and shows only while the video does. *Keep Every Line*, on unless you clear it, keeps every line the check would take out, so the sync takes out no line. Each is moved with the lines around it, and a line of a scene the video does not have, which has no place between them, is kept after the line before it, where it shows for its own length over the lines around it, so it never flashes by. The lines of such a scene follow one another, so they show one at a time. Its row is marked, so you see that it had no place in the video, and you can take it out with its *Take Out* button. Lines the sync would move to before the start of the video, such as the signs of a cold open, are kept at the start one after another, in their order, before the first line that stays. Each shows for its own length when they fit there, and when they do not, each still shows for at least a second, or its own length when that is shorter, so the ones that do not fit show over the first lines that stay. *Audio Track* chooses which track to listen to, and *Speeds to Try* chooses which frame rate changes the check tries: *Changes to and from 25 fps*, which most subtitles timed for another copy need, *Every Frame Rate Change*, or *No Change Only*. Choosing another track or other speeds checks again. *Sync* stays off until the check has an answer that changes something, and nothing is written until you click it. A file is synced by {task:e4fe9391} and an SRT track inside a video by {task:b3fc5052}, with the method *Against the Audio*. The synced subtitle keeps waiting on {page:NewSubtitles} until you mark it as checked, and when you opened the dialog from {page:NewSubtitles}, the strip at the bottom shows its alerts as they are after the sync, so you can fix whatever else it needs first.

When the check is not sure, the step says why, such as that the subtitle has too few spoken lines or that the video has no audio track in the film's original language. It then offers *Basic Sync*, *Ask Bazarr to Sync* for a subtitle from Bazarr, and a button that checks again with another audio track of the video, named for its language, such as "Use the Spanish Audio Track".

## Pitfalls and quirks

A file name can't hold every flag. Anything a change sets that the subtitle can't hold is left out, and a note beside *Apply* names it with a count.

When a folder can't be read, the list comes from the last scan, and the dialog says so above the list. While a run you started is still going, a blue bar at the bottom of the dialog says which task runs and that the list updates when it finishes, and its *Refresh* button at the right end of the bar updates the list sooner. The bar goes when the run ends.
