---
title: Sonarr, Radarr, and Lidarr
description: Connect your media managers and every title gains what they know, from its monitored state to each file's quality, and they rescan whatever Tabularr moves or renames.
order: 1
start: 3
where:
  - Settings → Connections
  - Settings → Libraries
covers:
  - page:Settings.Connections
  - page:Settings.Libraries
  - src/Connections/Servarr/ServarrModule.php
  - src/Web/Views/pages/settings/connections.php
  - src/Web/Views/partials/settings/connections/connection-modal.php
  - src/Web/Views/partials/settings/connections/table.php
  - src/Web/Views/partials/settings/connections/path-mapping-modal.php
  - src/Web/Views/partials/settings/metadata/section-metadata-priority.php
  - src/Web/Views/partials/settings/libraries/path-modal.php
  - src/Connections/Registry/ScanRequests.php
  - src/Library/Scanner/FolderIdParser.php
  - src/MetadataProvider/Models/TvdbId.php
  - setting:metadata.required_series_providers
  - setting:metadata.source_precedence
  - setting:tasks.default_rename_in_media_manager
  - task:0a44d5f0
  - task:eb7dd9e5
  - task:cff71ed8
  - task:b03d51b3
  - task:3fc27da9
help:
  - dialog:connection#add-the-connection
  - dialog:connection-path-mappings#when-it-sees-your-files-by-another-path
---

## What a connection adds

Sonarr, Radarr, and Lidarr each know things about a title that its files do not:

- Whether the title is monitored, and its quality profile.
- Each episode's title and air date, and which file holds it. Tabularr puts each file on the episode Sonarr has it on, whatever its file name says.
- Each file's quality, release group, and custom format score.

A connection reads all of it into the *Media Table*, where it becomes columns, filters, and the title's *Sources* tab.

An episode's air date is the day it aired where it was broadcast, as TVDB and your media server show it. A movie's *Release Date* is its premiere, and Radarr's digital or disc release shows apart as *Home Release*. An album's *Added* date is the day Lidarr added its first track, not the day it added the artist.

A movie's *Collection* is the one Radarr puts it in, and TMDB's where Radarr names none. Where neither names one, it is the set in the movie's NFO file, once a library path reads NFO files.

A connection also works the other way. When a task moves, renames, or deletes a file, Tabularr asks the media manager that owns the title to rescan it, so it never loses track of a file Tabularr changed. *Scan Requests*, below, can turn that off.

| App | Holds | Port |
|---|---|---|
| Sonarr | Series | 8989 |
| Radarr | Movies | 7878 |
| Lidarr | Albums | 8686 |

Every connection is optional, and a library works the same without one. Tabularr changes a title in a media manager only through an action or a task that says so, such as *Edit Title* in a title's panel, or {task:b03d51b3} when you choose to remove the title from Sonarr as well. {task:3fc27da9} adds titles a media manager lost back to it, with the root folder, quality profile, and monitoring it held them with.

## Versions it works with

Tabularr talks to Sonarr and Radarr through version 3 of their API, and to Lidarr through version 1 of its own. It works with these versions, in containers and installed on Debian.

| App | Versions |
|---|---|
| Sonarr | 4.0.20 and 5.0.0. Sonarr 5 is a preview, from Sonarr's develop branch |
| Radarr | 6.3.0, 6.4.4, and 7.0.3 |
| Lidarr | 3.1.0, and 3.2.0 from Lidarr's nightly branch |

An older version that serves the same API may work, but this page cannot promise it. A version that stops serving the API Tabularr speaks fails *Test Connection*, and the message says so.

## Add the connection

1. Open {page:Settings.Connections} and choose *Add Connection*.
2. Under *Found Services*, choose Sonarr, Radarr, or Lidarr when the dialog found it, which fills in its address and port. Otherwise choose media managers as the kind, then which of the three it is.
3. Fill in the rest of the form and choose *Save Connection*.

*Found Services* asks this computer for each app at its usual port when the dialog opens. To look on another machine, type its name or address beside *Search* and choose it. An app on another port, or behind a URL path, is not found, so choose its kind and type its address.

| Field | What to enter |
|---|---|
| *Display Name* | The name lists show, such as Sonarr. A second Sonarr, such as one for 4K, needs a name of its own. |
| *Address or Host* | The address Tabularr reaches Sonarr at, with no `http://` and no port. [Choose the address](#choose-the-address) says which one to use. |
| *Port* | Filled in with the media manager's usual port, such as 8989 for Sonarr. Change it when yours differs. |
| *Base URL Path* | Fill it in only when you open Sonarr at an address like `http://host:8989/sonarr`, which is Sonarr's URL Base. Most setups leave it blank. |
| *Web URL* | The address you open Sonarr at in a browser, with `http://` or `https://`. The links that open a title in Sonarr use it. When it is blank, the links use the address above, with its port and its base path. |
| *API Key* | Sonarr's API key, from *Settings → General* in Sonarr, under *Security*. Radarr and Lidarr keep theirs in the same place. The line under the field says so, and once the address is filled in, its link opens that page in Sonarr. |
| *Enabled* | On for a new connection. Off keeps the connection and its data, and Tabularr asks nothing of Sonarr. |
| *Use SSL* | Off for a new connection. Turn it on when Sonarr answers only on `https://`. |
| *Scan Requests* | Labeled with the media manager's name, such as Sonarr Scan Requests. It asks Sonarr to rescan a title when its files change, so Sonarr keeps pointing at the right files. *All Changes* is the default, and the next section explains the choices. |
| *Allow Changing File Qualities* | Under the permissions in the dialog, such as Sonarr Permissions, and off until you turn it on. It lets {task:fa5b0d84} give a file it renames the quality its new name carries, so a rename in Sonarr or Radarr does not put the old quality back. [What each permission changes](../../manual/settings/connections.md#what-each-permission-changes) lists every permission. |
| *Allow Adding Release Profiles* | Under the same permissions, and off until you turn it on. It lets {task:9c14f09e} add the release profile that keeps a title to one release group, streaming service, or word |

*Save Connection* tests the connection first, and it stays disabled until that test and the save have answered. When the test fails, nothing is saved and the dialog says why, such as a refused key. A second *Save Connection* with nothing changed saves it anyway, for an app you are still setting up.

*Test Connection* runs the same test without saving. After that Tabularr checks every connection in the background, and a connection that stops answering shows *Unavailable* in its row and on {page:Settings.Status}.

### Choose the address

The address is the one Tabularr reaches Sonarr at, which depends on where each of them runs. Inside a container, `localhost` is the container itself, so an app in a container gets a refused connection at `localhost`.

| Tabularr runs | Sonarr runs | *Address or Host* |
|---|---|---|
| Installed on a computer | On the same computer, installed or in a container | `localhost` |
| Anywhere | On another computer | That computer's address, such as `192.168.1.30` |
| In a container on host networking | On the same computer | `localhost` |
| In Docker | On the same computer, outside Tabularr's Compose file | The computer's address, such as `192.168.1.20` |
| In rootless Podman 5 | On the same computer | `host.containers.internal` |
| In rootless Podman 4 | On the same computer | The default gateway, with the quadlet line in [Reach a program on this computer](../getting-started/install-with-rootless-podman.md#reach-a-program-on-this-computer) |
| In Docker Desktop | On the same Mac or Windows computer, installed or in a container | `host.docker.internal` |
| In the same Compose file as Sonarr | In that Compose file | Sonarr's service name, such as `sonarr` |

[The computer's address](../monitoring/uptime-monitors.md#the-computers-address) says how to find it. Rootless Podman 5 gives a container that same address, so from there it reaches the container itself, and `host.containers.internal` is the way back to the computer. A Sonarr in a container is reached only on the ports it publishes, such as `8989:8989` in its own compose file. Under Docker Desktop, `host.docker.internal` also reaches a port published only on this computer, such as `127.0.0.1:8989:8989`. A container on host networking, set with `network_mode: host` in a compose file or `--network host`, shares the computer's own addresses, so `localhost` there is the computer.

A URL base that no longer matches Sonarr's own, or a proxy in front of it, answers "not found" for everything it does not know. Tabularr takes "not found" for a title as the title being gone only when the same address also answers as Sonarr, so *Delete Title* stops with an error that names the URL base and the proxy rather than going on as if Sonarr no longer had the title. A page in place of a list, such as a sign-in page from a proxy, counts as a failed read and empties nothing.

## Choose what it is told

*Scan Requests* decides which changes Tabularr reports, so the media manager rescans the titles they touch.

| Choice | The media manager rescans after |
|---|---|
| *All Changes* | Everything below, and a changed file a scan finds that the media manager does not list, such as a file renamed by hand |
| *Tabularr's Changes* | A move, a rename, a delete, or a task's new file, a title folder Tabularr renamed, and a title moved to the trash |
| *Off* | Nothing, unless you ask for it |

Whatever you choose, when a scan finds a changed file that the media manager does not list yet, the next *Library Scan* reads that title again, so the file shows up once the media manager finds it on its own. Only *All Changes* also asks the media manager to rescan each of those titles, and more than 25 such titles at once queues another run for the rest, chained until every one has been asked. A title whose file is still being copied waits for its copy. Tabularr never asks the media manager on its own to rescan the whole library, because that reads every title it holds. The one exception is a track that lies loose in a Lidarr root folder, outside any artist's folder, because Lidarr rescans the whole root folder for it, so a task asks Lidarr for that rescan once, when the task ends, however many such tracks it changed.

Lidarr can add an artist it doesn't have when a rescan finds files of one. A rescan that Tabularr sends on its own asks it not to, so Tabularr does not bring back an artist you deleted in Lidarr while you kept the files. {task:eb7dd9e5}, when you start it, and the rescan in the connection's menu leave that to Lidarr.

With *All Changes*, a file still being copied, such as a title Sonarr is moving to another drive, is asked about once the copy has finished, so Sonarr does not record part of it. A title still in use after 12 hours is asked about anyway. {setting:tasks.default_check_file_use} turns that wait off.

A task you start can still ask for a rescan with its *Ask Connections to Rescan* option, whatever this choice says. Each rescan runs after the file work is done, and a rescan that fails never fails the task. A dry run sends nothing.

## Give it its library paths

A connection only feeds the library paths you link it to. Open {page:Settings.Libraries}, edit a path, and choose the connection under *Media Manager*. A path holds one media manager, and the list offers only those that fit the path's *Media Type*: Sonarr for *Series*, Radarr for *Movie*, and Lidarr for *Music*.

The *Bound To* column on {page:Settings.Connections} counts the paths that name each connection, and *Not bound* marks one that no path names yet. *Could not read* there means Tabularr could not read the library paths, so it can't count them.

The first path you give a connection queues {task:0a44d5f0} over the libraries it now serves, so titles Tabularr already holds get its data without waiting. You can cancel that run in the task queue, and the next *Library Scan* then asks the connection once about each title it has no data for. The same happens when you turn a connection back on or choose it on another path later.

[Add a library](../your-library/add-a-library.md) covers the rest of the path dialog.

## When it sees your files by another path

Sonarr often runs in a container where your series sit under `/tv` while this machine sees `/media/Series`. Tabularr then needs a path mapping, or it matches none of the files Sonarr reports.

Open the connection's menu on {page:Settings.Connections} and choose *Manage Path Mappings*. *Detect Mappings* asks Sonarr for its root folders and fills in a row for each one it can pair. Check each row, choose *Test Mappings* to count the files each one reaches, then choose *Save Mappings*.

| Path Tabularr uses | Path the other service reports |
|---|---|
| `/media/Series` | `/tv` |
| `/media/Anime` | `/anime` |

A folder both see at the same path needs no row. [Libraries on network storage](../your-library/libraries-on-network-storage.md#when-another-app-sees-the-share-by-another-path) has more on shares that two machines reach differently.

## How a title is matched

The first scan after you connect finds each title's series, movie, or artist. A title folder that carries an ID, such as `{tvdb-81189}`, `{tmdb-603}`, or `[imdbid-tt0133093]`, is found by it. Any other title is found by its path, through the path mappings. Once found, a title is found by the ID Tabularr stored, so a later rename in Sonarr keeps the match. Radarr keeps every film in a folder of its own, so a film kept loose directly in a movie path, such as `/media/Movies/Heat (1995).mkv`, is never matched to Radarr, and Tabularr reports no fault for it.

A title that Sonarr, Radarr, or Lidarr imported in the last day, such as a new series whose folder name carries no ID or a new album, is found through that program's history first, because the record of the import names the series, movie, or artist it went into. That saves the scan from listing every series, movie, or artist Sonarr, Radarr, or Lidarr holds, which takes from a few seconds to two minutes in a large library. A title the history does not name is found by its path, as above.

A scan that reaches a connection and matches none of its titles, or none of the titles in a library folder of at least 10 titles, looks for those titles in the list of everything Sonarr or Radarr holds, by the TVDB or TMDB ID each title has. When Sonarr or Radarr holds them in another folder of its own, such as `/movies/Kids`, the path mapping is wrong: the scan writes a warning to {page:Settings.Events} that names that folder, and the titles stay managed by Sonarr or Radarr. When it does not hold them, because nobody added them there or someone deleted them there, nothing is wrong with the mapping, so no warning is written. When none of the titles has an ID, and for Lidarr, which lists artists rather than albums, the warning says that a missing or wrong path mapping is the usual cause. The closing lines of the scan and of {task:0a44d5f0} say it too.

### When Sonarr gets its series from TMDB

Sonarr reads its series from TVDB, but some people put a proxy in front of Sonarr, or run a changed copy of Sonarr, so that it reads some series or all of them from TMDB or from an anime site instead. Such a Sonarr still fills in the field where Sonarr keeps a series' TVDB ID. For a series that TVDB lists, it fills in the real TVDB ID. For a series that TVDB does not list, it fills in a number of its own, such as one of ten digits or a negative one, which is no TVDB ID at all.

Tabularr does not take such a number for a TVDB ID, so it never writes it into an NFO file, a folder name, or a list of your titles. The series is found on TMDB by the TMDB ID that Sonarr holds, and the Sonarr section of the title's panel shows *None* in its *TVDB ID* row, with a line below that says why. The episodes are matched by their names and air dates, so files that Sonarr numbers in TMDB's order still find their episodes on TVDB.

When most of your series come from TMDB this way, choose TMDB in {setting:metadata.required_series_providers}, in the *Title Matching* section of {page:Settings.Metadata}, so that the {page:ReviewMatches} page asks you to confirm those series on TMDB rather than on TVDB, which does not list them. A series that Tabularr read before it learned this keeps the old number until {task:df67aee3} reads Sonarr again.

Lidarr is matched album by album. An album folder outside the artist folder Lidarr expects, as Picard or beets lay out a library, still finds its artist by the MusicBrainz ID in its tags or by the folders Lidarr reports for its tracks. Once an album is found, Tabularr keeps the Lidarr artist it was found under, so when a file of the album changes later, the scan reads that one artist rather than listing every artist Lidarr holds.

## Keep the table up to date

A scan asks the media managers about the titles whose videos or audio changed. An NFO file or an image another program wrote beside them changes nothing a media manager tracks, so it asks nothing. {task:0a44d5f0} asks Sonarr, Radarr, and Lidarr about every title you run it on again, which suits a fix on their side, such as a movie you matched again in Radarr. It is in *Run Task*, and under *Get Latest Data* in a path's menu on {page:Settings.Libraries}.

When you delete an artist in Lidarr and keep its files, Tabularr goes on showing its albums as Lidarr's until it has read all of Lidarr twice and found neither the album nor the artist. Run {task:0a44d5f0} on the whole music library twice to see it at once.

{task:eb7dd9e5} asks the connections that cover a title to rescan it, and reads the title again once its media manager's rescan ends. The connection's own menu also offers a rescan of its whole library, which Sonarr, Radarr, and Lidarr run without Tabularr waiting.

## Rename to the names Sonarr and Radarr choose

{task:cff71ed8} gives each file the name Sonarr or Radarr suggests for it. Its *Rescan Titles First* option, on by default, rescans the title before the rename, so the suggestion reflects the file as it is now.

{setting:tasks.default_rename_in_media_manager} does the same at the end of any other task. A task that changed a file, such as one that removed an audio track, then queues the rename for the titles it changed. The renaming happens only when *Ask Connections to Rescan* is on for that run.

> [!NOTE]
> **A file Sonarr or Radarr has not read again keeps its name.** They re-read a file only when its size changes, so a rename after an edit that kept the size is skipped, and the task says which languages they still list.

A file that {task:180674e4} gave a shorter name keeps it too, unless the task's *Rename Shortened Files* is on, because Sonarr and Radarr would suggest the long name again.

The rename tasks work on Sonarr and Radarr titles only, so they skip music.

---

## Which source wins

A media manager and a media server can disagree about a title, such as its rating or its genres. *Metadata Priority* on {page:Settings.Metadata} ranks the sources, and for each field the first source with a value wins. It is an advanced section, so turn on *Show Advanced* in the page header to see it. Sonarr, Radarr, and Lidarr rank first until you move another source above them with its arrows and choose *Save* at the top right of the page. [Names and episode numbers in each app](names-and-episode-numbers-in-each-app.md) shows the settings of each app side by side.

[Plex, Jellyfin, and Emby](plex-jellyfin-and-emby.md) covers the media servers, and [Triggers from other apps](triggers-from-sonarr-and-radarr.md) runs a task on each file a media manager imports.
