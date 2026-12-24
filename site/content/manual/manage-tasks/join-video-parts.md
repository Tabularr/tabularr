---
title: Join Video Parts
description: Join Video Parts joins the parts of one film or episode, such as pt1 and pt2, into one file without encoding anything, with a chapter at the start of each part.
order: 2
covers:
  - task:5819ec84
  - src/Tasks/User/Manage/JoinVideoParts.php
  - src/MediaProcessing/Joining
  - src/Library/Identity/JoinableStackReader.php
  - src/Library/Scanner/PartStack.php
  - src/Tasks/Staging/StagedOutputInstaller.php
  - web/assets/js/app/timeline-adjust.js
help:
  - task:5819ec84
  - dialog:trim-at-the-joins#trim-at-the-joins
---

## When to use it

Use it when a film or an episode is split into two or more files, as old releases that had to fit on a CD often are, and you want one file that plays from start to finish.

## What it does

Files named like `Movie (1999) - pt1.avi` and `Movie (1999) - pt2.avi` are one film in two parts. Plex plays the parts as one film on some devices and not on others, remembers where you stopped only within one part, and cannot make an optimized version of them. Radarr and Sonarr keep one file per film or episode, so they list one part and not the others.

The task joins the parts end to end into one Matroska file, such as `Movie (1999).mkv`. The video, audio, and subtitles inside the parts are copied as they are, so nothing loses quality, and a join takes about as long as copying the files. The parts go to the trash once the joined file is in the library.

## How it works

<!-- task:summary 5819ec84 -->

1. It finds the parts the library scan recognized. Two videos in one folder are parts when their names are the same except for the part number, which follows one of the part names listed under [Part names it reads](#part-names-it-reads), the same rule Plex uses. The folder and the library have to agree on the parts, so a part copied in since the last scan is never left out of a join. A set is left alone when another video could be one more part of it, such as `pt10`, or `pt3` in another container, or when a name such as `pt1 of 3` says there should be another part.
2. It looks for subtitle files beside the parts. Text subtitles that every part has, such as `Movie (1999) - pt1.en.srt` and `Movie (1999) - pt2.en.srt`, are joined along with the video. The parts are left alone when:
   - one part has an image subtitle, such as `.sub` and `.idx`
   - only some parts have a subtitle file
   - a part has an audio file of its own
   - a part with a subtitle would start more than ten hours in
3. It reads each part with mkvmerge and compares its tracks with part 1's: how many there are, their order and type, their codecs, the resolution and display shape, the frame rate, the channels, and the sample rate. Parts whose tracks differ cannot follow each other in one file, so they are left alone, and the reason names the first track that differs. Parts with FLAC audio, or AVI parts with WMA audio, are left alone too, as [Audio that cannot be joined](#audio-that-cannot-be-joined) describes.
4. It works out the joined name, which is part 1's name without the part number, the word before it, and the separator, and checks that the name is free and that the trash can take every part.
5. From here until the join is done, no other task can change a part or a part's subtitle file. If another task is changing one, the join waits until it is done. It reads the titles, languages, and flags of part 1's tracks with mkvmerge, FFprobe, and, for an MP4, M4V, or MOV file, MediaInfo, because mkvmerge reads few of them from containers other than Matroska. It joins the parts with mkvmerge into the `.tmp` folder beside part 1, sets what it read, and then reads the result back. If the joined file's tracks do not match part 1's, or its length is off from the parts' total by more than a second per part, it is deleted and the file fails. The same happens when the parts could not be read completely, such as from a failing disk.

   For parts that are MP4, M4V, or MOV files, it also checks that the joined file holds every frame of their videos, because mkvmerge 92 can leave out the last seconds of an H.265 video, as {task:4c0462e8} describes. When frames are missing, it makes an MKV of each such part with its whole video, joins those, and deletes them, so the `.tmp` folder needs room for the parts twice. When frames are missing after that too, the file fails, its row says how many frames are missing, and the parts stay where they were.
6. It writes the chapters. Each part's own chapters are kept and shifted to where that part starts in the joined file, so each stays on the picture it marks, also in a part whose sound starts before its video. A part with no chapter within a second of its start gets one named "Part 1", "Part 2", and so on, on its first picture.
7. It writes the joined subtitles, with each later part's times shifted to where that part starts. They are saved as UTF-8, whatever encoding the parts used. When a part is saved in an older code page that neither its words nor a language tag in its name identify, the parts are left as they are.
8. With *Finished Output* at *Always Wait*, this task's default, the joined file waits in [Staged Files](../tasks/staged-files.md) until you press *Accept*. At *Install*, it is installed straight away. At *Wait When Unsure*, it is installed straight away unless one part is a fifth of the longest part or shorter, because such a part may be a sample or an extra, and then it waits with a sentence that names the part. When a run that installs the joined file stops while it puts the joined file in place, the join waits in *Staged Files*, as [A join that stopped partway](#a-join-that-stopped-partway) describes.

The joined file becomes the next version of part 1, so it keeps part 1's place in the library, its tags, and its [File History](../tasks/file-history.md). Part 1's other files with the same name, such as a poster or an `.nfo`, are renamed to match. Those files of a later part keep their old names, and you can delete them yourself.

A join waits in *Staged Files* whatever *Finished Output* says, and its row says why, in three cases:

- mkvmerge warned that the result may not play well, which happens when the parts were encoded with different settings. Play it across the point where the parts meet before you accept it.
- An audio or subtitle track has a different language in a later part, such as when the languages are in another order or one part has a language the other lacks. mkvmerge joins the parts' tracks by position, so the joined track would switch language partway. The row names each track, such as "Audio track 1 is English in part 1 and Japanese in part 2." Reject it, put the parts' tracks in the same order with {task:c89a360c}, and join again. A track whose language is tagged in only one part counts as a different language.
- mkvmerge could not read a track, such as the QuickTime text of a MOV file, so the joined file lacks it. The row says what is missing, such as "mkvmerge left out 1 subtitle track". When it names a video track, the joined file has no picture, so reject it.

The joined file keeps the tracks' titles, languages, and flags, the file's title, the chapters, and the parts' cover and fonts, as far as their container holds them. {task:4c0462e8} lists what each container holds. A cover that every part has appears in the joined file once.

Two parts can differ in a track's name or flags and still be joined. The joined file keeps part 1's, and the task monitor lists each difference under "Kept as in part 1".

*Ask Connections to Rescan* starts on for this task, because the file your other apps had listed is gone after a join. Radarr, Sonarr, Plex, Jellyfin, and Emby are told about the joined file when the run ends, or after *Accept*. Turn it off in *Run Task* if you do not want a run to ask. Where Radarr or Sonarr listed one of the parts, the joined file keeps the quality, languages, release group, and edition they had for that part.

A dry run reads the parts, makes every check, and reports "Would join 2 parts into Movie (1999).mkv". It joins nothing.

### Part names it reads

Tabularr reads the same six part names that Plex reads, in any mix of capital and small letters:

| Part name | Example |
|---|---|
| `pt` | `Movie (1999) - pt1.mkv` |
| `part` | `Movie (1999) - part1.mkv` |
| `cd` | `Movie (1999) - cd1.mkv` |
| `disc` | `Movie (1999) - disc1.mkv` |
| `disk` | `Movie (1999) - disk1.mkv` |
| `dvd` | `Movie (1999) - dvd1.mkv` |

- The part number is one digit from 1 to 9, which may have one `0` before it, as in `pt01`, or a letter from `a` to `h`, as in `pta` and `ptb`.
- Spaces may stand between the part name and the number, as in `part 1`. A dot, a hyphen, or an underscore there means the files are not parts, so `pt.1` and `pt.2` are two versions of one film, which is how Plex shows them too.
- The part name may stand anywhere in the file's name, and the other parts' names must match the first part's in their capital letters and their extension.
- A name alone never makes a file a part. A lone `Movie (1999) - pt2.mkv` with no `pt1` beside it is a whole film.

### Undo

*Choose Parts*, in the *Outputs* of the join's row in [Staged Files](../tasks/staged-files.md#adjust-a-tasks-output), lists the parts in the order they were joined, each with how long it runs. Uncheck a part to leave it out, so it stays in the folder, and move a part with its arrows to join the parts in another order. Part 1 stays first and stays checked, because the joined file takes its place. *Apply* runs the join again with your parts, and *New output*, beside it, says whether the new joined file waits in *Staged Files* or is installed at once.

Until you accept the join, nothing in the library has changed. The joined file waits in [Staged Files](../tasks/staged-files.md), and *Reject* moves it to [the trash](../tasks/trash.md), or deletes it when the library has no trash, and leaves the parts where they are.

After the join, every part and every part's subtitles are in the trash. *Restore* on part 1 in [File History](../tasks/file-history.md) puts part 1 back under its old name, with its poster and its `.nfo`, and moves the joined file to the trash. Restore each later part and each subtitle the same way, from its own *File History* or from {page:Settings.Trash}, in any order. Restoring part 1's subtitle moves the joined subtitle to the trash.

### Trim at the Joins

*Trim at the Joins*, beside *Choose Parts*, cuts a stretch out of the joined file, such as a recap or the credits that one part repeats where it meets the next. It opens a timeline of the joined file that waits, with a pink line at each join, where the next part starts, and finds no stretch for you.

1. Choose *Add Mark*. The first mark goes on the first join, and the next on the next join, or in the middle of the longest stretch once every join has a mark.
2. Move each mark to where the stretch to cut out starts and ends. Drag its yellow marker on either strip. With *Exact Cuts* on, the arrow keys move it by one frame, with Shift by one second, and Page Up and Page Down by five seconds, and with it off, from keyframe to keyframe, as the marker's tooltip says. A small preview beside the two strips shows the joined file at the blue playhead, paused where the stretch after the selected mark starts, and goes there again each time you move the mark. It plays with the player's own controls inside the video, and its seek bar and the blue playhead follow each other. Click an empty spot on either strip, or drag the blue handle below it, to move the playhead and the preview there without moving a mark, and with the handle selected the arrow keys move the playhead as they move a mark. Under the preview, *Go to Mark* puts the playhead back where the stretch after the selected mark starts, and *Move Mark Here* moves the selected mark to it. When the picture the preview shows is more than half a second from the playhead, the line under the preview names the keyframe it shows. A legend under the strips names each mark they draw. Closing the dialog stops the preview.
3. Clear *Keep* on the stretch to cut out. A stretch cut out is at least a second long, and some of the file must stay.
4. Choose *Apply*. The join runs again from the parts, cuts the stretch out of the joined file and out of its subtitles, and moves each chapter after it earlier. *New file*, beside *Apply*, says whether the new joined file waits in *Staged Files* or is installed at once.

With [Exact Cuts](#exact-cuts) on, which it is by default, each stretch kept starts and ends exactly at its marks, and only the few seconds between each mark and the next keyframe are re-encoded. The *Exact Cuts* switch, beside the legend under the strips, starts as the run had the option, and *Apply* runs the join with the switch as you leave it. The callout below it and the purple diagonal lines on the lower strip show what is re-encoded at the selected mark, as those of *Adjust Cuts* in {task:0dd0c39e} do, which [its page](split-multi-episode-files.md#adjust-the-cuts) describes. A mark re-encodes only what is kept beside it: the seconds after it where the stretch after it is kept, the few frames before it that need a frame after it where the stretch before it is kept, and nothing where both stretches are kept or both are cut out, so a new mark shows no lines until you clear a *Keep* box beside it. A stretch kept that holds no keyframe, such as one of a second or two, is re-encoded whole. The callout then says so at both of its marks, such as "1.2 seconds are re-encoded, the whole of Stretch 2, so it starts exactly at the mark.", and the joined file's row counts those seconds at the mark the stretch starts at. When a mark that a stretch kept starts or ends at has no keyframe within 15 seconds before it, or none within 15 seconds after it, every stretch is cut on keyframes, and the callout says so and names that mark. With it off, the join copies the streams without encoding them again, so each stretch kept starts and ends on the first keyframe at or after its mark, a mark snaps to a keyframe as a cut does there, and the timeline shows that keyframe in green. A stretch kept that starts after the joined file's last keyframe starts on that keyframe instead, which keeps a few more seconds, and one that ends after it runs on to the end of the file, because no keyframe follows its mark, and the joined file's row says so. The joined file's row says how many seconds each mark re-encoded, such as "*Exact Cuts* re-encoded 1.2 seconds at 10:05.0 and 0.8 seconds at 10:52.0.", or why the stretches were cut on keyframes instead. A trim on a joined file that already lost a stretch keeps that stretch cut out. *Choose Parts* joins the parts again with no stretch cut out, because a stretch marked on one order of the parts is in another place in the next, so on a trimmed join the line beside its *Apply* names each stretch the new joined file keeps.

### Audio that cannot be joined

mkvmerge joins every common kind of audio but FLAC, and it cannot read WMA or FLAC audio in an AVI file. Such parts are left alone with "These parts have FLAC audio, which cannot be joined", in a dry run too. To join MKV, MP4, M4V, or MOV parts with FLAC audio, do this first:

1. Run {task:ee4009d0} on every part, which adds an AAC track beside the FLAC one.
2. Run {task:57ce6efd} on every part to take out the FLAC track.
3. Run this task again.

The AAC track has two channels, and the FLAC track stays in each part's old version, which is in the trash. For AVI parts, convert the audio of each part to another format, such as AAC, with another program first.

### A join that stopped partway

When the joined file is installed straight away, the join records itself in *Staged Files* before it moves anything, and takes the row away once the joined file is in place and every part is in the trash. It works in this order:

1. It puts the joined subtitles and the joined file beside part 1.
2. It moves the later parts and every part's subtitles to the trash.
3. It gives part 1's NFO file and its other files the joined name.
4. It moves part 1 to the trash.

A run that stops in between, because Tabularr was stopped or the computer went off, leaves the row, which says that the run stopped while it put the output in place. *Accept* makes the moves the run had left and records the joined file as part 1's next version, wherever the run stopped. *Reject* puts every part, every part's subtitles, and part 1's other files back where they were, with their old dates, and moves the joined file to the trash, so the folder is as it was before the join. When the run was stopped while it copied a part to a trash on another disk, *Reject* also removes the unfinished copy it left there. While the run that recorded the row is still working, the row is marked *Installing*, and neither *Accept* nor *Reject* touches it.

## What it needs

<!-- task:needs 5819ec84 -->

The trash has to be able to take every part. The folder needs free space for all the parts together, because the joined file is written in full before they leave. A trim also needs room for the stretches it keeps once more when it keeps more than one, or with *Exact Cuts* on, because it writes each one by itself before it joins them. When the disk has no room for that, the join fails, the parts stay as they are, and the row gives the space the disk has and the space the trim needs. When *Exact Cuts* alone does not fit, the stretches are cut on keyframes instead, and the log says so.

A run on a library or a folder finds its files in the library. A film or an episode in parts is found through part 1, and any other part, even one the run names, is left for part 1's join.

## Options

<!-- task:options 5819ec84 -->

### Exact Cuts

It is on by default, under *Advanced*, and it changes only what [Trim at the Joins](#trim-at-the-joins) cuts out. Each stretch kept starts and ends exactly at its marks, and only the few seconds between each mark and the next keyframe are re-encoded, because a stretch copied without re-encoding can only start on a keyframe. With it off, each stretch starts and ends on the first keyframe at or after its mark, and nothing is re-encoded. A stretch that ends on a keyframe can then lack the few frames right before it, which cannot be shown without it, as [the split's page](split-multi-episode-files.md#the-frames-before-a-keyframe-with-exact-cuts-off) explains, and the row says how many. It re-encodes H.264 and H.265 video, as *Exact Cuts* of {task:0dd0c39e} does, which [its page](split-multi-episode-files.md#exact-cuts) describes, and needs FFmpeg for it, while the join itself needs only MKVToolNix, so a join without FFmpeg cuts the stretches on keyframes.

## What it skips

<!-- task:skips 5819ec84 -->

A file with no part number, or one the library does not know as a part, is listed as unchanged, not skipped, because the task read it and found nothing to join. A part mkvmerge cannot read at all fails with mkvmerge's message.

## What overrides it

<!-- task:overrides 5819ec84 -->

*Finished Output* starts at *Always Wait* for this task, whatever {setting:tasks.default_finished_output} says, because the parts leave the library once the joined file is in. *Ask Connections to Rescan* starts on, and *Skip Processed Files* starts off.

Some settings outside the options affect a join too:

- {setting:tools.mkvmerge_path}, {setting:tools.mkvextract_path}, {setting:tools.mkvpropedit_path}, {setting:tools.ffprobe_path}, and {setting:tools.mediainfo_path} name the tools it runs.
- {setting:trash_dir} names where the parts go.
- {setting:library.long_names} says what happens to a joined name that is too long.
- {setting:library_read_only} says whether it may write at all.

## Pitfalls and quirks

- The joined file is always Matroska, so AVI and MP4 parts become one `.mkv`. A device that cannot play Matroska needs it converted afterwards.
- A run that reads the disk and installs each joined file straight away reaches the later parts after part 1 has already joined them. They are listed as joined into the new file, or as not found if the run had not read them yet, and the joined file holds them.
- Two films whose names differ only by the part number, such as `Kill Part 1.mkv` and `Kill Part 2.mkv` in one folder, are two titles in the library, so they are not joined. Two whole films inside one title's folder would be joined, so look at the joined file before you accept it.
- `Part 1` and `Part 2` in an episode's title, such as `S01E05 - The Trip Part 1.mkv` and `S01E06 - The Trip Part 2.mkv`, are not parts, because the episode numbers differ too.
- When the number is stuck to the end of a longer word, such as `Depart1.mkv`, only the number is dropped, and the join is named `Depart.mkv`.
- If a part changes between the join and *Accept*, the install stops and nothing moves. Reject the joined file and run the task again.
- A part someone is playing holds up *Accept*. The joined file keeps waiting, and *Retry Deferred* on the run's row of the {page:Tasks}, or *Accept* again, installs it once nobody is playing the part.
- With the trash on another disk, every later part is copied there before the joined file goes in. If the trash has no room for one, or Tabularr stops during those copies, the install stops, and the parts and the joined file stay where they were.
- A part that another program still has open after the joined file is in stays in the folder, and the run's report names it under "Not moved to the trash".

## Examples

A film in two AVI parts with subtitles:

| Before | After |
|---|---|
| `Film A (1999) - pt1.avi`, 10 seconds | `Film A (1999).mkv`, 18 seconds, with the chapters "Part 1" at 0:00 and "Part 2" at 0:10 |
| `Film A (1999) - pt2.avi`, 8 seconds | |
| `Film A (1999) - pt1.en.srt` and `Film A (1999) - pt2.en.srt` | `Film A (1999).en.srt`, where the line at 0:01 of part 2 is at 0:11 |
| `Film A (1999) - pt1.nfo` | `Film A (1999).nfo` |

The task monitor shows "Joined 2 parts into Film A (1999).mkv", with ", waiting in *Staged Files*" after it while the joined file waits there, and the *Parts* row names each part with where it starts and how long it runs.

A film in three Matroska parts, where part 1 has the chapters "Opening" and "Middle", part 2 has one chapter three seconds in, and part 3 has none, ends with these chapters:

- "Opening" at 0:00
- "Middle" at 0:05
- "Part 2" at 0:10
- "Late" at 0:13
- "Part 3" at 0:18

A film whose first part has AAC audio and whose second has AC-3 is left as it is: "Audio track 1 is AAC in part 1 and AC-3 in part 2, so the parts are not joined".
