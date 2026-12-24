---
title: Split Multi-Episode Files
description: Split Multi-Episode Files cuts a file that holds two or more episodes into one file per episode, at the break between them, and names each part for its episode.
order: 1
covers:
  - task:0dd0c39e
  - src/Tasks/User/Manage/SplitMultiEpisodeFile.php
  - src/MediaProcessing/Splitting
  - src/Tasks/Staging/StagedOutputInstaller.php
  - src/MediaProcessing/Subtitles/Timing
  - src/Tasks/Execution/TimelineAdjustment.php
  - web/assets/js/app/timeline-adjust.js
help:
  - task:0dd0c39e
  - dialog:timeline-adjust#adjust-the-cuts
---

## When to use it

Use it when a release packs two or more episodes into one file, as many children's shows do, and you want each episode separate:

- listed separately in your media server
- watched separately
- tracked as its own file

## What it does

A file named like `Show (2020) - S01E01-E02 - Pilot and Second Wind.mkv` holds two episodes back to back. A media server lists it as one item that plays both, Sonarr counts one file for two episodes, and a search for one episode finds both.

The task cuts the file where one episode ends and the next begins, which is usually a moment of black screen, and writes one file per episode. Each part keeps the source's name with its own episode number and title, and keeps the source's tracks, track titles, flags, cover, and attachments, plus the chapters of its own stretch. Each subtitle file beside the original is cut at the same points, so each part gets the stretch of the subtitle that plays over it. The original goes to the trash once the parts are in the library, with its subtitle files and the other files named after it, such as its NFO file and its thumbnail, because those describe the original alone.

## How it works

<!-- task:summary 0dd0c39e -->

1. It finds out which episodes the file holds from what the library scan recorded, which includes the episodes Sonarr matched. When the scan recorded none, such as for a file a run names before any scan has read it, it reads them from the file name. It leaves alone a file with fewer than two episodes, one whose episodes belong to no season, and one whose name has no episode number to build the parts' names from. With *Split Only Multi-Episode Filenames* on, which it is by default, it also leaves alone a file whose name names one episode, as [Multi-episode file names it reads](#multi-episode-file-names-it-reads) describes. When the database does not answer while it reads what the scan recorded, the file fails with that reason and nothing is cut, rather than being split by part of its episodes.
2. Before it cuts anything, it checks that the trash can take the original. If not, the file fails with "The trash is unavailable for the original file", with the reason on the next line.
3. It reads the runtime from the file's media information, or reads the file itself when no scan has.
4. It works out where each cut should be. With two episodes that is half the runtime, with three a third and two thirds, and so on, each moved later by *Expected Intro Length*, because the next episode often opens with credits.
5. It looks for black screens with FFmpeg in a window around each expected cut, reaching *Cut Search Window* times the runtime on either side. To go faster it shrinks the picture by *Black Detection Downscale* first, and the three *Black Detection* options decide what counts as black.
6. For each cut it takes the first of these signs of a break that it finds in the window, and of several of one kind the one nearest the expected cut:
   - A black screen, by its middle.
   - A chapter mark, which it reads from the file's chapters with FFprobe.
   - A nearly black screen during a moment of silence, such as a dark gray card or a black screen with a logo on it.
   - A scene change during a moment of silence, which is how one cartoon often hands over to the next.

   The last two it looks for only when the window holds neither of the first two, because it reads the window once more with FFmpeg for them. A nearly black screen while the sound goes on is not a break, because it is most often a dark scene inside an episode, but in a file with no audio track every nearly black screen is one, as [A file with no sound](#a-file-with-no-sound) describes. A cut where it finds none of the four is missing, and the file is then not split, as [When no break is found](#when-no-break-is-found) describes.
7. It cuts the file with FFmpeg. With [Exact Cuts](#exact-cuts) on, which it is by default, each part starts on the frame at its cut and ends on the frame before the next cut. A copy of the video can only start on a keyframe, so the task re-encodes the few frames from each cut to the next keyframe, with the codec, profile, level, pixel format, colors, HDR10 and HDR10+ metadata, and Dolby Vision metadata of the video around them, joins them to the copied rest, and re-encodes the frames at the end of the part before only where they need a frame past the cut. In an MP4 that hides its first frames, as [An MP4 that hides its first frames](#an-mp4-that-hides-its-first-frames) describes, it also re-encodes the first part from the first picture shown to the first keyframe. Every audio and subtitle track is copied from the cut, and nothing else is re-encoded. With *Exact Cuts* off, or for a file it does not re-encode, the cut is a stream copy with FFmpeg's segment muxer, so every track is kept as it is and nothing is re-encoded. A stream copy can only start a part on a keyframe, the first one at or after the time FFmpeg is sent, so for each cut it makes, the task reads the keyframes within 15 seconds of the cut with FFprobe and sends the time just before the keyframe nearest the cut, before or after it, and the part starts on that keyframe. A cut you set with [Adjust Cuts](#adjust-the-cuts) is sent at the thousandth of a second you set, so its part starts on the first keyframe at or after it. The parts are written to the `.tmp` folder beside the original. Each part of an exact cut is then copied once more, because that copy stores the picture and the sound of each moment side by side, which a player needs to start the part at once. So is a part of a file with chapters, or of an MP4 with a cover, because neither cut writes chapters, and the segment muxer gives an MP4's cover only to the first part. A part that a subtitle line runs into or out of is copied once more too, with that line cut at the part's start or end, as [Subtitle tracks inside the file](#subtitle-tracks-inside-the-file) describes. Before the task keeps an exact part, it reads the part's start and its end and compares them with the file: the pictures at both cuts, and how far each audio track reaches. Each track of a part keeps its place, its title, its language, and its flags, such as *Default* and *Forced*, and the part keeps the covers and the fonts. FFmpeg copies neither the region of a language, such as the 419 of `es-419`, nor that a track of an MKV is not enabled, so the task sets both again with mkvpropedit.
8. It names each part after the source, with the part's episode number and title in place of the episode range and the titles. Each title is the episode's title Tabularr stores, which comes from Sonarr, an NFO file, Plex, Jellyfin, Emby, TMDB, or TVDB, cleaned the way Sonarr cleans a title for a file name. A part whose episode has no stored title takes its title from the file name, split at each " + ", or at each " and " when the name has no " + ". An absolute range right after the episode range, such as `013-014`, gives each part its own absolute number. A trailing part of the last title that names a version, such as ` - Extended`, belongs to the whole file, so every part gets it, as [A trailing part of the name goes on every part](#a-trailing-part-of-the-name-goes-on-every-part) describes.
9. It cuts each subtitle file of the original at the same points, beside it or in its `Subs` folder, as [Subtitle files of the original](#subtitle-files-of-the-original) describes, and names each piece after its part, with the subtitle's own language and labels, such as `.en.forced.srt`.
10. With *Finished Output* at *Always Wait*, this task's default, the parts wait in [Staged Files](../tasks/staged-files.md). *Accept* moves them and their subtitle files into the folder, and the original, the files named after it, and its Jellyfin `.trickplay` folder to the trash. At *Install*, that happens straight away, and at *Wait When Unsure* it happens straight away unless a cut is unsure, as [When a split is unsure](#when-a-split-is-unsure) describes. When a run that puts the parts in place straight away stops while it moves the parts into the folder, the split waits in *Staged Files*, where *Accept* puts the rest in place, as [A split that stopped partway](#a-split-that-stopped-partway) describes.

Steps 5 and 6 follow [ffmpeg-black-split](https://github.com/slhck/ffmpeg-black-split) by Werner Robitza, which {page:Settings.About} credits.

### When no break is found

A file in which the task finds no break for a cut is not split. The task monitor lists it as skipped, says near which time it found nothing, and says what you can do: "No break between the episodes was found near 11:47, so the file is not split" and "Set the cut yourself with *Choose Where to Cut*, or run the task again with *Split Evenly When No Break Is Found* on to split the file in half." Nothing is cut, and nothing waits in *Staged Files*.

- *Choose Where to Cut* on the file's row opens the file's timeline, where you set the cuts, as [Choose where to cut a skipped file](#choose-where-to-cut-a-skipped-file) describes.
- *Split Evenly When No Break Is Found*, under *Advanced* in the task's options, is off by default. With it on, the missing cut falls at its even share of the runtime, without the intro padding, which is half of the file for two episodes. The row then says "Cut at 11:47, at half of the file's length."

When the window holds a nearly black screen that the task did not take because the sound goes on through it, the row names it before what you can do, such as "The nearly black screen at 11:52 is not taken as a break, because the sound goes on through it." *Choose Where to Cut* still shows it as a place where a break may be.

In a file with three or more episodes, the task looks for each cut by itself. When it finds no break for one of them, the whole file stays as it is, and the row gives the time of the cut it did not find. With *Split Evenly When No Break Is Found* on, only the missing cut falls at its even share, and the others fall where the task found them.

The task looks for black screens and chapter marks only, and not for the two other signs, in a file that may hold fewer episodes than its name gives. That is a file that runs less than 0.6 of the runtimes Tabularr stores for its episodes added up. A nearly black screen or a scene change during a silence in such a file is most often inside one episode. When the task then finds no break, the row gives both times, such as "Tabularr looked only for black screens and chapter marks, because the file may hold fewer episodes than its name gives: it runs 23:20, while the 2 episodes in its name run 46:00 together."

### What the row says about a cut

The file's row in the task monitor says where the file was cut and at what, unless a black screen close to the expected cut is the reason. The *Staged Files* row says the same when the parts wait there.

| The cut is at | What the row says |
|---|---|
| A black screen more than half the search window from the expected cut | "Cut at 19:21, at a black screen 3:39 before the expected 23:00." |
| A chapter mark | "Cut at 12:20, at a chapter mark." |
| A chapter mark more than half the search window from the expected cut | "Cut at 7:36, at a chapter mark 1:49 before the expected 9:25." |
| A nearly black screen | "Cut at 11:19, at a nearly black screen." |
| A scene change during a silence | "Cut at 12:06, at a scene change during a silence." |
| The even share of the runtime | "Cut at 22:30, at half of the file's length." |
| The place you set it at with *Adjust Cuts* or *Choose Where to Cut* | "Cut at 22:05.4, where you set the cut." |
| The first keyframe after the place you set it at, when none lies at that tenth of a second, with *Exact Cuts* off | "Cut at 22:06.0, at the first keyframe after 22:05.4, where you set the cut." |

A cut far from where it was expected names the time it was expected at, the file's even share moved later by *Expected Intro Length*, and says whether the cut is before or after it. A file with several such cuts gets one sentence that names each, such as "Cut at 25:56 and 48:56, each at a scene change during a silence, and at 1:15:05, at a nearly black screen." A chapter mark is named too, because some files mark a chapter every few minutes rather than at each episode.

Play the part after such a cut from its start, and move a wrong cut with [Adjust Cuts](#adjust-the-cuts) while the parts wait.

The row also says what can make a cut wrong or leave it out:

- A file may hold fewer episodes than its name gives. It then runs much shorter than the runtimes Tabularr stores for its episodes, and also about as long as fewer of the series' other episodes do, such as "The file may hold only 1 episode, because it runs 23:20, while the 2 episodes in its name run 46:00 together." The series' other episodes are the files of the same series that hold one episode each, of the same season when it has at least three of them. The sentence changes no cut, so check the file before you accept its parts.
- The search for black screens failed: "The search for black screens failed, so a black screen between the episodes may have been missed. The log of this run says why."
- The search for the two other signs failed: "Tabularr looked only for black screens and chapter marks, because the search for nearly black screens and scene changes failed. The log of this run says why." When FFmpeg is older than version 4.3, which brought the filter that finds scene changes, the row says that instead and names the setting that chooses the FFmpeg.
- The keyframes near a cut could not be read: "The keyframes near a cut could not be read, so its part starts on the first keyframe after the whole second before the cut." The split goes ahead, and that part can then start up to a keyframe interval into the next episode.

With *Exact Cuts* on, the row also says how many seconds each cut re-encoded, or why the file was cut on keyframes instead:

| What happened | What the row says |
|---|---|
| Each part starts at its cut | "*Exact Cuts* re-encoded 2.2 seconds at 1:00.2." In an MP4 that hides its first frames, the row counts the seconds before its first keyframe too, as in "*Exact Cuts* re-encoded 3.5 seconds at the start of the file and 1.8 seconds at 1:08.9." A dry run says what it would re-encode. |
| The file is of a codec or a kind *Exact Cuts* does not re-encode | "Each part starts on a keyframe, because *Exact Cuts* re-encodes only H.264 and H.265 video, and the video of this file is VP9." The other reasons are interlaced video, a profile other than the common ones, Dolby Vision of a profile other than 8, HDR10+ metadata that the FFmpeg Tabularr runs cannot write, no keyframe within 15 seconds of a cut on both sides, no keyframe in the first 15 seconds of an MP4 that hides its first frames, frames that have no time of their own, as in an AVI or a WMV file and in any MPEG program stream, such as a VOB or an MPG file, a track the cut cannot take, which the row names, such as "because subtitle track 1 of this file is teletext, which *Exact Cuts* cannot cut", and an FFmpeg without the encoder or the filters the cut needs. |
| The re-encode failed, FFmpeg re-encoded other frames than the ones at the cut, or a part did not start or end with the pictures and the sound it should | "*Exact Cuts* could not re-encode the video, so each part starts on the first keyframe at or after its cut. The log of this run says why." |

Only a subtitle file whose times cannot be moved keeps the parts in *Staged Files* whatever *Finished Output* says, as [Subtitle files of the original](#subtitle-files-of-the-original) describes.

### When a split is unsure

*Wait When Unsure*, one of the three values of *Finished Output*, keeps the parts in *Staged Files* when the split is unsure of a cut, and puts them in the library straight away otherwise. A cut is unsure in these cases:

- Its black screen or chapter mark lies more than half the search window from where the cut was expected. The search window reaches *Cut Search Window* times the runtime on either side, so at the default of 0.1 a cut is unsure when it lies more than a twentieth of the runtime away, which is more than 2 minutes 15 seconds in a 45-minute file.
- It is at a nearly black screen, which can also be a dark scene.
- It is at a scene change during a silence, which can also be inside an episode.
- It is at the even share of the runtime, because the task found no break and *Split Evenly When No Break Is Found* is on.

When the parts wait for this reason, the task monitor says so in a sentence, such as "*Finished Output* is *Wait When Unsure*, and the cut at 12:06 can be inside an episode, so the parts wait in *Staged Files*." The *Staged Files* row gives only the reason, such as "The cut at 12:06 can be inside an episode.", because the page shows that the parts wait. At *Install* the parts of an unsure split go into the library straight away, and at *Always Wait*, this task's default, every split waits.

The task monitor shows a held split as "Split into 2 parts, waiting in *Staged Files*", and as "Split into 2 parts" once you accept or reject it, and the *Parts* row names each part with where it starts in the original and how long it runs, as FFmpeg reports them after the cut. The sentence that says where the file was cut follows the parts, and when the split waits because of them or of a subtitle, so does the sentence that says why.

A MOV file that holds a track in a language QuickTime's own list lacks, such as Filipino, is skipped with "A MOV file cannot hold the language code "fil". Convert this video to MKV first", in a dry run too, because its parts would lose that language. A dry run stops before the cut. It still looks for the breaks, so it takes about as long as that search. It reports "Would split into 2 parts" with the sentence that says where the file would be cut below it, or skips the file as a run would when it finds no break for a cut. It lists the subtitle files it would cut under *Subtitles cut with the parts*, and says which go to the trash whole. The task monitor and the *Staged Files* row list the other files named after the original under *Files that go to the trash with the original*.

### Multi-episode file names it reads
<!-- earlier name: multi-episode-names-it-reads -->

A file's episodes come from the library, and the library learns them two ways:

- From the file's name, when the library scan reads it. The scan reads one multi-episode form, a range such as `S01E01-E03`, which names episodes 1, 2, and 3 of season 1. The season may have up to four digits, as in `S2009E01-E02`, and small letters work too, as in `s01e01-e02`.
- From Sonarr, which matches a file to its episodes itself. A file Sonarr matches to two or more episodes holds them in the library whatever its name says.

With *Split Only Multi-Episode Filenames* on, the file's name must also name two or more episodes, in one of these forms:

| Form | Example | The episodes it names |
|---|---|---|
| A range with `E` | `Show - S01E01-E02.mkv` | Episodes 1 and 2 of season 1, and every episode between the first and the last, as in `S01E01-E03` |
| A range without `E` | `Show - S01E01-02.mkv` | Episodes 1 and 2 of season 1 |
| Episodes one after another | `Show - S01E01E02.mkv` | Episodes 1 and 2 of season 1 |
| Season by episode | `Show - 1x01-1x02.mkv` | Episodes 1 and 2 of season 1 |

The scan reads only the first of these forms by itself, so a file named in another form is split when Sonarr has matched it to its episodes. A name such as `Show - E01-E02.mkv` or `Show - Episodes One and Two.mkv` names no season, so it is not a multi-episode format. Turn *Split Only Multi-Episode Filenames* off to split a file whose name names one episode, such as `S01E01`, when Sonarr matches it to two or more. Each part's name then takes its own episode's number in place of the one the name holds.

### Subtitle files of the original

A subtitle file belongs to the video in these places:

- Beside the video, when its name starts with the video's name, such as `Show (2020) - S01E01-E02 - Pilot and Second Wind.en.srt`.
- In the video's own folder inside a `Subs` folder beside it, such as `Subs/Show (2020) - S01E01-E02 - Pilot and Second Wind/2_English.srt`, as some downloads arrive.
- When the video is the only video in its folder, beside it with another name, such as `English.srt`, or right inside the `Subs` folder, unless the name names another episode, such as `S01E03`.

Each part's piece goes where the original's subtitle was. A subtitle in a `Subs` folder goes to the part's own folder there, such as `Subs/Show (2020) - S01E01 - Pilot/2_English.srt`, and the original's own folder there is removed once its subtitles have gone to the trash with the original and it holds nothing else, and so is the `Subs` folder when nothing is left in it. A subtitle of another name beside the video gets the part's name in front of its own, such as `Show (2020) - S01E01 - Pilot.English.srt`. The task treats each one by its format:

| Format | What the task does |
|---|---|
| SubRip (`.srt`), WebVTT (`.vtt`), and Advanced SubStation Alpha (`.ass` and `.ssa`) | It cuts the file at the picture each part really starts on, and moves each cue's times so that the cue stands on the same picture in the part, where the same line of a subtitle track inside the part stands too. A cue that runs across a cut is in both parts, ending at the cut in the first and starting at the cut in the second. A part whose stretch holds no cue gets no subtitle file. The styles of an ASS file are kept in each part. |
| Blu-ray PGS (`.sup`) | It cuts the file at the same starts and moves each picture's time the same way, and keeps every picture's bytes as they are. A picture on screen at a cut is in both parts, shown from the first moment of the second. A part whose stretch holds no picture gets no subtitle file. |
| VobSub (an `.idx` with its `.sub`) | It cuts the pair the same way, so each part gets an `.idx` and a `.sub` of the pictures of its stretch, every language included, even when the `.sub` mixes the languages' pictures. A picture on screen at a cut shows from the first moment of the second part for as long as the original showed it. An `.idx` whose `.sub` is missing is treated as the next row describes. |
| MicroDVD (`.sub` with no `.idx` beside it), and any other format | It cannot move the times of the format, so it treats the file like the original video: the file goes to the trash whole with the original, and no part gets it. The split waits in *Staged Files* for a check whatever *Finished Output* says, and the row says which file goes and why. |
| A text file with none of the cue times above | It goes to the trash whole too, and the split waits for a check. |

### Subtitle tracks inside the file

A line of a subtitle track inside the file that runs across a cut is in both parts, as it is in a subtitle file beside it: it ends at the cut in the first part and starts at the cut in the second, for as long as it had left. This holds with *Exact Cuts* on and off, and with it off the line is cut where the part really starts, on its keyframe. It holds for text, for the pictures of a DVD's VobSub track, for those of a Blu-ray's PGS track, and for the DVB subtitles of a television recording. A DVB subtitle names the time it may be shown for in whole seconds, so in the second part that time is rounded up to the next second. A picture that is on the screen where a part ends is cleared there.

The captions of a Japanese recording, in the ARIB format, are copied as they are, so a caption that starts before a cut is missing from the part after it.

With *Exact Cuts* off, only a part with such a line is copied once more. When the lines cannot be written, such as on a disk with no room for that copy, the part stays as FFmpeg cut it: the line is whole in the first part and missing from the second. The log of the run says so.

### Each part on the New Subtitles page

Each part's subtitle file stands on the {page:NewSubtitles} page the way the original's row stood:

- A subtitle that waited for a check waits in each part, and one you marked as checked is checked in each part.
- An ignored subtitle stays ignored.
- A subtitle the page never listed stays off it. The subtitle tracks inside the parts follow the same rules.

*Staged Files* is where you check that the subtitles were cut right, before you accept the split.

### Undo

Until you accept the split, nothing in the library has changed. The parts wait in [Staged Files](../tasks/staged-files.md), and *Reject* moves them to [the trash](../tasks/trash.md), or deletes them when the library has no trash, and leaves the original where it is.

An NFO file, a thumbnail, or a Jellyfin `.trickplay` folder that arrives for the original while the parts wait goes to the trash with the original when you accept, because *Accept* looks for those files again. A `.trickplay` folder of any other name stays where it is. A subtitle file that arrives beside the original while the parts wait, or one that changes, belongs to no part, so *Accept* fails and says which file it is. *Reject* the parts and run the task again, and the new split cuts that subtitle with the others.

After *Accept*, the original is in the trash, and its [File History](../tasks/file-history.md) shows it was split. *Restore* puts it back at its old path and moves the parts to the trash, as it moves a joined file after a join, and a part you renamed since goes too, and so does a part Sonarr replaced since with a better release of that episode. A part you already deleted stays deleted. To keep a part as well, restore it from {page:Settings.Trash} afterwards, and the subtitle files that went to the trash with it come back with it.

*Restore* of the video also undoes the split of its subtitle files and the files named after it. Each part's subtitle files, NFO file, and thumbnail go to the trash with the part, one that Tabularr has not read yet among them, such as a subtitle downloaded for the part since the last scan, and the original's subtitle files, NFO file, thumbnail, and `.trickplay` folder come back from the trash with the video, one that was downloaded after the last scan among them. Each of them is listed on the {page:NewSubtitles} page again as it was before the split: a subtitle you marked as checked is checked again, an ignored one stays ignored, and one that waited waits again. A file whose name another file has taken since stays in the trash, and the restore's message in the task monitor names it, so you can restore it from {page:Settings.Trash} once its name is free.

### Adjust the cuts

*Adjust Cuts*, in the *Outputs* of a split's row in [Staged Files](../tasks/staged-files.md#adjust-a-tasks-output), opens a timeline of the original, so you can move, add, or remove the cuts and split the file again with them. A file's right-click menu offers the same timeline under *Edit* as *Episode Cuts*, only on a file whose split waits in *Staged Files*, where it opens *Adjust Cuts*, or that the task skipped, where it opens *Choose Where to Cut*.

The dialog opens on the cuts of the parts that wait, and picks no other place for you. The top strip shows the whole file, with each part, each cut's search window as a band along its bottom, the black screens and chapter marks found in it, and the cuts. Black screens and chapter marks show where an episode may end. Where a window held neither, the nearly black screens and scene changes during a silence found in it show as gray marks, lighter than a black screen or a chapter mark, because they show where an episode might end. Choose any of these to move the nearest cut to it. The strip below it shows half a minute around the selected cut, with the file's keyframes. On that strip a black screen or a nearly black screen wide enough for its name shows it inside its box, on one line or two, beside the cut where the cut lies inside the box, and every mark names itself in its tooltip. Under the strips a legend names each mark they draw, with a small sample of it: the yellow cut, the blue playhead, a keyframe, the green keyframe the part starts on, the purple diagonal lines over what is re-encoded, and each kind of place the run found, such as the pink chapter marks. The table of parts below gives where each part starts and how long it runs.

The *Exact Cuts* switch, at the right end of the legend's row, or below the legend in a narrow window, starts as the run that staged the parts had the option, and *Apply* runs the split with the switch as you leave it. The callout below says how the part after the selected cut starts:

| The switch | Where a part starts | What the callout says |
|---|---|---|
| On | Exactly at its cut. The cut stays where you put it. | "2.2 seconds are re-encoded, from the cut to the next keyframe, so Part 2 starts exactly at the cut." For a cut on a keyframe it says "Nothing is re-encoded, because the cut is on a keyframe, and Part 2 starts exactly there." |
| Off | On the first keyframe at or after its cut, because a copy can only start on a keyframe. The cut snaps to a keyframe: a drag to the nearest keyframe of its stretch, a choice of a black screen, a nearly black screen, a chapter mark, or a scene change, and *Move Cut Here*, to the keyframe the part would start on there, and the arrow keys from keyframe to keyframe. | "Part 2 starts on the keyframe at 21:51.51, because the split copies the video without re-encoding, so a part can only start on a keyframe." When a snap moves the cut off the place you chose, the callout first says where it went, such as "The cut moved from 21:47.67 to the keyframe at 21:51.51." When frames are lost before that keyframe, it ends with how many, such as "The parts leave out about 4 frames before that keyframe, because such a frame cannot be shown without it. *Exact Cuts* keeps such frames." |

While *Exact Cuts* re-encodes something at the selected cut, purple diagonal lines on the lower strip mark it, behind the black screens and every mark: from the cut to the next keyframe, or to the end of the strip when that keyframe is past it. The lines, and the seconds in the callout, also take in the few frames before the cut that need a frame after it, as the row of the run counts them. They move with the cut as you drag it, and the legend names them *Re-encoded* while they show.

With *Exact Cuts* on, the split still cuts the whole file on keyframes when one of its cuts has no keyframe within 15 seconds before it, or none within 15 seconds after it. The callout of every cut then says so and names that cut, such as "Each part starts on a keyframe, because no keyframe lies within 15 seconds after the cut at 22:05.4. Part 2 starts on the first keyframe after the cut.", and no purple lines show. The switch and the cut stay as you set them, and moving that cut to a place with a keyframe on both sides makes the split exact again. A cut with no keyframe between it and the end of the file, less than 15 seconds later, is still exact, and the callout says that the seconds from the cut to the end of the file are re-encoded.

A file *Exact Cuts* does not re-encode, such as one of VP9 video, one with a teletext track, or an MP4 that hides its first frames and has no keyframe in the 15 seconds after them, behaves as with the switch off, which you cannot turn on, and the callout gives the reason. While the keyframes near the cut are read, the callout says so, and when they cannot be read, it says that where the part starts is not known.

Beside the two strips, from the top of the first to the foot of the second, a small preview shows the original at the blue playhead, which both strips draw, so the yellow marker is the cut alone. It plays with the player's own controls inside the video, as every player of Tabularr does, and its seek bar and the blue playhead follow each other. The preview opens paused where the part after the selected cut starts, and goes there again each time you move the cut, so it shows the first picture of that part, also in a file whose video starts a little after its sound, as in many MP4 files. A file your browser cannot play asks first, as the player does, whether Tabularr may convert it, and the preview plays nothing until you allow it. When the picture the preview shows after you move the playhead is more than half a second from it, which a converted stream can do because it starts only at a keyframe, the line under the preview names that keyframe, such as "The preview shows the keyframe at 19:56.86, 0.8 s after the playhead." Closing the dialog stops the preview.

| To | Do |
|---|---|
| Move the selected cut | Drag its yellow marker on either strip, or choose a black screen, a chapter mark, or a keyframe. With *Exact Cuts* on, the arrow keys move it by one frame, with Shift by one second, and Page Up and Page Down by five seconds, and with it off, from keyframe to keyframe, as the marker's tooltip says |
| Look at another place | Click an empty spot on either strip, drag the blue handle below either strip, or use the seek bar inside the preview, which moves the playhead and the preview there and leaves the cut where it is. With the handle selected, the arrow keys move the playhead by one frame, with Shift by one second, and Page Up and Page Down by five seconds |
| Watch the file | The play button inside the preview plays from the playhead, and the playhead moves with it |
| See where the next part starts | *Go to Cut* puts the playhead and the preview where the part after the selected cut starts |
| Set the cut where the preview is | *Move Cut Here* moves the selected cut to the playhead, or with *Exact Cuts* off to the keyframe the part would start on there |
| Choose how the parts start | The *Exact Cuts* switch, beside the legend under the strips |
| Add a cut | *Add Cut*, at the end of the line above the stretch, puts one in the middle of the longest part, and the new part becomes the next episode |
| Remove the selected cut | *Remove Cut*, while the file has more than one cut |
| Change the episode a part becomes | Choose it under *Becomes*: the episodes the file's name and Sonarr name, and the episode after the last of them |

*Apply* runs the split again with your cuts, as [Run Again with Other Options](../tasks/staged-files.md#run-a-task-again) does, with the options of the run that staged the parts. *New parts*, beside *Apply*, says whether the new parts wait in *Staged Files*, the default, or are installed at once, and the dialog remembers your choice in this browser. The parts that wait now go to the trash only once the new parts exist, so a run that fails or is stopped leaves them as they were. *Apply* stays off while a part would be shorter than a minute, or while two parts would become the same episode, and the line beside it says why.

When the split stopped while it put its parts in place and already sent the original to the trash, the dialog opens on the original in the trash, and *Apply* puts the original back before the split runs again.

#### Choose where to cut a skipped file

A file the task did not split because it found no break shows *Choose Where to Cut* on its row in the task monitor, beside *Allow Again*. It opens the same timeline. A cut the task found stands where it found it, and a missing one stands at its even share of the runtime. Set each cut where an episode starts, and *Apply* runs the split on the file with your cuts. When a later run has split the file and its parts wait in *Staged Files*, the button opens *Adjust Cuts* on those parts instead.

## What it needs

<!-- task:needs 0dd0c39e -->

The trash has to be able to take the original, because the original goes there once the parts are in place. If it cannot after all, such as when its disk fills during the split, the original and the files named after it stay in the folder beside the parts, and the run says so. The folder needs free space for a second copy of the file, because the parts are written in full before the original leaves. With *Exact Cuts*, it also needs room for the largest part once more, because the task writes the video of each part in pieces before it joins them, or for the whole file once more when Tabularr cannot tell how large each part is, as in an MP4 that holds its video and its sound one after the other. The task checks for that room before it writes anything, and a file that would not fit is left as it is, with the space the disk has and the space the split needs on its row. With *Exact Cuts* off, a file with chapters, an MP4 with a cover, or a file with a subtitle line that runs across a cut needs room for its longest part once more while that part is copied.

Without mkvpropedit, which comes with MKVToolNix, an MKV is still split. Its parts then say Spanish where a track said Spanish (Latin America), and a track that is not enabled comes out enabled, and the log says so.

A run on a library or a folder finds its files in the library: the ones the scan linked to two or more episodes. A file the scan linked to no episode, such as one copied in since the last scan, is split only by a run that reads the disk: one that names the file, or one with *File List Source* set to *Disk*. Such a run reads the episodes from a range in the name, such as `S01E01-E02`. No connection is needed, though the episode titles a Sonarr or Plex sync stores give the parts their full titles.

The task reads only video files, and it cuts the subtitle files of each video it splits with that video, as [Subtitle files of the original](#subtitle-files-of-the-original) describes. A subtitle file whose name does not start with the video's name, in a folder of several videos, is not cut and stays where it is, because Tabularr cannot tell which video it belongs to.

## Options

<!-- task:options 0dd0c39e -->

### Split Only Multi-Episode Filenames

It is on by default. A file is split only when its file name names two or more episodes, in a form [Multi-episode file names it reads](#multi-episode-file-names-it-reads) lists, so a run over a whole library touches only the files that say they hold several episodes. Turn it off to split a file whose name names one episode, such as `S01E01`, when Sonarr has matched it to two or more episodes.

### Expected Intro Length

Many episodes open with a minute of credits, so the black screen between two episodes sits a little after the exact half. This padding moves each expected cut later by that many seconds before the search, but never by more than half the *Cut Search Window*, so a black screen at the exact half is always searched and never counts as far from the cut. On a file shorter than about ten minutes the padding is therefore smaller than you set it. Set it to 0 for a show whose episodes start without credits. A cut that *Split Evenly When No Break Is Found* makes falls at the even share of the runtime without it.

### Cut Search Window

The window is a share of the whole runtime on either side of each expected cut. At 0.1 on a 44-minute file it reaches about 4 minutes 25 seconds either way. The task looks in it for a black screen, then for a chapter mark, then for a nearly black screen during a silence, and then for a scene change during a silence. In a file with no audio track, a nearly black screen counts without a silence. A wider window finds a break in more files, but is also more likely to pick a fade inside a scene. A black screen more than half the window away from the expected cut is still used, and the file's row says how far it is from where the cut was expected.

### Split Evenly When No Break Is Found

It is off by default. It decides only what happens to a file in which the task finds no break for a cut, after it looked for all four signs. With the option off, the file is not split. With it on, the missing cut falls at its even share of the runtime, which is half of the file for two episodes, a third and two thirds for three, and so on. The episodes of one file are seldom equally long to the second, so such a cut is most often some seconds or minutes from where the next episode starts. Check the parts in *Staged Files*, and move the cut with [Adjust Cuts](#adjust-the-cuts). A cut the task found falls at the same place with the option on or off.

### Exact Cuts

It is on by default, under *Advanced*, because a person who splits a file expects each episode to start where it starts. Each part starts exactly at its cut, and only the few seconds between each cut and the next keyframe are re-encoded, because a part copied without re-encoding can only start on a keyframe. With it off, each part starts on a keyframe: the one nearest a cut the task finds, or the first one at or after a cut you set, and nothing is re-encoded.

The seconds it re-encodes take the codec, the profile, the level, the pixel format and bit depth, the colors, and the HDR10 mastering display and light levels of the video around them, at a quality a little above most releases, so they look like the frames beside them. In Dolby Vision profile 8, whose metadata lies over an HDR10, SDR, or HLG picture, each re-encoded frame keeps the Dolby Vision metadata of the frame it replaces, and each part keeps the Dolby Vision record a player reads, as measured on every frame of test files of profile 8.1, over HDR10, 8.2, over SDR, and 8.4, over HLG, in MKV and in MP4. A file of another kind is cut on keyframes, with the reason on its row, because the re-encoded seconds would lose what makes it: Dolby Vision profile 5 has no HDR10 picture beneath its metadata, so those seconds would show in the wrong colors, and profile 7 has an enhancement layer a re-encode cannot hold. In HDR10+, each re-encoded frame keeps the metadata of the frame it replaces where the FFmpeg that Tabularr runs has an x265 encoder built with HDR10+, as the one {page:Settings.Tools} installs on Windows has. The FFmpeg of many Linux systems and of Homebrew has none, and the file is then cut on keyframes, because those seconds would play as plain HDR10. Tabularr asks the encoder itself, so nothing needs to be set, and it compares the metadata of every re-encoded frame with the original's before it keeps a part. Measured on test pictures, H.264 and H.265 in MKV and MP4, 8-bit and 10-bit with HDR10, each part started on the frame at its cut, decoded with no error, and kept the sound within a thousandth of a second of the picture on both sides of the re-encoded seconds, which took under a second for each cut at 720p on six processor cores. A larger picture takes longer, which was not measured. It re-encodes H.264 and H.265 video that is not interlaced, and a file of another codec is cut on keyframes, with the reason on its row. It needs an FFmpeg with the `libx264` or `libx265` encoder of the file's codec and the `noise` and `setts` bitstream filters, as FFmpeg 7.1 has, and a file this FFmpeg cannot re-encode is cut on keyframes too.

Every part but that of an MP4, M4V, or MOV file is put together in a Matroska file, and FFmpeg does not write every kind of track into one. A file with such a track, for example teletext or Blu-ray PCM sound in a recording or a disc's M2TS file, or a data track such as the markers of a broadcaster's ad breaks, is cut on keyframes. Its row and the callout in *Adjust Cuts* name the track, and nothing is encoded before that is known. The parts keep the track.

### Black Detection

*Minimum Black Duration*, *Dark Pixel Share*, and *Dark Pixel Brightness* are passed straight to FFmpeg's black detection. Raise *Minimum Black Duration* when a quick fade inside a scene gets picked. Lower *Dark Pixel Share* when the black between episodes shows a channel logo. Raise *Dark Pixel Brightness* when the black of an old or washed-out source is really gray.

## What it skips

<!-- task:skips 0dd0c39e -->

A file the task leaves alone because of its name or its episodes was read and found unfit to split, so the task monitor lists it as unchanged. A file it leaves alone because of where its cuts would fall, two of them too close together or one it finds no break for, is listed as skipped, so a later run tries it again. A file whose trash or runtime cannot be read fails instead, with the cause.

## What overrides it

<!-- task:overrides 0dd0c39e -->

*Finished Output* starts at *Always Wait* for this task, whatever {setting:tasks.default_finished_output} says, because a cut the task found is worth a look before the original leaves the library. *Skip Processed Files* starts off too.

Some settings outside the options affect a split too:

- {setting:tools.ffmpeg_path} names the FFmpeg it runs.
- {setting:trash_dir} names where the original goes.
- {setting:library.long_names} says what happens to a part's name that is too long.
- {setting:library_read_only} says whether it may write at all.

*Run Task* also fills the options from your last run of the task in this browser.

## Pitfalls and quirks

### With Exact Cuts off, a part starts on the keyframe nearest its cut
<!-- earlier name: a-part-starts-on-the-keyframe-after-its-cut -->

With *Exact Cuts* off, the split is a stream copy, and a stream copy can only start a part on a keyframe, so a part starts on the keyframe nearest the cut the task found, before or after it, and the *Parts* row shows where that is. How far it lands from the cut depends on how often the source has a keyframe: up to 15 seconds before or after the cut, and when no keyframe lies within 15 seconds of it, on the first keyframe after it, however far that is. The row then says how far the part starts from its cut and why, as in "Part 2 starts 24 seconds after its cut, on the first keyframe after it, because no keyframe lies within 15 seconds of the cut." A dry run, which cuts nothing, says only that the part starts on the first keyframe after its cut. In the two examples below it is 0.07 seconds at a DVD encode's chapter mark, which sits on a keyframe, and 0.42 seconds before the cut in a WEB-DL with a keyframe every few seconds, where the next keyframe after the cut is 10 seconds into the next episode. The previous part runs up to the same keyframe, so nothing is lost but the few frames the next section describes: when the keyframe is before the cut, the last fraction of the episode plays at the start of the next part, and when it is after the cut, the first seconds of the next episode play at the end of the previous part. A cut you set yourself with *Adjust Cuts* starts its part on the first keyframe at or after it, and the dialog shows that keyframe.

### The frames before a keyframe with Exact Cuts off

Many H.265, H.264, and MPEG-2 videos store the few frames right before a keyframe behind it, because those frames are drawn from the pictures on both sides. After a cut on that keyframe neither part can show them: the part after the cut lacks the pictures before it, and the part before the cut lacks the keyframe. The task leaves them out, so no part starts with broken pictures. It is usually 2 to 4 frames, about a tenth of a second, and the row says how many: "The parts leave out about 4 frames before the cut at 22:05.4, because such a frame cannot be shown without the keyframe that starts the next part. *Exact Cuts* keeps such frames." With *Exact Cuts* on, the task re-encodes them into the part they belong to. A video whose frames before a keyframe are drawn from the keyframe alone keeps them, at the start of the part after the cut.

### An MP4 that hides its first frames

A program that cuts the start off an MP4 without encoding it again can only cut at a keyframe, so it keeps the frames from the keyframe before and writes a list into the file that tells a player not to show them. The split keeps them hidden. With *Exact Cuts* on, the first part starts on the first picture the file shows, and the frames from it to the first keyframe are re-encoded. With it off, the first part keeps the hidden frames and such a list of its own. Every time on the row counts from the first picture shown, as a player counts it.

### The timecode of a MOV or an MP4

A camera can write a timecode into a MOV or an MP4, the clock time or the count of its first frame, from which an editing program numbers every other frame. FFmpeg copies it into the first part of a MOV alone, and into no part of an MP4, so the task gives each other part a timecode of its own: the file's own plus the frames before the picture the part starts on, counted at the file's own rate. A timecode that leaves numbers out to keep up with the clock, as at 29.97 frames a second, goes on doing so. This holds with *Exact Cuts* on and off. With it off, each part that gets its own is copied once more for it. A file without a timecode gets none.

### Cuts less than a minute apart leave the file whole

Each cut has to fall at least a minute after the one before it. Two breaks found on the same spot, or within a minute of each other, would give a part too short to be an episode and shift every later name by one episode. So the file is skipped instead, with a reason such as "Two cuts fall 59.96 seconds apart, at 11:40.0 and 12:39.9, so a part would be shorter than a minute and the file is not split". The reason gives the gap in seconds and both times to the tenth of a second, so two cuts just under a minute apart never read as a whole minute apart. Split it by hand, or check its chapters.

### Episodes with no black screen between them

Some shows run one episode straight into the next. With no black screen in the window, the cut falls at a nearby chapter mark if there is one, and otherwise at a nearly black screen or at a scene change during a silence. Each of these can also lie inside an episode. A file with a chapter every few minutes has a chapter mark at a scene change, and a cartoon can be silent for a moment between two of its scenes. So keep *Finished Output* at *Always Wait* for such a show, and play each part from its start to check where the episode begins before you accept, or move the cut with [Adjust Cuts](#adjust-the-cuts).

When the task finds none of these, the file is not split. To cut it where the episodes really start, use [Choose Where to Cut](#choose-where-to-cut-a-skipped-file). To split it into equal parts, run the task on it again with *Split Evenly When No Break Is Found* on. Such a cut is unsure, so its parts wait in *Staged Files* unless *Finished Output* is *Install*.

### A file with no sound

A file with no audio track has no silence the task can hear, so in it a nearly black screen counts as a break without a silence, and the task finds only a black screen, a chapter mark, or a nearly black screen in it. When it finds none of these, the file is not split, and its row says that no break was found.

### Titles come from the file name when none is stored

A file whose episodes have no stored title, such as in a library no connected app or metadata provider gives episode titles for, takes the titles from its name. The task splits the titles in the name at each " + ", which Sonarr and Tabularr write between them. A name without one is split at each " and ", and when there are more pieces than episodes, the extra pieces go to the first title. So a second title that contains "and" is cut apart, and so is a title that contains " + ":

| Source | Part 1 title | Part 2 title |
|---|---|---|
| `Barnyard Pup (2023) - S01E11-E12 - [DSNP][WEBDL-1080p][EAC3 5.1][x265] - Adventures in Mud Racing and Dogs and Boots -TEAM.mkv` | Adventures in Mud Racing and Dogs | Boots |

When Sonarr or {setting:library.long_names} shortened the list of titles with `...`, the last parts get only their episode number. Rename them after *Accept*, or let Sonarr rename them.

### A trailing part of the name goes on every part

A name such as `Show (2017) - S01E01-E02 - First and Second - Extended.mkv` ends in a part that names a version of the whole file, so each part keeps it: `Show (2017) - S01E01 - First - Extended.mkv` and `Show (2017) - S01E02 - Second - Extended.mkv`. That keeps the parts of two versions of one double episode apart, so the second split does not stop on a name the first one took. When the scan stored the last title, the part after it is the trailing part, whatever it says. When no title is stored, the task knows a trailing part by the words a version uses, such as Extended, Director's Cut, Theatrical, Uncut, Unrated, Remastered, or IMAX, so a last title with a dash in it stays whole.

### A split that stopped partway

When the parts go into the library straight away, the split records itself in *Staged Files* before it moves anything, and takes the row away once every part is in the folder and the original in the trash. A split that runs again for a split already waiting there, such as *Adjust Cuts* with *Install at Once*, records nothing, because the waiting split keeps its row until the new parts are in place, so a new split that fails leaves it as it was. A run that stops in between, because Tabularr was stopped or the computer went off, leaves the row, which says that the run stopped while it put the output in place. The row then offers two ways on:

- *Accept* finishes the split. It puts the rest in place and sends the original to the trash. When the run had already sent the original to the trash, *Accept* sends the files that were still beside the parts, such as the NFO file, after it, leaves the original in the trash, and lists the original in its [File History](../tasks/file-history.md) as a file in the trash, so *Restore* can still bring it back.
- *Reject* undoes it. It puts the folder back as it was before the split: it takes the parts already in the folder back out, removes each part's folder in the `Subs` folder that is left empty, brings the original and the files named after it back from the trash if the run had moved them there, and then moves every part to the trash, or deletes the parts when the library has no trash. The original, its subtitle files, its NFO file, and its pictures come back with the modified times they had before the split, also from a trash on another disk. When the run was stopped while it copied a file to a trash on another disk, *Reject* also removes the unfinished copy it left there. When a part in the folder is no longer the file the split made, because something else put a file under that part's name, *Reject* moves nothing, keeps the row, and names the parts, so you can move that file away and reject again.

A run of the task over the same file skips it while the row waits. While the run that recorded the row is still working, the row is marked *Installing*, and neither *Accept* nor *Reject* touches it.

### A file that changes while it is split stays as it is

Another app can put another file in the original's place while the task cuts it, such as Sonarr with a better release. The parts then hold the old file, or cannot be written because the new file is shorter, so the task deletes them, leaves the new file where it is, and marks the file failed with "The file changed while it was split, so it was left as it is. Run the task again to split it." When the file changes later, while the parts wait in *Staged Files*, *Accept* installs nothing and says that the original changed.

### A part whose name is taken stops the Accept

*Accept* installs the parts only when every part's name is free. When a file already has one of the names, such as a single episode downloaded beside the double one, *Accept* installs nothing, the original stays, and the row says which name is taken. Move or delete that file, then accept again.

### Black between scenes can win

In a show that fades to black within its episodes, such a fade can be picked as the cut when it lies nearer the expected cut than the real gap between episodes. Narrow *Cut Search Window*, raise *Minimum Black Duration*, or check the parts in *Staged Files* before you accept them.

### A chapter over a cut is in both parts

Each part has the chapters of its own stretch, with their titles, timed from the part's start. A chapter that spans a cut appears in both the part before and the part after. A sliver of a chapter shorter than half a second at a cut is left out.

### What a stream copy cannot carry

FFmpeg keeps a Matroska track's language as three letters, so `pt-BR` becomes `por` in the parts. AVI, TS, and WMV files hold no chapters, and a WMV file's cover is not written. The statistics mkvmerge measured over the whole file, such as its bit rate and frame count, are removed, because they are not true for a part.

## Examples

Both are runs with the task's defaults and *Exact Cuts* off, as the last line of the first block of each says, so each later part starts on a keyframe. The first file has no black screen between its episodes but has chapter marks, so its row says the cut is at a chapter mark. The second has a black screen between its episodes. The Keyframes line lists the keyframes near each cut, and each later part starts on the one nearest its cut. With *Exact Cuts* on, each later part would start at the cut itself, 12:20.14 and 11:47.16.

A two-episode anime file from a DVD. The cut is expected 30 seconds after the halfway point, at 12:47, and there is no black screen in the window. There are two chapter marks, at 12:10 and 12:20, and the cut takes 12:20, the nearer one. That is where episode 14's title card opens, and FFmpeg's part starts 0.07 seconds after it. The scan stored both titles, and each part gets its own absolute number.

```text title="Before"
File:          Ho Ri Kazane Nyo! (2003) - S01E13-E14 - 013-014 - [CMv2][SDTV][8bit][x265][AAC 2.0][JA] - Midorigawa no Asagohan da yo and Asagohan no Kayou Time da yo -TEAM.mkv
Runtime:       24:35.88
Black screens: none
Chapters:      0:00, 1:30.19, 12:10.13, 12:20.14, 22:45.17, 24:15.28
Keyframes:     12:20.073
Stored titles: Midorigawa no Asagohan da yo; Asagohan no Kayou Time da yo
Options:       Exact Cuts off
```

```text title="After"
Ho Ri Kazane Nyo! (2003) - S01E13 - 013 - [CMv2][SDTV][8bit][x265][AAC 2.0][JA] - Midorigawa no Asagohan da yo -TEAM.mkv    Starts at 00:00:00, 00:12:20 long
Ho Ri Kazane Nyo! (2003) - S01E14 - 014 - [CMv2][SDTV][8bit][x265][AAC 2.0][JA] - Asagohan no Kayou Time da yo -TEAM.mkv    Starts at 00:12:20, 00:12:15 long
Note: Cut at 12:20, at a chapter mark.
```

A two-episode, 21-minute WEB-DL with no chapters. The cut is expected at 11:12, and the window around it holds four black screens. The one at 11:46.75 to 11:47.58, where the first episode fades to black, has the middle nearest the expected cut, so the cut is at 11:47.16. The keyframe nearest it is at 11:46.748, 0.42 seconds before it inside the black screen, and the second part starts there. The next keyframe after the cut is at 11:57.175, ten seconds into the second episode. The parts wait in *Staged Files* because *Finished Output* is *Always Wait*, and they ask for no look.

```text title="Before"
File:          Camp Snoopy (2024) - S02E07-E08 - [ATVP][WEBDL-1080p][EAC3 Atmos 5.1][x265] - The King of the Sandcastle and A New Camp Record -playWEB.mkv
Runtime:       21:25.47
Black screens: 9:32.03 to 9:32.86, 11:46.75 to 11:47.58, 12:35.00 to 12:36.09, 12:39.09 to 12:39.17
Chapters:      none
Keyframes:     11:40.825, 11:46.748, 11:57.175
Stored titles: The King of the Sandcastle; A New Camp Record
Options:       Exact Cuts off
```

```text title="After"
Camp Snoopy (2024) - S02E07 - [ATVP][WEBDL-1080p][EAC3 Atmos 5.1][x265] - The King of the Sandcastle -playWEB.mkv    Starts at 00:00:00, 00:11:46 long
Camp Snoopy (2024) - S02E08 - [ATVP][WEBDL-1080p][EAC3 Atmos 5.1][x265] - A New Camp Record -playWEB.mkv             Starts at 00:11:46, 00:09:38 long
```
