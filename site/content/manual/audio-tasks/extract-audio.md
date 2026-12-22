---
title: Extract Audio
description: Extract Audio copies audio tracks out of video files into audio files of their own, one per track, and leaves the videos as they are.
order: 8
covers:
  - task:180b9ff0
  - src/Tasks/User/Audio/ExtractAudio.php
  - src/Tasks/Extraction
  - src/MediaProcessing/Extraction
help:
  - task:180b9ff0
---

## When to use it

Reach for it when you want a film's soundtrack, a commentary, or a dub as a file of its own:

- to play on a music player
- to keep before you remove the track
- to work on in another program

The video itself is never changed.

## What it does

An audio track lives inside its video, and a player that plays audio files cannot reach it. The task copies each chosen track into a Matroska audio file, `.mka`, with no encoding, so the copy sounds exactly like the track.

{task:f3dfaf96} does the same for the picture, and shares the placement rules below.

## How it works

<!-- task:summary 180b9ff0 -->

1. Before the first file, it checks *Destination Folder*. A folder must exist, be writable, and lie outside every library, or the run does not start.
2. It reads the file's audio tracks from the MediaInfo a library scan stored, so the file must have been scanned.
3. It chooses tracks with the options: their languages, codecs, roles, and positions, and commentary and audio description only with *Extract Commentary Tracks* on.
4. It reads the file's tracks again with mkvmerge and checks they are the ones the scan stored. A file changed since its scan is skipped until you scan it again.
5. It names each output after the video, with the track's language code and `.mka`, such as `Movie (2010).en.mka`. When two tracks share a language, each name takes its track number too, such as `Movie (2010).track2.en.mka`.
6. If a file with that name already exists, the task leaves it alone and skips the track, unless *Replace Existing Output Files* is on. Then the old file goes to the trash, wherever it sits. Outside every library and work folder, the trash is the trash folder set in {page:Settings.Trash}, or a hidden `.trash` folder in the folder that held the file. The task monitor lists it under *Replaced*.
7. mkvmerge copies each track into a temp file, and the task checks that the copy holds the track it asked for. A video that cannot be read to the end, such as one on a failing disk, fails and leaves no file behind. Last, it checks that the video did not change during the copy, and moves each copy to its name.

The task monitor reports "Extracted 2 audio tracks", with each new file under *Outputs* and each name left alone under *Kept*, then one line per audio track saying why it was or was not chosen.

### Where the files go

| *Destination Folder* | *Hide Output Files* | The files go | The library |
|---|---|---|---|
| Blank | Off, the default | Beside the video | Lists them with the video's title |
| Blank | On | Beside the video, named with a leading dot | Leaves them out while {setting:skip_hidden} is on |
| A folder | On or off | In that folder, with a dot when the option is on | Lists them only when the folder is a work folder |

### Undo

The task never changes the video, so there is nothing to put back there, and it holds nothing in [Staged Files](/manual/tasks/staged-files). The audio files are new. A file it replaced under *Replace Existing Output Files* is in [the trash](/manual/tasks/trash), and *Restore* in {page:Settings.Trash} puts it back. To take a run back, delete the audio files it lists under *Outputs*. A file the library lists has a [File History](/manual/tasks/file-history) of its own, starting at the extraction.

## What it needs

<!-- task:needs 180b9ff0 -->

The file needs a library scan first, because the tracks are chosen from the MediaInfo the scan stored.

## Options

<!-- task:options 180b9ff0 -->

### Choosing tracks

Every audio track is chosen unless an option rules it out. *Track Languages to Extract* keeps only the tracks in the languages it lists, English by default, as `en` and `enm`, so a run extracts one language rather than every language a video holds, and a cleared field extracts every language. *Audio Codecs to Extract* keeps only the codecs it lists, and a codec picked from the list covers its family. *Required Track Roles*, *Excluded Track Roles*, and *Required Track Positions* narrow the choice as they do for every track task. Commentary and audio description stay out until *Extract Commentary Tracks* is on.

### Hide Output Files

The option is off by default, which gives the audio files plain names, so the {page:MediaTable} lists them and a later task can work on them. When it is on, each name starts with a dot. Linux and macOS hide such a file, media servers leave it out, and so do the {page:MediaTable} and every scan while {setting:skip_hidden} is on. Turn it on when you want the audio files kept out of sight beside a video that already holds the same sound.

## What it skips

<!-- task:skips 180b9ff0 -->

A file whose audio tracks the options all rule out is not skipped. It reads "No audio tracks match the extraction filters", with a line for each track saying which option ruled it out.

## What overrides it

<!-- task:overrides 180b9ff0 -->

An existing file with an output's name is replaced only with *Replace Existing Output Files* on. If that file cannot go to the trash, the video fails before anything is extracted, and the video is skipped when a [safety policy](/manual/settings/title-tags#safety-policies) protects the file its output would replace.

## Pitfalls and quirks

### Two videos of one name share an output name

With *Destination Folder* set, every output lands in one folder, so two videos named alike in different folders want the same audio file name. The first one in the run takes it, and the second reads "Name taken by another file in this run".

### A file can wait for its Detailed MediaInfo

*Audio Codecs to Extract* reads a track's codec, and while *Extract Commentary Tracks* is off, which it is unless you turn it on, the task reads each track's commentary and audio description mark. A library scan that finds more than 100 new files reads them with a fast MediaInfo read, which can give DTS for a DTS-HD Master Audio track and leave out the mark of a Dolby Digital track, so this task leaves out a file whose stored values a detailed read could change until {task:344efb6d} has read it, and a run that a trigger started reads such a file in detail itself. A file with only AAC, Opus, or FLAC audio never waits. The page of {task:344efb6d} has the whole rule and the button that reads the files left out and runs the task again.

### The language in the name comes from the track's tag

A track tagged `und`, or with a tag that is not a language code, is named `.und.mka`. Fix the tag with {task:c89a360c} first when the names matter.

## Examples

A film with two English tracks and one French, with *Track Languages to Extract* set to `en` and the other options at their defaults.

```text title="Before"
Movie (2010).mkv
Track 1  Audio  English  AC-3  6 channels
Track 2  Audio  English  AC-3  2 channels  Commentary
Track 3  Audio  French   AC-3  6 channels
```

```text title="After"
Extracted 1 audio track
Outputs: Track 1 (English, AC-3, L R C LFE Ls Rs)

Tabularr picked audio 1 (English, AC3), because its language, English, is in Track Languages to Extract.
Tabularr did not pick audio 2 (English, AC3), because it is a commentary track, and Extract Commentary Tracks is off.
Tabularr did not pick audio 3 (French, AC3), because its language, French, is not in Track Languages to Extract.

Movie (2010).en.mka
```
