---
title: Libraries
description: Libraries holds each library with its folders, says which apps know each folder, scans them, and shows what every library holds.
order: 2
where:
  - Settings → Libraries
covers:
  - page:Settings.Libraries
  - src/Web/Views/pages/settings/libraries.php
  - src/Web/Views/partials/settings/libraries
  - web/assets/js/app/settings-libraries.js
  - web/assets/js/app/settings-media-location.js
  - task:bb3ab062
  - task:df67aee3
  - task:46b98506
  - task:f728f9a2
  - task:a3596770
help:
  - page:Settings.Libraries
  - dialog:move-library-path#moving-a-path-to-another-library
---

Come here to add a library and the folders it reads, to change how a folder's titles get their names and metadata, or to find out why a folder isn't scanned. [Add a library](../../guides/your-library/add-a-library.md) walks through a first library, and [Scan and update](../../guides/your-library/scan-and-update.md) explains the scans.

## The page header

*Scanning Settings* opens {page:Settings.Scanning}, which decides which files are included in a library.

Notices above the list say:

- when a path can't be opened right now, with *Show the Paths* and *Check Again*
- when an upgrade left a refresh to run, with buttons to run it or dismiss it
- which libraries have not started their first scan yet, which the {page:MediaTable} shows too. Changes in those libraries start no scan, and a scheduled scan leaves them out until the first scan has started. *Start First Scan* starts a {task:bb3ab062} of them.
- as a warning, which libraries started their first scan and stopped before it had read every folder, because Tabularr was restarted or the scan failed or was canceled. *Start First Scan Again* scans those libraries again.

While {setting:scan.read_mediainfo} on {page:Settings.Scanning} is off, a notice says that library scans leave MediaInfo out and how many files wait for it, and the count follows the scans and the runs that read the files. Its *Read Missing MediaInfo* button starts {task:a3596770}, which reads them, and *Scanning Settings* opens the setting. The notice goes away when the setting is on again and the page is opened again.

## The libraries

A library is a group of paths you choose, and the {page:MediaTable}, the scans, and the library statistics show and count each library on its own. Everything else belongs to each path: its *Media Type*, which says whether it holds movies, TV shows, music, or other videos, its media manager, and its media servers. So one library may hold movies, shows, and music together, and folders that different Sonarr, Radarr, Lidarr, Plex, Jellyfin, or Emby connections know. An Anime library, for example, may hold an anime movies path that Radarr knows and an anime shows path that Sonarr knows, each with its own *Media Type*.

The list has *All Libraries* and a chip for each library, with a dot when one of its paths can't be opened. The filter box narrows the chips, and *Add Library* creates one. Its dialog asks for a name, a description, and a *Default View*, and Tabularr makes the library's ID in the settings file from the name, with a number added when another library has that ID. Each library needs a name of its own, which no work folder has either, so a name that is taken is refused before anything is saved. With three libraries or fewer, the chips are in a row above the library, with no filter box. With more, a wide window shows the list at the left of the library, with each library's paths, files, and size under its name, and a narrower window shows it as a row of chips above the library. A chip shows the library's name alone.

*Default View* is the view the {page:MediaTable} switches to when you pick the library: *Last Used*, *Flat*, *Folder*, *Tree*, or *Posters*, each with the icon of its view button on the {page:MediaTable}. It changes only how the {page:MediaTable} shows the library, and what each path holds is that path's *Media Type*, in its *Edit Library Path* dialog. *Flat* suits movies, because a movie path holds one file in each folder, and *Folder* suits TV shows, whose episodes stand under their season folders. *Last Used*, which every library starts on, leaves the {page:MediaTable} in your own view. [A library's own view](../media-table/views.md#a-librarys-own-view) explains how the {page:MediaTable} uses it. In [Setup](../../guides/getting-started/your-first-hour.md), the *Add Library* dialog and each library the list suggests show the same *Default View*, which starts on *Flat* for movies, *Folder* for TV shows, and *Last Used* for any other type, and you can change it before the library is added.

The icon beside a library shows what its paths contain:

- movies, series, or music
- one icon for a mix
- gray shapes when a path is of the *Other* type
- a gray question mark when the library has no path yet

### All Libraries

*All Libraries* is what the page opens on.

| Part | What it shows or does |
|---|---|
| The heading | How many libraries and paths there are, and when their statistics were counted. If the times differ, it gives the oldest, and says how many are out of date. "Statistics of 6 of 8 libraries" means two have none yet, and the tooltip names them. |
| *Scan Libraries* | Runs {task:bb3ab062} on every library. Its arrow offers {task:df67aee3}, {task:46b98506}, and {task:eb7dd9e5} for every library, and *Change Location…*, which moves every library path to a new folder in one step, as {task:f728f9a2} explains. |
| The tiles | The libraries together: titles, files, folders, size, files added in the last 30 days, and files with no MediaInfo yet. A film in two libraries counts as two titles, because a title is a folder. |
| The paths | Every library's paths in one table, under the library's name with *Add Path* beside it. The filter box narrows them without changing any total. |

![Settings → Libraries with All Libraries chosen](shot:libraries "All Libraries, with the tiles of the three libraries together and every path under the name of its library.")

### One library

Clicking a library's name, or its chip, shows just that library.

| Part | What it shows or does |
|---|---|
| The heading | The library's name, its media manager, its paths, and when its statistics were counted |
| *Edit* | Changes the library's *Library Name*, *Description*, and *Default View* |
| *Add Path* | Opens *Add Library Path* for a new folder |
| *Scan* | Scans this library, and its arrow offers the other scans for this library |
| The tiles | Titles, files, folders, size, files added in the last 30 days, and files with no MediaInfo yet |

## Paths

Each folder of the library has a row.

| Column | Shows |
|---|---|
| *Path* | The folder as this machine sees it. A lock marks a path set to read only, and a warning marks one Tabularr couldn't write to when the path was saved, with the system's reason in its tooltip. |
| *Type* | Movie, series, music, or other |
| *Depth* | How deep the title folders sit below the path |
| *Watch* | *Live* when a change on disk starts a scan of the title folder that changed, *Off* when monitoring is off for the path, *Inactive* when this server can't watch folders, and *Limit reached* when this computer can't watch that many folders. The column appears once any library has a path with monitoring on. |
| *Servers* | The Plex, Jellyfin, and Emby connections that have it |
| *Manager* | The Sonarr, Radarr, or Lidarr connection that supplies its titles |

A path of the *Other* type holds media that is not movies, series, or music, as the "Other Videos" library type does in Plex. Tabularr makes a title of each folder and of each file directly in it, reads MediaInfo, and runs the tasks that work on files, but matches no title on TMDB or TVDB, reads no episodes or tracks, and takes no media manager. A new path asks for its type before it saves, so no folder becomes *Other* by mistake. When you change a path from *Other* to *Movie* or *Series*, the next *Library Scan* gives each of its titles that type, so they are matched, and a title that already had a type keeps it.

A path that gives a connection its first library queues a read of that library from the connection, and a message says so. The menu at the end of a row, the ⋮ button, edits and scans the path. *Edit* opens the path's dialog at its top, as *Add Path* does, however far down it was scrolled when it last closed, and *Metadata Settings* and *Title Folder Exceptions* open the same dialog at that section, whose title then names it. *Get Latest Data* reads one media manager or media server again for the path, and its NFO files when the path reads them, and *Advanced* has the less common actions, including {task:3dd385ff}. *Purge Scanned Data* and *Delete Path* remove what the scans recorded about the path, or the path itself.

### Moving a path to another library

*Move to Library…*, in the menu at the end of a row, moves the path to another library while its folder stays where it is on disk. Choose the library in its dialog and select *Move*. The files keep their MediaInfo and their matches in Sonarr, Radarr, Lidarr, Plex, Jellyfin, and Emby, and the path keeps its own settings, such as its media type, its media manager, its media servers, and its monitoring. Nothing changes in those apps, no scan starts, and both libraries count their titles and files again. The menu offers it when there is more than one library. To move the files themselves to another folder, use *Change Location…* in *Advanced* instead.

<!-- fold When would I move a path? -->
A library is a group of folders that Tabularr shows and scans together, and a path is one of those folders. You might have added a folder of 4K movies as a library of its own and later want it in *Movies*, or put a folder of documentaries in *TV Shows* and want them apart. Deleting the path and adding it to the other library would mark its files removed and read every file again, and *Move to Library…* keeps everything Tabularr knows about them.
<!-- /fold -->

### Several paths at once

*Select Multiple*, at the left of the bar above the list of paths, puts a checkbox before each path. With one library picked, *Add Path* stands at the right of the same bar. The checkbox on a library's row in *All Libraries* selects every path of that library, and the one in the table's heading selects every path shown. With a path selected, a bar at the bottom of the page says how many are selected, and its *Edit* button opens one dialog for all of them. With only one path selected, *Edit* opens that path's own dialog. Press *Select Multiple* again to hide the checkboxes and clear the selection. Picking another library also clears it, and a path whose library the filter box hides leaves the selection, so *Edit* only changes paths you can see.

The dialog for several paths lists the selected paths and has the settings that make sense for many paths at once: *Metadata*, *Access*, and *Monitoring*. What belongs to one folder alone, such as the path itself, its media type, its media manager and media servers, and where its title folders sit, stays in each path's own dialog.

When every selected path has the same value for a setting, the setting shows that value. When they don't, a list shows *Differs by Path*, a checkbox shows a dash instead of a check mark, and a line under the setting says how many of the paths have it. Such a setting stays as each path has it unless you change it. Choosing *Differs by Path* in a list again takes your change back. A metadata field shows only when every selected path has it, so a music path and a series path together show only *First Source*, and *NFO Files* shows only when every selected path has a media type.

*Save* changes only the settings you changed, and a message says how many paths it saved. A path that already had those settings is not counted.

### Metadata of a path

*Metadata* in a path's dialog says where the titles under the path get their names and text from. *Edit Metadata* opens the choices under the path's name, or under the number of selected paths, and the dialog's title says *Metadata Settings* until *Back* returns to the dialog. A path with no choices says *Follows the defaults*.

<!-- fold When would I change these? -->
Most libraries never need to. An anime folder is the usual case: Sonarr may call a series one thing and TMDB another, or number it differently, and you want the same answer for every series in that folder. Another is a folder of movies in another language. Choose it here once, and every title under the path follows, new ones too.
<!-- /fold -->

| Field | What it does | Titles it is for |
|---|---|---|
| *First Source* | The connection or site that comes first for the titles. The others fill in what it leaves empty. The IDs never follow it, so this choice can't change which title a folder is | All |
| *Episode Order* | The order the files are numbered in. Sonarr's order for a series, and one set in a media server, take priority, because Sonarr names the files | Series |
| *Language* | The language TMDB and TVDB use. The title, summary, tagline, genres, and the names of seasons and episodes then come from them first | Movies and series |
| *Certification Country* | The country whose age rating they give | Movies and series |
| *Use Original Title* | Whether titles use the name they were released under. A title with no original title from any source keeps its usual name | Movies and series |
| *NFO Files* | Whether a scan reads the NFO files, which the next part explains | All |

*Use Default* uses the settings, and the line under a field shows the resulting value in bold. The bottom of the tab says once that the defaults are set on {page:Settings.Metadata}. A title with its own choice, made in [Metadata choices](../media-table/metadata-choices.md), keeps it.

*What Changes* appears once a field would change a title. It says how many titles will be asked about again from TMDB and TVDB, roughly how many requests that takes, and how many titles keep their own choice. *Save* starts it. Titles whose values the sources already have change within a minute or so, through {task:ea85805a}, and the rest as TMDB and TVDB answer, through {task:2522e26c} and {task:92a9f0b3}. Only the titles the choice affects are asked about.

In the dialog for several paths, *What Changes* appears once a metadata field you choose would change at least one of the selected paths, and goes away again when you set the field back. It says only that the titles under each changed path change in the background after the save, because the counts are worked out for one path at a time.

> [!NOTE]
> {task:ee3206ea}, {task:edf12298}, and every other task that names files from a template use the new names from their next run, so a template that holds the title renames the files of a path in another language, or with original titles, the next time one of them runs. {task:79c42c09} names the folders as Sonarr or Radarr does, so a choice here does not change them.

A title that neither provider has in the language keeps the name your other sources give it, and so does an episode they only number, such as `Folge 3`.

A settings file you import brings its paths' choices with it. The next scan updates the titles, and the daily {task:2522e26c} run asks the providers again.

### NFO files

An NFO file is a small text file beside a video, such as `Alien (1979).nfo`, or in a title's folder, such as `tvshow.nfo`. It contains the title, the plot, the cast, and the IDs of a movie, a series, an episode, or an album, or information about an artist. Kodi, Jellyfin, Emby, Sonarr, Radarr, Lidarr, and tinyMediaManager write them.

*Read NFO Files* under *Metadata* in a path's dialog makes each scan of the path read new and changed NFO files, and {task:7c1de84a} reads all of them again. Tabularr never changes an NFO file. A new path starts with {setting:library.new_paths_read_nfo} in the *New Library Paths* section of {page:Settings.Scanning}, which the *Connections* step of {page:Setup} also sets. It is off unless you turned it on, a change to it leaves every path you already added as it is, and only a path with a media type has the box.

![The Metadata Settings dialog of a path, with Read NFO Files checked](shot:path-nfo "The Metadata Settings of a TV Shows path, with Read NFO Files at the end."){.narrow}

What the files say becomes a source in [Metadata Priority](metadata.md#metadata-priority), second by default, after Sonarr, Radarr, and Lidarr. Uncheck the box and Tabularr removes their values from every title under the path, in the background. Where the folder's name and the file have different TMDB or TVDB IDs, the title keeps the folder's, unless the provider has nothing under it. A title's people, including its producers and crew, only come from its NFO file when no other source lists any, and the same goes for an episode's. The file's original title is one more name a search can find the title by. An episode the file only numbers, such as `Episode 5`, gets the real name from any other source that has one. The order a `tvshow.nfo` from tinyMediaManager marks as active becomes the series' episode order when neither Sonarr nor a media server sets one.

Some files don't give any values. The *NFO* column and filter of the {page:MediaTable} show which, and a title's *Sources* tab says why.

| The column says | Why |
|---|---|
| *Read* | The file was read and its values count |
| *Numbers Differ* | The file has a different season or episode number from the video's episode, which is the one Sonarr has the video on, or the one in the video's name when Sonarr doesn't have it |
| *Unreadable* | The file is broken, too large, or describes something other than what its location and name suggest |
| *Written by Tabularr* | Tabularr wrote it, so it says nothing the library doesn't already know |
| *Not an NFO* | A release's text file, which is common and not a problem |
| *Locked* | Shown alongside another state. The file says tools may not change it |

| File | Read for |
|---|---|
| `movie.nfo` in a movie's folder, or a file named after its video | The movie. The file named after the video comes first |
| `tvshow.nfo` in a series' folder | The series and the names of its seasons |
| `season.nfo` in a season's folder | The season |
| A file named after an episode's video | The episode, or each episode of a video that contains several |
| `album.nfo` in an album's folder | The album |
| `artist.nfo` in an artist's folder, above the albums | The artist |

The files are read even when `nfo` is in {setting:library.exclude.ignore_extensions} on {page:Settings.Scanning}, which keeps them out of the library's file list. An episode's file is only used when its season and episode number match the video's episode. A file that is a symbolic link is only read when it points to a file inside a library.

The IDs in a movie's or a series' file also help TVDB and TMDB find the title. They are tried when Sonarr, Radarr, your media servers, and the folder's name have no ID that leads there.

| The ID in the file | What happens |
|---|---|
| Sonarr, Radarr, or a media server has a different one | It isn't used. Open the title's [media panel](/manual/media-table/the-detail-panel) and choose *Sources*: the source that disagrees shows both IDs as *ID Conflict* |
| The folder's name has a different one, such as `{tmdb-348}` | The folder's is tried first, and the file's only when the folder's leads nowhere. *NFO Files* and the TMDB or TVDB source show both IDs as *ID Conflict* |
| Two titles' files have it | It isn't used for either, because one of them must be a copied file naming the wrong title |
| It only appears in a web address, such as a link to IMDb after the text | It isn't used |
| The folder's name has none, and you confirmed a different match, or TMDB or TVDB found the title by another source's ID | It isn't used. The provider's source and *NFO Files* show both IDs as *ID Conflict* |
| The provider has no title under it | The title doesn't take it, and is searched for by its folder's name and year. It counts again once the provider has a title under it |

*ID Conflict* under *NFO Title* is a column and a filter that finds every title with a conflict. An ID in a file never changes which title a folder is. Two folders are never merged or split because of one, and the title keeps the TVDB, TMDB, and IMDb IDs it has.

#### Albums and artists

In a music path only an audio or video file makes an album. A picture, an NFO file, or any other file in an artist's folder belongs to no album, and the table shows it without one. A cover in an album's folder joins the album once a track is there, whichever came first. A format Tabularr does not know as audio, such as `dff`, makes an album once you add its extension to the `audio` group under [Patterns and extension groups](scanning.md#patterns-and-extension-groups).

`album.nfo` gives an album its title, artist, date, genres, type, label, summary, and MusicBrainz IDs, wherever Lidarr leaves them empty. MusicBrainz is a free database of music, and its IDs tell two albums of one name apart. The IDs of a file are not used where Lidarr, or the tags in the album's own tracks, name another artist or album, because a file that was copied there is of another one. The *Sources* tab says so, and *ID Conflict* finds such albums. Where the files of two folders name one release, such as a FLAC and an MP3 copy of an album, each file's IDs are used while the two albums' titles and their tracks' tags agree. Where they differ, neither file's IDs are used, and the *Sources* tab names the other album.

`artist.nfo` belongs to the artist with its MusicBrainz ID, else to the one artist with its name. Many artists share a name, so a file that matches nobody, or more than one, is not used, and the *Sources* tab of the albums in its folder says why. Where an artist has a file in their own folder and one in an album's folder, the one in their own folder is used. What a used file says of the artist shows as *Artist* on the *Overview* tab of their albums. A music video's file is not read.

## Danger zone

*Purge Scanned Data* removes everything the scans recorded about the library, including its titles and their tags, and keeps the library and its paths, which fill up again at the next scan. After a purge of a whole library no scheduled scan and no change starts that scan, so press *Start First Scan* in the notice above the list, or *Scan Libraries*. Until that scan finishes, a task on the library warns as it did before the [first scan](../system-tasks/library-scan.md#tasks-warn-until-a-librarys-first-scan-finishes). *Delete Library* removes the library and its paths from Tabularr, marks its files removed, and deletes their MediaInfo, media manager, and media server data. Both name the library or the path they act on and list what will be removed before they ask, and neither touches a file on disk. [Remove a library](../../guides/your-library/add-a-library.md#remove-a-library) says what stays.

A purge runs in the background as {task:b4631100}, because the purge of a large library takes minutes. Its dialog shows how far it is until it ends, and when you close the dialog, the purge goes on and {page:Tasks} shows its progress. It waits for a scan of the library that is running, and no scan starts while it runs. When you check *Also permanently delete all scanned data for this library* in *Delete Library*, or *Also permanently delete all scanned data for this path* in *Delete Path*, the purge runs first and removes the library or the path once it is done, so a purge that stops partway leaves the library or the path in place, and you can purge it again to remove the rest.

## Work folders

A folder outside every library that a task ran on shows here, with its file count, when it was last used, a link to its files, and *Remove*. *Remove* purges the work folder's scanned data with {task:b4631100} and then removes the work folder, and its dialog shows the purge's progress. The files on disk stay. This section only appears while {setting:tasks_outside_libraries} on {page:Settings.General} is *Allowed*, or while an earlier work folder is still here.

## Pitfalls

### A library added to config.json by hand does not appear
<!-- earlier name: every-change-is-refused-after-a-restore -->

Tabularr keeps your libraries in its database, and this page is where you add, change, and remove them. After every change, Tabularr writes a copy of them to `libraries-and-connections.json` in its data folder, which only a new database reads. A library you add to that file or to `config.json` by hand changes nothing, so add it here. [Where the libraries and connections are kept](backups.md#where-the-libraries-and-connections-are-kept) says more.

### A path in Tabularr's own folders is refused

A library path can't be Tabularr's data folder or program folder, contain either of them, or be inside Tabularr's own files in the data folder, such as `tasks` or `databases`. Otherwise a task could change the files Tabularr itself runs. A folder of your own inside the data folder, such as `media`, is fine.

A folder on the system's PATH and a folder listed under `tools.trusted_folders` are refused the same way, and so are `C:\Windows` and `C:\Program Files` on Windows, where Tabularr can write to them. Another way to reach a refused folder is refused too, such as a share, a drive letter, or a link.

### A path says Limit reached

Linux only lets Tabularr watch a set number of folders, and this path would go over the limit. Its changes wait for the next scan. {page:Settings.Status} names the paths and the commands that raise the limit, and [Scan and update](../../guides/your-library/scan-and-update.md#when-a-library-has-too-many-folders-to-watch) walks through them.

### A path shows a dot and cannot be opened

The share isn't mounted, the drive letter belongs to another user, or Tabularr isn't allowed to read the folder. A scan skips such a path and keeps what it already indexed there. [When the path does not open](../../guides/your-library/add-a-library.md#when-the-path-does-not-open) and [Libraries on network storage](../../guides/your-library/libraries-on-network-storage.md) cover the causes.

### Films sit loose in a movie path

A movie path needs no setting for films kept directly in it, such as `/media/Movies/Heat (1995).mkv`. On *Directly Under Path* each folder directly under the path is a title and each video file there is a title of its own, so loose films and title folders mix freely. A subtitle, an NFO file, or a poster named after the film, such as `Heat (1995).en.srt` or `Heat (1995)-poster.jpg`, belongs to the film's title, and another file there that is not a video belongs to no title. A folder holding several films, such as a trilogy, needs *Directly Under Folder* under *Title Folder Exceptions*. Radarr keeps every film in a folder of its own, so it never links a loose film, and Tabularr reports no fault for that. [Films kept loose](../../guides/your-library/add-a-library.md#films-kept-loose) shows each layout.

### A Series path warns about episode files

{page:Settings.Status} names a *Series* path whose episode files sit directly where its series folders belong, with how many there are and one of them, because each such file becomes a title of its own with no series and no episodes. Move the files into a folder named for their series, and the item clears after the next scan. When the path keeps its series at another depth, the item's *Edit Path* opens the path, where *Series Folders* sets the depth. A movie path and a path of the *Other* type keep such files on purpose and never get the item.

### A music path lists each artist as one album

The path looks for titles *Directly Under Path*, while Lidarr keeps each album folder inside its artist folder. A new path starts on *One Folder Down* once its *Media Type* is *Music*, so this only happens to a path saved before that, or set by hand. When the path is a Lidarr root folder, {page:Settings.Status} names it after the next scan, and its *Edit Path* opens the path on *Title Folders*. [Where the title folders sit](../../guides/your-library/add-a-library.md#where-the-title-folders-sit) shows each layout.
