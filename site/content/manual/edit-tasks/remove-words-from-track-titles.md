---
title: Remove Words from Track Titles
description: Remove Words from Track Titles removes release-group tags such as GRP from the titles of a video's tracks, so a player's audio and subtitle menus show plain names.
order: 17
covers:
  - task:247a092a
  - src/Tasks/User/Convert/CleanTrackTitles.php
  - src/Tasks/TrackEdit/TrackPropertyRecorder.php
help:
  - task:247a092a
---

## When to use it

Reach for it when a player's subtitle or audio menu shows names like "English [GRP]" or "GROUP - English", or the file's own title shows a release group where the film's name belongs. It removes the keywords you list from the titles of the tracks, and from the file's own title when *Clean Container Title* is on, and leaves the rest of each title. The list starts empty, so add the tags your library carries before the first run. An MKV is edited where it stands, so even a large file changes in a moment.

## What it does

A release group often writes its name into the titles of the tracks it muxed and into the file's title. A player shows those titles in its menus and sometimes in its info panel, so "English [GRP]" stands where "English" would do. The task cleans each title in three steps:

1. It strips each keyword of *Title Keywords to Strip*.
2. It drops brackets a keyword leaves empty.
3. It trims the spaces, dashes, and slashes left at either end.

## How it works

<!-- task:summary 247a092a -->

1. It looks in the library database for videos with a keyword in a title the run cleans. A video the scan has not read yet is missed, unless the run reads the disk: a run a trigger or an API call starts, or one with *File List Source* set to *Disk*.
2. It reads the video's titles from the library's media information, or from the file when the scan has none, and cleans each kind of title the run cleans: the titles of its video, audio, and subtitle tracks, and the file's own title when *Clean Container Title* is on.
3. A video with no title to clean is left with "No track title to clean".
4. For an MKV, it writes the new titles into the file's header with mkvpropedit, where the file stands. A track it cannot address, because its media information gives it no track UID, keeps its title.
5. For another container, it writes a new file with FFmpeg that copies every track and carries the new titles, and installs it in the original's place, unless *Finished Output* is *Always Wait*. A file that cannot be read whole, as from a share that drops or a failing disk, stays as it was.

The task monitor's line says "Cleaned 2 track titles", with a tag for each title that shows the title before and after, such as "Text: English Dialogue → English". A title that was only a keyword reads "Audio: Hindi → no title".

### Undo

An MKV is edited where it stands, right away and whatever *Finished Output* says, so [the trash](/manual/tasks/trash) keeps no copy of it. The run stores the titles it changed, the file's own title among them, and *Restore* on the old version in [File History](/manual/tasks/file-history) writes them back with mkvpropedit. The file keeps its current name.

*Restore* refuses when the file has changed since the run, or when a later version replaced the one the run made, and its tooltip says which. *Restore Original* in the run's task monitor runs the same check. It undoes only the newest in-place edit of a file. An MKV the task could not read before the edit is not edited, and its result says "Could not read the track titles before the edit".

With *Finished Output* at *Always Wait*, a new MP4 or another container waits in [Staged Files](/manual/tasks/staged-files), and the original stays in place and in use until you accept it. *Reject* moves the new file to the trash.

Once the new file is installed, the original is in the trash and the new file has its path, and *Restore* in *File History* puts the original back while the trash keeps it.

## What it needs

<!-- task:needs 247a092a -->

It needs mkvpropedit for an MKV and FFmpeg for every other container. {page:Settings.Tools} shows where Tabularr finds each tool. A run that reads the library database needs the media information a library scan reads.

## Options

<!-- task:options 247a092a -->

### Title Keywords to Strip

Each keyword is removed wherever it appears in a title, in any case, as a part of a word as well as a whole word. The list starts empty, and a run with no keyword finds no video and changes nothing. Add each tag as it shows in your titles, such as `[grp]` or `group`. The task removes the longest first, so with both `grp release team` and `grp` listed, `grp release team` comes out whole before `grp` is tried, and the order of the list does not matter.

### Titles to Clean

Each switch turns on one kind of title. *Clean Video Track Titles*, *Clean Audio Track Titles*, and *Clean Subtitle Track Titles* are on by default. *Clean Container Title*, the title of the file itself, is off by default and sits in the *Advanced* section, because it is not a track title. A player may show it in place of the file name.

## What it skips

<!-- task:skips 247a092a -->

A video left with a reason keeps every title as it was.

## What overrides it

<!-- task:overrides 247a092a -->

## Pitfalls and quirks

### A keyword can match inside a word

The match ignores word boundaries, so a keyword removes those letters from any word that holds them. Keep keywords long enough that no ordinary title holds them, such as `[grp]` rather than `grp`.

### Restore refuses a file that changed

Stored titles are written back only over the file the run left. A different size or date, or a title that no longer reads as the run wrote it, refuses with "The file has changed since this edit, so its track properties cannot be written back.", and the file stays as it is.

### A title can become empty

A title that is only a keyword, such as "GRP", becomes empty, and the track then shows in a player's menu by its language alone.

## Examples

### Tagged track titles

`Movie (2020).mkv` has these titles, cleaned with `grp`, `[grp]`, and `group` as the keywords and *Clean Container Title* on:

| Title | Before | After |
|---|---|---|
| File | `Movie (2020) - GRouP` | `Movie (2020)` |
| Audio 1 | `English - GROUP` | `English` |
| Subtitle 1 | `English [GRP]` | `English` |
| Subtitle 2 | `English` | `English` |

The task monitor's line says "Cleaned 3 track titles". The third row shows the longest keyword at work: `[grp]` comes out whole, brackets and all, before `grp` is tried.

### A keyword inside brackets

With `grp` as the only keyword, "English (GRP) SDH" becomes "English SDH". The brackets the keyword leaves empty go with it, and the two spaces around them close up to one. A title no keyword matches keeps its spacing as it is.
