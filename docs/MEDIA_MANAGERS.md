---
covers:
  - src/MediaManager
  - src/Connections/Servarr
  - src/Tasks/User/Manage/AskConnectionsToRescan.php
  - src/Tasks/User/Rename/AbstractMediaManagerRename.php
  - src/Tasks/User/Rename/RenameFilesInMediaManager.php
  - src/Tasks/User/Rename/MediaManagerRenameLauncher.php
  - task:eb7dd9e5
  - task:cff71ed8
  - task:0a44d5f0
  - setting:tasks.default_rename_in_media_manager
---

# Media managers

A media manager is an app that owns a library's wanted state: it monitors titles, imports
files, and renames them. Sonarr, Radarr, and Lidarr are the media managers the app connects to,
all three through the Servarr adapter in `App\Connections\Servarr`. The app reads their data
into satellite rows beside its own titles, asks them to rescan what it changed, and lets them
rename files. [CONNECTIONS.md](CONNECTIONS.md) has the ports, and "How Sonarr and Radarr find a
title" there has the matching.

## The role and the adapter

An identifier names the role when it would still be true for a media manager that does not
speak the Servarr API. Otherwise it names the adapter.

| Names the role | Names the adapter |
|---|---|
| The `mediamanager_*` tables and `App\MediaManager` | The Servarr API clients and `ServarrTypeMeta` |
| The update a file operation sends to the owning manager | The sync that maps API payloads to rows |
| Coverage and statistics of manager rows | Custom formats, which only the Servarr API has |
| `ConnectionRole::MediaManager` | `ServarrWebhookReader`, which reads the bodies Sonarr and Radarr post to a trigger |
| The task option `rename_in_media_manager` | The scan gate `force-populate-servarr` and the precedence source `servarr` |

Text a person reads follows the same split. An action aimed at one title's owner names the
service, as "Remove from Radarr". Text about the role says "media manager", as "Rename in Media
Managers". The precedence source reads "Sonarr, Radarr, Lidarr". "*arr" and "Servarr" never
appear in the UI.

The sync is one reconcile for the three apps, `ServarrSyncService`, with an adapter for each app
under `App\Connections\Servarr\Sync`. The reconcile picks the titles a usable connection covers,
groups them by app and address, hands each adapter its groups, and then records what the pass
found, merges, and settles the owed reads. An adapter lists its app's catalog, looks up one item,
maps an item to a title's row, and lists an item's files. Sonarr's and Radarr's adapters look each
title up alone through `ServarrItemReconcile`, and Sonarr's adds a series' episodes and seasons.
Lidarr's walks its artists to find the albums, because a Tabularr music title is an album, and runs
after the other two, once their catalogs are dropped, so two catalogs the size of a library are
never held at once. A fourth app is a fourth adapter.

A media manager bound to its first library path queues Get Latest from Media Managers over the
libraries it then serves. A library a manager has not been asked about is owed a read of each of
its titles the manager holds no row for at the next plain scan of that library, see LIBRARY_SCAN_CONTRACT.md
[A connection added after a library's first scan](LIBRARY_SCAN_CONTRACT.md#a-connection-added-after-a-librarys-first-scan).

An answer read into memory may be 128 MB, `SERVARR_RESPONSE_MAX_BYTES`, because a list such as
Lidarr's albums covers a whole library. The bulk catalog streams to a temporary file, under the
4 GB every streamed answer has. A longer answer fails the read with a sentence that names the
limit, and the worker goes on. The scan's history lookup reads pages of 5,000 records and has
its own smaller limit of 32 MB a page, `SERVARR_HISTORY_LOOKUP_MAX_BYTES`, past which it leaves
the page's titles to the catalog without an error, as step 3 of CONNECTIONS.md "How Sonarr and
Radarr find a title" describes. After the first lookup by the ID in a folder name that a manager
does not answer, as a Radarr that cannot reach TMDB does after about five seconds, the pass asks
that manager no more such lookups and finds its other titles in the history and the catalog, as
the same section says.

A pass that could not read some titles names them in one info line after its closing counts,
the first `MediaManagerSyncStats::FAILURES_NAMED` with the reason for each, such as that the
manager did not answer, and then counts the rest.

A title the manager answered that it does not have is no failure, because it answered. The pass
counts it apart, by the name of the connection, since another Sonarr may have the series, and names
it in an info line of its own, `MediaManagerSyncStats::notListedLines()`. An album Lidarr holds no
track file of counts the same way. `UnlistedTitles` holds the count through every pass of a run, in
the pass's stats, the lane's counts, and `EnrichmentOutcome::$unlisted`, to
the closing line, which says "3 titles are not in Sonarr", and a run with no other fault finishes
as completed. It finishes with errors where a manager did not answer or where Tabularr could not
save what it read. Nothing else differs for such a title: it keeps its absence row, and it leaves a
library that had no first fill open for the next plain scan,
`MediaManagerSyncStats::settledEveryTitle()`, as a title that failed does.

A manager that answers that it has none of at least
`SettingsRegistry::SERVARR_NO_MATCH_WARNING_TITLES` titles, none of that many titles that make up a
whole library folder, or none of the two or more titles Tabularr
holds for it, may have a wrong path mapping, or may not have those titles at all. Where Sonarr or Radarr
has none of them in any of those three ways, the list of every item it sent,
which the pass already holds, tells the two apart, through
`ServarrTitlesElsewhere`: a title is the same item when its TheTVDB or TMDB ID is, which the folder name
gives, or else the title's own sources, or the manager's row of it, held now or kept since it let the
title go. The manager's own ID proves nothing there, because a manager gives its IDs out again once its
database is built anew. An item whose path leads to another title Tabularr has, as the same film in a
second library folder does, or to a folder Tabularr can see, as after a person moved the folder in the
manager, is no title under another path, and each look at the disk goes through `UnreachableRootGuard`.
On Windows a path rooted at `/` that no mapping translates, as a Linux manager lists its folders, is
never looked for on disk, because Windows reads it on the drive Tabularr runs from, where a library
such as `C:\media` can hold a folder of that spelling.
That gives three cases:

- The manager has some of the titles under another path, one or more. The mapping is wrong, so those
  titles stay managed by it, and the pass logs a warning that names the folder it has them under, as
  the manager spells it, such as "Lab Radarr has 9 of the 12 titles in /media/Kids under another
  folder, /movies/Kids, so Tabularr keeps those 9 as managed by Lab Radarr". A title kept so takes
  the manager's own ID of the item it was found as, because that ID changes once the manager's
  database is built anew, and an edit or a tag Tabularr sends by the old one would reach another item.
  Where the ID changed, the title's file, episode, and season rows of that connection go, as a
  release takes them, because their IDs come from the same old database and Release Info sends its
  edits by a file's ID. The title row stays, and the next sync that finds the title at its folder,
  once the mapping is right, writes those rows again.
- The manager has none of them. Nobody added them there, or a person deleted them, so no warning is
  written, and the titles count as any title the manager does not have. A title it held is let go.
- No title holds an ID, a read failed, or the disk did not answer. Nothing can be told, so the pass
  logs the warning that a wrong path mapping is the usual cause, as it does for every Lidarr album,
  because Lidarr's artist list cannot prove an album held under another path without asking Lidarr
  for the albums of each artist.

In the first and the third case the run's closing line says so with the count, the library folder where
it is not the whole connection, the manager's path where it showed one, and where to look, and the run
closes at warning level, `UnlistedTitles::hintsAtAPathMapping()`, so it does not read as one with
nothing wrong. The line counts those titles there alone. A connection that had a title in another pass
of the same run, or did not answer for one, is not said to have none, and neither is a library folder
in which another pass found a title. `UnlistedTitles` counts each title in its library folder, so the
passes of a run add up.

A manager that answers that it lists no title in a title's folder no longer manages the title, so
the pass removes that connection's rows of the title through `MediaManagerTitleRepository::release()`,
the title keeps its identity, and the merge draws the title again from the sources that still hold
it. The releases of one pass run in one transaction, so a failed delete leaves every title of the
pass as it was. A connection whose answer would release every title it holds releases
none of them, because an empty catalog or a wrong path mapping answers that way for all of them at
once, and the pass logs a warning that names the connection and how many titles it kept, which the
Events page shows. A pass that already judged the connection matched none of the titles it asked
about logs no second warning: it warned of it, or the manager's list showed that it does not have
them. A title the manager has under another path is never released, whatever its connection keeps. The guard holds only for a connection that holds more than one
title, so the one title of a one-title connection is released when the manager's complete answer no
longer lists it. A connection that answered only in part releases nothing in that pass, because a
title the failed part would have found looks the same as one the manager no longer holds: a title it
did not answer for, a detail read or a file read that failed, a source row it could not save, or an
artist list Lidarr could not read. It is the same for Sonarr, Radarr, and Lidarr. An artist list that
could not be read records no `mediamanager_title_absences` row either, because it is empty and would
answer for every album that no artist has it.

An album whose artist a person deleted in Lidarr is let go by the second full sync in a row that finds
neither the album nor the artist, because one list that leaves an artist out would otherwise empty
every album of it. `LidarrArtistResolver::settleAlbumsOfDeletedArtists()` keeps the count:

- The artist is gone when the artist list holds it neither by the ID the album was held under nor by its
  MusicBrainz ID, and the album when Lidarr answers none for its release group.
- The first full sync marks the album's folder in `runtime.mediamanager_artist_folders` with the artist
  ID -1, which no read of that cache returns, and the second lets the album go as any other title. A
  lost `runtime.db` only starts the count again.
- A sync is full when it compares every title the connection holds and no request failed. A sync of some
  libraries or titles, and one with a failed request, neither counts nor takes a count away. Until the
  second full sync, the album stays held and gets no `mediamanager_title_absences` row, but the pass
  counts it among the titles the connection does not list, so the closing line of the first sync names
  it as the second does.
- A full sync that does not read an album keeps that album's mark. Wave 1 of a parallel Scan & Update
  holds back an album whose new files the scan still reads, and wave 2 reads only those albums. The two
  waves are one full sync for the albums held back when wave 1 was full for the connection, so such an
  album goes in the same Scan & Update as the artist's other albums. Wave 1's lane reports the
  connections it read in full, `MediaManagerSyncStats::fullSyncs()`, and none when it failed or was
  stopped, and wave 2 gets them with the albums as `HeldBackAlbums`. An album that both waves read,
  because its files changed during the scan, is counted by wave 1 alone. Where wave 1 was not full,
  wave 2 did not finish, or Lidarr did not answer, no mark is set and nothing is let go.
- A sync of any kind that finds the album again takes its mark away.
- A list that leaves out the artist of every album the connection holds marks none, and the guard above
  keeps them all and warns.

A row with no ID of the manager's own is no holding. An earlier version wrote one for a title the manager
only looked up, with the quality profile of an earlier holding where there was one, so it neither counts
among the titles a connection holds nor stays with the ones the guard keeps, and the next sync removes it.

`release()` first copies the connection, the quality profile, the monitoring, the series type, the
genres, and the IDs into `mediamanager_released_titles`, so
[Add Titles Back](#adding-a-title-back) can add the title the way it was. No other code reads that
table, so the title counts as unmanaged everywhere else. The row goes when the connection holds the
title again, when the connection is deleted or its type changes, and when the title is purged. A
merge of two titles moves it to the kept title, unless a media manager holds that title.

A scan of some folders asks only the managers a library path over them is assigned to, so Lidarr
takes no part in a scan of a movie folder. The decision reads the assignments and sends no
request. See LIBRARY_SCAN_CONTRACT.md
[A scan asks only the media managers its folders are assigned to](LIBRARY_SCAN_CONTRACT.md#a-scan-asks-only-the-media-managers-its-folders-are-assigned-to).

A scan over selected paths downloads no catalog and no Lidarr artist list for a title outside
the libraries it holds whole, because both list every title the service holds. A title there that
neither its stored ID, the ID in its folder name, nor the history finds is left unanswered, so
nothing records that the service does not hold it, and its owed read stays due for the next run
that covers its library. A library whose every path the scan holds is read as a scan of every
library reads it, catalog included. `processTitles()` takes the titles the catalog may answer as
`$catalogFence`, which `syncChangedTitlesForScan()`, `syncForceForScan()`, and `syncOwedTitles()`
set to the part of the scan's fence that holds whole libraries, and which `syncQuick()` sets to
hold nothing for one folder. See LIBRARY_SCAN_CONTRACT.md
[A scan over selected paths stays inside them](LIBRARY_SCAN_CONTRACT.md#a-scan-over-selected-paths-stays-inside-them)
and [A scan of a whole library](LIBRARY_SCAN_CONTRACT.md#a-scan-of-a-whole-library).

## The satellite tables

| Table | One row per | Holds |
|---|---|---|
| `mediamanager_titles` | Title and connection, `UNIQUE(media_title_id, connection_id)` | The item's remote ID, names, IDs, monitored state, quality profile, ratings, for Sonarr the series type, and, for Sonarr 5, `episode_order`, `episode_order_name`, and `metadata_language` |
| `mediamanager_released_titles` | Title and connection | What the connection held of a title it no longer lists: the quality profile, the monitored state, the series type, the genres, and the IDs, read only by Add Titles Back |
| `mediamanager_volumes` | Volume and connection | The season's or disc's monitored state, its `volume_number` as the media manager numbers it, and for Sonarr the season's `episode_file_count`, `total_episode_count`, and `size_on_disk`. A Lidarr album's disc is always the album's own disc, whose `media_volumes.edition` is empty, because the disc of another release in the same album folder holds only the songs Lidarr does not hold at that place, as MEDIA_IDENTITY.md "Two releases in one album folder" says |
| `mediamanager_entries` | Entry and connection | The episode's or track's remote ID, title, dates, monitored state, and MusicBrainz IDs, and its `volume_number` and `entry_number` as the media manager numbers them. A Lidarr track number that is not a number, such as a vinyl side's `A1`, leaves `entry_number` null. For Sonarr, `remote_file_id` is the record of the file Sonarr has on the episode, its `episodeFileId`, which `SonarrFilePlacement` compares with `mediamanager_files.remote_file_id` to tell which episode a file is on |
| `mediamanager_files` | File, a unique index on `media_file_id` | The file record's remote ID, release group, languages, quality, custom format score, and edition |
| `mediamanager_tags` | Remote tag and connection | The connection's tag catalog, with the settings each tag is used by |
| `mediamanager_auto_tag_rules` | Rule and connection | The connection's auto tagging rules, as the tag refresh last read them. The app never edits a rule. |
| `mediamanager_title_absences` | Title | That the title was offered to its media manager and came back unmatched, or that the item it would hold is held at the title `held_by_media_title_id` names. A pass that gets the same answer again writes nothing, so `probed_at` says since when the answer has held |
| The `media-manager-path` rows of `scan_owed_work_items` | Title and connection | The new folder of a title that moved while Sonarr or Radarr did not answer, with the folder the service held it at, until the folder is sent |
| `media_title_folder_choices` | Title | A folder name kept on purpose, with the ID the media manager held then, which Find Renamed Title Folders then lists only when the ID changes, and Rename Title Folders to Match Media Manager skips. `reason` is empty for a name the user kept, `shortened` for a name Shorten Long Paths for Windows gave the folder, and `characters`, `title_length`, or `characters_and_title_length` for a name Replace Special Characters, Shorten Long Titles, or both gave it in Rename Title Folders to Match Media Manager or Rename Title Folders from Template. It is user data, so no sync or connection purge touches it |
| `mediamanager_custom_formats`, `mediamanager_file_custom_formats` | Format and connection, file and format | Custom formats and each file's formats in order |
| `runtime.mediamanager_artist_folders` | Folder, artist, and connection | Lidarr's artist folder index, a cache |
| The `media-manager-read` rows of `scan_owed_work_items` | Title folder | A read a scan owes the title after it changed a file of it, until a read answers for every live media file the service can list, with the reads counted and the rescan asked and finished. [LIBRARY_SCAN_CONTRACT.md](LIBRARY_SCAN_CONTRACT.md) states the backoff |
| `runtime.mediamanager_rescan_holds` | Title folder and connections asked | When a title's rescan was first held back for a file in use. `runtime.mediamanager_rescan_hold_runs` has the runs that hold it or are queued to look again |

- The tables are one family named by the role, told apart by `service`, the type of the
  connection that wrote the row. A table per service would repeat the media table's joins,
  filter groups, column groups, merge joins, and statistics for every service, and filling
  `servarr_*` tables with another manager's rows would make every query name the wrong thing.
- A table whose rows are one adapter's own concept keeps that adapter's name. Custom formats
  exist only in the Servarr API, and the artist folder index exists only for Lidarr.
- Every remote ID is `TEXT`, because other media managers issue string IDs. A site that orders
  or compares remote IDs casts them to `INTEGER`, and the Servarr adapter reads an ID back as an
  int before it builds an API path.
- A column that means the same thing as a `mediaserver_*` column carries the same name, so the
  precedence merge maps one vocabulary. Lidarr's `foreign*` IDs take the MusicBrainz names
  `media_titles` uses.
- A file has one manager row. Two managers holding one file would need a winning-row rule for
  files.
- A Sonarr sync that read a series whole, the series, its episodes, and every file record, deletes
  the `mediamanager_files` rows of the series' live files that Sonarr no longer lists, because such
  a row makes the file one Sonarr manages, on the episode Sonarr last had it on. A file whose record
  no episode row names, beside the file Sonarr has on its episode, is judged by its own name, as
  METADATA_PROVIDERS.md "Copies of an episode's file" says. A row whose file
  record Sonarr still lists stays, by the record's `remote_file_id`, whatever path Sonarr gives the
  file, because Sonarr keeps a record's ID when it renames or moves the file and the library scan
  sees the new path only later. A read with a failed request, or with a file record a library
  exclusion keeps from being looked up, deletes nothing, and the identity chain and the file stay. Radarr's and Lidarr's rows are not pruned so.
  [METADATA_PROVIDERS.md](METADATA_PROVIDERS.md) "A file Sonarr manages" says what follows.
- The merge, the Media Table, a rename, the statistics, and matching read a title's, a season's,
  and an episode's manager row through `MediaManagerWinningRow`, which reads only a connection in
  use, so the row of a connection that is off or deleted gives the title nothing while it stays
  stored, and a toggle owes a merge of every title the connection holds, which the run the save
  queues writes after the save. A read of a connection's
  own rows, as the Sources tab makes, passes `everyConnection`. METADATA_SOURCES.md
  [A connection that is off](METADATA_SOURCES.md#a-connection-that-is-off) has the whole rule.
  `MediaManagerWinningRow::listsFile()` asks the same of a file, which matching reads to tell a file Sonarr
  manages, and so holds the episode Sonarr has it on, from one it does not.
- The rows mirror the manager and a sync refills them. A deleted key that is added again as another
  type loses them through `MediaManagerConnectionPurge`, and a connection that is deleted or cleared
  through `MediaManagerDataPurge`, see CONNECTIONS.md [Deleting a connection's data](CONNECTIONS.md#deleting-a-connections-data).
- Sonarr's season figures come from each season's `statistics` in the series listing, which the
  sync already reads, so they cost no request. `totalEpisodeCount` counts every episode Sonarr
  lists for the season and changes only when that list changes, and `episodeFileCount` counts the
  episodes with a file. Measured on all 227 seasons of lab guest 687 with Sonarr 4.0.20 on 2026-12-01.
  `episodeCount` is not stored, because it counts the episodes with a file or monitored and aired
  by now, so it moves with the clock while no row changes.
- A sync writes an existing `mediamanager_entries` or `mediamanager_volumes` row only when a value
  differs from the stored one, through `UpsertChangeGuard`, so a repeat read keeps its stamps. A
  `mediamanager_titles` row is stamped on every read, because `remote_updated_at` there records
  when a sync last finished the title.
- A title whose files are all gone keeps its rows as a record of what it was, whether or not its
  manager still holds the item. A title whose folder moved to another library takes its rows with
  it, see MEDIA_IDENTITY.md
  [A title folder moved outside the app keeps its title](MEDIA_IDENTITY.md#a-title-folder-moved-outside-the-app-keeps-its-title).
- Sonarr's episode sync writes each episode's absolute number onto its entry, and then joins the
  title's videos named in absolute numbers, as `Show - 076 - Title.mkv`, that a scan left on an item of
  their own, see MEDIA_IDENTITY.md
  [A video named in absolute numbers joins Sonarr's episodes](MEDIA_IDENTITY.md#a-video-named-in-absolute-numbers-joins-sonarrs-episodes).
- Once a series' episodes and files are written, the sync puts each file on the episode Sonarr has it on,
  with no request of its own, see MEDIA_IDENTITY.md
  [A file on the episode Sonarr has it on](MEDIA_IDENTITY.md#a-file-on-the-episode-sonarr-has-it-on).
- Sonarr has an episode at each number in its own order, so where the name of a file Sonarr does not
  manage names another episode than the one at its number, the episode map reads the file's name and the
  merge leaves Sonarr's name, date, and plot out of that episode, as METADATA_PROVIDERS.md [The episode map](METADATA_PROVIDERS.md#the-episode-map) says.
- The `media-manager-path` rows of the owed work ledger are the one record here that holds a write to
  the manager rather than a copy of it, and a sync sends them rather than refilling them.
  [CONNECTIONS.md](CONNECTIONS.md) says when a row is sent and when it is dropped.

### The collection

`mediamanager_titles.collection` is the name of the collection Radarr puts a movie in, `collection.title`
of a movie's answer, which the app reads anyway. Radarr leaves the title out of some answers, and those
movies hold none. The bulk catalog keeps the name alone. Sonarr and Lidarr have no collections.

### The series type

`mediamanager_titles.series_type` holds what Sonarr's `seriesType` says of a series, `standard`, `daily`,
or `anime`, as `App\Config\Model\SonarrSeriesType` spells it. It decides which of the three episode
formats names a file, by the rule of Sonarr's `FileNameBuilder`: a daily series takes the Daily Episode
Format except for a file of season 0, an anime series takes the Anime Episode Format when every episode
of the file has an absolute number, and every other file takes the Standard Episode Format.

- A sync of a series and a save in Edit Title store the type. The column is null for a series no
  sync has read since the schema step added it.
- `SeriesTypes::fillOwed()` fills the null rows in each run of Prune History and Logs, with one
  `GET /series` to each Sonarr that has such a row and none once every type is known. A row Sonarr
  did not list stays null and is asked about in the next run, because a Sonarr that answers an empty
  list once may answer rightly the next time.
- `SeriesTypes::of()` reads the type of one series before Rename from Template names its files. When Sonarr
  does not answer, the files are skipped, because a guess could give them another name than Sonarr's.
  They are skipped too when Sonarr does not find a series the library has a record of, because a
  wrong path mapping or a folder that just moved answers that way.
- Add Titles Back to Media Manager adds a series with the stored type, and as Anime or Standard by
  its genres only when no type is stored.
- A title its manager no longer holds has no row, and `mediamanager_released_titles` keeps the type
  it was last held with for Add Titles Back. `SeriesTypeRepository` takes a row with no `remote_id`,
  which an earlier version wrote for a series Sonarr only looked up, for a series no Sonarr manages,
  so its files follow the Standard Episode Format until the next sync removes the row.
- When two Sonarr connections hold a title, the one the library path of the title folder is bound to
  decides, and a title no Sonarr holds is Standard.
- `App\Core\Files\NamingFormatOfFile` is the port through which the version tag and Long Name Handling
  read the format of one file, and `App\Library\Rename\SeriesNamingFormat` answers it from the database
  alone, so neither waits for Sonarr. They read the Standard Episode Format while the type is null.

### Use Season Folders

Sonarr keeps for each series whether its episodes go in a folder for each season, `seasonFolder` on
the series record, which Edit Title shows as Use Season Folders. Tabularr stores no copy of it.
[Move Episodes into Season Folders](../site/content/manual/manage-tasks/move-episodes-into-season-folders.md)
asks it through `MediaManagerSeasonFolderSource` once a run for each series it would move an episode
of, one read of the series' record from the Sonarr that covers the folder, and leaves a series whose
setting is off as it is, because Sonarr would put its next episode in the series folder again. A
Sonarr that does not answer fails those episodes, and a series no Sonarr holds is not asked about.
### The dates

Each date holds what its label says, read from the field below.

| Column | Sonarr | Radarr | Lidarr |
|---|---|---|---|
| `mediamanager_titles.release_date` | `firstAired` | `inCinemas`, the premiere | The album's `releaseDate` |
| `mediamanager_titles.home_release_date` | | `releaseDate`, the first of the digital and physical releases | |
| `mediamanager_titles.remote_added_at` | The series' `added` | The movie's `added` | The earliest `dateAdded` of the album's track files |
| `mediamanager_titles.status` | The series' `status` | The movie's `status` | Empty |
| `mediamanager_entries.release_date` | `airDate` | | |

- An episode's date is `airDate`, the day it aired in the network's own calendar, which TheTVDB
  and the media servers show. `airDateUtc` is an instant, and its UTC day is a day off for an
  evening broadcast in the Americas or a morning one in Asia, so it is not stored.
- A movie Radarr holds no premiere for has no release date of Radarr's, and the merge takes a
  media server's or a metadata provider's. Radarr's home release never stands in for it.
- Lidarr's album resource has no added date or status of its own. The artist's would date every
  album to the day the artist was added.
- Lidarr sends `0001-01-01T00:00:00Z` for an album with no release date, so a date whose year is
  below 1000 is stored as no date and no year. The merge then takes the year of a media server or
  a metadata provider, and otherwise keeps the year the scan read from the folder name.

## API versions

The app speaks `/api/v3` to Sonarr and Radarr, and `/api/v1` to Lidarr, from
`ServarrTypeMeta::$apiVersion`. Sonarr 5 still serves every v3 route the app calls, with the
same fields Sonarr 4 gives plus fields it adds. A `PUT` sends back the record it read, so the
added fields survive a write. The one v5 route the app calls is an episode order change, which
[MEDIA_MANAGER_TITLE_EDIT.md](MEDIA_MANAGER_TITLE_EDIT.md) describes.

Radarr 6 and Radarr 7 both serve `/api/v3`. Measured in the lab on 7.0.3, Radarr 7 answers every
read and write the app makes and sends the same webhook payloads. It answers a create with 201
and an update with 202, and the app takes any status below 400 as success. Its added fields
are `mediaInfo.audioStreams`, `mediaInfo.subtitleStreams`, and `statistics.movieFileQualities`,
and the app reads none of them.

Each type and version numbers its own languages. Radarr's 26 is Hindi and Sonarr's is Arabic,
Sonarr 5 adds Irish as 53 and Radarr 7 as 58, and Sonarr 4 lists nothing above 46. A file
language is read by its name, and a language edit sends only IDs from the instance's own
`GET /language`, read once per title. An ID the instance does not list breaks it. Measured on
Radarr 6.3, the edit answered 500 and stored the ID anyway, and every movie read answered 500
afterwards. `tests/Fixtures/Servarr/*-languages.json` holds each version's list as measured.

Three languages have a regional variant on both types: Portuguese (Brazil), Spanish (Latino)
and Flemish beside Portuguese, Spanish, and Dutch. The app reads a variant as its language's
ISO 639-1 code. An edit keeps the IDs the file's record already holds for a language, so a
variant stays itself, and a language new to the record takes the ID listed under its own name.
Neither type lists Norwegian Bokmål or Nynorsk, so a track tagged `nb` or `nn` is sent and
compared as Norwegian.

### Answers the app does not take

- A stored ID is read again before a write that names only the ID. The apps number their items
  from one upward, so a restored or rebuilt database can hold another title under an ID a
  satellite row or a trash record stores, and a URL that now points at another instance does the
  same. A tag push holds each item against the row's provider ID, as
  [TITLE_TAG_SYNC.md](TITLE_TAG_SYNC.md) says. A restore monitors an episode, a movie, or an album
  again only when `ServarrMonitorClient::folderOf()` answers a folder that holds the restored
  path, and otherwise leaves it unmonitored and says so in the restore's log. Delete Title removes
  a Lidarr album only when `LidarrAlbumClient::findAlbum()` answers the stored ID with the
  `foreignAlbumId` the row stores, and fails before any file moves when it answers another album.
  Sonarr and Radarr removals hold the item against the title's folder instead.
- A 404 for one title or album is a title already gone only when the same address answers
  `GET /system/status` with the app's own `appName` in that run. A URL base that no longer
  matches, and a proxy in front, answer 404 for what they do not know.
  `AbstractServarrClient::answersAsItself()` asks once per `ServarrContext`, and every read of
  one title, Delete Title's delete, and Lidarr's album delete take a 404 through it. Otherwise
  the 404 is a failure like a request that went unanswered.
- A list read that comes back 200 with a JSON object is a failed read, not an empty list, because
  a proxy or an error page answers so and an empty tag catalog, track file list, or history would
  empty what the app holds. `getJsonList()` and the `$lists` batch read hold every list the app
  reads to a JSON list, and the webhook lookup before Add Webhook does the same, so no second
  webhook is added.
- A save of a webhook that runs out `SERVARR_WEBHOOK_TEST_TIMEOUT_SECONDS` is a test the app
  could not finish, because Sonarr and Radarr send a test message to the webhook's URL before
  they save it. `ServarrWebhookSetup` gives that failure the reason
  `MediaManagerWebhookSaveFailure::TestUnanswered` and names the URL's port, which a firewall on
  the computer that runs Tabularr most often holds. `SetupWebhookPortMove` starts one step for each
  app that `SetupTriggers::movePlan()` names, and `SetupTriggers::moveApp()` ends such a step as
  `SetupWebhookJob::HELD`, apart from the steps of the apps that refused or did not answer, so the
  Status note can name the firewall once for all of them. An app whose webhook was moved, or calls no
  former port, is marked as reached in `PortChangeNotice`, which keeps the marks until every app
  answered, so the Status item names only the apps that are left and the next move asks only those.
- A save whose test reached nothing at the webhook's address, or reached a server that refused it,
  gets the reason `MediaManagerWebhookSaveFailure::TestFailed`, so the trigger wizard can tell an
  app that cannot reach Tabularr at that address from one that refused the save for a reason of its
  own. Every message about a save names only the scheme, host, and port of the webhook's URL, which
  `UrlRedactor::origin()` gives, because the rest of a trigger's URL names the trigger.
- `MediaManagerWebhookSetup::webhooks()` lists an app's Webhook connections with their URLs, and
  `remove()` deletes one. The trigger wizard counts a webhook as one Tabularr added for a trigger
  when its name is one the wizard or Setup gives and its URL carries the trigger's own segment, so
  Add to Sonarr finds the webhook it added before, and deleting the trigger removes it. A webhook
  under another name whose URL carries the segment, and each turned-off connection of the app,
  which is not asked, get an error line in the delete's answer that says where to remove it.
- The app's test of a webhook sends the webhook's password, which is the trigger's token, to its
  address, so Add to Sonarr, `SetupTriggers` and the port move first call `AppReachCheck::reach()`,
  which sends a test with a check code to `/hooks/check`, and write the webhook only when that test
  reached this install. The app passes a test that any server answered with a success, so a passed
  test counts only when this install's hook left a receipt for its code, as docs/API.md
  "Setup's address check at `/hooks/check`" says. `MediaManagerWebhookCheck::$waitedOut` marks a check that got no answer
  within the wait, which the port move lists as held by a firewall, as it lists a save that waited out.
- Bazarr sends the trigger's token at its next subtitle event and has no test message to ask for,
  so before `SetupTriggers` or the wizard's Set in Bazarr writes Bazarr's webhook,
  `AppReachCheck::reachFromHere()` posts a check code to `/hooks/check` at the address from this
  install itself and the webhook is written only when this install's hook left a receipt for it.
  That proves that the address leads to this install, though not that Bazarr reaches it there.
  The request may reach Tabularr's own port, because it carries only the check code.
- Bazarr keeps one webhook, which a person may rely on, so deleting a Bazarr trigger leaves it
  as it is, and `SubtitleManagerTriggerWebhook::linesAfterDelete()` answers an error line for each
  Bazarr connection whose webhook still calls the trigger, or that is turned off or did not answer,
  which says where to clear it in Bazarr.

`ServarrConnectionTester` reads `GET /api` only after the status route fails with an HTTP error
that is not a refused key. A healthy service costs no second request. When `/api` lists the
app's version as neither current nor deprecated, the test and the monitor say the service no
longer serves the API version the app speaks. An answer without both lists gives no verdict.

A title's other names live in `media_title_names`, one row per name, with the connection that
gave it and its kind: `original`, `alternate`, or `translation`. A source replaces only its own
rows, and the main title is never a row there. `fts5_search_title_names` indexes the names, so
the general search finds a title by any of them.

## A Sonarr that serves another source's data

Some installs put a proxy in front of Sonarr that stands in for Sonarr's metadata server, or run a
fork of Sonarr, so that Sonarr reads some series or all of them from TMDB, TVmaze, or an anime site
rather than from TheTVDB. Sonarr's API answers such a series in its usual shape, and nothing in
`/api/v3/series` names the source, so the app reads it as it reads any series. A fork may name the
source in `/api/v5/series`, which the app does not read. Read from three such projects' sources on
2026-11-27, the answer differs from TheTVDB's in these ways.

| Field | What such a Sonarr answers |
|---|---|
| `tvdbId` | TheTVDB's ID where the source links one, else a stand-in: 1,000,000,000 plus the TMDB ID, 2,000,000,000 plus the TVmaze ID, or 2,147,000,000 plus the AniDB ID from the proxy, and a negative number from the fork |
| `tmdbId`, `imdbId` | TMDB's ID and TMDB's link to IMDb |
| `tvMazeId` | 0 |
| Season and episode numbers | The source's own order, or the TMDB episode group chosen for the series, and one season 1 for an anime source |
| Episode `tvdbId` | Stand-ins from 180,000,000 upward from the proxy, and 0 from the fork |
| Titles, plots, and air dates | The source's |
| Sonarr 5's `seasonType` | `official`, or the ID of the TMDB episode group, which is none of Sonarr's words |

- `App\MetadataProvider\Models\TvdbId` is the one rule for what can be a TheTVDB ID: a whole number
  from 1 up to 99,999,999. TheTVDB's largest IDs are its episodes', near twelve million in 2026, so a
  stand-in is never a TheTVDB ID, and the sync stores none as one. Sonarr's own NFO files and its folder
  names carry the same stand-ins, so `FolderIdParser`, `NfoIdCollector`, and the Plex, Jellyfin, and Emby
  mappers apply the rule too, and no NFO file, folder token, list export, or provider anchor of the app
  takes a stand-in.
- A Sonarr series with no TheTVDB ID is a series such a Sonarr serves from another source, because
  Sonarr holds every series it reads from TheTVDB under its TheTVDB ID. The detail panel's Sonarr
  section then reads None in its TVDB ID row and says why in a line under its facts, which
  `MediaDetailTitlePanel::managerTvdbNote()` words. The series anchors on
  TMDB by Sonarr's TMDB ID, which is the manager's own ID, as METADATA_PROVIDERS.md
  [Which ID wins](METADATA_PROVIDERS.md#which-id-wins) describes for any manager ID.
- A series the source links to TheTVDB keeps TheTVDB's ID, and its files follow the source's numbers.
  The episode map joins them to TheTVDB's episodes by name and date and never by number, as
  METADATA_PROVIDERS.md [The episode map](METADATA_PROVIDERS.md#the-episode-map) says, so a file the
  source numbers S01E13 finds TheTVDB's S02E01, and TheTVDB's order fits only where the two orders agree.
  Metadata Matches therefore counts TheTVDB's order as matching every file only where TheTVDB's own
  episodes fit the files.
- A `seasonType` that is a TMDB group's ID names no order `EpisodeOrder::fromMediaManager()` knows, so
  the media manager's step of the episode order chain does not answer, and the steps after it do.
- Rename Title Folders to Match Media Manager takes Sonarr's own suggestion, which Sonarr's lookup by
  the item's ID gives, without an empty ID tag, as CONNECTIONS.md [Folder IDs](CONNECTIONS.md#folder-ids)
  says. So a stand-in in the folder name is Sonarr's spelling, and the app reads none back as TheTVDB's.
- A row a sync stored before the rule keeps its stand-in until a read replaces it: Scan & Update for
  Sonarr and the media servers, and Get Latest from NFO Files for NFO files.
- A proxy that only translates names and plots leaves the IDs and the numbers TheTVDB's, and the
  episode map treats the translated names as it treats Sonarr 5's metadata language.

## How a Lidarr album finds its artist

Lidarr's `artist.path` is where Organize would put the files, not where they are. A library
organized by Picard, beets, or by hand disagrees with it, and not only in spelling: Picard
writes a folder per credit, so one artist owns files in `A$AP Ferg`, `FERG`, and
`A$AP Ferg feat. Future`, and one folder can hold albums by several artists.

`LidarrArtistResolver` therefore nominates every plausible artist for each album title, and the
sync joins albums to titles by exact path equality on `trackfile.path`. A wrong nomination
matches nothing, so widening nomination can only add matches or waste one request.

| Tier | Key | Cost |
|---|---|---|
| T1, the path | `dirname(title_path)` to `artist.path` | None, from the artist list in hand |
| T2, the MusicBrainz artist ID | The files' `mediainfo_music_tags.musicbrainz_album_artist_id` and `media_titles.musicbrainz_artist_id`, each split at `/` and `;`, to `artist.foreignArtistId` | One read of the titles' tags |
| The release group | `media_titles.musicbrainz_release_group_id` to the artist of the album `GET /album?foreignAlbumId=` returns | One request per album, only when every unplaced title carries an ID and it costs fewer requests than T3 |
| T3, the track file folders | The folders `GET /trackfile?artistId=` reports for each candidate artist | One request per artist, cached in `runtime.mediamanager_artist_folders` |

- The tiers are a union, not a ranking. Ranking T2 above T1 would let one wrong tag move a
  title off an artist that matches by path.
- T3 runs only for folders T1 and T2 left without a candidate, and a library Lidarr organized
  never reaches it. Artists whose path is not a local folder are probed first.
- The cache is read for every folder, placed or not. A folder holding albums of two artists is
  placed under the first by path and reaches the second through its cached row.
- The artist walk sends the same `GET /trackfile?artistId=` request, so it records each walked
  artist's folders in the cache, and T3 probes only the artists the walk does not read.
- A library scan probes every artist with files that holds no probe within the TTL, so the scan
  that finds an album places it. With every artist probed it answers from the rows alone.
- A Scan & Update probes again rather than trusting the rows, at most
  `SettingsRegistry::MEDIAMANAGER_ARTIST_FOLDER_PROBE_MAX` artists, 500, the least recently probed
  first. Each probed artist leaves rows keyed by its ID, which is how the next run knows where to
  continue.
- A folder gets a negative row, artist ID 0, only once every artist with files holds a probe
  within the TTL or was walked in the same pass. A negative after a partial probe would brand a
  folder absent when its owner was simply not reached yet. A cached row that names an artist Lidarr no
  longer lists owns nothing, so it does not keep the folder from such a row.
- An album no tier placed and no probe ruled out is unplaced. It holds no
  `mediamanager_title_absences` row, so its owed read stays and a later scan asks about it again
  once the read is due. The scan's closing
  sentence and the Status page count it. The Status page leaves out an album whose owed read no
  scan has made yet, which is every album of a first scan still running.
- Rows expire after `SettingsRegistry::MEDIAMANAGER_ARTIST_FOLDER_TTL_DAYS`, 14, and a forced sync
  bypasses them, which is how an artist added to Lidarr later is found.
- In a folder holding two artists' albums, the first artist whose files match a title writes
  its row, because a title has one row per connection.
- A placed album no walk reached gets a second round over the other artists its folder's cache
  rows name. It is recorded as not in Lidarr only when every artist with files was walked or
  probed within the TTL.
- One album in two folders goes to the title that already holds it, else the one holding most of
  its track files. The other title's absence row names the holder, and its detail panel shows the
  holder's folder as the Lidarr folder.

### An album whose artist is already known

The tiers need Lidarr's whole artist list, which a pass downloads for any album title it reads,
and on a production server that listing took 28 seconds for 3,177 artists. A plain or watch
scan, its owed reads, and a Scan & Update of some libraries therefore walk an album first under
an artist already known for it, which they learn in two ways that cost no list.

- An album an earlier read found holds that artist's ID in `mediamanager_titles.artist_remote_id`,
  the row its own connection wrote. This is how a changed file of an album the app knows finds its
  artist, which is the owed read that cost a large library's job 15 the 28 seconds.
- A new album is named in the record of the import that wrote its track files. The pass reads
  Lidarr's history of the last `SettingsRegistry::SERVARR_HISTORY_LOOKUP_SECONDS`, a day, a page
  of 5,000 records at a time, newest first, while an album of the pass that has no stored artist
  is not named yet, and only when some album of the pass has no stored artist. Step 3 of
  CONNECTIONS.md "How Sonarr and Radarr find a title" describes the paging.

`LidarrSyncAdapter::syncLidarrAlbumsUnderKnownArtists()` is the one step that walks these
artists, each read by its ID with `GET /artist/{id}`, with the same walk and the same exact join
on `trackfile.path` as the full walk, so the album gets the same rows. The two ways nominate as a
union, as the tiers do, so an album the history names under another artist than its stored one is
walked under both, and the join decides.

- An artist Lidarr no longer holds, an artist that cannot be read, a folder the history names under
  two artists, and a history that cannot be read leave the album to the full walk, and so does an
  album the walk of its known artists did not write, as when Lidarr now holds the album under
  another artist or a misfiled import named the wrong one.
- The walk of the known artists records nothing about an album it did not write, no absence row
  and no negative cache row, because only the full walk's resolution is complete enough to say
  Lidarr does not hold it.
- A pass whose albums the known artists all place downloads no artist list, and a pass that reads
  every library downloads it as before, because it walks every artist.

## Files a media manager cannot list

A file the service holds no record for keeps its title's owed read open until a rescan lists it.
Some files no rescan lists, and `MediaManagerUnlistedFileReason` names them, in one SQL fragment
that the owed reads, the scan's unlisted file check, the rescan requests, and the detail panel
share:

| Reason | The file |
|---|---|
| `no_entry` | sits at an episode or track the service lists nothing for |
| `slot_held` | repeats an episode or track another listed file holds, or for a movie, the movie |
| `held_here` | belongs to an album another folder of which holds the track files Lidarr lists |
| `unplaced` | sits at no episode or track, such as an episode 0 inside a regular season, but not a series' file whose name holds an air date, because Sonarr finds the episode of a daily series' file by its date and can list it |

A read whose every unlisted file has a reason retires the title at once and logs it at info with
the reasons. A changed file with a reason owes its title no read either. A file with no reason
keeps the waits of an hour and then a day, the rescan request, and the read limit. A change the
media manager reports for the title later, in its history or through a trigger, reopens it for one
read. The detail panel's Library table shows
each unlisted count with its reason. A file with no reason reads as one the media manager has not
listed yet while the title is owed a read, and as one it does not list once the reads end, which
only a fix in the media manager changes.

## How a Lidarr track finds its song

Lidarr's track list numbers the release Lidarr picked, which can differ from the files' own
numbering. A track therefore joins the entry of the file Lidarr links to it by `trackFileId`,
and that file is matched by exact path, so the join is exact.

- The artist's track file rows are written before its albums' tracks, because the track join
  reads them.
- A track with no file writes nothing, so a track's data comes only from the file Lidarr links
  to it. Its number can name another song's entry, as when Lidarr's release orders the songs
  differently from the files.
- A track whose file sits in another folder, or one the app does not track, writes nothing,
  for the same reason.
- A complete pass drops the connection's rows on the album's entries it did not write.

## Adding a title back

[Add Titles Back to Media Manager](../site/content/manual/connection-tasks/add-titles-back-to-media-manager.md) adds a title a manager lost through the `MediaManagerTitleAdder`
port, which `ServarrTitleAdder` serves for Sonarr, Radarr, and Lidarr. The title's
`mediamanager_titles` row names the connection, quality profile, monitoring, and genres, because
a removed library has no path binding left to route by. A title with no such row goes by its
`mediamanager_released_titles` row, unless its library is bound to another connection now, because the
old one no longer manages that folder. A title with neither, such as one a sync released before
schema step V338, is skipped with a reason that says to add it by hand. The root folder is the parent of the
title's folder, mapped through the connection's path mappings, and the add refuses one the
manager does not have rather than choosing another.

The app keeps neither a movie's minimum availability nor an artist's metadata profile. A movie
is added with Released, and an artist with its root folder's default metadata profile. Lidarr
unmonitors the artist when `addOptions.monitor` is `none`, and a non-empty `albumsToMonitor`
replaces `monitor` for the albums, so the add sends `all` beside a list of albums and `none`
without one. An album the metadata profile leaves out is never listed, so it stays unmonitored.

## Release profiles and locks

[Add Locking Tags](../site/content/manual/connection-tasks/add-locking-tags.md) is the one task that adds
a setting to Sonarr or Radarr: a release profile that requires a release group, a streaming service, or a
word of the titles that carry a tag such as `lock-mark`. `MediaManagerReleaseProfileEditor` is its port,
`ServarrReleaseProfiles` the adapter, and `ReleaseLockPlanner` decides which lock a title gets without
asking anything. The connection's Allow Adding Release Profiles permits it.

Both apps read a profile the same way, measured on 2026-12-23 on Sonarr 4.0.20 and 5.0.0 and Radarr 6.3.0
and 7.0.3 with made-up releases sent to `POST /release/push`:

| Question | Answer |
|---|---|
| Which titles a profile holds for | Those that carry one of its tags. A profile without a tag holds for every title |
| Several terms in Must Contain | One of them is enough |
| Several profiles that hold for one title | A release has to pass each of them, so two groups turn every release away |
| A term | Text that the release name contains in any letter case, or a .NET pattern when it is written as `/pattern/i` |
| A profile that is off | Holds for no title |
| A pattern that cannot be read | Accepted by the API, so Tabularr escapes every value it puts in one |
| A tag ID that names no tag | Accepted by the API, and the profile holds for no title |

Radarr before version 5 has restrictions at `/restriction` in place of `/releaseprofile`. They have no
name and no switch, and they keep their terms as one text with commas between them.
`ServarrReleaseProfileClient` falls back to them on a 404, which rests on Radarr's source and was not
measured.

A profile without a tag would stop most downloads, so `ServarrReleaseProfiles::addReleaseProfile()` never
leaves one behind. It reads the tag from the app by its ID right before the add, reads the profile back
right after, and deletes it when the tag is missing. An add whose answer was lost can still have worked,
so the list is read again for a profile of that name and term before the add counts as failed. The title's
tag goes on before the profile is added, because a tag alone locks nothing, so a stop between the two
leaves a title that the next run finishes.

A profile a person made counts as a lock when each of its terms asks for the same value.
`ReleaseLockKind::isAskedForBy()` tests a term against made-up release names that carry the value and
against the same names with another value, because a person can have written the term as text or as a
pattern of their own.

## Rescan and rename

The wording keeps the direction plain. "Ask … to Rescan" has another app look at the disk, and
"Get Latest" reads another app's data into this one. "Scan" is this app's own walk, and "Update"
appears only in [Scan & Update](../site/content/manual/system-tasks/scan-update.md) and
[Deep Scan & Update](../site/content/manual/system-tasks/deep-scan-update.md).
`ScanActionNamesTest` holds user-facing text to this.

[Ask Connections to Rescan](../site/content/manual/connection-tasks/ask-connections-to-rescan.md)
asks every connection that covers a title folder, the manager through `MediaManagerTitles` and
the media servers through `MediaServerNotifier::rescanOnRequest()`. `RescanConnections` answers
which connections cover a folder after path mapping, for the menus, the dialogs, and the run. The
task waits on the manager's rescan through `MediaManagerTitleRescan`, for Sonarr, Radarr, and
Lidarr, and never on a media server. When the run ends one
[Get Latest from Media Managers](../site/content/manual/system-tasks/get-latest-from-media-managers.md)
run over the rescanned titles reads what the managers now know. Its options Ask Media Managers and
Ask Media Servers narrow whom it asks.

- A whole library path, or every library, sends one request per connection and waits for none.
  `SettlesFoldersInterface` lets the task settle those folders before discovery, so no file is
  walked. A manager moving titles is skipped and named, because the rescan would record the files
  the move is still copying.
- A run with file filters goes title by title, because the filters take part of a path.
- The closing sentence and each file's details name the connections asked. A dialog's line, a toast,
  and a result line say connections, because one request reaches every one that covers the folder.
- The Rescan All item of a connection's menu on the Connections page sends one command for the
  whole library too. Both are a person's request, so they ignore the connection's Scan Requests
  choice. Nothing else sends a media manager a rescan of its whole library, and
  `MediaManagerRequestsTouchOnlyChangedTitlesTest` holds that.

Ask Connections to Rescan is also the run option `ask_connections_to_rescan` of a task that
changes files. `LibraryChangeBroadcaster` then asks the connections that cover the files the run
touched, as each connection's Scan Requests choice allows. Delete Title and Rename Title Folders to Match Media Manager
ask the media servers alone, because the media manager did the work and knows of it, and so does
Shorten the Title Folder of Shorten Long Paths for Windows, which has the media manager move a title
folder to a name the app chose, through `MediaManagerFolderRenamer::moveTitleFolder()` and the same
`moveFiles` path update. Rename Title Folders to Match Media Manager goes through the same method when
Replace Special Characters or Shorten Long Titles changed the name the media manager gives, and marks
the folder name as kept in `media_title_folder_choices` as Shorten the Title Folder does, through the
`KeptTitleFolderMove` both share. Shorten Long Titles finds where the title ends in the name by the
title the media manager holds, which `MediaManagerFolderSuggestion::$managerTitle` carries, so a title
that holds braces is cut and the tags after it stay, as NAME_AND_PATH_LIMITS.md "Title folder cuts for
Shorten the Title Folder" says. Neither Sonarr 4 nor Radarr 6 gives such a folder its format's name
back by itself: a refresh, a rescan, and a rename of the files leave the path, and Radarr's
`autoRenameFolders` is a stored setting that nothing in its core reads. A person who moves the title
to another root folder in their editor gives it the format's name again. Rename Title
Folders to Match Media Manager first waits for the `MoveSeries` or `MoveMovie` command that its path update queued,
through `ServarrCommandProcessor::awaitMove()`, because a server asked before the move ends reads a
folder that is going. It waits whether or not a media server is asked, because the run holds the
files until they have moved and `MovedTitleFolder` then has the library follow the folder at once,
and it asks no media server when the move failed or did not finish in `SERVARR_COMMAND_WAIT_SECONDS`.
Sonarr and Radarr also
finish a move that could not touch the files and put the old path back, so the folder has to be at
its new path on this host too, as `RemoteRenameWait` sees it.

After a run renamed, moved, or changed files inside a Sonarr or Radarr title, `ServarrSyncCoordinator`
waits for that title's rescan and then reads the title again, in one `ServarrSyncService` pass per
type through `ServarrRescanReads`. The rescan gives a renamed file a new file ID and reads its
quality from the new name, so Release Info shows both at once rather than after the next Get Latest
from Media Managers. A path no title holds, a title folder move, a copy, and a delete are rescanned
without a wait. Each title is asked once for each change, at its folder, however many of its
folders changed, as [SCAN_AND_REFRESH.md](SCAN_AND_REFRESH.md) says. A track that lies loose in
a Lidarr root folder has no album folder of its own, and Lidarr's rescan of its folder reads the whole
root folder, so `LidarrUpdateProcessor` holds that rescan to the end of the run and sends it once
however many loose tracks the run changed. A call made outside a run is a run of its own.

Lidarr's `RescanFolders` command adds an artist it does not hold whose files it finds, unless the command
says `addNewArtists` false. Every rescan Tabularr sends Lidarr by itself says so, because it would bring back
an artist a person deleted there with the files kept: the one after a change of a run, the one of a
root folder at the run's end, and each run of Ask Connections to Rescan that
`MediaManagerRescanLauncher` or a trigger's report of a missing file queues, which carries the hidden option
`asked_by_tabularr`. A rescan a person, a person's schedule, or the API asks for leaves the setting to
Lidarr, and a title such a run hands on to wait keeps that. A title Tabularr asks about joins a person's
waiting run, and a person's never joins one of Tabularr's, as `RescanAsks::joins()` says.

A run a scan queues for a file the manager has not listed has Skip Files in Use on, as
`tasks.default_check_file_use` says, and so does the run a trigger queues for a file the manager
reported missing while it is on disk. A run with it on rescans no title whose files or folders on
disk are in use. The run waits for such a title as one run, which goes back to the queue and
looks again once they settle, and a scan's later ask for the title joins it. A run that also sent
other rescans hands the title to `MediaManagerRescanLauncher::queueHeld()` instead. A title held
for 12 hours is rescanned whatever is in use. While the media manager does not take that rescan,
the title stays held and the attempt counts as no rescan sent, so the run waits again as itself
and tries every `MediaManagerRescanLauncher::OTHER_USE_WAIT_SECONDS`, rather than ending with
errors and queuing a new run each time.
[FILE_USE.md](FILE_USE.md#where-the-check-runs) has the rule.

`ServarrCommandWaiter` waits on one command by reading its status in the task worker. This is
work inside a running task, not front-end polling. The gap between reads doubles from
`SERVARR_COMMAND_FIRST_POLL_SECONDS`, 1 s, to `SERVARR_COMMAND_MAX_POLL_SECONDS`, 10 s, within
`SERVARR_COMMAND_WAIT_SECONDS`, 600 s, because a busy Sonarr queues a rescan behind its own
work. A command that ends in any state but `completed` fails that title's step. A command still
running at the deadline is a warning, and the files keep their names. Three failed reads in a
row end the wait the same way.

[Rename Files in Media Manager](../site/content/manual/rename-tasks/rename-files-in-media-manager.md) gives each file the name Sonarr or Radarr suggests.

- With Rescan Titles First, on by default, the title is rescanned and waited on first. The file record
  must then match the file on disk in size, and its audio and subtitle languages must match the
  app's MediaInfo. Sonarr and Radarr re-read a file only when its size changes, so an edit that
  kept the size leaves them with stale languages, and such a file is skipped with a warning
  naming what they still list.
- A suggestion that is not a path inside the title folder, such as one with `..`, a leading slash,
  or a drive, is skipped and the file keeps its name. `ServarrRenamePath::insideTitleFolder()`
  decides it, and a title folder rename takes only one plain folder name. A backslash separates
  folders only in a path of a Windows system, which `ServarrContext::usesWindowsPaths()` reads from
  the remote side of the connection's path mappings, or from this host with no mapping, so a Linux
  folder such as `AC\DC` stays one name. A title folder's new name is also read the Windows way
  when this host runs Windows, because the folder lives on both systems.
- A file that still has the name Shorten Long Paths for Windows gave it, which
  `media_file_shortened_names` records by its path, is skipped while Rename Shortened Files is off,
  and the manager is not asked to rename it, because its suggestion is the long name again.
- A run that renamed a file forgets what Set Episode Order in Media Servers kept of each media
  server's read of the file's series, `KeptOrderRepository::forgetSeriesOf()`, because that read
  names the files by their old names. Sonarr has each file on its episode, so a person's answer in
  Choose Episodes holds no rename back.
- A media manager on Windows lists paths in backslashes. `ServarrRenamePath::pathMatchesFilter()`
  finds the file of such a path on Linux and macOS too. `ServarrFilesClient` gives the
  `relativePath` of each file record forward slashes when `usesWindowsPaths()` says so, so every task
  that finds a file by it, such as Set Audio Languages in Media Manager, finds it on every system.
- Each file is renamed by its own `RenameFiles` command under its mutation claim, and recorded
  as an `OutputKind::Move` outcome, so the file keeps its identity here.
- [Replace Special Characters in Filenames](../site/content/manual/rename-tasks/replace-special-characters-in-filenames.md), Remove Repeated Year, and the Long Name Handling option adjust the suggested
  name. `RenameFiles` takes no name, so with any of them on the app renames the file through
  `FileTransfer` and then rescans the title.
- Sidecar files the manager does not track follow the new name after the move is confirmed,
  and the report of the video lists the ones Tabularr moved under `RenameReport::SIDECARS`. The
  video's `.trickplay` folder and its folder in `Subs` are among them, because neither Sonarr
  nor Radarr renames a folder. The library rows of the sidecars the manager renamed itself
  follow them through `StoppedMoveLibraryRows::follow()`, read from the written-down moves by
  `SidecarFiles::madeElsewhere()` before Tabularr moves any, so the next library scan counts
  none of them as missing. Sonarr and Radarr give a subtitle a file name of their own format, such
  as `.2.en.srt` for the second English subtitle that Tabularr names `.en.2.srt`, so
  `SidecarFiles::filesBefore()` reads each sidecar's size, modified time, and number in the file
  system before the rename, and `madeElsewhere()` finds a sidecar that is neither at its old file
  name nor at the one Tabularr wrote down by those in the folder's listing afterwards. Its library row
  then has the file name the manager gave it when the run ends, with no library scan of the title and
  no request to the manager. A
  dry run lists every sidecar `SidecarFiles::wouldRenameWith()` finds for the old and the new
  name, those the manager renames itself too, because each ends under the new name either way.
  A rename the manager did not answer about, or reported complete before this host sees the new
  name, hands its written-down sidecar moves to Finish Stopped Renames, which waits while the manager
  has a rename of the title in its queue and moves the sidecars once the video has its new name, see
  [TASK_ENGINE.md](TASK_ENGINE.md).
- Files that trade names are renamed by `NameTrades`, because Sonarr gives no file a name another
  file has and answers the `RenameFiles` command as if it had. `RenameTurns` first puts the renames
  in the order that frees each name before another file takes it, so files that only follow each other need
  nothing more, and finds the rings of two or more. In a ring the first file waits in the hidden folder
  `TempDirectoryNames::tradingNamesFolder()` names, the others are renamed from the last one on,
  and each file Sonarr renames is at the path its record names while Sonarr does, so the record
  keeps its ID and gets one `episodeFileRenamed`. Each step is written down in a `name-trade` row
  of the owed work ledger before it is made, see [TASK_ENGINE.md](TASK_ENGINE.md). A name that a file
  outside the run's renames has is not asked for: the file is skipped with `NAME_TAKEN`. The order,
  the rings, and the refusal are in `AbstractMediaManagerRename`, so Radarr's renames and Rename
  Temporary Episode Titles have them too. The files of a ring are settled together, and a trade that
  could not be finished lists every one of them with `RENAME_UNFINISHED` and the cause.
- Lidarr has no rename suggestion here.

Rename in Media Managers, `rename_in_media_manager`, is a run option that depends on Ask
Connections to Rescan, with `tasks.default_rename_in_media_manager` off. When a title finishes in a run
with it on, `GroupCompletionTracker` hands the title's changed files to
`MediaManagerRenameLauncher`, which queues one [Rename Files](../site/content/manual/manage-tasks/rename-files.md) in Media Manager run with Rescan
Titles First on. The edit's own run finishes without waiting, and skips its own rescans for that title,
because the rename run rescans first and tells the media servers after the rename, so they scan
the new name. A rename run never queues another one. An in-place language edit is skipped by the
Rescan Titles First check, because remuxing a whole file to change its size was rejected as too costly
for a relabel.

Release Info offers Rename in Sonarr or Radarr after a save. It queues the rename with Rescan
Titles First off, because the release fields are the manager's own data and its suggestion already
reflects them. When only some files update there, those are renamed, and Retry Update takes the
files that failed.

### Files Tabularr renames keep their records

Sonarr, Radarr, and Lidarr record a file by its path. Their library scan leaves the record of a path as it
is, whatever file is there, drops the record of a path that is gone, and gives a file at a new path a new
record, read from the name and the audio tracks. A rename on the disk would therefore leave the record of
each file of a trade with the other file, and give a file with an unused name a record without its release
group, its revision, its quality, and its languages. `KeptFileRecords` in `App\MediaManager\FileRecords`
gives each file its record back, for every task that renames a managed file through `FileTransfer`:

- Rename Files with each mode of Bulk Rename and its undo, Rename from Template, Rename from MediaInfo,
  Replace Special Characters in Filenames, and Shorten Long Paths for Windows
- Move Files, Move Episodes into Season Folders, and Import Files when it moves
- Rename Files in Media Manager and Rename Temporary Episode Titles, for the files Tabularr names itself.
  A file Sonarr or Radarr renames keeps its record there already
- Every task whose output replaces a file at another path, at Install and through Accept in Staged Files:
  a conversion under another extension, such as Convert to MKV of an MP4, a version tag that gives a
  remuxed file a new file name, and Join Video Parts, whose joined file takes the record of the first part that
  Sonarr or Radarr lists on an episode or a movie, because each lists at most one file of an episode or a movie, and that
  need not be the first part. Sonarr keeps the record of a part it took off its episode, as after a person imported a
  later part for it, and that record is on nothing, so it counts only where no part's record is on an episode.
  `OutputFileReconciler` calls `keepReplaced()` once the output is in place, because only then is there a
  file to know it by, and the media manager still records the old path until its library scan

`RenamedFilesKeepTheirRecordsTest` finds each task that renames a video and names the ones that need
none of this, with the reason.

`keep()` runs right before the rename. It reads the records of the title once for each run and writes what
each file has, and what its new path has, into a `file-record` row of the owed work ledger, synced to the
disk. A row that cannot be written stops the rename of that file. A task that knows where its files go
writes the rows of a batch of files with one sync before the first of them moves, see TASK_ENGINE.md, and
`keep()` of each file then writes nothing for a row that is still there, and replaces it where the file got
another new path. `settle()` runs once for each title, after
the library scan that the task asked for and before Tabularr reads the title again, and it writes back
only what differs. A run with Ask Connections to Rescan off sends no library scan, and `settle()` then
gives each path its record at once, so the next library scan that the manager makes of its own finds every
path with the right record.

A run asks Sonarr or Radarr for the series or the movie of such a title twice, once before its files move
and once after the library scan, rather than at each of the four steps that need it. `ServarrRunTitleReads`
keeps the first answer for the library scan, which needs only which series or movie holds the folder, and
forgets it once the scan is asked for, because the scan gives renamed files new IDs and Radarr names the file
it shows by its ID. `putBack()` then reads the item again, and the read of the title into Tabularr's library
takes that answer, so a change a person or Sonarr made while the run waited is in both. The records of the
files are read anew at every step.

| Detail | What the file has after the rename |
|---|---|
| The episodes in Sonarr | For a template, and for a move, the episodes the file was on. For a name a person typed or a rule made, the episodes the new name numbers, and the ones the file was on where it numbers none. Two files never end on one episode because of it |
| The movie in Radarr | The movie. Where a movie has more files than one, Radarr shows the one it showed before |
| The tracks in Lidarr | The tracks the file was on, because Lidarr reads them from the tags |
| The quality, the revision, the languages, the release group, the edition | The file's own, and what the new name states in place of it |

Sonarr and Radarr fill in a quality and a language of their own where a name states none, so
`ServarrNameReader` asks them to read the name with the extension `.webm`, which stands for no quality,
and without the titles in it. What is not Unknown in that answer is stated. A name of nothing but titles
and numbers is asked about by nobody. A word of a title is nothing that the name states: Sonarr reads
the release group "Man" from an episode titled "Spider-Man" and a second release from "A Proper Burial",
and Radarr reads an edition from "The Final Cut". A name that states a resolution alone leaves the source
to the file, and the other way around.

Details alone go through `PUT /episodefile/bulk` or `/moviefile/bulk`, one request for the title. Sonarr
ignores the episodes in it, so a file that is to be on another episode goes through one `ManualImport`
command with the import mode `auto`, which leaves the file where it is. That command deletes the subtitles, NFO
files, and images the manager recorded beside each file, so `NameTrades::hold()` puts them aside for it. In
Lidarr, the details go through `PUT /trackfile/editor`, one request for each group of equal details. A
library scan of Lidarr that finds one new file reads every file of the album as new, and one that finds a file that is
no better than the one it had there reads the quality of the record again and leaves the rest. Radarr
shows the file it read last. `TitleFileRecords::$changesTogether` therefore writes down every file of such
a title. None of this depends on Allow Changing File Qualities, because it changes nothing that a person
sees in the manager, and it asks for no metadata refresh.

Undo Rename gives each file the record it had before the rename it undoes. `putBack()` answers with what each
file's record was before its rename and what it is once the rename gave it back, `RecordBeforeRename`, and
`KeptFileRecords` keeps both with the run through `RenamedFileRecordJournal`, which `RenamedFileRecordsOfRuns`
writes into the run's `renamed-file-records` group, so the run's task history holds them as long as its Undo
lasts. `keep()` of the undo, which `RenameFiles` passes the run it undoes, puts them into each file's row, and
`FileRecordPlanner` gives the file the earlier record whole, a detail the rename's file name stated included,
while the file's record is still the one the rename gave it. A record a person or the manager changed after
the rename is planned as any other is, so it stays. A run whose records were kept before this existed has
nothing in that group, and its undo plans each record as a rename does.

A record that a person or the manager changed in the meantime is not written over. A library scan assumes a
quality by the file's extension and by the size of its picture, so a quality that is neither is one that a
person set. A manager that does not answer before the rename is asked again afterwards, and the row keeps
the record ID and the details Tabularr last read of the file. The record is then the one the manager still
has under that ID, or the one its library scan dropped since, which the history of Sonarr and Radarr holds
with its episodes, quality, revision, languages, and release group. Lidarr writes none of this into its
history, so a track file gets back what Tabularr last read. What still waits at the end of a run is finished by `StoppedFileRecords` in
Finish Stopped Renames, on the same schedule as a stopped trade, and `RenamedFileRecordsHealthCheck` names the
titles on Settings, Status until then. See [TASK_ENGINE.md](TASK_ENGINE.md).

### A part ending, and files moved to other episodes

Sonarr's names leave out a part ending such as ` - part1`, so `AbstractMediaManagerRename` keeps
it through `MediaManagerPartEndings`: a suggested name gets the file's own ending back and the app
writes it, as an adjusted name, then rescans the title, and a part Sonarr does not manage is named
from the new name of the part beside it. A rename a person starts in Sonarr drops the ending.

Reorder Files hands Rename Files in Media Manager its `chosen_episodes` option, see
`ChosenEpisodes`. Before the names are read, `MediaManagerFileRenamer::moveToEpisodes()` has Sonarr
move the files in one `ManualImport` command with the import mode `auto`, which is what Sonarr's
Manage Episodes sends for a file whose episodes changed. Measured on a lab Sonarr 4, it keeps every
file of a swap and of a rotation where it is with its name, and a Manual Import with the mode
`move` keeps the names of files already in the series' folder too, so the rename after it is what
gives the new names. `PUT /episodeFile/bulk` answers 202 and ignores `episodeIds`. Two files sent
to one episode keep the last and drop the other from Sonarr with no warning, so the dialog asks
first, and the move refuses such a pair. A Manual Import deletes the subtitles, the NFO files, and the
images Sonarr recorded beside each file it moves, permanently and whether or not it writes metadata,
and the library scan that follows gives a subtitle to the video whose episode its name names. So
`NameTrades::hold()` puts the files beside every moved video in the hidden folder before the import, and
`release()` gives them back once the video has its final name. The rescan of Rescan Titles First
comes before the import, because Sonarr writes its own metadata files anew in a rescan. After the batch, `RenumberedItems::place()` puts each
moved file's item on its new episode, because an item keeps its episode through a scan, and the
title is read from Sonarr again. With Rename Episodes unchecked, Sonarr's rename preview is empty,
so the files keep their names.

Files a person chose for one episode keep a part ending the first one has, such as ` pt1`, and
take ` - part1` otherwise, and each later part takes the first part's new name with that ending
and its own index, `MediaPartParser::endingOfPart()`. `RenumberedItems::asPart()` then makes each
file's item that part of the episode, as a library scan does when a part arrives, so Join Video
Parts finds the parts in the library. For a series no media manager manages, the dialog hands the
same groups to Rename Files to Episode Order as its `chosen_parts` option, and
`EpisodeRenamePlanner` names them, see METADATA_PROVIDERS.md "Renaming to an order".
