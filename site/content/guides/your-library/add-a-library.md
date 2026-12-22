---
title: Add a library
description: In Tabularr, a library is a group of folders on your disks that you give one name, such as Movies for the folders that hold your movies. For each folder you say what kind of media it holds and which of your apps know about it, and the folder's first scan lists its files in the table.
order: 1
start: 2
where:
  - Settings → Libraries
  - Settings → Scanning
covers:
  - page:Settings.Libraries
  - page:Settings.Scanning
  - page:Settings.Connections
  - src/Web/Views/pages/settings/libraries.php
  - src/Web/Views/partials/settings/libraries/library-modal.php
  - src/Web/Views/partials/settings/libraries/path-modal.php
  - src/Web/Views/partials/settings/libraries/master-detail.php
  - src/Web/Presenters/PathStatusPresenter.php
  - src/Config/Model/MediaKind.php
  - setting:library_read_only
  - setting:skip_hidden
  - setting:library.index.only_extensions
  - setting:library.exclude.ignore_extensions
  - setting:library.exclude.ignore_patterns
  - task:bb3ab062
  - task:b4631100
help:
  - dialog:library#create-the-library
  - dialog:library-path#add-its-folders
---

## Create the library

On a new install, the *Libraries* step of {page:Setup} builds your libraries from the apps you connected, as [Your first hour](../getting-started/your-first-hour.md#choose-your-libraries) shows. This page adds one by hand, for a folder no app knows or a library you want laid out your own way.

Open {page:Settings.Libraries} and choose *Add Library*. Give it a *Library Name*, such as Movies or Anime Shows, and *Save*. The *Description* is optional, and it shows under the library's name on {page:Settings.Libraries}.

*Default View* in the same dialog is the view the {page:MediaTable} switches to when you pick the library, and it changes nothing else. What a folder holds is its path's *Media Type*, which you choose when you add the path below, so one library may hold movies, shows, and music together, such as an Anime library with an anime movies path and an anime shows path. *Flat* suits movies, because a movie path keeps one file in each folder, and *Folder* suits TV shows, whose episodes stand under their season folders. A new library starts on *Last Used*, which leaves the {page:MediaTable} in your own view, because it has no folder yet to say what it holds. [A library's own view](/manual/media-table/views#a-librarys-own-view) says how the {page:MediaTable} uses it.

![Settings → Libraries with three libraries](shot:libraries "Add Library at the end of the row of libraries, and Add Path beside the name of each library.")

A library holds nothing until it has a path. Titles match best when each movie or show has its own folder named with its year, as Plex recommends, such as `Movies/Heat (1995)/Heat (1995).mkv`. Both library dialogs say so and link Plex's naming guides for movies, TV shows, and music. A film may also sit loose in a movie path, as [Films kept loose](#films-kept-loose) shows. The library's name is what the library menu above the *Media Table* shows, and one library can hold folders on several disks.

## Add its folders

Choose *Add Path* on the library. The dialog asks for the folder and what is in it.

![The Add Library Path dialog](shot:add-path "Add Library Path, opened from a library's Add Path button."){.narrow}

<!-- fold Where are my drives on Linux? -->

Linux has no drive letters. A path starts at `/`, and a disk or a share appears as a folder in that tree, such as `/media/Movies`. `df -h` in a terminal lists each disk with the folder it appears at. An app in a container sees only the folders you mounted, by their paths inside the container.

<!-- /fold -->

| Field | What it decides |
|---|---|
| *Path* | The folder, as this machine opens it. The folder button beside the field browses the server's disks, from `/` on Linux or from each drive on Windows, and the desktop app opens the system's folder chooser instead. The line under the field says at once whether Tabularr can open it. The description under *Path* says how to name the folders inside so titles match best, and links Plex's naming guides. |
| *Media Type* | *Movie*, *Series*, *Music*, or *Other*. It decides how files are grouped into titles and which services Tabularr asks about them, so a new path starts with no type and the dialog asks for one before it saves. *Other* is for media that is not movies, series, or music, as the Other Videos library type is in Plex, and [A path of other media](#a-path-of-other-media) says what Tabularr does with it. |
| *Media Manager* | The Sonarr, Radarr, or Lidarr connection that supplies the titles under this path, or *None*. Picking one while no *Media Type* is chosen, or while it is *Other*, sets the type to what it holds, such as *Series* for Sonarr. |
| *Media Servers* | The Plex, Jellyfin, and Emby connections that hold this folder. They supply metadata for its titles and receive its scan requests. |
| *Title Folders* | How deep the title folders sit below the path. |
| *Metadata* | Where the titles under the path get their names and text from, such as TMDB first or in Japanese, and whether a scan reads the [NFO files](/manual/settings/libraries#nfo-files) beside the videos. Leave it alone for a first library: *Follows the defaults* is right for most. A new path reads its NFO files from the start when *Read NFO Files* is on in the *New Library Paths* section of {page:Settings.Scanning}. [Metadata of a path](/manual/settings/libraries#metadata-of-a-path) explains each choice. |
| *Access* | *Read and Write*, or *Read Only* to keep every task from changing a file here. |
| *Monitor for Changes* | A change on disk starts a scan of the title folder that changed. It starts checked for a new path. A note under it opens when the path is on a network share, which reports fewer changes, or when this computer cannot watch folders. Editing a path shows how many folders it held at the last count. |

The footer saves the path with *Save*, or saves it and scans it at once with *Save and Scan*. For a new path *Save and Scan* is the main button, because nothing has read the folder yet. If the scan is refused, the path is saved all the same, and the dialog opens on it and says why.

A folder you put in the wrong library moves with *Move to Library…* in the menu at the end of its row on {page:Settings.Libraries}, which keeps its files where they are and keeps everything Tabularr knows about them. [Moving a path to another library](../../manual/settings/libraries.md#moving-a-path-to-another-library) has the details.

The connections in the dialog come from {page:Settings.Connections}. Once the path names a folder, each media server's card says whether that server holds the folder, and the servers that hold it start checked.

### A path of other media

A path whose *Media Type* is *Other* holds media that is not movies, series, or music. Tabularr does these for it:

- It makes a title of each folder, and of each file directly in the path, except a subtitle, an NFO file, or a picture named after a video beside it, such as `birthday.en.srt` beside `birthday.mp4`, which belongs to the video's title.
- It reads each file's MediaInfo.
- It runs the tasks that work on files.

It leaves out what needs to know what a title is:

- It matches no title on TMDB or TVDB.
- It reads no episodes or tracks.
- It takes no media manager.

When you change a path's *Media Type* from *Other* to *Movie* or *Series*, every title and file under it stays, and the next *Library Scan* gives each of its titles that type, so TMDB or TVDB matches them. A title that already had a type keeps it.

### Where the title folders sit

A title folder holds one movie, one series, or one album. *Title Folders* tells Tabularr where to find them, and the line under it shows the layout for your path. The field takes the name of the media type, such as *Album Folders* for *Music*. A file that sits directly at that place, outside any folder, is a title of its own, so on a *Movie* path the line reads `[movie folder] or [movie file]`, and on an *Other* path `[title folder] or [file]`.

A new path starts on *Directly Under Path*, and on *One Folder Down* once *Media Type* is *Music*, because Lidarr keeps each album folder inside its artist folder. The field follows the type until you choose a depth yourself.

| Your folders | Where the title folders sit |
|---|---|
| `/media/Movies/The Quiet Harbor (2019)/` | *Directly Under Path* |
| `/media/Movies/The Quiet Harbor (2019).mkv` | *Directly Under Path*, a film kept loose |
| `/media/Anime/2024/Lanterns of Kiso (2024)/` | *One Folder Down*, below a folder per year |
| `/media/Music/Artist/Album/` | *One Folder Down*, where the artist folder names the album artist |

A path that is itself a Sonarr, Radarr, or Lidarr root folder but reads its titles at another depth gets an item on {page:Settings.Status} after the next scan, and the item opens the path on *Title Folders*.

When a few folders break the pattern, such as a collection folder among the title folders, *Edit Exceptions* lists the folders under the path and lets each keep its title folders at its own depth. *Back* at the bottom left returns to the other fields.

### Films kept loose

A movie path may hold films directly in it, with no folder of their own, such as `/media/Movies/The Quiet Harbor (2019).mkv`. Each is a title of its own, named from its file name, so `The.Quiet.Harbor.2019.1080p.mkv` reads as The Quiet Harbor from 2019. A path may mix the two layouts, loose films beside title folders, and needs no setting for it, because *Directly Under Path* makes each folder directly under the path a title and each video file there a title too.

A folder that holds several films, such as `/media/Movies/Back to the Future Trilogy/` with one file per film, would read as one title. Choose *Edit Exceptions*, pick the folder, and set it to *Directly Under Folder*, so each film in it is a title of its own.

A subtitle, an NFO file, or a poster beside a loose film belongs to the film's title when its name starts with the film's file name, followed by a dot, a hyphen, or an underscore, as Plex names them: `The Quiet Harbor (2019).en.srt`, `The Quiet Harbor (2019).nfo`, and `The Quiet Harbor (2019)-poster.jpg` all belong to `The Quiet Harbor (2019).mkv`. Such a file whose film is not there, or any other file that is not a video, belongs to no title, and the *Media Table* shows it without one until its film arrives.

Plex, Jellyfin, and Emby find a loose film by its file, so its title links to them as a film in a folder does, and {task:edf12298} keeps the title when it renames the file. *Delete Title* moves the file to the trash and *Restore* puts it back under the same title, as for any other title. Radarr keeps every film in a folder of its own, so it never links a loose film. Such a film has no Radarr entry, and Tabularr reports no fault for it. A film Radarr manages lives in its own folder, which links as usual.

A *Series* path keeps each series in a folder, so an episode file directly at its *Series Folders* depth becomes a title with no series and no episodes. {page:Settings.Status} names such a path after the next scan and says to move the files into a folder named for their series.

## When the path does not open

The line under *Path* says what is wrong, which is one of these:

- The folder does not exist.
- The folder is on a share that is not mounted on this computer.
- Tabularr is not allowed to read the folder. When Tabularr runs as a Windows service, a folder only you can open, such as one inside your user folder, is not allowed, and the line says to run the Windows installer again and choose Reinstall (repair), which lets the service in. The line calls the installer *Setup*, the name Windows gives it.
- On Windows, the path uses a mapped drive letter, which is the usual cause there. The line offers the share's own path when it can find one.
- The folder gives no answer within 3 seconds, such as a share that is mounted but asleep. *Check Again* asks once more.

On a computer so busy that the check cannot even start within 3 seconds, the line says the folder was not checked yet. Nothing is wrong with the folder then, and *Check Again* tries once the computer is less busy.

A path Tabularr cannot open right now is not always a wrong path. A NAS that is asleep is still your library, so *Add Anyway* saves the path after you confirm it. From then on {page:Settings.Libraries} lists each path it cannot open, and a scan skips that path and leaves what it already indexed there untouched.

[Libraries on network storage](libraries-on-network-storage.md) covers shares, drive letters, and the account Tabularr runs as.

## Scan it

Choose *Save and Scan* when you add the path, or press *Scan* on the library. The first scan of a folder indexes every file and reads its tracks, which takes a while on a large library. Each scan after it reads only the files that are new or changed. A path you saved with *Save* waits until you start that first scan: no scheduled scan reads it and no change in it starts a scan, and a notice on {page:Settings.Libraries} and in the {page:MediaTable} names the library and has a *Start First Scan* button.

The library's panel on {page:Settings.Libraries} fills in as the scan runs. It counts the library's titles, files, and folders, and its size, and it lists the library's paths with the media manager, the media servers, and the monitoring of each.

![A library on Settings → Libraries, with its counts and its paths](shot:library-detail "A library with one path, its counts, and the media manager and media servers that know it.")

[Scan and update](scan-and-update.md) covers the three kinds of scan and when each runs.

> [!NOTE]
> **A library never changes a file by being added.** A scan reads the folder, and a new install is read only until you switch {setting:library_read_only} to *Read and Write*.

## Leave files out

{page:Settings.Scanning} decides which files enter a library at all. {setting:library.exclude.ignore_extensions} and {setting:library.exclude.ignore_patterns} leave out files by extension or by path, such as the text files and sample folders a download leaves beside the video, and *Use the Suggested List* fills both with a list for those. {setting:library.index.only_extensions} keeps only the extensions you name, and {setting:skip_hidden} leaves out dot files, the ones a task wrote hidden among them.

A rule applies from the next scan of the folder.

---

## Remove a library

Three buttons take a library or its data out of Tabularr, and none of them touches a file on disk.

- *Delete Library* removes the library and its paths from Tabularr, and *Delete Path* removes one path. Their files leave the *Media Table* with their MediaInfo, media manager, and media server data. The titles, the file history, the tags, and the release details you edited stay, and they take the files back when the path is added again and scanned.
- *Purge Scanned Data* permanently removes everything the scans recorded about the library, its titles and the tags on them included. It keeps the library and its paths, which start empty until the next scan. Copies in [the trash](/manual/tasks/trash) stay listed there with their records until they are emptied or expire. The purge runs in the background as {task:b4631100} and shows its progress in its dialog and on the {page:Tasks}, because a large library takes minutes.
