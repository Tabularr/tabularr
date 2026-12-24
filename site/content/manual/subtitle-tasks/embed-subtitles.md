---
title: Embed Subtitles
description: Embed Subtitles puts the subtitle files beside an MKV, MP4, or M4V inside it as tracks, each with the language, forced, and SDH flags its name carries, so the subtitles travel with the video.
order: 12
covers:
  - task:22da6dcb
  - src/Tasks/User/Subtitles/EmbedSubtitles.php
  - src/MediaProcessing/Subtitles/Embedding
help:
  - task:22da6dcb
---

## When to use it

Reach for it when you want a video and its subtitles in one file: to copy it to a device, to keep a downloaded subtitle from getting lost, or because a player reads embedded tracks and not the files beside a video. It adds each subtitle file beside the video as a track, and moves the files to the trash once they are inside. {task:df956d14} does the opposite.

## What it does

A subtitle file beside a video belongs to it only by name. Copying the video alone, or renaming it, leaves the subtitle behind, and some players and devices never look beside the video at all. An embedded track goes wherever the video goes.

The task reads each file's language and type from its name, as `Show - S01E01.en.forced.srt` reads as English and forced, and gives the track the same language and flags. A track titled by its language, such as "English (Forced)", lets a player's menu tell the tracks apart.

## How it works

<!-- task:summary 22da6dcb -->

A run you start on a library or a folder looks in the library database for its files, so a file copied in since the last scan is found only by a run that reads the disk: one that names the file, one that a trigger or an API call starts, or one with *File List Source* set to *Disk*. A folder outside every library, and a library whose first scan has not finished, is read from the disk.

1. It takes each MKV, MP4, and M4V of the run. Another container is skipped unless *Convert Video to MKV* is on.
2. It finds the subtitle files beside the video that share its name and have an extension of *Subtitle Formats to Embed*. A VobSub `.idx` is embedded with its `.sub`, and one that holds several languages adds [a track for each](#a-vobsub-file-with-several-languages).
3. A file whose name carries no language takes one from *Missing Subtitle Language*: none, the language its text reads as, or the one language you set. A VobSub file names its languages inside, and goes by those when its name carries none. The task keeps the files in a language of *Subtitle Languages to Embed*, or every file when that is blank.
4. With *Keep Embedded Subtitle Files* and *Keep Existing Subtitle Tracks* on, it leaves out a text file an MKV already carries: a track of the same format, language, and forced flag with as many lines. It leaves out a VobSub language the same way, by its number of pictures. A video that carries all of them is left with "The video already carries every subtitle this run would embed". When it carries some and the others cannot be embedded, such as a VobSub index whose `.sub` is missing, the result counts the files and the reasons, such as "2 subtitle files beside the video were not embedded, for 2 different reasons", and a line for each reason names its files.
5. It converts each text file to UTF-8 for the embed when it is in another encoding, and with *Clean New Subtitle Tracks* on cleans it on the way, as {task:4b48ea81} cleans a file. The files beside the video stay as they are.
6. It writes a new video with mkvmerge, or with FFmpeg for an MP4 that keeps its container. With *Keep Existing Subtitle Tracks* on, the video keeps its tracks and gains the new ones. With it off, the new tracks replace every subtitle track the video held. A video that cannot be read whole, as from a failing disk, stays as it was.
7. Unless *Finished Output* is *Always Wait*, the new video takes the original's place, and the original goes to the trash. With *Keep Embedded Subtitle Files* off, its default, each embedded file goes there too.

The task monitor's line says "Embedded 2 subtitles", with an *Embedded* tag for each, such as "English (Forced), SRT", and a line for each file whose language came from *Missing Subtitle Language*.

### Undo

With *Finished Output* at *Always Wait*, the new video waits in [Staged Files](/manual/tasks/staged-files), and the original video and its subtitle files stay in place and in use. *Accept* installs the new video, and with *Keep Embedded Subtitle Files* off it moves each embedded file to the trash. A subtitle file that changed while the video waited stays beside it, because the new video does not hold the change, and the result names it. *Reject* moves the new video to the trash, and the folder stays as it was.

Unless *Finished Output* is *Always Wait*, the original video moves to [the trash](/manual/tasks/trash), and so does each embedded subtitle file with *Keep Embedded Subtitle Files* off. [File History](/manual/tasks/file-history) records the new video as the next version and each file as moved to the trash. *Restore* there, or *Restore Original* in the run's task monitor, puts the original video back while the trash keeps it. The embedded subtitle files wait in the trash for as long as it keeps them, and restoring each from there puts it back beside the video.

## What it needs

<!-- task:needs 22da6dcb -->

It needs mkvmerge for an MKV and for *Convert Video to MKV*, and FFmpeg for an MP4 or an M4V that keeps its container. {page:Settings.Tools} shows where Tabularr finds each tool. *Detect from Text* reads the subtitle's text, so it works for SRT, ASS, SSA, and VTT files, and leaves an image subtitle undetermined, except a VobSub file, which names its own languages.

## Options

<!-- task:options 22da6dcb -->

### Subtitle Languages to Embed and Missing Subtitle Language

A file's language comes from its name first, and the language of a VobSub file whose name carries none comes from the file. *Missing Subtitle Language* decides for any other file whose name carries none:

- *Undetermined* embeds it with no language.
- *Detect from Text* reads its text and embeds it as the language found, or as undetermined when the text is short or unclear.
- *Set Language* gives it the one language of *Language to Set*. A VobSub file with one language gets it too.

*Subtitle Languages to Embed* then keeps the files in its languages, after *Missing Subtitle Language* has decided.

### Subtitle Formats to Embed

SRT, ASS, and PGS by default. Blank embeds every format mkvmerge reads: SRT, ASS, SSA, VTT, PGS, VobSub, and USF. An extension group such as `@subtitle` stands for its extensions, and one mkvmerge cannot read is left out. An MP4 or an M4V that keeps its container takes text formats only.

### Keep Existing Subtitle Tracks

The option is on by default. When it is on, the video keeps every subtitle track it had and the new tracks follow them. When it is off, the new tracks replace them all, which suits a video whose embedded subtitles are wrong.

### Convert Video to MKV

When the option is off, an MP4 stays an MP4 and an AVI or other container is skipped. When it is on, each video of the run becomes an MKV, which takes every subtitle format.

From *Edit Subtitles*, *Embed into the Video* asks before it converts, and then converts [only the videos that need it](../media-table/edit-subtitles.md#a-video-that-becomes-an-mkv).

## What it skips

<!-- task:skips 22da6dcb -->

A video skipped with a reason keeps every track as it was, and so do the files beside it.

A video whose folder Tabularr may not list fails with "Could not look for subtitle files beside the video" and the system's reason, such as "Permission denied", and the run goes on with the next video. Give the account Tabularr runs as read access to the folder, then run the task again.

## What overrides it

<!-- task:overrides 22da6dcb -->

*Skip Processed Files* starts off, so a video that gains a new subtitle file since the last run embeds it. A run from *Edit Subtitles* names the files to embed and their languages, which replace the search beside the video, *Subtitle Languages to Embed*, and *Subtitle Formats to Embed*.

## Pitfalls and quirks

### A second run knows an MKV's files only

With *Keep Embedded Subtitle Files* on, the files stay beside the video. A second run over an MKV compares each text file with the tracks the media information lists, and leaves out the ones the video carries. A VobSub file is compared by its pictures. An MP4's timed text and a PGS file carry no count to compare, so a second run over an MP4, or with a PGS file, embeds them again. Leave *Keep Embedded Subtitle Files* off for those, so each file is in the video once.

A schedule and a trigger therefore cannot run the task with *Keep Embedded Subtitle Files* on, unless *Keep Existing Subtitle Tracks* and *Convert Video to MKV* are on too, so that every video ends as an MKV whose tracks the next run checks. Bazarr calls a trigger once for each subtitle it saves beside a video, so each call would embed the subtitles beside an MP4 again, and the video would hold the same subtitle more than once. [A trigger whose preset would change the video again at each call](/manual/settings/triggers#a-trigger-whose-preset-would-change-the-video-again-at-each-call) says what happens to a trigger saved with it.

A file cleaned on the way in, with *Clean New Subtitle Tracks* on, may lose lines, and then reads as a different file on the next run. Turn *Keep Existing Subtitle Tracks* off for that run, so the new tracks replace the old ones.

### A VobSub file with several languages

A VobSub `.idx` from a DVD often holds several languages. Each becomes a track of its own, with its own language and title, and *Subtitle Languages to Embed* picks among them one by one. A language in the file's name, as in `Show - S01E01.en.idx`, is not used for such a file, because the name has room for one language only, while a label such as `.forced` or `.sdh` goes to every track of the file.

When *Subtitle Languages to Embed* leaves out one of the languages, the `.idx` and its `.sub` stay beside the video, even with *Keep Embedded Subtitle Files* off, because they hold the language that is not in the video. The run names it: "Left out of Show - S01E01.en.idx: French. The file stays beside the video, because it holds that language." A later run that takes French adds that track alone, and then moves both files to the trash.

### A language must be in the name

With *Subtitle Languages to Embed* set and *Missing Subtitle Language* at *Undetermined*, a file named `Show - S01E01.srt` has no language and is not embedded. The video is left with a reason that gives a name that would match, such as `Show - S01E01.en.srt`.

### A language the file cannot hold

An MP4 holds a track's language as three letters, so `Show - S01E01.pt-BR.srt` becomes a Portuguese track there, and an MKV keeps the region. A tag that names no language, such as the `xx` of `Show - S01E01.xx.srt`, gives a track with no language. In an MKV, a tag mkvmerge does not know, such as `en-full`, is written as the part of it that it knows, English here.

### An MP4 takes text subtitles only

An MP4 or an M4V that keeps its container cannot hold PGS or VobSub, so those files stay beside it. Turn *Convert Video to MKV* on to embed them.

### A conversion that would lose a track changes nothing

mkvmerge cannot read a few kinds of track, such as the QuickTime text subtitles of some MOV files. With *Convert Video to MKV* on, a video whose MKV would hold fewer tracks than it had fails with "The MKV would hold fewer tracks than the video, so nothing was changed", and the video and its subtitle files stay as they were. This holds for every run of the task, whether you start it or a schedule does. Run {task:4c0462e8} on the video instead. Its MKV without that track waits in *Staged Files*, and once you accept it, the subtitles can be embedded into it.

The same holds for an MP4, M4V, or MOV whose MKV would not hold the whole video, as step 5 of [Convert to MKV](/manual/convert-tasks/convert-to-mkv#how-it-works) describes. The video's row then says how many frames are missing. An H.265 MP4 can also hold frames before its first keyframe, which no player can show. The MKV leaves those out, and the row says how many.

### The whole video is written again

Embedding means writing the whole video: the task needs room for a second copy while it works, and the original then takes the same room in the trash.

## Examples

### A video with three subtitle files
<!-- earlier name: a-video-with-two-subtitle-files -->

`Show - S01E01.mkv` has these files beside it:

| File | Embedded as |
|---|---|
| `Show - S01E01.en.srt` | English, titled "English" |
| `Show - S01E01.en.forced.srt` | English, forced, titled "English (Forced)" |
| `Show - S01E01.fr.ass` | French, titled "French" |

With the defaults, all three are embedded after the video's own tracks, and the three files move to the trash. The task orders the SRT files first among the new tracks, so the French ASS track comes last. The task monitor's line says "Embedded 3 subtitles".

### An MP4 with a PGS file

`Movie (2020).mp4` has `Movie (2020).en.sup` beside it. With the defaults, the MP4 takes text subtitles only, so the video is skipped with "An MP4 takes text subtitles only. Turn on Convert Video to MKV to embed image subtitles".
