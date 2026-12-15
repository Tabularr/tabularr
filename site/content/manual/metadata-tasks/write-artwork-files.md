---
title: Write Artwork Files
description: Write Artwork Files saves each title's poster and other artwork as image files in its folder, under the names Plex, Jellyfin, Emby, and Kodi read, so the artwork travels with the files.
order: 18
covers:
  - task:bb911f39
  - src/Tasks/User/Metadata/ExportArtwork.php
  - src/Library/Artwork/ArtworkExporter.php
help:
  - task:bb911f39
---

## When to use it

Reach for it when you want the artwork you chose to live beside the media, so a new media server, a rebuilt library, or a copy on another drive shows the same posters without fetching them again.

## What it does

Each media server keeps its artwork in its own database. A poster you picked in Plex is lost when the library is rebuilt, and Jellyfin, Emby, and Kodi never see it. A media server reads artwork saved in the title folder under known names, such as `poster.jpg` and `fanart.jpg`, and prefers it to what it downloads.

The task saves the artwork Tabularr already reads from your connections as such files:

| Title folder before | After, with *Write Poster* and *Write Background* |
|---|---|
| `Arrival (2016) [Bluray-1080p].mkv` | `Arrival (2016) [Bluray-1080p].mkv`, `poster.jpg`, `fanart.jpg` |

## How it works

<!-- task:summary bb911f39 -->

1. It works one title at a time. In [the task monitor](/manual/tasks/task-monitor#seasons-and-titles) each title is one row with the artwork it wrote, which opens to list the title's files, and each file carries the title's result.
2. For each kind of artwork it writes, it checks the name the image would take. With *Existing Artwork Files* at *Skip*, a file already there under that name, with any image extension, is kept. An album's existing cover is also any `cover` or `folder` image in its folder, such as `folder.jpg`, so *Skip* writes no `cover.jpg` beside it, and the result says which file it kept.
3. It takes the image from *Artwork Source*. *Automatic* asks the media managers and media servers in the order of {setting:metadata.source_precedence}, then TMDB and TVDB, and takes the first that has the image, at its full size. An album with no other source takes the cover embedded in its music files. A named source has no fallback, and *Artwork Source* lists only the sources you have connected.
4. It reads the image's format and gives the file its extension, such as `.jpg` or `.png`. An image in a format Plex cannot read is not written, and the result names the format.
5. Under *Replace*, each existing image goes to the trash first, one of the same name included, such as `poster.png` or an older `poster.jpg` for a new `poster.jpg`. Under *Replace When Different*, an image with the same bytes is kept. An album ends with one cover, because *Replace* also moves a `folder.jpg` to the trash when it writes `cover.jpg`. An image a [safety policy](/manual/settings/title-tags#safety-policies) protects is kept under every choice.
6. It writes the image. A series writes its artwork in the title folder, and with *Write Season Posters* on, each season's poster inside its season folder. An album writes its cover as `cover.jpg`. A movie writes in the title folder or, under *Artwork Save Location* at *Beside Video File*, beside the film as `Film (2020)-fanart.jpg`.

### Undo

Each new image is a file of its own, so the video's [File History](/manual/tasks/file-history) does not change. To take one back, move it to the trash with {task:cb0081ea}. An image *Replace* moved aside is in [the trash](/manual/tasks/trash) under the run.

## What it needs

<!-- task:needs bb911f39 -->

A connection that holds artwork for the title: Plex, Jellyfin, Emby, Sonarr, Radarr, Lidarr, TMDB, or TVDB. Season posters come from a media server or from TMDB or TVDB, because Sonarr has none. An album needs no connection when a cover is embedded in its music files. Plex reads exported artwork only when the Local Media Assets agent is on for the library in Plex.

## Options

<!-- task:options bb911f39 -->

### Artwork

*Write Poster* writes a movie's or a series' poster, and an album's cover. *Write Clear Logo* and *Write Square Art* apply to movies and series, and only Plex reads square art. Music writes its cover alone.

### Season Poster Filename

The default, `Season{season:00}`, gives `Season01.jpg` in the `Season 01` folder, the name Plex reads. Specials always take `season-specials-poster`.

## What it skips

<!-- task:skips bb911f39 -->

A kind of artwork no source holds is listed in the result, such as "No banner on any source", and the rest of the title goes on.

An album whose folder already holds its cover as `cover.jpg` or `folder.jpg`, and no other source has one, writes nothing under any choice of *Existing Artwork Files*, because that image is already the cover a media server reads. When the cover embedded in its music file cannot be read, as in a damaged file, the result names the file.

When a media manager or media server that has the title does not answer, nothing is written in place of its image from TMDB, TVDB, or the album's music files, because that image would stay in the folder as the title's own. The result names each connection that did not answer, TMDB and TVDB included, so run the task again once it answers.

## What overrides it

<!-- task:overrides bb911f39 -->

*Skip Processed Files* follows {setting:tasks.default_skip_processed}. A title whose artwork changed upstream is exported again only with *Skip Processed Files* off.

## Pitfalls and quirks

### Replace keeps the old image until the new one is written

*Replace* writes the new image to a temporary file first, then moves the old images to the trash and puts the new one in place. When the write or the move fails, the old images stay, or come back from the trash, and the file fails with the cause. The result names an image that could not come back, which is then still in the trash. Nothing is written into a folder Tabularr could not read, because it may already hold an image.

### A file at the root of a library has no folder

A movie whose file sits directly in a library root writes its artwork beside the file, named after it. A series or an album file there writes nothing, because it has no folder of its own.

## Examples

*Write Artwork Files* on a series with *Write Poster*, *Write Background*, and *Write Season Posters* on, with Plex holding every image as JPEG.

| Folder | Files written |
|---|---|
| `/tv/Shows/Bluey (2018)/` | `poster.jpg`, `fanart.jpg` |
| `/tv/Shows/Bluey (2018)/Season 01/` | `Season01.jpg` |
| `/tv/Shows/Bluey (2018)/Season 02/` | `Season02.jpg` |
| `/tv/Shows/Bluey (2018)/Specials/` | `season-specials-poster.jpg` |
