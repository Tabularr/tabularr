---
title: Embed Cover Art in Music Files
description: Embed Cover Art in Music Files writes each album's cover into every one of its music files, at the size you choose, so players and devices that read no image beside the music still show the cover.
order: 21
covers:
  - task:67054a09
  - src/Tasks/User/Metadata/EmbedCoverArtInMusicFiles.php
  - src/Tasks/User/Metadata/AbstractMusicTagTask.php
  - src/MediaProcessing/MusicTags
help:
  - task:67054a09
---

## When to use it

Use it when a phone, a car stereo, a portable player, or an app shows a blank square for your albums, because it reads the cover only from inside the music file and not from the `cover.jpg` beside it.

## What it does

A music file can carry its album's cover inside its tags, so the cover goes wherever the file goes. Media servers such as Plex and Jellyfin read a `cover.jpg` in the album folder, but many players, and every copy of a song you take somewhere else, only see the cover inside the file.

The task takes the album's cover and writes it into each music file of the album as its front cover:

| Album folder before | After |
|---|---|
| `cover.jpg`, `01 - Track 1.flac` with no cover | `cover.jpg`, `01 - Track 1.flac` with the cover inside it |

## How it works

<!-- task:summary 67054a09 -->

1. It works one album at a time, and looks for the album's cover once.
2. It reads the tags of each file. With *Existing Covers* at *Skip*, a file that already holds a cover is passed over.
3. It takes the cover from *Cover Source*. *Folder Image First* reads the album folder as it is now for `cover.jpg`, `cover.jpeg`, `cover.png`, `folder.jpg`, `folder.jpeg`, or `folder.png`, and then the folder of the file, which on an album of several discs may hold its own. With no image there, it asks the artwork sources as {task:bb911f39} does, the media managers and media servers in the order of {setting:metadata.source_precedence} and then the metadata providers, and last it takes the cover already embedded in another file of the album.
4. A cover larger than *Largest Cover Size* is scaled down with FFmpeg to that many pixels on its longer side and saved as a JPEG. A cover in a format other than JPEG or PNG, such as WebP, is saved as a JPEG too, because most players show only those two. A PNG with transparent parts stays a PNG.
5. It writes a copy of the file with the cover in the place each format keeps one: a picture block in FLAC, a picture comment in Ogg and Opus, an `APIC` frame in MP3, WAV, and AIFF, the `covr` item in M4A, a `Cover Art (Front)` item in WavPack, Monkey's Audio, Musepack, and TAK, and a `WM/Picture` attribute in WMA. The audio is copied byte for byte, and every other tag stays as it was.
6. It reads the copy back to check the cover is there, and the copy takes the file's place.

### Undo

With *Finished Output* at *Always Wait*, each file waits in [Staged Files](/manual/tasks/staged-files) until you accept or reject it. Once a file with its cover takes the original's place, the original is in [the trash](/manual/tasks/trash) under the run, and [File History](/manual/tasks/file-history) lists the change, so you can put the original back from either.

## What it needs

<!-- task:needs 67054a09 -->

An image in the album folder needs no connection. A cover from the artwork sources needs Lidarr, a media server, or a metadata provider that holds the album.

## Options

<!-- task:options 67054a09 -->

### Largest Cover Size

Every file of an album holds its own copy of the cover, so a 3 MB cover on a 20-song album adds 60 MB. A cover of 1000 pixels, the default, is sharp on any screen a player has and adds about 150 KB to each file. Some older car stereos and portable players show no cover larger than 500 or 600 pixels, so choose a smaller size for those. 0 embeds the cover as it is.

### Existing Covers

A cover is the front cover, or a picture of no stated kind, which many taggers write for the cover. *Replace* takes out those pictures and writes the new cover, and leaves the others, such as a back cover or a booklet page. An M4A file gives its pictures no kind, so *Replace* takes out every picture in it.

## What it skips

<!-- task:skips 67054a09 -->

A song outside a music library, such as a series' theme song, belongs to no album, so it is passed over.

## What overrides it

<!-- task:overrides 67054a09 -->

*Skip Processed Files* is off, because the tags in each file say whether it has a cover, and *Existing Covers* decides what happens to it.

With *Finished Output* at *Wait When Unsure*, a file waits in *Staged Files* when *Replace* would put a smaller cover in place of a larger one and *Largest Cover Size* did not make it smaller, because the cover the file had may be the better one. The reason shows on the *Staged Files* page.

## Pitfalls and quirks

### The cover comes from the first source that has one

*Folder Image First* takes the `cover.jpg` you put in the folder over the one Lidarr would give, so the cover you chose wins. When the folder holds no image and a source that may hold the cover, such as Lidarr, does not answer, no file is written, because a cover from a lower source would be written in its place. Run the task again once the source answers.

### A guessed match writes no cover

When the only match of the album is one a metadata provider found by searching its name, the task writes no cover from the artwork sources until you confirm the match, because the cover may be another album's. An image in the album folder is still written.

### A Musepack, Speex, TAK, OptimFROG, or M4B file is not in the library

The library takes a file by its extension, and `.mpc`, `.spx`, `.tak`, `.ofr`, and `.m4b` are not in the `audio` group, so a scan passes those files over and the task never sees them. Add the extensions to the `audio` group in [Extension Groups](/manual/settings/scanning#extension-groups) on {page:Settings.Scanning}, scan the library again, and run the task.

## Examples

*Embed Cover Art in Music Files* with its defaults on an album whose folder holds a 1400 × 1400 `cover.jpg` of 1.2 MB:

| File | Result |
|---|---|
| `01 - Eyeball.flac` | Embedded the album cover from cover.jpg, JPEG, 1000 × 1000, 152 KB |
| `02 - The Glamour of Rock.flac` | The file already has an embedded cover |
