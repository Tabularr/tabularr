---
title: Edit Tracks
description: Edit Tracks reorders, removes, retags, and reflags the audio, subtitle, and video tracks of MKV and MP4 files, from an edit you make by hand or from presets you run on many files.
order: 4
covers:
  - task:c89a360c
  - src/Tasks/User/Convert/EditTracks.php
  - src/Tasks/TrackEdit
  - web/assets/js/app/track-editor.js
  - src/MediaProcessing/Pipeline/Services/Mp4TrackDefaults.php
  - src/MediaProcessing/Pipeline/Processors/MkvPropEditProcessor.php
help:
  - task:c89a360c
  - dialog:track-editor
---

## When to use it

Reach for it when a file's tracks are in the wrong order, carry the wrong language or flag, or include tracks you never play. One file at a time you edit its tracks by hand, and across a library you run presets that say what every file should look like.

## What it does

A release can put a commentary track first, tag English audio as undetermined, mark a forced subtitle as default, or carry a dozen subtitle languages. A player then starts the wrong track, and every viewer changes it by hand.

The task writes the tracks you want, in the order you want, with the languages, titles, and flags you set, and leaves out the ones you remove. The picture and sound are copied as they are.

## How it works

<!-- task:summary c89a360c -->

The edit comes from one of two places.

- *Edit Tracks* on a file in the *Media Table* opens the track editor. What you set there is the plan, and *Apply Edits* starts the task on that file. The editor opens at most 2,000 MKV, MP4, and M4V files at once, which holds a whole long series, such as an anime with more than a thousand episodes. Other files in the selection do not count toward that, and a selected folder adds only its video files, so the subtitles, artwork, and NFO files beside the episodes stay out of the list. For a larger show, open the editor on a few season folders at a time. The editor draws only the files you scroll to, so a long list opens and scrolls without a wait, while the selection, the bulk selector, the presets, the checks, and *Apply Edits* still cover every file in it. Opened on several files, the editor has a search box and *Supported Files Only* to narrow the list, and a line says how many files they hide and why, with *Show All* to bring them back. A hidden file keeps your edits but sits out: the presets, *Apply Edits*, and the subtitle content check work on the files that show, and the footer counts the ones left out. Clicking the error or warning total in the footer shows only the files that have one, and a file you fix there stays in view. *Reset* clears hidden files too, and asks first when one of them has edits you made by hand. *Apply Edits* asks the same, because it closes the editor and those edits are lost.
- *Run Task*, or a schedule, runs one or more presets made in the *Tracks Preset Builder*, which has [templates](/guides/tasks/task-presets#templates-of-track-presets) to start from. When the run starts, the presets turn into the same kind of plan for each file, and where two presets change one track, the earlier one wins. A file the presets would leave alone is left out of the run, and the launch names it.

For each file, the task then does this.

1. It reads the file's tracks from the library's MediaInfo, so the file must have been scanned.
2. It checks that the file still holds the tracks the plan was made from, no more and no fewer, with the same kind and identity. A file whose tracks changed since the plan was made fails, and nothing is written.
3. It picks the tool. On an MKV, a change of language, title, or flag alone is written in place with mkvpropedit. Before it writes a flag that way which MediaInfo does not report for an MKV, such as *SDH* or *Commentary* with MediaInfo before version 26.05, it reads the file's own flags with mkvmerge and writes only a flag that differs, so a schedule or a trigger changes the file once. mkvpropedit finds a track by the unique ID most MKV files give each track, and a track without one, as in a file an old or unusual program wrote, by its position in the file, so its change is written in place too. Removing or reordering tracks rewrites the MKV with mkvmerge. An MP4 or M4V is rewritten with FFmpeg for any change, and keeps its chapters and cover art. A file that cannot be read to its end, as from a share that drops, stays as it was.
4. A rewritten file is checked and installed in place of the old one, and the old one goes to the trash. An in-place edit changes the file where it stands.

The two kinds of change take very different time and space. mkvpropedit changes only the MKV's header, the part of the file that lists its tracks with their languages, titles, and flags, so it writes a few kilobytes however large the file is. FFmpeg cannot change an MP4 or M4V file where it stands and can only write a whole new file, so even an edit that copies every track unchanged reads and writes every byte, and the new file needs free space as large as the old one until it takes its place. Removing or reordering tracks needs mkvmerge, which writes a whole new file too. That new file is why a rewrite can wait in *Staged Files* and leaves the old file in the trash, while an in-place edit of an MKV does neither.

The task monitor reports "Removed 2 tracks", with a tag for each track that went, or "Edited the tracks" when it only reordered or changed properties. A file that already matches the plan reads "The tracks already match the edit".

### Removing tracks

A track you remove, or a preset removes, reads *Removed* on its row, and the foot of the editor counts the removed tracks. *Apply Edits* then asks first. It says how many tracks of how many files go and of which kinds, such as "This removes 4 tracks of 2 files: 2 audio tracks and 2 subtitles." Edits that remove none start at once.

A preset that can remove tracks carries a *Removes Tracks* badge. From *Run Task*, a schedule, or a trigger nobody is asked, so a note under the presets says it, and the launch counts the tracks its presets remove.

### Undo

A rewrite, which removing or reordering tracks and any MP4 edit is, waits in [Staged Files](/manual/tasks/staged-files) when *Auto-accept Output* is off, which the track editor says beside *Apply*. *Reject* moves it to the trash, or deletes it when no trash is set. Once installed, the old file is in [the trash](/manual/tasks/trash) with every track it had. Its [File History](/manual/tasks/file-history) shows the change, and *Restore* on the old version puts it back.

An in-place edit of an MKV keeps no copy of the file. It changes the file at once, even with *Auto-accept Output* off, and nothing goes to *Staged Files* or the trash. The run stores the languages, titles, and flags it changed, and *Restore* on the old version in *File History* writes them back with mkvpropedit. The file keeps its current name.

*Restore* refuses, and its tooltip says why, when:

- the file has changed since the edit
- a later version replaced the one the edit made
- a [safety policy](/manual/settings/title-tags#safety-policies) blocks changes to the file

It undoes only the newest edit of a file, so an older edit stays refused and its values go back through the track editor. Each restore makes a new version, and the two versions it passes over read *No copy was kept*.

## What it needs

<!-- task:needs c89a360c -->

An in-place MKV edit needs {setting:tools.mkvpropedit_path}, a rewritten MKV needs {setting:tools.mkvmerge_path}, and an MP4 needs {setting:tools.ffmpeg_path}, and {setting:tools.mediainfo_path} to keep its track titles. The file needs a library scan first, because the plan and the check before writing both read the tracks the scan stored.

## Options

<!-- task:options c89a360c -->

The edit lives in the track editor or in the presets, not in options of the task. [Task presets](/guides/tasks/task-presets#presets-of-edit-tracks) explains how several presets combine. *Ask Connections to Rescan* decides whether Sonarr, Radarr, and the media servers hear of the change.

## What it skips

<!-- task:skips c89a360c -->

Whether a preset skips a file is decided when the run starts, from the tracks the file has then. A file stays in the run when a preset skips it, because no track other than a commentary track matches *Tracks to Keep* while *If None Match* is *Skip the File*, or because the edit would leave an MP4 without a *Default* track, and so does a file that a schedule or a trigger skips because its presets never settle. Each such file's row in the task monitor gives the reason, as the table says. When a preset skips every file you chose in *Run Task*, nothing starts and Tabularr says why at once. A schedule or a trigger whose presets skip every file it names still runs, so the task monitor lists the skips, and Sonarr or Radarr does not count the call as a failure.

## What overrides it

<!-- task:overrides c89a360c -->

A file that already matches its plan is left as it is.

{setting:tasks.hard_link_policy} decides what an in-place edit does to a file with other hard links, such as one a download client still seeds. *Edit a Copy*, the default, gives the file a name of its own first, so the other names keep the old tracks.

## Pitfalls and quirks

### An MP4 keeps a Default track of each kind

An MP4 cannot hold audio, video, or subtitles with no track marked *Default*. An edit that would clear every default of a kind skips the file, with "Track edits skip this file because MP4 requires a Default subtitle track. Convert to MKV first". Convert it with {task:4c0462e8}, or keep one track of that kind as the default.

### A schedule or a trigger changes a file only once when its presets would change it at every run

A schedule runs the same presets again and again, and Sonarr, Radarr, and Bazarr call a trigger again for the same video. Some presets never leave a file as it is. *Default Track* set to *None*, beside a custom rule that marks every audio track without the *Default* mark as the default, moves the mark from one audio track to the other at each run. A title change by a regular expression that adds a letter at the end of a title adds another letter at each run. A custom rule that removes a track by its position in the file, such as the second subtitle track, removes another track at each run, because the tracks behind a removed track move up one position.

A custom rule that removes or keeps a track by its *Default*, *Forced*, *SDH*, *Audio Description*, *Commentary*, or *Original* flag, its title, or its language does the same when the preset also gives that value to a track by the position of that track. *Default Track* set to a track number, a language, or the original language marks the first of the tracks that are left, and so does a custom rule that picks the first subtitle track and turns its *Forced* flag on. On a test video with four subtitle tracks, a rule that removed the forced subtitle track, beside a rule that made the first subtitle track forced, made the English track forced at one run, removed it at the next, and then made the Spanish track forced.

So a run that a schedule or a trigger starts works out, for each file, what its presets would do to the file as the run leaves it. When a second run would change the file again, the run still changes the file once, and Tabularr remembers how it left the tracks. A later run of the same presets skips a file whose tracks are as an earlier run left them, and the file's row in the task monitor names the presets: "The tracks are as one run of the preset "Swapper" leaves them, and every further run would change them again, because the edits of the preset undo or repeat one another. Change the preset so that a second run leaves the file as it is". In the example of the forced subtitle track, a schedule makes the English track forced once and then leaves every track where it is. A file with other tracks, such as the new file of an upgrade, is changed once too. A run you start yourself from *Run Task* or from the library is not checked, because you chose that run.

Two runs of the same presets can start a moment apart, such as a schedule and a trigger, and both are planned before either has changed the file. So each run looks at the file's tracks again just before it changes the file, and the second run skips a file that the first run left as the presets leave it, with the same reason, rather than failing because its tracks are no longer the ones it planned for.

Before a run plans a file, it reads the file again when the file's size or modification time differs from what Tabularr read last, so the new file that Sonarr or Radarr puts in place at an upgrade is planned from its own tracks when they call the trigger. A file that Sonarr or Radarr names that no library scan has found yet, such as a newly imported episode, or the new copy of an upgrade whose name now carries a different quality, is added to the library first and then planned the same way. When Bazarr or a script names a folder instead, the run looks through the folder as a library scan does and adds each video that no scan has found yet, unless *File List Source* is set to *Library Database*. A path keeps a space at the end of a file or folder name, so a folder named with a space at its end is found as it is named.

A Bazarr trigger waits 135 seconds for the files to settle before its run starts, and its run plans the files only then. So a video that lands in the folder Bazarr names during the wait is in the run, and a file that changes during the wait is planned from the tracks it has when the run starts. Bazarr's call is answered once the checks that need no plan pass, such as whether the folder is in a library and whether the presets can be read. A problem that only the plan finds, such as a folder that holds no video, ends the run with that reason, which the run's task log and the [task monitor](/manual/tasks/task-monitor) show, rather than the answer to Bazarr.

Tabularr forgets how it left a file's tracks when no run has found the file with those tracks for as long as {task:748b6b6d} keeps the history of runs, which {setting:tasks.prune.age_days} sets, so a file that is gone, or a preset you changed, leaves nothing behind. When it forgets a file that a preset still leaves the same way, the next run changes that file once more.

A preset whose second run finds nothing more to change runs on a schedule and a trigger as before. That includes a rule that removes every subtitle track after the fourth, because once those tracks are gone the next run finds none. A rule that removes the second subtitle track would take another track at each run until only one is left, so a schedule and a trigger remove the second track once and then skip the file. A file that the first run leaves with two subtitle tracks loses the second one at the next run too, because nothing is left for a run after that to change. When you change a preset, Tabularr treats it as a new preset, so its next run changes each such file once more.

### A rule by the SDH, Commentary, Audio Description, or Original flag needs MediaInfo 26.05

A custom rule that keeps or removes a track by its *SDH*, *Commentary*, *Audio Description*, or *Original* flag finds that flag in an MKV file only when the MediaInfo that read the file records it, and MediaInfo learned to read these flags from MKV files only in version 26.05, released in May 2026. On a system whose MediaInfo is older, such a rule matches no track of an MKV file, so the run reports that the tracks already match. Debian 13, and Tabularr's Docker image, which is built on it, install MediaInfo 25.04, and Ubuntu 24.04 installs 24.01, while the copy that Tabularr installs on Windows from {page:Settings.Tools} is 26.10. The *Default* and *Forced* flags are read on every system, and most files carry no other flag, because few people set them. Once MediaInfo is 26.05 or newer, {task:3dd385ff} reads the files that an older version read, so the rule finds their flags.

<!-- fold How do I see which MediaInfo I have? -->
On Linux, open a terminal and type `mediainfo --version`. The last line names the version, such as `MediaInfoLib - v25.04`.
<!-- /fold -->

### An AVI, WebM, or MOV is skipped

Only MKV, MP4, and M4V files are edited. A run that lists another extension reaches the file and skips it. Convert it first.

### A file that changed since the edit was made fails

A run can start long after you chose *Apply*. Before it writes, it compares the tracks the file has now with the tracks the edit was made for, whether the edit came from the track editor, from *Edit Subtitles*, or from a preset. An MP4 holds no track IDs, so there each track is known by its type, codec, channels, language, and title. A file that gained, lost, or exchanged a track since then stays as it is and fails with the cause, such as "The file has other tracks than the plan was made for, so nothing is changed. Make the edit again." Scan the file first, then make the edit again.

A run queued by an earlier version of Tabularr can lack that list of tracks. It fails with "The plan does not list the tracks of the file it was made for, so nothing is changed. Make the edit again.", and so does a retry of such a run, because without the list the task cannot tell a track the file gained from a track it should remove.

### An in-place edit does not wait for Accept

A language, title, or flag change on an MKV is written by mkvpropedit at once, even with *Auto-accept Output* off, because the file is edited where it stands. Run a dry run first to see what a preset would change. *Restore* in *File History* writes the old values back, as [Undo](#undo) describes.

### Restore refuses a file that changed

A stored edit is written back only over the file the edit left. A different size or date, or a track that no longer holds the value the edit gave it, refuses with "The file has changed since this edit, so its track properties cannot be written back.", and the file stays as it is. To change such a file back, set the values in the track editor. *Restore Original* in the task monitor runs the same check and shows the same reason.

### A preset that is not saved stays applied

*Apply to These Tracks* in the *Tracks Preset Builder* runs the preset as its form holds it and saves nothing. The preset then shows *Modified* beside its name, on its chip and in the preset lists, and a preset that was never saved shows as *Unsaved Preset*. It stays applied while you choose or reorder other presets. *Save* stores it and brings the tracks up to date, and the × on its chip takes it away. The run the dialog starts names the version that was applied.

### A reload keeps your edits

Reloading the page opens the dialog again with its unsaved edits, its chosen presets, its selection, and a *Tracks Preset Builder* you had open. The *Undo* button starts with nothing to undo. *Cancel*, *Apply Edits*, and closing the tab drop the edits. A file whose tracks changed meanwhile comes back without them, and a message says so.

### Commentary and audio description can become the default

*Track Number* of *Default Track* takes the track at that place after *Order*. A commentary or an audio description that stands first is then the default. A rule on *Commentary* or *Audio Description* set to *Last* in *Order* puts it behind the others, and the [templates](/guides/tasks/task-presets#templates-of-track-presets) do. A forced subtitle is passed over, and forced audio is not.

### Commentary alone counts as no match

Where *Tracks to Keep* would leave a file with commentary alone, *Keep All Tracks* of *If None Match* keeps every track and *Skip the File* skips the file, as for a file with no match at all. *Remove Them* removes the other subtitles and leaves the commentary, because it is in a language you listed.

### A track tagged mul reads Multiple languages

A track whose language is `mul` is named "Multiple languages" in the preview and in a title built from its language, and one tagged `zxx` "No linguistic content". A track tagged `und` has no name in a title built from its language, and *Language Name* of a preset names it "Undefined".

### A file can wait for its Detailed MediaInfo

A rule can pick, sort, or title a track by its audio codec, channel layout, bit rate, commentary mark, or HDR format. A library scan that finds more than 100 new files reads them with a fast MediaInfo read, which can leave those values empty or different for a DTS, TrueHD, or Dolby Digital track, and Dolby Vision without its HDR10 fallback, so this task checks each file before it acts on it. A file whose stored values a detailed read could change is left out, with a line that says why, until {task:344efb6d} has read it. A run that a trigger started reads the file in detail itself and then acts on it. A run you started that left files out this way offers *Read Detailed MediaInfo and Run Again* on the {page:Tasks} and in [the task monitor](/manual/tasks/task-monitor), which reads those files in detail and runs the task on them again. A file with only AAC, Opus, or FLAC audio and no Dolby Vision video never waits. The page of {task:344efb6d} has the whole rule.

## Examples

A preset that keeps English audio and English subtitles and makes the full English subtitle the default, run on one MKV.

```text title="Before"
Track 0  Video  HEVC
Track 1  Audio  E-AC-3  English   Default
Track 2  Audio  AC-3    Spanish
Track 3  Text   SRT     English   Forced, Default
Track 4  Text   SRT     English
Track 5  Text   SRT     Spanish
```

```text title="After"
Removed 2 tracks
Removed: Audio · spa, Text · spa

Track 0  Video  HEVC
Track 1  Audio  E-AC-3  English   Default
Track 2  Text   SRT     English   Forced
Track 3  Text   SRT     English   Default
```
