---
title: Upload Subtitles
description: Upload Subtitles places the subtitle files you upload in the Upload step of Edit Subtitles beside the videos you matched them to, under the names you chose, and can convert ASS and VTT files to SRT on the way.
order: 19
covers:
  - task:8dd9d4f9
  - src/Tasks/User/Subtitles/UploadSubtitles.php
help:
  - task:8dd9d4f9
---

## When to use it

*Edit Subtitles* runs this task when you apply its *Upload* step. There you:

1. Drop subtitle files from your computer.
2. Match each one to a video.
3. Choose its name.

The task then puts each file beside its video. It never appears in *Run Task*, because it needs the files you uploaded.

## What it does

A subtitle you found yourself, or fixed in another program, needs to sit beside its video under the video's name before a player or a media server finds it. Copying it there by hand means finding the folder and typing the name exactly. The *Upload* step matches each file to a video and builds the name from the language and type you pick, and this task writes the file in place.

## How it works

<!-- task:summary 8dd9d4f9 -->

1. It takes the files the *Upload* step lists, each with:
   - its video
   - its new name
   - whether to convert it to SRT
   - what to do when another file already has that name
2. It checks that each received file is complete and the same file the step reviewed, and that its video is still at its path, in a library, and writable.
3. When a file holds the new name, the choice decides:
   - *Skip* leaves it and discards the upload.
   - *Keep Both* adds the first free number before the language.
   - *Replace* moves the existing file to the trash.

   A file a [safety policy](/manual/settings/title-tags#safety-policies) protects is never replaced.
4. It converts an ASS, SSA, or VTT file to SRT when the step said so, as {task:a5f62764} converts a file.
5. It places the file beside the video and adds it to the library, then tells the media manager and the media servers about the new files when the step's options say so.

The task monitor lists each placed file as "Uploaded", with "Replaced the file that was there" or "Kept both" when a name was taken. A file it does not place has a row under the name it would have taken, with the reason and the uploaded file's name.

### Undo

The task never holds its output in *Staged Files*. Deleting a placed file undoes its upload, since nothing else changed. A file that *Replace* moved aside waits in [the trash](/manual/tasks/trash) for as long as it keeps it, and *Restore* on its version in [File History](/manual/tasks/file-history) puts it back.

## What it needs

<!-- task:needs 8dd9d4f9 -->

It needs no outside tool. It needs a plan from the *Upload* step of *Edit Subtitles*, and the files that step received, so it runs only from there.

## Options

<!-- task:options 8dd9d4f9 -->

The task takes no options of its own, because the *Upload* step decides every name and conversion. The file use check is off, because the received files arrive complete before the task runs.

## What it skips

<!-- task:skips 8dd9d4f9 -->

A skipped file's row carries the name it would have taken, with the uploaded file's name under it. A file that changed between the *Upload* step and the run fails instead, with the reason on its row: "The received file changed after the review", "The video moved or changed after the upload matched it", or "The video's folder is outside every library or read-only".

## What overrides it

<!-- task:overrides 8dd9d4f9 -->

The options every other task shares are hidden, because the *Upload* step sets them. A new name past the limit of {setting:library.long_names} is refused rather than cut, since a cut name would no longer pair with its video.

## Pitfalls and quirks

### A video that moved stops its upload

The step matches a file to a video at a path. A video that Sonarr upgraded or a task renamed between the step and the run is not at that path, and the file fails with "The video moved or changed after the upload matched it". Upload it again against the video's new name.

## Examples

### Two files for one episode

In the *Upload* step, `english.srt` and `english-sdh.ass` are matched to `Show - S01E01.mkv`, the second set to SDH and converted to SRT:

| Uploaded | Placed as |
|---|---|
| `english.srt` | `Show - S01E01.en.srt` |
| `english-sdh.ass` | `Show - S01E01.en.sdh.srt`, converted |

The task monitor lists both, `Show - S01E01.en.srt` and `Show - S01E01.en.sdh.srt`, each "Uploaded".

### A name that is taken

`Show - S01E01.en.srt` already sits beside the video, and the *Upload* step's choice for a taken name is *Skip*. The upload of `english.srt` is discarded, and the task monitor's row `Show - S01E01.en.srt` says "A file named Show - S01E01.en.srt exists", with "Uploaded file: english.srt" under it. The file beside the video is unchanged.
