---
title: Plex, Jellyfin, and Emby
description: Connect your media servers and every title shows what they know about it. With Scan Requests on, each server also hears about the folders Tabularr changed, so it never needs a full library scan for them.
order: 2
where:
  - Settings → Connections
  - Settings → Libraries
covers:
  - page:Settings.Connections
  - page:Settings.Libraries
  - page:Settings.Scanning
  - page:Settings.Tasks
  - src/Connections/Plex/PlexModule.php
  - src/Connections/Jellyfin/JellyfinModule.php
  - src/Web/Views/partials/settings/connections/connection-modal.php
  - src/Web/Views/partials/setup/connections-apps.php
  - src/Web/Views/partials/settings/connections/table.php
  - src/Web/Views/partials/settings/connections/path-mapping-modal.php
  - src/Web/Views/partials/settings/metadata/priority-list.php
  - src/Web/Views/partials/settings/libraries/path-modal.php
  - src/Connections/Registry/ScanRequests.php
  - src/Connections/Registry/FolderWatchStatus.php
  - src/Web/Services/MediaServerFolderCheck.php
  - setting:metadata.source_precedence
  - setting:library.media_server_notify_gap_ms
  - setting:tasks.file_use.playback_enabled
  - task:035ebe58
  - task:73a56416
  - task:b299c95a
  - task:eb7dd9e5
  - task:aaae34bd
---

## What a connection adds

A media server knows how it presents each title: its name and summary there, its ratings, genres, labels, and collections, its editions, and whether it can find each file. A connection reads that for every title Tabularr tracks, and the *Media Table* gains a column group per server.

In return, the server can hear about each change Tabularr makes. With *Scan Requests* on, when a task renames, moves, or replaces a file, Tabularr asks every server that holds the folder for a library scan of that title's folder, which reads the disk for what was added, moved, or removed, and for no metadata refresh.

| Server | Port |
|---|---|
| Plex | 32400 |
| Jellyfin | 8096 |
| Emby | 8096 |

A connection reads only the libraries that overlap a library path of yours, and only the titles Tabularr tracks. A scan stores nobody's watch history or ratings. Only {task:eaed39c0} does, in a file only Tabularr can read, when you run it.

Before the first scan, *Setup* asks your servers how many movies, episodes, and tracks their libraries hold, one server after another until every new folder is counted. It asks for the totals only and reads no title. [Your first hour](../getting-started/your-first-hour.md#run-the-first-scan) says what the count shows.

## Add the connection

1. Open {page:Settings.Connections} and choose *Add Connection*.
2. Under *Found Services*, choose Plex, Jellyfin, or Emby when the dialog found it, which fills in its address and port. Otherwise choose media servers as the kind, then Plex, Jellyfin, or Emby.
3. Sign in, or paste a key. For Plex, choose *Sign In with Plex*. For Jellyfin and Emby, enter the username and password of an administrator of the server and choose *Sign In*, or for Jellyfin choose *Use Quick Connect*. The next section has each. To paste a key instead, enter it under *API Key*, as [Create a Jellyfin or Emby key](#create-a-jellyfin-or-emby-key) shows.
4. Fill in the rest of the form and choose *Save Connection*.

*Found Services* asks this computer for Plex at port 32400 and for Jellyfin and Emby at port 8096 and at their https port 8920 when the dialog opens. When a machine runs both Jellyfin and Emby, one of them answers at 8096 and the other usually at 8097, so when one answers at 8096, the dialog also asks 8097 for the other. It asks even when the one at 8096 is already connected, so the other stays in the list until you connect it too. To look on another machine, type its name or address beside *Search* and choose it. Setup's *Connections* step looks the same way and lists what it found as rows, as [Your first hour](../getting-started/your-first-hour.md#connect-your-apps) shows.

| Field | What to enter |
|---|---|
| *Display Name* | The name lists show, such as Plex. |
| *Address or Host* | The address Tabularr reaches the server at, with no `http://` and no port. [Choose the address](sonarr-radarr-and-lidarr.md#choose-the-address) says which one to use, the same way it does for Sonarr. |
| *Port* | Filled in with the server's usual port. Jellyfin and Emby both start at 8096, so one of them has another port when both run on one machine. |
| *Base URL Path* | Jellyfin and Emby only. Fill it in only when you open the server at an address like `http://host:8096/jellyfin`, and leave it blank otherwise, as most setups do. Plex never sits under a path, so its dialog has no such field. |
| *Web URL* | The address you open the server at in a browser, with `http://` or `https://`. The links that open a title on the server use it. When it is blank, the links use the address above, with its port and its base path. |
| *Username* and *Password* | Jellyfin and Emby only, for the sign-in. Tabularr sends them to the server once and keeps neither. |
| *API Key* | Blank after a sign-in, which keeps the key it found or makes the key at the save. Otherwise, for Plex, your Plex token: in Plex Web, open any title's menu and choose Get Info, then View XML, and the address that opens ends with the token after `X-Plex-Token=`. For Jellyfin and Emby, a key you create in the server, which the line under the field names and links to. A saved key shows as dots and *Saved*, and the field stays blank to keep it. |
| *Enabled* | On for a new connection. Off keeps the connection and its data, and Tabularr asks nothing of the server. |
| *Use SSL* | Off for a new connection. Turn it on for a server that answers only on `https://`. |
| *Scan Requests* | Labeled with the server's name, such as Plex Scan Requests. It asks the server to scan a folder when its files change, so new files appear there without waiting for the server's own scan. *Off* is the default, and a later section explains the choices. |
| *Allow Setting Folder Times* | Plex only, on for a new connection. When Tabularr moves or renames a title folder, or asks Sonarr or Radarr to rename one, it sets the modified time of the folder and the folders inside it, because Plex reads the subtitle files beside the videos again only in a folder whose modified time changed. [Connections](/manual/settings/connections#allow-setting-folder-times) says more. |
| *Allow Writing Watch History* | Lets {task:56b77da5} put a saved watch history back on this server, and lets {task:79e7bc1a} put back the marks an order change moved. Off until you turn it on. {task:eaed39c0} only reads and works without it. |
| *Allow Setting Episode Orders* | Plex only. Lets {task:79e7bc1a} set the order a series follows. Off until you turn it on. The preview works without it. |
| *Allow Changing Library Agents* | Plex only. Lets *Add to Plex* on {page:Settings.Metadata} give the libraries you check another metadata agent, as [Tabularr Metadata Provider](tabularr-metadata-provider.md) shows step by step. Off until you turn it on. |
| *Allow Locking Metadata* | Lets {task:20c92dd9} and {task:f716a4f8} lock and unlock titles and summaries. Off until you turn it on. A dry run works without it. |

The four rows from *Allow Writing Watch History* on are the connection's permissions, which stand under a heading with the server's name, such as Plex Permissions. Each says what Tabularr may change in the server, and reading needs none.

*Save Connection* tests the server before it saves, and it stays disabled until that test and the save have answered. If the server is down right now, the test fails, and pressing *Save Connection* again without changing anything saves it anyway.

## Sign in instead of copying a key

Each media server offers a sign-in in the dialog, and each takes a pasted key too. The sign-in comes first, then a line that says OR, then *API Key*, so you use one or the other. Tabularr keeps the key a sign-in gives it, and never your password.

### Sign In with Plex

*Sign In with Plex*, under *Display Name* and above *API Key*, opens Plex's own sign-in page in a window of its own. In the Tabularr desktop app the page opens in your web browser instead, and the dialog says so before it opens. Sign in there with your Plex account. The window then closes, or in the desktop app plex.tv says only that you signed in and that you may close the window, which is when you come back to Tabularr's window, and the dialog lists the servers your account owns or has been shared, each with the addresses Plex knows. The first address of your own server is filled in for you. Choose another from the list when Tabularr should reach the server another way, such as a local address over plain http. A server someone shared with you lists its local addresses as secure ones only, because a local address on their network may be a different computer on yours.

<!-- fold What is a secure address? -->

An address marked Secure is a `plex.direct` name, which reaches the same server over https with a certificate Plex issues. A router that blocks such names, often called DNS rebinding protection, makes them fail, and the plain local address works there.

<!-- /fold -->

When the window does not close by itself, close it and choose *Continue* in the dialog.

When this computer reaches the internet through a proxy, enter Plex by its address, such as `192.168.1.30`, rather than by its name. Plex sends Tabularr on to a `plex.direct` name, and behind a proxy Tabularr carries your token there only when you entered the address that name spells out, so a server entered by name fails its test.

<!-- fold How do I know whether this computer uses a proxy? -->

A proxy is a machine that passes on a computer's web requests for it, often set up at work or school. Tabularr uses one only when its service has the `http_proxy`, `https_proxy`, or `all_proxy` environment variable set. If you never set one, Tabularr uses none, and either the address or the name works.

<!-- /fold -->

A Plex found in *Setup*'s *Connections* step offers *Sign In with Plex* above its key. It opens the dialog above on that server's address and starts the sign-in at once, and the dialog picks that same server among your account's.

The key stays in Tabularr. *API Key* says the key came from the Plex sign-in, and *Show API key* reveals it. Changing the address afterwards keeps the key behind, because it belongs to the server you signed in to, so sign in again or enter a key.

Each sign-in appears on plex.tv as a device named Tabularr, which you find in Plex Web under *Settings*, then Authorized Devices under your account. When you sign in again and save, Tabularr removes the device of the sign-in the connection held before, when Tabularr's own sign-in created that device and no other connection in Tabularr uses it. A connection whose token you pasted has no such device, so nothing is removed for it. When plex.tv does not remove the earlier device, because it refused or did not answer, the connection is still saved with its new token, and the message after the save and a *Warning* on the *Events* page say that the earlier device is still listed. Remove it yourself then: open Plex Web at app.plex.tv, select *Settings*, then Authorized Devices, and remove the older device named Tabularr, because the newest one is the device the connection uses now.

A sign-in you do not save removes its device too. Tabularr removes the device named Tabularr that the sign-in created on plex.tv in each of these cases:

- You close the dialog without saving.
- You leave the sign-in unsaved for an hour.
- You sign out of Tabularr before you save.

This also holds when you approved the sign-in on Plex's page but closed the dialog before it listed your servers. A sign-in you approve only after you closed the dialog is no longer asked about, so remove its device in Plex Web. When plex.tv does not remove the device, a *Warning* on the *Events* page says so, and you remove it in Plex Web under *Settings*, then Authorized Devices.

### Sign in to Jellyfin or Emby

Jellyfin and Emby sign in at the address you entered, so fill in *Address or Host* and *Port* first. The sign-in then sits above *API Key*, with a line that says OR between them, because either one connects.

1. Enter the username and password of an administrator of the server, the account you sign in to its dashboard with.
2. Choose *Sign In*. The line under it says the server accepted the sign-in, or why it did not, and the password field empties either way.
3. Leave *API Key* blank and choose *Save Connection*.

The save creates an API key named Tabularr in the server, stores that key, and signs out of the server again. You find the key in Jellyfin under Dashboard, then API Keys, and in Emby under *Settings*, then API Keys. Closing the dialog or leaving the page without saving signs out and creates no key, and so does a sign-in left unsaved for an hour. After that hour, *Save Connection* asks you to sign in again.

*Use Quick Connect*, for Jellyfin only, signs in without a password. It needs Quick Connect turned on in Jellyfin under Dashboard, then *General*, which is how Jellyfin ships. The dialog shows a six-digit code. The *Open Quick Connect* link opens the Quick Connect page of your Jellyfin profile, where you enter the code, and then you choose *Continue* in the dialog. The account that approves the code must be an administrator. The save then works as it does after a password.

A Jellyfin or Emby found in *Setup*'s *Connections* step shows *Username* and *Password* in its row, and *Connect* signs in, tests the server, and saves the connection with its new key. *Use Quick Connect* on a Jellyfin row opens the dialog on that row's address and shows the code there. Under the sign-in, past the line that says OR, the row also has *API Key* with a *Connect* of its own, for a key you created yourself.

A connection you edit later keeps its key until you sign in again or enter another one. Signing in again creates a new key named Tabularr, and the save deletes the key the connection held before from the server's list of API keys, when Tabularr created that key by a sign-in and no other connection in Tabularr uses it. A program you copied that key into then stops connecting, so the connection's dialog says this beside the sign-in, before you sign in again. Tabularr records each key it creates when it saves the connection, and a key it has no record of is never deleted, which is every key you pasted, even one you named Tabularr. When the server does not delete the earlier key, because it refused or did not answer, the connection is still saved with its new key, and the message after the save and a *Warning* on the *Events* page say that the earlier key is still in the server's list. Delete it yourself then: in Jellyfin under Dashboard, then API Keys, and in Emby under *Settings*, then API Keys. It is the older key named Tabularr, because the newest one is the key the connection uses now.

<!-- fold Why does Tabularr keep a key and not my password? -->

A password opens everything your account may do, and you may use it elsewhere. A key opens only this server, Tabularr can use it without asking you again, and you can delete it in the server at any time without changing your password.

<!-- /fold -->

## Create a Jellyfin or Emby key

Instead of signing in, you can create a key in Jellyfin or Emby yourself and paste it. The line under *API Key* says where, and its link opens that page on the server at the address you entered. In *Setup*'s *Connections* step, the row shows the same field and the same line under its sign-in.

1. In Jellyfin, open Dashboard, then API Keys. In Emby, open *Settings*, then API Keys.
2. Add a key and name it Tabularr, so you know later what uses it.
3. Copy the key, paste it into *API Key*, and choose *Save Connection*, or *Connect* in *Setup*.

The account that creates the key must be the server's administrator. Tabularr stores the key and no password, and a connection that already holds a key keeps it, however the key was made.

<!-- fold What is an API key? -->

An API key is a long code one program gives another so it can use it without a person's password. You can delete it in the server at any time, which disconnects Tabularr, and create a new one to connect it again.

<!-- /fold -->

## Choose its library paths

A new server is not used for any library until you say so. Right after *Save Connection*, the dialog lists your library folders, with the ones the server's own libraries hold already checked. For each folder you check, Tabularr shows the server's posters and metadata, and with *Scan Requests* on, asks the server to scan when files change. *Add* gives the checked folders this server, and the *Skip* button leaves them for later.

When the server has none of your folders, the dialog says so. The usual cause is that the server sees them under another path, such as `/data/movies` inside Docker. Add a path mapping with *Manage Path Mappings* in the connection's menu, then check the folders on {page:Settings.Libraries}.

*Add* also queues {task:035ebe58}, {task:73a56416} or {task:b299c95a} over the libraries those paths belong to, so titles Tabularr already holds get this server's data without waiting. You can cancel that run in the task queue, and the next *Library Scan* then reads those libraries from this server once. The same happens when you turn a server back on or check it for another path later.

From then on, each path's *Media Servers* on {page:Settings.Libraries} decides which servers supply its metadata and receive its scan requests. A path can name several servers, and a path with none checked is left alone by every server. When you enter a new path there, the dialog asks each server which folders it holds and checks the servers that hold it. A film kept loose in a movie path, with no folder of its own, is found on each server by its file, so it links to the server as a film in a folder does.

> [!NOTE]
> **A server holds a path only where its own libraries do.** A path checked for Plex is read only where a Plex library covers it, so a path whose folders Plex holds in part is read in part.

## A series with more than 999 episodes in Plex

A Plex library of TV shows that holds a series numbered past episode 999 needs the scanner named Plex TV Series. The scanner is the part of Plex that reads the season and episode from each file's name. Plex TV Series reads a file named by its number in the whole series, such as `Show (2000) - 1001 - The Return.mkv`, as season 1, episode 1001, which is also the number Tabularr writes in such an episode's NFO file. The older Plex Series Scanner reads such a number up to 999, so the episodes from 1000 on do not show in Plex, and Plex gives no message about them. A file named with its season and its episode, such as `Show (2000) - S01E1001 - The Return.mkv`, is read right by both scanners.

To see which scanner a library uses, open the library's settings in Plex Web and look at the Scanner setting on their *Advanced* tab. Plex no longer develops the Plex Series Scanner, and a library made with it keeps it until someone changes that setting.

<!-- fold Why does Plex number these episodes from the whole series? -->

A long series, such as an anime that runs for years, is often numbered from its first episode to its last with no seasons, so its files carry numbers like 1001. Plex puts each such episode in season 1 at that number. Sonarr names a series' files with these numbers when the series' type in Sonarr is Anime.

<!-- /fold -->

## Tell it what changed

*Scan Requests* decides which changes Tabularr reports to this server.

| Choice | The server is asked to look at |
|---|---|
| *Off* | Nothing, unless you ask for it |
| *Tabularr's Changes* | The folders of the files a task moved, renamed, deleted, or wrote |
| *All Changes* | Those, and the changes a scan finds, such as a Sonarr import, a file deleted outside Tabularr, or a folder moved outside Tabularr |

A scan that finds new, changed, or gone videos, audio, or subtitles in more than 25 of a server's folders sends that server nothing, because a server told part of a batch is worse off than one told nothing, and the server's own scan covers bulk changes. Two connections to one server share the 25, because the server takes the requests of both. That holds when the two reach the server by different addresses too, such as its IP address and its `plex.direct` name, or once with https and once without, because Tabularr tells servers apart by the ID each server answers with when you save its connection. Folders where only NFO files or images changed do not count toward the 25, and neither do folders that only NFO files or images were moved out of. Jellyfin and Emby are sent up to 25 of them as well, and more than that are left to the server's own scan. Plex is not asked about them at all, because a Plex scan does not read NFO files or images, and the scan's log says so. A task's own changes are always sent, and past 25 title folders on one server as one library scan of the whole library when the task ends.

When the server does not watch its own library folders and *Scan Requests* is not *All Changes*, a gray line under its *Scan Requests* choice, in the *Update* column of {page:Settings.Connections}, names the changes it misses until its next scan. Hover over the line for the reason. To fix it, turn on folder watching in the server or choose *All Changes*. Setup's *Connections* step gives the same warning under *Scan Requests* in its *Choices for Every Connection* section, with the server's name.

Plex is sent a library scan of the folder of each title a task changed, once in the task, in every library that holds it. A folder that no Plex library holds is skipped with a warning, and never widened to a whole library. When Tabularr moves or renames a title folder, it sets the modified time of the new folder and the folders inside it first, unless *Allow Setting Folder Times* is off, so the library scan reads the subtitle files beside the videos again and they keep playing. With the switch off, or a folder whose time cannot be set, Plex is asked to refresh that one title's metadata once the task is over and Plex lists the title at its new folder. Plex is not sent a library scan of the old folder while the title stays in the same Plex library, because Plex would remove the title and add it again without its added date and collections. When a delete removes a folder, and a copy of a movie or episode in it stays under another of the Plex library's own folders, Plex is sent one library scan of that whole library when the task ends, because a library scan of the deleted folder alone would remove the copy you kept from Plex, with its watched marks and collections. Jellyfin and Emby read alone the folder of a title they already hold, other than a movie in Jellyfin, so each of them is sent those folders at once, in one request for each batch of changes. They reach any other folder only through a library scan of the whole library: a new, renamed, or deleted title folder, a title they never had, and in Jellyfin also the folder of a movie, because Jellyfin holds a movie as its video file. A title folder that held files before more arrive, as when a library scan finds episodes another program moved into a series, is not a new folder, so it is sent at once too. A task that changes a file in its own folder, such as *Convert Dolby Vision Profile 7 to 8.1*, sends that title folder at once even when Tabularr has not yet read that the server holds the title, because the folder is neither new nor gone, and a server that does not hold the title reads its whole library for it anyway. So each library that holds such a folder is sent one library scan of the whole library when the task ends, however many such folders the task changed. A library whose own folder is the folder of one title, such as a library with a single series, is sent one library scan of that folder when the task ends, which reads that title alone. None of these requests is a metadata refresh, and none makes a server refresh the metadata of a title it already holds.

Tabularr never asks any server for a metadata refresh of a whole library, and never sends Plex a forced request, which Plex turns into a metadata refresh of every title in the library. A library's own folder, such as the folder you gave a Plex library, holds the whole library, so a task sends each server at most one library scan of it, when the task ends, and only where no library scan of a title folder reaches the change: a file that lies in the library's own folder, outside any title folder, more than 25 changed title folders on one server, or a folder Jellyfin or Emby reaches only through the whole library. {task:eb7dd9e5} sends a library scan of a library's own folder when you run it on that folder. The log says which request Tabularr left out, for which folder, and which task or scan asked for it.

{setting:library.media_server_notify_gap_ms} on {page:Settings.Scanning} spaces the requests to one server, 1 second apart unless you change it, so a large task never floods it. {task:eb7dd9e5} asks every server to rescan the title folders you select, whatever *Scan Requests* says.

## When it sees your files by another path

A server in a container often sees your library at another path, such as `/data/movies` where this machine sees `/media/Movies`. Tabularr then needs a path mapping, or no title matches.

Open the connection's menu on {page:Settings.Connections} and choose *Manage Path Mappings*. *Detect Mappings* asks the server for its library folders and suggests a row for each one it can pair. *Test Mappings* counts the files each row reaches, and *Save Mappings* stores them.

The same mappings carry every scan request, so a server told about a change hears it by its own path. [Libraries on network storage](../your-library/libraries-on-network-storage.md#when-another-app-sees-the-share-by-another-path) has more on paths two machines see differently.

## When the server has not caught up yet

A server scans after Tabularr does, so right after a change its view of the title is still the old one. {task:aaae34bd} reads each changed title again 1, 5, and 15 minutes after the scan, until the server lists its new files. After that, {task:8f33f57a} finds a file in the server's list of recent changes once the server holds it. A file still missing after that, or on a server that neither watches its folders nor gets *Scan Requests*, waits for the server's own next scan of that library. The next *Library Scan* after it reads the title. Two such scans that still do not list the file count as the server's answer, and a *Scan & Update* reads it after that.

## Read a server again

A scan reads a server's library only when the server says it changed, so an unchanged library costs one request. It reads a title again only when a file the server reads changed: videos, audio, and subtitles for Plex, and NFO files and images too for Jellyfin and Emby. {task:035ebe58}, {task:73a56416}, and {task:b299c95a} read every library of that server that overlaps a Tabularr library, whatever it reports, and leave the files and their tracks alone. They are in *Run Task*, and under *Get Latest Data* in a path's menu on {page:Settings.Libraries}.

A normal read of Jellyfin or Emby picks up where the last one ended. Their Get Latest task reads the whole library again, which takes hours on a large music library, so Tabularr asks before it starts.

## Skip a file that is playing

{setting:tasks.file_use.playback_enabled} on {page:Settings.Tasks} has a task skip a file that Plex, Jellyfin, or Emby is playing, paused included, and process it on a later run. It is on by default. A server that does not answer counts as playing nothing.

---

## Which source wins

*Metadata Priority* on {page:Settings.Metadata} ranks the sources of a title's metadata, highest first. It is an advanced section, so turn on *Show Advanced* in the page header to see it. For each field the first source with a value wins, and the ones below fill in the rest. Move a source with its arrows, and choose *Save* at the top right of the page, so the new order applies.

A movie's collection comes from Radarr, or from TMDB where Radarr names none, or from its NFO file where neither does, because a collection in Plex is often a list someone made. *Field Order*, under *Metadata Priority*, can use Plex's instead. Plex is the only connection with Rotten Tomatoes audience scores, and *File Tags*, the tags MediaInfo reads from the files themselves, is the only source of MusicBrainz release IDs. A source with no connection is not listed.

[Plex after TVDB](plex-after-thetvdb.md) says which of your shows Plex numbers by TVDB and what you can do about them in Plex.

[Names and episode numbers in each app](names-and-episode-numbers-in-each-app.md) shows where Plex, Jellyfin, and Emby each decide names, episode order, and language, beside Sonarr, Radarr, and Tabularr. [Sonarr, Radarr, and Lidarr](sonarr-radarr-and-lidarr.md) covers the media managers.
