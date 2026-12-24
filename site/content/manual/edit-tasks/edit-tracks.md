---
title: Edit Tracks
description: Edit Tracks reorders, removes, retags, and reflags the audio, subtitle, and video tracks of MKV and MP4 files, and of other videos it converts to MKV, from an edit you make by hand or from presets you run on many files.
order: 4
covers:
  - task:c89a360c
  - src/Tasks/User/Convert/EditTracks.php
  - src/Tasks/TrackEdit
  - web/assets/js/app/track-editor.js
  - src/Web/Views/partials/track-preset-builder/builder.php
  - src/MediaProcessing/Pipeline/Services/Mp4TrackDefaults.php
  - src/MediaProcessing/Pipeline/Processors/MkvPropEditProcessor.php
help:
  - task:c89a360c
  - dialog:track-editor
  - dialog:tracks-preset-builder#the-tracks-preset-builder
---

## When to use it

Reach for it when a file's tracks are in the wrong order, carry the wrong language or flag, or include tracks you never play. One file at a time you edit its tracks by hand, and across a library you run presets that say what every file should look like.

## What it does

A release can put a commentary track first, tag English audio as undetermined, mark a forced subtitle as default, or carry a dozen subtitle languages. A player then starts the wrong track, and every viewer changes it by hand.

The task writes the tracks you want, in the order you want, with the languages, titles, and flags you set, and leaves out the ones you remove. The picture and sound are copied as they are.

## How it works
<!-- earlier name: a-reload-keeps-your-edits -->

<!-- task:summary c89a360c -->

The edit comes from one of two places.

- *Edit Tracks* on a file in the *Media Table* opens the track editor. What you set there is the plan, and *Apply Edits* starts the task on that file. [The Edit Tracks dialog](../media-table/edit-tracks.md) describes the editor, how many files it opens at once, and how it asks before it removes tracks.
- *Run Task*, or a schedule, runs one or more presets made in the *Tracks Preset Builder*, which has [templates](/guides/tasks/task-presets#templates-of-track-presets) to start from. When the run starts, the presets turn into the same kind of plan for each file, and where two presets change one track, the earlier one wins. A file the presets would leave alone is left out of the run, and the launch names it.

For each file, the task then does this.

1. It reads the file's tracks from the library's MediaInfo, so the file must have been scanned.
2. It checks that the file still holds the tracks the plan was made from, no more and no fewer, with the same kind and identity. A file whose tracks changed since the plan was made fails, and nothing is written.
3. It picks the tool. On an MKV, a change of language, title, or flag alone is written in place with mkvpropedit. Before it writes a flag that way which MediaInfo does not report for an MKV, such as *SDH* or *Commentary* with MediaInfo before version 26.05, it reads the file's own flags with mkvmerge and writes only a flag that differs, so a schedule or a trigger changes the file once. mkvpropedit finds a track by the unique ID most MKV files give each track, and a track without one, as in a file an old or unusual program wrote, by its position in the file, so its change is written in place too. Removing or reordering tracks rewrites the MKV with mkvmerge. An MP4, M4V, or MOV is rewritten with FFmpeg for any change, and keeps its chapters and cover art. A file that cannot be read to its end, as from a share that drops, stays as it was.
4. A video whose container cannot hold its edit, such as an AVI, a WebM, or a MOV whose edit needs a language or a flag a MOV cannot hold, is skipped, or converted to MKV with the edit while [Convert Unsupported Videos to MKV](#convert-unsupported-videos-to-mkv) is on.
5. A rewritten file is checked and installed in place of the old one, and the old one goes to the trash. An in-place edit changes the file where it stands.

The two kinds of change take very different time and space. mkvpropedit changes only the MKV's header, the part of the file that lists its tracks with their languages, titles, and flags, so it writes a few kilobytes however large the file is. FFmpeg cannot change an MP4, M4V, or MOV file where it stands and can only write a whole new file, so even an edit that copies every track unchanged reads and writes every byte, and the new file needs free space as large as the old one until it takes its place. Removing or reordering tracks needs mkvmerge, which writes a whole new file too. That new file is why a rewrite can wait in *Staged Files* and leaves the old file in the trash, while an in-place edit of an MKV does neither.

The task monitor reports "Removed 2 tracks", with a tag for each track that went, or "Edited the tracks" when it only reordered or changed properties. A file that already matches the plan reads "The tracks already match the edit".

### The Tracks Preset Builder
<!-- earlier name: a-preset-that-is-not-saved-stays-applied -->

A preset of this task is made and changed in the *Tracks Preset Builder*, which *Edit Presets* in *Run Task* opens. [Task presets](/guides/tasks/task-presets#presets-of-edit-tracks) says how a run combines several presets, and offers templates to start from.

The builder has a tab for each of *Video*, *Audio*, and *Subtitles*, and one for *Custom Rules*. A setting on *Leave as Is* changes nothing.

| Setting | Choices |
|---|---|
| *Tracks to Keep* | *Leave as Is*, *Only These Languages*, or *All Except These*, and *None* for subtitles |
| *Order* | *Leave as Is* or *Sort* |
| *Default Track* | *Leave as Is*, *Track Number*, *Original Language*, *A Language*, or *None* |
| *Missing Languages* | *Leave as Is*, *Original Language*, or *A Language*, for a track with no language |
| *Track Names* | *Leave as Is*, *Language Name*, *Template*, or *Clear* |

*Order* sorts tracks by rules, the top rule first. Audio sorts by language, channels, format, bitrate, commentary, and audio description, and subtitles by forced, language, format, SDH, and commentary. A rule on *Commentary* or *Audio Description* set to *Last* keeps such a track from becoming the default wherever the file has another one. A forced subtitle never becomes the default, and forced audio can.

*If None Match* says what happens to a file where *Tracks to Keep* would keep no track. *Keep All Tracks* and *Skip the File* count commentary alone as none, so a Korean film with an English commentary keeps its Korean audio under an English list. *Remove Them*, for subtitles, removes all of them, and leaves a commentary in a language you listed.

A few cases work differently than you might expect:

- With *Original Language* in *Tracks to Keep*, a file whose title has no original language on record keeps every track of that type, and the result and the launch say so.
- *Also Remove Extra Tracks of One Language* keeps the first track of each language and kind. Full, forced, SDH, and commentary subtitles are separate kinds, and so are main audio, commentary, and audio description. A subtitle titled only *Signs* and one titled only *Songs* count as separate, and so do two regions of one language, such as Portuguese of Brazil and of Portugal. An empty subtitle never wins over one that has lines.
- *Norwegian* in a list also means Bokmål and Nynorsk, and the original language of a Norwegian film matches all three.
- *Only These Languages* with an empty list keeps every track. With *Keep Forced Tracks in Any Language* as well, it keeps only the forced subtitles and those with no language.
- When *Track Names* removes the title that alone marked a track as commentary, SDH, or audio description, it sets that flag instead, so the track keeps its role.
- A subtitle titled *Signs*, *Songs*, or *S&S* counts as forced, unless its title also names dialogue or a full track.

A *Custom Rules* rule on *Language* matches every region of it, so Portuguese matches tracks tagged `pt`, `pt-BR`, and `pt-PT`. An imported rule can name a region or a script, such as `pt-BR`, and then matches that tag alone. A rule for every language that is not `pt-BR` leaves a track tagged only `pt` as it is, because it may be the same.

*Result* searches for a title or an episode and shows that file's tracks *Before* and *After* the preset, without changing it. Opened from *Edit Tracks*, it shows the file's tracks with the edits you made there by hand, as *Apply to These Tracks* leaves them, and while the preset changes nothing yet, a note says that the tracks show those edits. A track's whole title shows, on a second line when it is too long for one. In a narrow window, *Result* is a button at the end of the tabs. *Save* stores it under its *Name* and leaves the builder open, and *Save & Close* stores it and closes the builder, or goes back to the tracks inside *Edit Tracks*. The *Description* field beside the name is for a sentence that says what the preset does, which every preset menu shows under the name, the *Edit Tracks* preset menu among them. It takes up to 400 characters, and it travels with the preset in an export, in *Copy JSON*, and in a settings file.

### Removing tracks

The track editor asks before *Apply Edits* removes a track, as [Removing tracks](../media-table/edit-tracks.md#removing-tracks) on its page describes. A preset that can remove tracks carries a *Removes Tracks* badge. From *Run Task*, a schedule, or a trigger nobody is asked, so a note under the presets says it, and the launch counts the tracks its presets remove.

### Undo

A rewrite, which removing or reordering tracks and any MP4 edit is, waits in [Staged Files](/manual/tasks/staged-files) when *Finished Output* is *Always Wait*, which the track editor says beside *Apply*. *Reject* moves it to the trash, or deletes it when no trash is set. *Open in Edit Tracks*, in the *Outputs* of its row, opens [the Edit Tracks dialog](/manual/media-table/edit-tracks#open-on-a-file-that-waits-in-staged-files) on the original with the run's presets and edits, and its *Apply Edits* replaces the file that waits. Once installed, the old file is in [the trash](/manual/tasks/trash) with every track it had. Its [File History](/manual/tasks/file-history) shows the change, and *Restore* on the old version puts it back.

A converted video is a rewrite too: the original goes to the trash, and the MKV beside it keeps its filename with the extension `.mkv`.

An in-place edit of an MKV keeps no copy of the file. It changes the file at once, whatever *Finished Output* says, and nothing goes to *Staged Files* or the trash. With *Finished Output* at *Always Wait*, the track editor says so beside *Apply* before you apply it. The run stores the languages, titles, and flags it changed, and *Restore* on the old version in *File History* writes them back with mkvpropedit. The file keeps its current name.

An in-place edit that does not finish, such as on a full disk, at a time limit, or when you cancel the run, leaves the file as it was. Tabularr keeps the part of the file an edit changes until the edit is done, puts it back, and says so on the file's row. When it cannot put it back, such as on a share that drops during the edit and does not come back within seconds, the row says that the file is damaged, and Tabularr puts the file back once it can be read and written again.

A power cut in the middle of an edit is undone too. When Tabularr starts again, it puts a file whose edit had not finished back as it was before the edit, and {page:Settings.Events} names the file. A file whose edit had finished keeps it. A file on a drive or a share that is not there yet is put back once it is. A file that another program changed in the meantime is left as that program wrote it, and when the edit had damaged it, {page:Settings.Events} says so.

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

The edit lives in the track editor or in the presets, not in an option of the task.

### Convert Unsupported Videos to MKV

The option is off by default. The task writes MKV, MP4, M4V, and MOV files. When the option is on, a video in another container that Tabularr can convert, such as an AVI or a WebM, is converted to MKV and edited in the same run, as {task:4c0462e8} converts it: the picture and the sound are copied without encoding them again, and the text subtitles of an MP4 become SRT. The subtitles of a DVD's VOB file are left out here, while {task:4c0462e8} keeps them when the DVD's IFO file is beside the VOB file. An MP4 or M4V is converted only when it cannot hold the edit, because the edit would leave a kind of track with no *Default* track, and a MOV also when the edit needs a language or a flag a MOV cannot hold, as [A MOV holds fewer languages and flags](#a-mov-holds-fewer-languages-and-flags) says.

Only a video that the edit changes is converted, so a second run finds the MKV with its tracks as the presets leave them and changes nothing. A sound file, a subtitle file, and the folders and images of a disc are never converted. A WMV, an ASF, and a DV file cannot be converted, so the task skips such a video and says so. When the conversion leaves out a track that mkvmerge cannot read, the MKV waits in [Staged Files](/manual/tasks/staged-files), whatever *Finished Output* says, and the original stays where it is.

A run over a folder then also takes the videos in those containers, unless you changed *Required Extensions*, which then decides alone. The run says how many videos it converts, and a dry run how many it would, and the row of each such file in the task monitor says it was converted.

A schedule and a trigger take the option from their presets, because they hold no options of their own. The *Tracks Preset Builder* has it under *Advanced*, below the settings of every track type. When a run uses several presets and one of them has the option on, the whole run converts, so a video is converted for the edits of the other presets too. In *Run Task*, the option turns on when you choose such a preset, and you can turn it off again for that run. The *Edit Tracks* dialog has the same option as [a check above the tracks](../media-table/edit-tracks.md#videos-edit-tracks-cannot-write).

 [Task presets](/guides/tasks/task-presets#presets-of-edit-tracks) explains how several presets combine. *Ask Connections to Rescan* decides whether Sonarr, Radarr, and the media servers hear of the change.

## What it skips

<!-- task:skips c89a360c -->

Whether a preset skips a file is decided when the run starts, from the tracks the file has then. A file stays in the run when a preset skips it, because no track other than a commentary track matches *Tracks to Keep* while *If None Match* is *Skip the File*, or because the edit would leave an MP4 without a *Default* track while *Convert Unsupported Videos to MKV* is off, and so does a file that a schedule or a trigger skips because its presets never settle. Each such file's row in the task monitor gives the reason, as the table says. When a preset skips every file you chose in *Run Task*, nothing starts and Tabularr says why at once. A schedule or a trigger whose presets skip every file it names still runs, so the task monitor lists the skips, and Sonarr or Radarr does not count the call as a failure.

## What overrides it

<!-- task:overrides c89a360c -->

A file that already matches its plan is left as it is.

{setting:tasks.hard_link_policy} decides what an in-place edit does to a file with other hard links, such as one a download client still seeds. *Edit a Copy*, the default, gives the file a name of its own first, so the other names keep the old tracks.

## Pitfalls and quirks

### An MP4 keeps a Default track of each kind

An MP4 cannot hold audio, video, or subtitles with no track marked *Default*. An edit that would clear every default of a kind skips the file, with "An MP4 cannot hold this edit, because it needs a Default subtitle track. Turn on Convert Unsupported Videos to MKV to edit it". Turn that option on to get an MKV with the edit, or keep one track of that kind as the default. A MOV is the same.

### A MOV holds fewer languages and flags

A MOV keeps a track's title and its *Default* flag, but it keeps a language only when QuickTime's own list of languages has it, and it keeps no *Forced*, *Hearing Impaired (SDH)*, *Visually Impaired (AD)*, or *Commentary* flag. An edit that sets such a language, such as Zulu, Croatian, or Serbian, or turns on such a flag, skips the file, with "A MOV file cannot hold this edit, because it cannot hold the language Zulu. Turn on Convert Unsupported Videos to MKV to edit it". Turn that option on to get an MKV with the edit. The track editor says the same as soon as you make the edit, and counts the MOV under *Convert Unsupported Videos to MKV*.

A MOV that another program wrote can already hold such a language on a track, such as Filipino as `fil`. An edit of any track of that MOV would write it again without that language, so the run skips the file with "A MOV file cannot hold this edit, because it cannot hold the language code "fil". Turn on Convert Unsupported Videos to MKV to edit it", and with that option on it makes an MKV, which keeps the language. Every other task that writes a MOV again with FFmpeg skips such a file too, with "A MOV file cannot hold the language code "fil". Convert this video to MKV first". The track editor cannot tell this before the run, because MediaInfo does not say which code a MOV holds.

### A Dolby Vision MOV can lose its Dolby Vision

A player shows Dolby Vision only when the file holds a small record that says so. FFmpeg cannot write that record into every MOV, such as one with PCM sound or the sensor tracks of a phone's video, so Tabularr writes the original's record into the new file itself and reads it back. When that fails, the new file has the same picture and sound but plays without Dolby Vision, and a profile 5 video plays in the wrong colors. The file's row says so: "The copy lost its Dolby Vision record and plays without Dolby Vision, because the record could not be written into this MOV." To keep it, put the original back from the trash and convert it to MKV with {task:4c0462e8} first. Every task that writes a MOV again with FFmpeg does the same.

### No MP4, M4V, or MOV keeps the Original flag

FFmpeg, which writes an MP4, an M4V, and a MOV, writes no *Original* flag into any of them. An edit that turns the *Original* flag on skips the file, with "An MP4 file cannot hold this edit, because it cannot hold the Original flag. Turn on Convert Unsupported Videos to MKV to edit it", and an M4V or a MOV is named the same way. Turn that option on to get an MKV with the edit. The track editor says the same as soon as you check the flag, and counts the file under *Convert Unsupported Videos to MKV*.

<!-- fold Why does a MOV keep fewer languages than an MP4? -->
A MOV is the QuickTime format, which is older than MP4. FFmpeg, which writes the MOV, marks a track's language in it only by a number from QuickTime's list of about a hundred languages, and writes every other language as no language at all. Tabularr writes each language by the code that list gives it, so German is written as `ger` in a MOV and as `deu` in an MP4. A few languages of that list are left out too, such as Welsh, Catalan, and Latin, because MediaInfo, which Tabularr reads the file with, reads them back as other languages. An MKV and an MP4 hold every language.
<!-- /fold -->

### A schedule or a trigger changes a file only once when its presets would change it at every run

A schedule runs the same presets again and again, and Sonarr, Radarr, and Bazarr call a trigger again for the same video. Some presets never leave a file as it is. *Default Track* set to *None*, beside a custom rule that marks every audio track without the *Default* mark as the default, moves the mark from one audio track to the other at each run. A title change that adds a letter at the end of a title adds another letter at each run. A custom rule that removes the second subtitle track removes another track at each run, because the tracks behind it move up one position, and a rule that removes the forced subtitle track, beside a rule that makes the first subtitle track forced, makes a new track forced and removes it again at every other run.

So a run that a schedule or a trigger starts changes such a file once, and Tabularr remembers how it left the tracks. A later run of the same presets skips a file whose tracks are as an earlier run left them, and the file's row in the task monitor names the presets: "The tracks are as one run of the preset "Swapper" leaves them, and every further run would change them again, because the edits of the preset undo or repeat one another. Change the preset so that a second run leaves the file as it is". A file with other tracks, such as the new file of an upgrade, is changed once too, and so is every such file after you change the preset, because Tabularr treats a changed preset as a new one. A run you start yourself from *Run Task* or from the library is not checked, because you chose that run. Tabularr forgets how it left a file's tracks when no run has found the file with them for as long as {task:748b6b6d} keeps the history of runs, which {setting:tasks.prune.age_days} sets.

A preset whose second run finds nothing more to change runs on a schedule and a trigger as before, such as a rule that removes every subtitle track after the fourth.

### A trigger plans each file from the tracks it has when the run starts

A run reads a file again before it plans it when the file's size or modification time differs from what Tabularr read last, so the new file of an upgrade is planned from its own tracks. A file that Sonarr or Radarr names that no library scan has found yet is added to the library first, and a folder that Bazarr or a script names is looked through as a library scan does, unless *File List Source* is set to *Library Database*. Each run looks at the tracks again just before it writes, so of two runs that start a moment apart, the second skips a file the first already left as the presets leave it. [Triggers](/manual/settings/triggers) says how long a Bazarr trigger waits before its run starts.

### A rule by the SDH, Commentary, Audio Description, or Original flag needs MediaInfo 26.05

A custom rule that keeps or removes a track by its *SDH*, *Commentary*, *Audio Description*, or *Original* flag finds that flag in an MKV file only when the MediaInfo that read the file records it, and MediaInfo learned to read these flags from MKV files only in version 26.05, released in May 2026. On a system whose MediaInfo is older, such a rule matches no track of an MKV file, so the run reports that the tracks already match. Debian 13, and Tabularr's Docker image, which is built on it, install MediaInfo 25.04, and Ubuntu 24.04 installs 24.01, while the copy that Tabularr installs on Windows from {page:Settings.Tools} is 26.10. The *Default* and *Forced* flags are read on every system, and most files carry no other flag, because few people set them. Once MediaInfo is 26.05 or newer, {task:3dd385ff} reads the files that an older version read, so the rule finds their flags.

<!-- fold How do I see which MediaInfo I have? -->
On Linux, open a terminal and type `mediainfo --version`. The last line names the version, such as `MediaInfoLib - v25.04`.
<!-- /fold -->

### An AVI or WebM is edited only as an MKV
<!-- earlier name: an-avi-webm-or-mov-is-skipped -->

The task writes MKV, MP4, M4V, and MOV files. A run over a folder passes an AVI or a WebM by, and a run that names one skips it, unless [Convert Unsupported Videos to MKV](#convert-unsupported-videos-to-mkv) is on. A WMV, an ASF, and a DV file are skipped either way, because they cannot be converted to MKV.

An AVI has no way to say which track is the default, so every track of the MKV it becomes is a default one until the edit says otherwise. A preset that changes only that, on an AVI whose tracks already read as it wants them, converts nothing.

### A file that changed since the edit was made fails

A run can start long after you chose *Apply*. Before it writes, it compares the tracks the file has now with the tracks the edit was made for, whether the edit came from the track editor, from *Edit Subtitles*, or from a preset. An MP4 holds no track IDs, so there each track is known by its type, codec, channels, language, and title. A file that gained, lost, or exchanged a track since then stays as it is and fails with the cause, such as "The file has other tracks than the plan was made for, so nothing is changed. Make the edit again." Scan the file first, then make the edit again.

### An in-place edit does not wait for Accept

A language, title, or flag change on an MKV is written by mkvpropedit at once, whatever *Finished Output* says, because the file is edited where it stands. Run a dry run first to see what a preset would change. *Restore* in *File History* writes the old values back, as [Undo](#undo) describes.

### Restore refuses a file that changed

A stored edit is written back only over the file the edit left. A different size or date, or a track that no longer holds the value the edit gave it, refuses with "The file has changed since this edit, so its track properties cannot be written back.", and the file stays as it is. To change such a file back, set the values in the track editor. *Restore Original* in the task monitor runs the same check and shows the same reason.

### Commentary and audio description can become the default

*Track Number* of *Default Track* takes the track at that place after *Order*. A commentary or an audio description that stands first is then the default. A rule on *Commentary* or *Audio Description* set to *Last* in *Order* puts it behind the others, and the [templates](/guides/tasks/task-presets#templates-of-track-presets) do. A forced subtitle is passed over, and forced audio is not.

### Commentary alone counts as no match

Where *Tracks to Keep* would leave a file with commentary alone, *Keep All Tracks* of *If None Match* keeps every track and *Skip the File* skips the file, as for a file with no match at all. *Remove Them* removes the other subtitles and leaves the commentary, because it is in a language you listed.

### A track tagged mul reads Multiple languages

A track whose language is `mul` is named "Multiple languages" in the preview and in a title built from its language, and one tagged `zxx` "No linguistic content". A track tagged `und` has no name in a title built from its language, and *Language Name* of a preset names it "Undefined". A track whose tag has a region, such as `pt-BR`, is named with its region in a title built from its language, "Portuguese (Brazil)", as the language list of *Edit Tracks* names it, so a `pt-BR` track and a `pt-PT` track get different titles.

### A file can wait for its Detailed MediaInfo

A rule can pick, sort, or title a track by its audio codec, channel layout, bit rate, commentary mark, or HDR format. A library scan that finds more than 100 new files reads them with a fast MediaInfo read, which can leave those values empty or different for a DTS, TrueHD, or Dolby Digital track, and Dolby Vision without its HDR10 fallback, so this task leaves out a file whose stored values a detailed read could change until {task:344efb6d} has read it, and a run that a trigger started reads such a file in detail itself before it plans the edit. When a file's *Detailed MediaInfo* is read after the run planned its edit from a fast read, the run leaves the file unedited and says so, and running this task on the file again plans it from the detailed read. A file with only AAC, Opus, or FLAC audio and no Dolby Vision video never waits. The page of {task:344efb6d} has the whole rule and the button that reads the files left out and runs the task again.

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
Removed: Audio, spa and Text, spa

Track 0  Video  HEVC
Track 1  Audio  E-AC-3  English   Default
Track 2  Text   SRT     English   Forced
Track 3  Text   SRT     English   Default
```
