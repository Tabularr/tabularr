---
title: Remove Empty Title Folders
description: Remove Empty Title Folders removes the series, season, and movie folders that hold no file, and says what Sonarr, Radarr, and the media servers do when one goes.
order: 19
covers:
  - task:cc2632c1
  - src/Tasks/User/Manage/RemoveEmptyTitleFolders.php
help:
  - task:cc2632c1
---

## When to use it

Use it when a library holds folders with nothing in them, as after you deleted a series' episodes in a file manager, moved a movie to another drive, or after Sonarr moved a season's files and left its old folder. Empty folders make a library look bigger than it is, and some media servers show a series for a folder that holds no episode.

## What it does

It removes each series folder, season folder, and movie folder, and the title folder of any other library, that holds no file. A folder counts as empty when it holds nothing but empty folders and the files your computer or your NAS writes into any folder by itself: `.DS_Store` and `._` files from a Mac, `Thumbs.db`, `ehthumbs.db`, and `desktop.ini` from Windows, `.directory` from Linux, and the `@eaDir` and `.AppleDouble` folders a NAS or a Mac keeps. Those go with the folder.

Any other file keeps its folder, a picture, an NFO file, a subtitle, or a theme song included, and so does a link. A library's own folder never goes, and neither does a folder between it and its titles.

## How it works

<!-- task:summary cc2632c1 -->

1. It lists the title folders below each folder the run names, and looks into each until it finds a file. A title folder with no file is listed whole. In a series folder that holds files, each season folder with no file is listed.
2. Each folder then passes the [safety policies](../settings/title-tags.md#safety-policies) of its title, as a file does.
3. When a folder's turn comes, it looks again, because a program may have put a file in it since. With *Skip Files in Use* on, a folder changed in the last two minutes stays.
4. It deletes the system files in the folder and removes the folder. Tabularr keeps the title in its library, so its history stays.
5. With *Ask Connections to Rescan* on, each media server that shows the library gets a library scan of the folder that held the removed one, so a series or a movie it showed for the empty folder goes. Sonarr and Radarr are not asked.

### Undo

Nothing goes to [the trash](../tasks/trash.md), because a folder with no file holds nothing to restore, and the [File History](../tasks/file-history.md) of the files the folder once held stays. To have a folder back, make a folder of the same name.

## What it needs

<!-- task:needs cc2632c1 -->

Nothing beyond a library. It reads the folders on disk and no data of a scan.

## Options

<!-- task:options cc2632c1 -->

It has no options of its own.

## What it skips

<!-- task:skips cc2632c1 -->

## What overrides it

<!-- task:overrides cc2632c1 -->

{setting:library_read_only} refuses the run while the library is read only, and a [safety policy](../settings/title-tags.md#safety-policies) keeps the folders of the titles it protects.

## Pitfalls and quirks

### Sonarr or Radarr makes the folder again

A series or a movie Sonarr or Radarr holds stays there when its folder goes. With Create Empty Series Folders checked in Sonarr's Media Management settings, or Create Empty Movie Folders in Radarr's, the next rescan of the title makes its folder again, and the next download goes into a folder made for it either way. Turn that setting off, or remove the title from Sonarr or Radarr, when you want the folder to stay gone.

### Sonarr and Radarr can do this themselves

Sonarr's and Radarr's Delete Empty Folders setting removes the series, season, and movie folders they leave empty during their own scans. This task covers the folders other programs left, and the libraries no media manager manages.

### What a media server does

Plex shows no title for a folder with no video, so nothing changes there. Jellyfin and Emby can show a series for a folder with no episode, which goes at the library scan the task asks for, or at their next scheduled scan.

### A folder with only a poster or an NFO file stays

It holds a file, and a media server reads it. Move the file to the trash from the *Media Table*, then run the task again.

## Examples

A run on the series library `/tv`.

| Folder | What happens |
|---|---|
| `/tv/Firefly (2002)`, with every episode in `Season 01` | Stays |
| `/tv/Firefly (2002)/Season 02`, empty | Removed |
| `/tv/Carnivale (2003)`, holding only an empty `Season 01` and `Thumbs.db` | Removed whole |
| `/tv/Deadwood (2004)`, holding only `poster.jpg` | Stays, because it holds a picture |
