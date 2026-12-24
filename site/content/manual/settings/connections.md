---
title: Connections
description: Connections lists every Sonarr, Radarr, Lidarr, Bazarr, Plex, Jellyfin, Emby, encoder, TVDB, and TMDB connection Tabularr talks to, with what each is told and whether it answers.
order: 4
where:
  - Settings → Connections
covers:
  - page:Settings.Connections
  - src/Web/Views/pages/settings/connections.php
  - src/Web/Views/partials/settings/connections
  - web/assets/js/app/settings-connections.js
help:
  - page:Settings.Connections
  - subject:connection-permissions#what-each-permission-changes
---

Come here to connect the apps that already know your library, so each title gets their metadata and they find out about the files Tabularr moves or renames. [Sonarr, Radarr, and Lidarr](../../guides/connections/sonarr-radarr-and-lidarr.md), [Bazarr](../../guides/connections/bazarr.md), [Plex, Jellyfin, and Emby](../../guides/connections/plex-jellyfin-and-emby.md), and [TVDB and TMDB](../../guides/connections/thetvdb-and-tmdb.md) walk through adding one.

## Connections

*Add Connection* opens a dialog that asks for the kind of app, then its address and API key, with *Test Connection* before *Save Connection*. *Save Connection* stays disabled until the save it started has answered, so a second click does not send the same save again. The line under the page title counts the connections by kind.

*Found Services* at the top of the dialog lists any Sonarr, Radarr, Lidarr, Bazarr, Plex, Jellyfin, and Emby that answer on this computer at their usual ports, and *Search* looks on another host you type. Choosing one fills in its address and port. Under *API Key*, the dialog says where the chosen app shows its key, with the path of earlier releases too when an app moved it, as Bazarr 1.6.1 did, or for Jellyfin and Emby where to create one, and links to that page. A saved key shows as dots and *Saved*, and is never sent to the page. Plex, Jellyfin, and Emby also offer a sign-in, so you copy no key:

- *Sign In with Plex* for Plex
- the username and password of an administrator of the server for Jellyfin and Emby
- *Use Quick Connect* for Jellyfin

Their dialog shows the sign-in first and the *API Key* under a line marked OR, because you use one or the other. A Jellyfin or Emby sign-in creates an API key named Tabularr in the server when you save the connection, and Tabularr keeps that key and never your password. When the key a connection holds came from an earlier sign-in, its dialog says beside the sign-in that signing in again deletes that key, so a program you copied it into stops connecting. [Sign in instead of copying a key](../../guides/connections/plex-jellyfin-and-emby.md#sign-in-instead-of-copying-a-key) describes each. Sonarr, Radarr, Lidarr, and Bazarr take their key alone.

Adding a connection can start a full read, and the message after saving says so. A new metadata provider fetches every movie and series once. A media server reads every title in the library paths you add it to. A media manager reads nothing until you link it to a path on {page:Settings.Libraries}. The read waits in the task queue, where you can cancel it.

Which source wins when two disagree, which language TVDB and TMDB use, and which wrong episodes of a media server Tabularr lists are set on {page:Settings.Metadata}.

The table groups the connections under media managers, media servers, metadata providers, subtitle managers, and encoders, the order the kinds have in the *Add Connection* dialog and on the *Connections* step of {page:Setup}.

A subtitle manager, Bazarr, downloads subtitles for the videos your Sonarr and Radarr hold. Its dialog has a *Sonarr Connection* and a *Radarr Connection*, which name the Sonarr and the Radarr that Bazarr follows, because Bazarr finds each video by their IDs. *As Set in Bazarr* uses the one Bazarr's own settings name, *None* uses none, and a passing *Test Connection* fills each in with the connection Bazarr names. Its row shows them under *Bound To*, because Bazarr uses no library path, and says "As set in Bazarr" there until a test fills them in. [Bazarr](../../guides/connections/bazarr.md) says what the connection adds.

### A connection that is turned off

A Sonarr, Radarr, Lidarr, Plex, Jellyfin, Emby, TVDB, or TMDB connection that you turn off gives your titles nothing: no name, year, overview, rating, or person, in the title, in the filters, and in the people of the *Cast* tab. The columns of that connection on the {page:MediaTable} page stay empty, its filters, sorts, and *Auto Tagging* rules find nothing in it, a rename takes no value from it, the library statistics in a library's header leave it out, and the other names it gave a title are neither listed on the {page:ReviewMatches} page nor found by the search. A person's photo is never fetched through it, so a person whose only photo came from it shows the photo Tabularr already holds, or none. Tabularr keeps what it already read from that connection, so turning it on again gives those values back without a request to that app. The *Sources* tab and the *Overview* of a title still show what the connection holds, with the line "This connection is turned off, so its values are not used." beside it.

Turning a connection on or off, here, in {page:Setup}, by importing a settings file, or by restoring a backup, starts {task:ea85805a} for the titles that connection holds, so each shows the change without asking any app again. For a Plex, Jellyfin, or Emby server, it also starts {task:a37d48ec}, which gives each of the server's files the *File Added* date of the servers still turned on, and until that run reaches a file, the file shows the date it had. Deleting a connection does the same through {task:c1ea4d0a}. A title that only a connection you turned off knows keeps the name, year, and IDs it shows until another source names it.

A metadata provider, TVDB or TMDB, is an online service, so its dialog doesn't ask for an address and its row has no path mappings. [TVDB and TMDB](../../guides/connections/thetvdb-and-tmdb.md) says what each one adds. A released build comes with a key for each, so *API Key* is marked *Optional* and you can leave it blank. A key you enter is used instead of the built-in one. A copy run from source, or a package built without the keys, has none, so the dialog asks for yours. TVDB ranks above TMDB out of the box, because its episode numbers are the ones Sonarr uses to name your files. With two connections of one provider, such as two TMDB connections, every title shows the text of the older connection that is on, so a provider with no connection on gives your titles nothing.

| Column | Shows |
|---|---|
| *Connection* | The name you gave it and the kind of app. A click edits it. |
| *Address* | The address Tabularr calls, and the address a browser opens when it differs |
| *Bound To* | How many library paths use this connection, which you set on {page:Settings.Libraries}, or for Bazarr the Sonarr and the Radarr it follows, or "As set in Bazarr" while Bazarr's own settings choose them. *Could not read* means Tabularr could not read the library paths, so it doesn't know what the connection is bound to, and {page:Settings.Events} shows why |
| *Mappings* | Its path mappings, and a link that manages them |
| *Update* | Its *Scan Requests* choice: *All Changes*, *Tabularr's Changes*, or *Off*, with a gray line under it when the server misses changes |
| *Priority* | Its place in *Metadata Priority* on {page:Settings.Metadata}, and the number opens that section. The list there also holds sources that are not connections, such as NFO files, and gives Radarr, Sonarr, and Lidarr one place, so a number can be missing from this column |
| *Status* | *Enabled*, *Disabled*, or *Unavailable* with the time it became so, *Paused* for a media server that answers as another server, and *Deleting* or *Clearing* while a task deletes its data |

The *Update* column shows the connection's *Scan Requests* choice:

| Choice in *Scan Requests* | A media manager is asked to rescan after |
|---|---|
| *All Changes* | Everything below, plus a changed file a scan finds that the media manager doesn't list, such as a file renamed by hand |
| *Tabularr's Changes* | A move, a rename, a delete, or a task's new file, and a title folder Tabularr renamed |
| *Off* | Nothing, unless a task asks for it |

A media server that doesn't watch its folders, with *Scan Requests* set to anything but *All Changes*, misses some changes until its own next scan. A gray line under its *Update* choice says which, and hovering over the line says why.

The menu at the end of a row offers *Edit Connection*, *Manage Path Mappings*, a rescan of every title for Sonarr, Radarr, and Lidarr, *Clear Data*, *Forget Earlier Server* for Plex, Jellyfin, and Emby, and *Delete Connection*. Bazarr's menu has no *Clear Data*, because Tabularr reads what Bazarr recorded of a subtitle once and keeps it.

*Delete Connection* deletes the connection along with everything it supplied. *Clear Data* deletes the same data but keeps the connection, its settings, and its library paths, and works on a disabled connection too. Each dialog counts what will be deleted and says what stays, which includes your files, your titles, and your tags. A task, [Clear Connection Data](../system-tasks/clear-connection-data.md), does the work, and the row shows its progress.

### A media server that answers as another server

When a Plex, Jellyfin, or Emby connection's address now reaches a different server, its row says *Paused*, and a dialog asks whether to clear or keep what the earlier server supplied. A server that just moved to a new address is the same server, so you aren't asked.

Until you choose, nothing syncs from the connection and nothing changes on it:

- No sync or scan reads it.
- No stored row of it is removed.
- *Get Recent Changes from Managers and Servers* leaves it out.
- No tag, label, lock, episode order, or watch history is written there.

The earlier server's items have the same numbers as the new server's, and none of them is the same item, so a write would reach the wrong one. Each task that leaves it alone says why.

| Choice | What happens |
|---|---|
| *Clear Data* | Deletes what the earlier server supplied, as the menu's *Clear Data* does, and the connection reads the new server from the start |
| *Keep Data* | Keeps it, for a server you installed anew over the same library, and the connection goes on |
| *Decide Later* | Leaves it paused, and the row keeps saying so |

Either way, the metadata locks and episode orders Tabularr set on the earlier server stay with that server, and undoing them works once that server answers at the connection again.

### Forget Earlier Server

A server that will not come back, such as a Plex you installed anew, leaves its records behind:

- the fields Tabularr locked there
- the episode orders it set
- its watch history saves
- a record of the watch history Tabularr wrote there
- where *Get Recent Changes from Managers and Servers* last read it

Undo of them is refused for good. *Forget Earlier Server* in the row's menu lists each earlier server with what Tabularr keeps about it, and forgets one after you confirm. Nothing on any server changes. *Undo Lock*, *Unlock Titles and Summaries in Media Servers*, and the undo of an episode order name it when they refuse for another server.

The server the connection reaches now is never offered, and neither is any server while the connection has never answered with its ID.

### Where the connections are kept
<!-- earlier name: a-connection-marked-missing -->

Tabularr keeps your connections in its database, and a connection leaves only when you press *Delete Connection*. After every change, Tabularr also writes a copy of them to `libraries-and-connections.json` in its data folder, which a new database takes them from. A change you make in that file or in `config.json` by hand changes nothing, so change a connection on this page. [Where the libraries and connections are kept](backups.md#where-the-libraries-and-connections-are-kept) says more.

Tabularr 0.2.0-beta and earlier stopped using a connection without showing it when it left `config.json`, or when its connection ID was given to a connection of another service. The first start after the update brings each such connection back, turned off and with its data, and {page:Settings.Events} names it. When its connection ID now names another connection, it gets a new connection ID and a name with its service in it, such as "Emby (Jellyfin)". Turn it on with *Edit Connection*, or remove it with *Delete Connection*.

### What each permission changes

The permissions of a media server, Sonarr, or Radarr, under a heading such as Plex Permissions in its dialog, say what the tasks you run may change there. Each switch is off until you turn it on, and nothing changes by itself. Reading needs no permission. A server you add starts with the permissions *Choices for Every Connection* holds on the *Connections* step of {page:Setup}, and before that step is saved, with each permission that every server offering it has on.

| Permission | Connection | What it allows |
|---|---|---|
| *Allow Writing Watch History* | Plex, Jellyfin, or Emby | {task:56b77da5} puts a saved watch history back, and {task:79e7bc1a} puts back the marks an order change moved. |
| *Allow Setting Episode Orders* | Plex, Jellyfin, or Emby | {task:79e7bc1a} sets which order a series follows, which Jellyfin and Emby call its "Display order". |
| *Allow Locking Metadata* | Plex, Jellyfin, or Emby | {task:20c92dd9} and {task:f716a4f8} lock and unlock titles and summaries. |
| *Allow Changing Library Agents* | Plex | *Add to Plex* on {page:Settings.Metadata} switches the libraries you check to another agent. |
| *Allow Changing File Qualities* | Sonarr or Radarr | {task:fa5b0d84} gives a file it renames the quality its new name carries, such as SDTV, so a rename in Sonarr or Radarr does not put the old quality back in the name. While it is off, the quality in the new file name stays as it is. |
| *Allow Adding Release Profiles* | Sonarr or Radarr | {task:9c14f09e} adds the release profile that keeps the titles of a tag to a release group, a streaming service, or a word. It never changes or deletes a profile you made. A dry run needs no permission. |

A task refused for want of one says which permission is off in which connection.

A rename needs none of them to keep what Sonarr, Radarr, and Lidarr have for each file. When a task renames a file, its episode, quality, languages, and release group in Sonarr stay with it, and only what the new file name says takes their place.

### Allow Setting Folder Times

*Allow Setting Folder Times*, in the dialog of a Plex connection under *Scan Requests*, is on until you turn it off. When Tabularr moves or renames a title folder, or asks Sonarr or Radarr to rename one, it sets the modified time of that folder and of the folders inside it to now, and then asks Plex for a library scan of the folder.

With the switch off, or where the folder does not let Tabularr set its time, Tabularr asks Plex for the library scan all the same, and once the task is over and Plex lists the title at its new folder, it asks Plex to refresh that one title's metadata, so the subtitles keep playing.

<!-- fold Why does Tabularr change the folder's time? -->
A folder renamed whole keeps the modified time it had. Plex's library scan finds the videos at the new place by their contents, but it reads the subtitle files beside them again only in a folder whose modified time changed. Without the new time, Plex keeps each subtitle listed at the old place, and it does not play until Plex refreshes the title's metadata. A library scan reads the disk for files that were added, moved, or removed, and is light. A metadata refresh asks Plex's agents again and downloads images, and is heavy, so the new time spares it. Tabularr asks Plex for a metadata refresh only of a single title: one you confirmed on {page:Metadata Matches}, or one it moved whose folder kept its old time. Measured on Plex Media Server 1.43.6.11212 in a library of 230 shows, and in libraries of 935 movies and of series, where 40 movies moved in one task were refreshed and no other title.

Only the folder's time changes. No file inside it is changed, and a folder that Sonarr or Radarr renames on its own keeps its time.
<!-- /fold -->

### Details to Keep

*Details to Keep*, in the dialog of a TMDB or TVDB connection, is *Standard* or *Detailed*. *Detailed* also keeps these, which the TMDB Details and TVDB Details groups of the column, filter, and style builders show:

- each title's keywords, companies, and ratings in every country
- TVDB's official lists
- every release of a movie
- the country, the language, or the type of each of the title's other names
- its creators, showrunners, executive producers, and hosts
- its official site and social pages
- TVDB's trailers and awards, and the works a movie is based on

*Detailed* asks the provider again about every title of the connection over the next 60 days to fill them in, a share of the titles each day, and the *Last Fetched* column keeps showing the day each title was really fetched until then. Switching back to *Standard* shows how many rows go before {task:5e7bdd12} deletes them. [Keep more details](../../guides/connections/thetvdb-and-tmdb.md#keep-more-details) has more. Tabularr reads a title from the connection of that provider added first, so when two connections of one provider have the title and the first keeps *Standard*, the details the second keeps never show.

## Path Mappings

A mapping turns a path the other app uses into the path Tabularr opens. You need one when the other app runs in a container or on another machine and sees the library under a different folder. *Detect Mappings* suggests them from the other app's own folders, and *Test Mappings* checks them before *Save Mappings*. [When it sees your files by another path](../../guides/connections/sonarr-radarr-and-lidarr.md#when-it-sees-your-files-by-another-path) has an example.

## Pitfalls

### A connection shows Unavailable

Tabularr checks each enabled connection in the background, and one whose check fails twice in a row is marked *Unavailable* and named on {page:Settings.Status}. A check fails when the service gives no answer, refuses the API key, or no longer offers the API version Tabularr uses. Until the connection is available again, tasks that read it send it nothing and say in their message that it was left out, and the mark clears by itself once a check works. Changing its address or key clears the mark right away.

### Titles match nothing in Plex, Jellyfin, or Emby

The server sees the library under different paths from Tabularr. Add a path mapping, or uncheck the server on the library paths it doesn't have. {page:Settings.Status} names a server whose last sync matched no files.

### The test says the service did not answer
<!-- earlier name: the-test-says-unreachable -->

The test says, for example, `Sonarr did not answer at 127.0.0.1:8989; nothing is accepting connections there.`, because Tabularr can't reach Sonarr at the address you gave. The end of the sentence says why: nothing accepting connections at that address and port, a name that could not be found, a request that ran out of time, or a secure connection that failed. When Sonarr answered but refused the API key, the test says that instead. Most often Tabularr runs in a container and the address is `localhost`, which inside a container means the container itself. [Choose the address](../../guides/connections/sonarr-radarr-and-lidarr.md#choose-the-address) gives the address for each setup.

### The test gives up after 20 seconds

*Test Connection* waits 20 seconds for the service, such as Sonarr, to answer. When the service accepted the connection and sent nothing back in that time, the test says so, and most often another program listens at that address and port, or the service is busy with other work. When nothing accepted the connection, the test says that instead, and the address, the port, or a service that isn't running is the cause. Scans and tasks wait longer for the same service, because some of their requests take minutes.
