---
covers:
  - src/Nfo
  - src/Web/Services/NfoTitleSource.php
  - src/Library/Merge/PlaceholderEpisodeName.php
  - src/Web/Presenters/NfoSourceText.php
  - src/Web/Repositories/NfoDetailRepository.php
  - src/Core/Database/Schema/NfoSchema.php
  - src/MediaServer/Support/MediaServerNfoEcho.php
  - src/MediaServer/Repositories/MediaServerNfoEchoRepository.php
  - src/Library/Identity/TitleCastEcho.php
  - src/Connections/Servarr/Services/ServarrNfoWriter.php
  - src/Connections/Jellyfin/Services/JellyfinFamilyNfoSavers.php
  - src/Tasks/User/Metadata/WriteNfoFiles.php
  - src/Core/Files/NfoWriteGate.php
  - src/Tasks/Execution/TaskNfoPreflight.php
  - src/Tasks/Contracts/WritesNfoFiles.php
  - src/Web/Presenters/NfoCompare
  - src/Web/Services/Files/NfoCompareReader.php
  - src/Web/Views/partials/nfo-compare-modal.php
  - src/Web/Views/partials/_nfo-diff.php
  - task:7c1de84a
  - task:7587aec0
---

# NFO files

An NFO file is a small XML file beside a video or in a title's folder that says what the title is.
Kodi reads it, Plex, Jellyfin, and Emby can read it, and Sonarr, Radarr, Lidarr, Jellyfin, Emby, and
tinyMediaManager write it. An album has one too, and so has an artist. A scan reads the ones under a library path whose Read NFO Files is on,
and stores what they say. `App\Nfo\Reading` reads one file, `App\Nfo\Scan` finds the files that
owe a read and reads them, `App\Nfo\Storage` holds the tables, and `App\Nfo\Source` is what the merge,
the columns, and the filters read of them. `App\Nfo\Writing` writes them for
[Write NFO Files](../site/content/manual/metadata-tasks/write-nfo-files.md), which needs no path to
read any.
A metadata provider may be asked by a title's IDs, as ["IDs"](#ids) says.

## The switch

`read_nfo` is a library path's own key in `config.json`, off when absent, and Read NFO Files under
Metadata in the path dialog. A path with no media type reads none, which `LibraryPath::readsNfo()`
answers. While no path reads them and Tabularr wrote none, a scan walks, stats, and opens nothing for NFO
files, and its plan has no phase for them. A path that reads none and holds files Tabularr wrote has those
noted, as ["The loop"](#the-loop) says. Saving a path that stops reading queues Rebuild Title Metadata,
which deletes its rows and merges the titles they spoke for. Prune History and Logs does the same for a
path that was removed or changed in `config.json`.

## Which files are read

| Name | Role | Where |
|---|---|---|
| `movie.nfo` | Movie | In the title folder of a movie |
| `<video name>.nfo` | Movie | Beside a video in the title folder, or beside a loose movie |
| `tvshow.nfo` | Series | In the title folder of a series |
| `season.nfo` | Season | In any folder of a series |
| `<video name>.nfo` | Episode | Beside a video of a series |
| `album.nfo` | Album | In the title folder of an album |
| `artist.nfo` | Artist | In a folder that holds album folders, or in an album folder |

- A name counts in lower case alone, as it does for Plex and Kodi.
- A track has no file of its own, and a music video is no kind the app has, so `<musicvideo>` is a wrong root.
- Every other `.nfo` file, such as the text art of a release, is never opened.
- A file that is itself a symbolic link is read only when it lands inside a library or a work folder,
  by the rule playback has. [SECURITY.md](SECURITY.md#linked-folders-that-point-out-of-the-libraries)
  states it, and `LinkedFileRoots` holds it. A file behind a linked folder is read as any other.
- A link that leads out is not recorded, and what was read of it before goes. Each scan asks it
  again, so a link that changes is read or dropped by the scan that finds the change. The log counts
  them in one line.
- A file is judged by its name and its place, and its root has to fit. `movie.nfo` holding an episode
  is a wrong root. A file whose role changes is read whole again.
- Files to Skip does not apply, because it says which files are a library's, and this reads one for
  its values. Skip Hidden Files does.
- A file named after the video speaks for a movie before `movie.nfo` does, and then the first by
  path. Of several files for one season or one episode, the first by path speaks.
- A file never changes identity. No title folds or splits because of one. A block joins the episode of its video with its season and
  episode number. One whose numbers are not the video's own joins none, and is marked.

## As a metadata source

`nfo` ranks after the media managers and ahead of the media servers, after the media servers for the
IDs, and after TMDB for the collection, so a file's set fills only what Radarr and TMDB leave empty.
[METADATA_SOURCES.md](METADATA_SOURCES.md) has the merge and what each source gives.

- Only a row `is_winner` marks gives a value. A block whose numbers are not its video's joins no
  episode, so it gives none. A file whose bytes are the ones Tabularr wrote is no winner, so another
  file of its title speaks, and one somebody edited since is theirs.
- A season's name comes from `tvshow.nfo` before `season.nfo`, and its summary the other way round. The row
  that `speaks` holds both, which the merge and the NFO Season group read.
- A name that only numbers its episode, such as `Episode 5` or `第5話`, goes behind a real one of any source, whichever
  source gives it, and stands where there is no other. `PlaceholderEpisodeName` has the words. The episode's own number
  alone, the word alone, the series' title or a season before a number, and a file's name with its `S01E05` are no real
  names either, because a media server shows them where it knows none. Another number alone is a name, as Glee's `2009`
  is. The series' title alone gives way to a real name of a later source only where the first source's name numbers
  the episode, because a pilot is often named after its series. The series' title is compared as normalized text, its
  letters and digits alone, so Jellyfin's `'Tis Time for Torture, Princess` is the title `'Tis Time for "Torture,"
  Princess`. A track's name is taken as it is.
- Kodi exports `1970-01-01` for a date it does not know, with the year 1970, and both are read as none. A year
  of 1970 with no such date is a year.
- The active group of a show's `episode_groups` is the order its episodes are listed in, where no media manager and
  no media server names one. [METADATA_PROVIDERS.md "Episode orders"](METADATA_PROVIDERS.md#episode-orders) has the order
  of the steps. A `displayorder` says what a player shows, and leads to nothing.
- A status is brought to the app's vocabulary for the kind of title and a country to its code, and one the app
  has no word for gives nothing. A certification with a country in front is the title's only in its certification
  country. One with none counts when no other is the country's.
- A file that gives another TheTVDB, TMDB, IMDb, or TVmaze ID than a source gives none of its IDs, because
  it may be of another work. Its other values still rank. It is held against the first of these that gives
  the kind: the media manager, the media servers, one of which has to agree, a metadata provider's own
  record, and the folder's name. A record that stands on a file's ID, or on a search nobody confirmed, is none.
- A title keeps its folder's TheTVDB or TMDB ID over a file's. A provider that holds nothing under it goes on to
  the file, and from then on its record stands on the file's ID, so the file's IDs count.
- An ID its own provider answered it holds nothing under fills no title, as ["IDs"](#ids) says.
- An ID a file gave leaves the title once the file gives none, though nothing of the file changed. The title
  falls back to the folder's, or to none. An ID it holds from elsewhere stays.
- A file of which another title's file names an ID gives no TVmaze ID either, because no index finds that one.
- A name of a file loses the ID tokens a title folder carries, such as `{tmdb-348}`. A rename would write
  one into a path, where it says which work the file is.
- A rating without a site's name is never read, so none can pass for IMDb's.
- A read that changed a value, a changed join, and a file that goes owe a merge of the title in
  the owed work ledger as a `title-merge` row, in the transaction that wrote them. A scan's final merge repays it, with no other title to
  merge too. A read that found the same owes none, as most of a Get Latest does.
- A read that takes nothing is repaid with a plain merge: the first one of a file that displaces none, and one
  that only adds. `NfoHeldValues` compares the values a merge keeps once no source gives them, which are a
  name, a year, an ID, and an episode's numbers, date, and runtime.
- `NfoTitlePeopleAndNames` runs with that merge. A file's actors, directors, writers, producers, and crew fill a title no other
  source credits in `media_title_people`, under `provider_connection_id` 0, and every other source that names any replaces them, a media server
  from the next Scan & Update on. They come back when a server's cast goes, and when a provider's answer that names nobody
  takes away the cast the same provider gave, which owes the title a merge. Its
  original, English, and local titles are names a search finds the title by, in `media_title_names`
  without a connection. Both go with the file.
- The people of an episode's file fill the episode in `media_entry_people`, under the same 0, while nothing else credits it.
  The People columns and filters read them beside the title's. An actor's character and a crew member's jobs are the `credit_detail`.
- Jellyfin and Emby write every person as an `actor` with a `type`. A producer, a director, and a writer are read as
  such, a guest star as an actor, and any other kind, as a composer, as crew with the kind as the job.

The media table has four groups, NFO File, NFO Title, NFO Season, and NFO Episode, while a library path reads NFO
files. NFO File reads the file named after a video, else its movie's `movie.nfo`, and a track's is its album's `album.nfo`. A release's text file
of that name gives way to `movie.nfo`. Its NFO column holds one of the first five states below, and
Locked beside it. `nfo_files.status_json` is a generated column, so no write keeps it in step.

ID Conflict of NFO Title is the title's row of `media_title_id_conflicts` whose connection is 0, on when a media manager, a media server, a match a
person confirmed, another record a metadata provider stands on, or the folder's name holds another ID than
the file. `NfoIdSources` decides it, as it does for the Sources tab, which says which of them it is.
It is stored, because neither the order of the sources nor a folder's ID can be read in SQL. The merge
refreshes it for each title it merges, which a sync, a read, a moved folder, and a changed order owe.

| Status | When |
|---|---|
| Written by Tabularr | Its bytes are the ones Tabularr wrote |
| Numbers Differ | A block of it holds another episode number than the episode its video is on |
| Read | It was read |
| Not an NFO | It is no XML |
| Unreadable | Any other state |
| Locked | It says its tool may not change it |

The Sources tab shows the values of the title's file, and one sentence per thing worth knowing from
`NfoSourceText`. A block of another episode number than the video's is compared with the episodes no
other block of the file speaks for, because the blocks that fit still give their values. No scan warns
of any of it.

## Albums

`album.nfo` is a title's file as `movie.nfo` is, and gives the merge an album's title, artist, date, year, genres,
type, summary, label, and MusicBrainz IDs, after Lidarr and ahead of the media servers and the tags.

- The artists are the ones Kodi credits the album to, else `albumartist`, else `artist`, which may be a track's.
  Several are one text with ` / ` between them, as tags write them, and then no artist ID is the album's. More
  than 512 characters of artists, or of labels, are none.
- The album's own date comes before an edition's, and `year` before `releasedate`. A date of another year than the
  album's is an edition's and is none of the album's. Lidarr 3 writes a date as its host does, so `03/01/1969` gives
  its year alone, and `10/25/1967`, `25.10.1967`, and `1967/10/25` the date, which has one reading.
- The label fills `studio`, as Plex's and Jellyfin's does. Lidarr 3 writes an album's labels with nothing between
  them, and a label that repeats itself is one.
- The type is one of `ReleaseKindVocabulary`, and one the app has no word for gives nothing. Kodi's `releasetype`
  is `album` where Kodi knows none, so that value says nothing.
- `musicbrainzalbumid` is the release's ID, and counts beside a `musicbrainzreleasegroupid` alone, because an old
  Lidarr wrote the group's ID there. An ID that is no UUID is none, and two of one kind that differ drop the kind.
- A file whose artist or release group is another than Lidarr's gives none of its IDs, and neither does one whose
  release group is another than the tags' where Lidarr gives none. The tags' artist is a track's and contradicts
  nothing. Where the tags name another release of the same group, the release is the tags'.
- Two albums whose files name one release are copies, such as a FLAC and an MP3 one, and each file gives its
  IDs. Where their titles differ, or their tracks' tags name another release or release group, neither file
  gives any. The title is the tags' album, else the file's, else the album's own, folded as a search folds it.
  `NfoAlbumIdConflicts::releaseCopies()` decides it from the files and the tags alone, so the order they are
  read in changes nothing. A release group and an artist repeat by themselves, because editions lie in several
  folders.
- A merge of an album takes along every album whose file names its release, and a read that changes a file's
  release owes those albums a merge, which takes back an ID the file gave before the other file was there.
- Lidarr's albums join a title by the exact path of their files, so an ID of a file leads Lidarr to no other.
- ID Conflict is on where a file's IDs are refused by Lidarr, the tags, or another album, and a sentence of the
  Sources tab says why.

## Artists

`artist.nfo` is read into `nfo_people`, one row per file, and speaks for no title. `people` holds nothing of it.
`NfoArtistJoin` says whom it speaks of, and writes the answer in `person_id` and `join_kind`.

| `join_kind` | When | Joined |
|---|---|---|
| `musicbrainz` | One person has the file's MusicBrainz ID | Yes |
| `name` | Nobody has its ID, and one performer has its name, whose ID is no other | Yes |
| `several` | Several people have its ID, several performers its name, or files of one name and several IDs lead to one person who has none | No |
| `other_id` | The one performer of its name has another ID | No |
| `unknown` | Nobody fits | No |
| `written` | Its bytes are the ones Tabularr wrote | No |

- A performer is credited so on an album or a track. An actor of the name is none.
- A name ignores case, as every name of `people` does, and so does an ID. Of several files of one person, one
  joined by its ID speaks before one joined by name, then the one higher up, then the first by path, which
  `is_winner` marks. So the artist's own file speaks before one in an album's folder.
- The people of an album come from tags a scan reads after the file. `MediaTitleOwedMerges::repay()` joins every file
  again, after a scan's final merge and after a sweep, and writes the rows whose answer changed alone. It asks nothing
  where no file of an artist was read.
- A file that joins nobody has a sentence on the Sources tab of the albums in its folder. One that joins the
  person another file speaks for has a neutral one, as two libraries cause, and none where both name one ID.
- `AlbumArtistTextRepository` reads what the winning files of an album's own artists say, for the Artist block of
  the detail panel's Overview and for Title Details. The track's performers are none of them, and neither is Various
  Artists. The block is the first artist the album's credit names whose file says more than a name, and the others
  stand in Title Details. An album with no credit takes the one artist of the name its title shows. A file under a
  path that reads none, one that is gone, and one that joins nobody show nothing.
- The text is plain. It is shown escaped, with its own lines, and no address in it becomes a link.
- Born, formed, died, and disbanded are the file's own text, because tools write a year, a date, or a date with a place.

## What a scan reads

While NFO reading is on for a path, a plain scan also reads an NFO file whose size or modified time
changed, and reads no NFO that stayed the same. A new item's NFO is read by the scan that finds it.
[LIBRARY_SCAN_CONTRACT.md "NFO files"](LIBRARY_SCAN_CONTRACT.md#nfo-files) is the rule.

1. `FileSearch` notes each NFO file the walk lists, with the size and modification time PHP already
   has from the walk's own stat.
2. `NfoWalk` compares them with `nfo_files` after each slice, and records that a new, changed, or
   returned file owes a read. A file that is gone keeps its row, and its values leave. A scan of one
   file lists no folder, so it asks by name for the files that speak for it, its title, its season, and its
   artist. A scan of an album folder asks for the `artist.nfo` of the folder above, which it does not list, and
   tells whether that one is gone.
3. `NfoReadPass` reads what the scope owes, once the titles have their rows, and writes a batch at a
   time. It opens the files outside any transaction.
4. It joins the files of the changed titles again, from what was read before, so a video that comes
   after its NFO file is joined without another read.

- A run that stops leaves the rest owed, and the next scan of those folders reads them.
- A file that cannot be read stays owed and is tried once per scan. The walk of the folders that changed
  during a scan reads only the files owed since it began, so it does not try again a file the scan's own pass
  could not read. One under storage the scan could not read is not tried. A share that itself fails, or whose files are slow to fail, is given up, and
  the rest of its files wait for the next scan. A file that fails alone holds up no other.
- The log names the first 20 files a pass could not read and counts the rest.
- A batch is 100 files, and fewer once they hold 1 MiB, because what a file says takes up to 25 times
  its bytes in memory.
- A file the database refuses is logged and stays owed, and holds up no other.
- A file whose bytes are the ones read before, such as one a tool wrote again, keeps its values.
- A gone file is judged as a missing video is. One under a folder the walk could not read is kept,
  and so is every one while the scan refuses to mark missing files. A file whose video the scan keeps
  is kept with it. A share that stops answering meanwhile is asked once, and its files are kept. A file
  whose name or folder changed by case alone is gone under the old spelling.
- The watcher queues the title folder of a changed NFO file, also when its extension is in Files to
  Skip.
- Get Latest from NFO Files reads every file of its scope again, whatever its size and time say, and
  leaves a file that is gone to a scan. It
  is what finds a file edited in place to the same size within the same second. Scan & Update reads
  what a plain scan reads.
- Deep Scan & Update reads every file Tabularr has read before, after the scan's own pass, and
  compares each file's bytes with the ones read before by their xxh128 hash. It parses and writes only
  a file whose bytes differ, so it finds a file edited in place as Get Latest from NFO Files does, and
  a run over files that did not change writes nothing. Its reads cost what the reads of Get Latest from
  NFO Files cost, which the table below gives.

An NFO file the library indexes is a file like any other. A changed one gets a new `media_files` row
and its old row is soft-deleted as `changed`, whether or not its values are read, and its title joins
the changed-title ledger. Reading adds no row to `media_files`. An install whose tools rewrite many
NFO files puts `nfo` in Files to Skip, which keeps the history out and the reading on.

## IDs

An ID of a title's NFO file may lead a metadata provider to the title, after every ID of a media manager
and a media server and after the folder's token. [METADATA_PROVIDERS.md "An ID from an NFO
file"](METADATA_PROVIDERS.md#an-id-from-an-nfo-file) is the rule.

- The IDs come from the file that speaks for the title, while its folder reads NFO files and the file
  is of the title's kind. A file the app wrote and nobody changed names none.
- An ID only an address names is stored, and `address_ids_json` lists it. It leads to nothing, and the
  merge takes it for no title.
- An ID two titles' files name leads to neither, and the merge takes it for neither. TMDB and TheTVDB
  number movies and shows apart, and an IMDb ID names one work of either kind.
- A read, a file that is gone, and a swept row owe a provider fetch to each title that gained or lost an
  ID, and to each title another file names the same ID for. `NfoIdChanges` finds them around the write,
  and reads the title's other files too, because one that takes over leaves their IDs behind.
  A title that stands on a source's ID or on the folder's token is owed none, but for the token's flag.
  It also owes a merge to each title of the same kind whose file names the ID, and a fetch to a series whose
  file names another episode order. All of it is owed in the transaction of the write.
- An ID its own provider answered it holds nothing under fills no title. TMDB answers for a TMDB ID and TheTVDB for
  a TheTVDB ID. `NfoUnheldIds` reads the answers of `metadataprovider_conversion_absences`, and owes each title whose
  file names the ID a merge before an answer is stored. A record the provider answers with later drops the answer,
  and the ID counts again. A provider that was not reached answered nothing. Get Recent Changes from Metadata Providers asks again
  for an ID answered 150 days ago, and an answer goes after 180 days as all provider data does.
- The Sources tab says of each such ID of the title's file that it is left out, in one line with the provider and
  the date it was last asked. `NfoTitleSource` reads it through `NfoUnheldIds`.

## What it costs

Measured on 2026-11-24 on a guest with 2 cores and 2 GB of memory, with production's 372,201 movie and
series files and 382,090 made-up NFO files of a usual size, from a cold file cache. SMB had 0.25 ms of
delay each way.

| Scan | Local disk | SMB |
|---|---|---|
| Plain, before the app read NFO files | 17 to 19 s of processor, 253 MB | 458 to 462 s, 238 MB |
| Plain, reading off | 17 to 18 s of processor, 254 MB | 458 to 466 s, 248 MB |
| Plain, reading on, nothing new | 22 to 23 s of processor, 324 MB | 469 to 470 s, 327 MB |
| The read of 100 changed files | Not told apart | 0.7 s |
| The first read of all | 202 s, 0.5 ms a file | 1,020 s, 2.7 ms a file |
| Get Latest from NFO Files | 188 s | 1,199 s, 3.1 ms a file |

- A local row compares processor time, because the guest's disk gave the same scan 28 to 67 s.
- The memory is the scan's peak. Reading adds about 70 MB for 382,090 files that are known already.
- The tables took about 345 MB with their indexes, and the database grew from 5,030 MB to 5,363 MB.

Music was measured on 2026-11-25 on a guest with 2 cores and 4 GB, with 23,000 made-up albums of 3,211 artists, 230,000
tracks, and 600,000 people, on a local disk from a cold file cache.

| Run | Reading off | Reading on |
|---|---|---|
| Plain scan, nothing new | 11.9 to 14.0 s, 6.6 s of processor, 226 MB | 13.1 s, 7.2 s of processor, 229 MB |
| The first read of 26,211 files | | 12.5 s, 0.48 ms a file, and 4.5 s of merge, 255 MB |
| Get Latest from NFO Files | | 22.2 s, 222 MB |
| A whole merge | 0.6 s | 1.5 s, 40 MB either way |
| The join of the artists' files, nothing changed | | 10 ms |

The database grew from 397 MB to 421 MB.

The same albums on an SMB share with 0.25 ms of delay each way:

| Run | Reading off | Reading on |
|---|---|---|
| Plain scan, nothing new | 236 to 242 s, 226 MB | 239 to 240 s, 230 MB |
| The first read of 26,211 files | | 85 s, 3.2 ms a file, 256 MB |
| The read of 100 changed files | | 0.4 s |
| Get Latest from NFO Files | | 157 s, 5.9 ms a file, 224 MB |

## The tables

| Table | One row per | Holds |
|---|---|---|
| `nfo_files` | File | Its path, role, title, size, modification time, hash, state, and what it owes, with the status and name generated from them. `written_hash`, `written_at`, `pinned_id`, and `written_sources_json` are what [the writer](#writing) recorded |
| `nfo_titles` | `movie.nfo`, `tvshow.nfo`, `album.nfo`, or movie's own file | The title's values. `is_winner` marks the file that speaks for the title, so a file that takes over needs no read. `address_ids_json` lists the IDs only an address names, `id_conflict` says whether another source names another ID, and `episode_group` is the show's active group |
| `nfo_volumes` | File and season | A season's name and plot, from `tvshow.nfo` or `season.nfo`. `is_winner` marks one for each season and role, and `speaks` the one that holds what both say, in `season_title` and `season_summary_id` |
| `nfo_entries` | File and block | An episode's values, its numbers, and the episode it joined. `is_winner` marks the one that speaks |
| `nfo_people` | `artist.nfo` | An artist's name, biography, genres, styles, dates, and MusicBrainz ID, and the person it joined. `is_winner` marks the file that speaks of that person |

- A file's values hang off `nfo_files.id`, and each row carries `media_title_id`, because a purge
  clears by title.
- Plots are in `shared_strings`. Lists and people are JSON.
- A missing file's row keeps what a writer recorded on it, and the title and episodes it spoke for.
- A file Tabularr wrote has its row and its values whether or not a path reads NFO files, and is no winner.
  The sweep of files no path reads leaves it.
- A name with no `connection_id` in `media_title_names` is an NFO file's.
- Change Media Location rewrites the paths with the library's, and drops what is stored under the
  new location.

## Writing

`WriteNfoFiles` writes a file beside each movie and episode video, a `tvshow.nfo` in each series
folder, and an `album.nfo` in each album folder, from the values the merge picks. `MetadataMergeService::pick()` gives them with the source of
each, with the title's own choices, and without the providers a run leaves out.

A title whose only match is one TMDB or TheTVDB found by searching its name gets no file, for the
title or its episodes, until a person confirms the match, and each of its rows says so and where to
confirm it. `SearchMatchHolds` decides, as for every task that writes a file from a title's data;
see METADATA_PROVIDERS.md "No file is written from a search match".

| Class | Does |
|---|---|
| `NfoTargets` | Names the files a video or a series gets, with their episodes, or why there are none. |
| `NfoSheetLoader` | Reads what may be written of a title: the picked values, the plots, the IDs, and the people. |
| `NfoComposer` | Turns that into the tags of each block. |
| `NfoPlanner` | Compares them with the file and decides. It writes nothing, so a dry run and a run plan the same. |
| `NfoDisk` | Reads the file, copies a replaced one to the trash, and writes through `FileTransfer`. |
| `NfoWrittenRepository` | Records the hash, the IDs, and the source of each value. |
| `NfoMark` | Makes the comment that marks a file with this installation's name, and says which installation's mark holds. |

### The write switch

Allow Tabularr to Write NFO Files, `library.allow_nfo_writing` in the NFO Files section of Settings → Scanning, is on
by default. When it is off, Tabularr only reads NFO files, so a person can be sure that no task, and no feature added
later, writes, fills, replaces, or deletes one.

- `NfoWriteGate` is the one gate. `FileTransfer` asks it in every method that changes the bytes at a path, which are
  `writeFile()`, `rewriteInPlace()`, `opensForRewrite()`, `replaceContents()`, `removeEmptyFile()`, and
  `installNewVersion()`, and in `move()`, `copy()`, and `copyAhead()` when they would write over an NFO file that is
  there. `NfoDisk` asks it before it copies the old file to the trash, so a refused plan copies nothing.
- A path is an NFO file by its name in any case, with the dots and spaces Windows drops from the end of a name and a
  `:stream` after it, and a link counts when its target is one, because a write through the link changes the target.
- A move, a rename, or a copy to a free name keeps the file's bytes, so a video that is moved or renamed still takes
  its NFO file along, as Rename Files and Rename Files to Episode Order do. A file a person uploads, sends to the trash,
  or restores from it moves the same way and is not refused.
- A task that implements `WritesNfoFiles`, which Write NFO Files does, is refused by `TaskNfoPreflight` at every launch
  door, Run Task, a schedule, a trigger, a retry, the API, and `bin/run.php`, before a job exists, a dry run too. Run
  Task shows the same sentence on the task's tile, with the settings page linked. A job queued while the switch was on
  is refused by `WriteNfoFiles::prepareDiscovery()` when the worker starts it.
- Run Task offers no Keep NFO Files Current schedule while the switch is off, and `NfoScheduleOffer::add()` refuses.
- `NfoWriteGateGuardTest` fails when a file under `src/` that knows of NFO files changes a file with PHP's own calls
  outside the gate, and when a task that uses the writer does not implement `WritesNfoFiles`. `FileTransferNfoGateTest`
  fails when a public method of `FileTransfer` is added that nobody judged.

### Whose a file is

- The second line of a written file is a comment that names the installation that wrote it and its home,
  and holds the xxh128 hash of every other byte of it, both included. The file is the installation's of
  that home while the hash holds, so a lost file record orphans none, and a file that came along with a
  moved folder is known.
- The home is the machine and the data folder: 16 hex characters of the hash of `/etc/machine-id` on Linux,
  of the host name elsewhere, and of the data folder's path. `InstallationId::place()` makes it and
  `homeOf()` holds the rule. A container makes a new machine ID and host name each time, while its data
  folder is a volume that outlives it, so there the home is the folder and the name.
- The name is `app.install_id`, 16 hex characters made at random on the first write or read and kept in
  `app_settings` by `InstallationId`. A settings file never carries it. It tells installations apart in a
  run's line and in Compare.
- So the files stay an installation's across a reinstall on the same server: a purge moves the data folder
  aside and the new one has a new name, but the same home. A copied database keeps the name and has another
  home on another machine, and so does a settings file imported there, so neither takes the files of the
  installation it came from. A backup restored on new hardware is the same case: the files written before
  are another installation's until a run under Replace writes them again.
- A mark that names no home, written by builds of 2026-11-26, is the named installation's. One that names no
  installation, written by builds of 2026-11-24 to 26 that only their tester ran, is the reading installation's,
  whose next run writes it again with its name and home. Two installations that each find such a file take it
  once, and from then on it names its home.
- A file another home wrote is someone else's, as a server and a desktop on one share each see the
  other's. So is a file whose hash does not hold, one that Tabularr wrote and somebody changed included,
  A run leaves it alone, under Fill Missing Tags adds the
  tags it lacks, or under Replace writes over it. Both copy it to the trash first. The run's line names
  another installation where one wrote it, and so does Compare.
- Rewrite Own Files Only writes this installation's files alone. A scan reads another installation's file
  as any other app's: it gives its values where a path reads NFO files, and is a winner like them.
- Two installations that both replace files written by others take each other's files in turn, each run
  copying the other's to the trash. Leave Alone on one of them ends it.
- A file whose bytes are not of the size its path names once they are read is no reading, and the next run
  or scan reads it again. A Windows client of a Samba share hands out a file's old bytes after the server
  itself changed it, while its size is already the new one.
- A file that says `lockdata`, `tmm_locked`, or `lockedfields` is left alone under every option.
- A link, a folder, and anything else that is no regular file is left alone under every option. A file
  that cannot be read fails.
- Nothing is deleted. A video's own file moves and goes to the trash with it as any sidecar does.
- A write is atomic, so a run that is killed leaves each file as it was or whole. The copy in the trash
  is made first, and is taken back when the write fails. Its owed trash record names the role
  `replaced`, so a run killed after the copy lists it as a replaced file.
- The video is claimed while its file is written, and a video that is gone by then gets none.
- A file is written where its folder leads. A title folder that is a link into a Read Only library, or out
  of every library, gets no file, and the run's line says why. [LIBRARY_ACCESS.md](LIBRARY_ACCESS.md#files-placed-through-a-linked-folder)
  has the rule.

### What is written

- A file whose bytes would be the same is not touched.
- A title's `year`, `title`, and IDs fall back to the stored ones, and so do an episode's name, date, and length.
- The default `uniqueid` is the ID the file was first written with, because Plex builds its GUID from it and
  keeps watched state by that. `nfo_files.pinned_id` holds it. A changed ID is written with Write Changed IDs alone.
- An episode's IDs are written only where the episode map is sure or a person matched it, and an ID two
  episodes hold is written for neither.
- An episode's name, date, and plot are the merge's, so a file Sonarr manages is written as the
  episode Sonarr has it on, whatever its own name says, and a file Sonarr does not manage whose own
  name names another episode than the one Sonarr has at its number, as in a show kept in its DVD
  order, is written as the episode its name names. The episode map marks the second `Sonarr Differs`,
  as [METADATA_PROVIDERS.md "The episode map"](METADATA_PROVIDERS.md#the-episode-map) says, and the
  media servers and the provider give its values.
- A block's numbers are those of the video's episode. Plex reads no file whose numbers differ from the ones
  in the video's name, so it reads none for a video Sonarr has on another episode than its name numbers,
  until Rename in Sonarr gives the video its own number. A video named in absolute numbers, as `Show - 076 - Title.mkv`, holds Sonarr's episodes of
  those numbers, and its block says the season of its season folder, or season 1 without one, and the
  absolute number, which is how Plex 1.43.3 read such names. `AbsoluteEpisodeName::shownAs()` gives
  them, and `NfoJoin` joins such a block back to the episode it was written for. Without Sonarr no episode
  holds the numbers, so the video gets no file, as
  [MEDIA_IDENTITY.md](MEDIA_IDENTITY.md#a-video-named-in-absolute-numbers-joins-sonarrs-episodes) says.
- A media server's IDs of an episode count only where they hold an ID such a match gives and none that differs
  from one. The wrong episode guard marks a file only where the server's ID, name, and date all disagree, so an
  unmarked server ID is no proof, and Plex would keep watched state by a wrong one.
- A file of several episodes holds a block for each. A block is written with its own numbers.
- A block with no title is written for no file, but for one of Tabularr's that a value has to leave.
- A date is a day. A rating is written under Kodi's name of the site and in the site's own scale.
- A season's name that only counts it, as Season 1 does, is not written.
- No image is written, and no address of one but under Write Poster Addresses. A show's title is not written in an
  episode's file.
- `movie.nfo` and `<video name>.nfo` are both kept current where Tabularr wrote both, because a player reads
  one of them.
- A written file is a file like any other to a library that indexes `.nfo`, so a rewritten one adds a row
  to its history. `nfo` in Files to Skip keeps that out.

### Albums

An album's tracks are no rows of a run. `WriteNfoFiles::narrowBuffer()` puts the album's `album.nfo` in
their place, once, and `NfoComposer::album()` fills it with the title, the artists, the genres, the type, the
summary, the date, the year, the label, and the MusicBrainz IDs. No `artist.nfo`, no track, and no image is
written.

| Tag | Read by, as measured on 2026-11-25 |
|---|---|
| `title`, `albumArtistCredits`, `type`, `label` | Kodi |
| `review`, `musicbrainzalbumid`, `musicbrainzreleasegroupid` | Kodi and Jellyfin |
| `genre`, `releasedate`, `year` | Kodi, and Jellyfin where the tracks' tags hold none |
| `studio`, `musicbrainzartistid` | Jellyfin, which reads no `label` and no credit |

- Jellyfin 10.11.11 takes an album's title and artists from the tracks' tags whatever the file says. Emby
  4.9.5 read nothing of the file in a music library that reads NFO files, and Plex reads none. Kodi is not
  in the lab. Its tags are the ones `CAlbum::Save()` writes, as the reader's fixture has them.
- Several artists are a credit each, split on ` / ` as the merge joins them, and then no artist ID is
  written, because the reader gives several artists none.
- An ID that is no single MusicBrainz ID is left out.
- An album's file keeps no pinned ID, because no player keeps anything by a MusicBrainz ID. Write Changed
  IDs changes nothing of it, and Provider to Leave Out neither, because no metadata provider gives music.
- `NfoTargets::album()` gives a folder none whose tracks are of several albums: two release groups in their
  tags, or two album names where a track names no group, compared as a search folds them and without a
  disc's number at the end. The run says *Its folder holds more than one album*.
- A track whose title path is itself, as a track in an artist's folder is, says *It has no album folder of
  its own*. The discs of an album in folders below its own write the one file of the album folder, which is
  the one a scan reads.

### The loop

A written file is read by a server, the server is read by a sync, and the file is read by a scan. One old
value would then support itself forever. Three rules stop that.

1. A file whose bytes are the ones Tabularr wrote speaks for nothing, and comes last in the merge.
2. A media server row that repeats such a file gives the merge nothing. A row of the table of its kind
   in `MediaServerNfoEcho::TABLES` marks it, and `MediaServerNfoEcho` decides it at the start of each merge.
3. A tag stays in the file until a source gives it another value, or until the source it came from answers
   and holds none.

- Plex names the agent in the GUID, so its row is an echo where the GUID begins with
  `tv.plex.agents.nfo` or `local://` and its file is Tabularr's.
- Jellyfin and Emby name none, so theirs is an echo where its file is Tabularr's and its library reads NFO
  files. `mediaserver_libraries.reads_nfo` holds that, from `DisabledLocalMetadataReaders` of the library's
  options, and a library whose options are unknown counts as reading.
- Of an album, Jellyfin's row alone is an echo, because Emby and Plex read no `album.nfo`.
  `ConnectionTypeDescriptor::$readsAlbumNfo` says which server reads one.
- A file that is gone still makes an echo, because a server keeps what it read. One somebody changed does
  not, so what a server read of it counts.
- An echo anchors no provider ID, proves no episode, and gives no cast. A provider's credits replace a cast
  that came from one, and a read of Plex, Jellyfin, or Emby in a refresh keeps a provider's credits of a
  title whose every item of those servers is an echo, rather than put the server's copy of the file's
  cast in their place, which the provider's next pass would only put back.
- `TitleCastEcho` counts only the items of a connection in use of a server that writes cast, which Plex,
  Jellyfin, and Emby are, and counts a Plex item in a library whose agent holds Tabularr's metadata
  provider as an echo too, because Plex shows there what the provider sent, as
  [MEDIA_SERVERS.md](MEDIA_SERVERS.md#an-item-that-repeats-the-tabularr-metadata-provider) says.

`NfoOwnRow` is rule 1 in the merge. A person with Plex alone would otherwise see their table empty once Plex
reads the files.

- Its values come after every source's, and after a title's and an episode's kept name. Any source that
  answers takes its place. It is no source of a title's order, and never gives an ID.
- A value gives way to the source it came from once that source holds a row, whatever the row gives. So
  Sonarr that answers without a plot empties it, though the file still says one.
- A value that came from a metadata provider is never given, because a provider's data may be kept only as
  long as it is fetched again. Provider to Leave Out rewrites the file, so nothing of that provider is left
  to give.
- A file that is gone, or whose bytes are no longer the ones written, gives nothing, and its title owes a merge
  that takes its values away. A scan notes both, in folders that read no NFO file too, where it opens the files
  Tabularr wrote and no other. `nfo_files` finds a moved one by its size and time, and by its bytes.
- The Sources tab names the tags that come from a written file. `MetadataMergeService::fromOwnFiles()` finds
  them.
- An album's file holds its plot as `review`, its date as `releasedate`, and its label as `label`.
  `NfoOwnRow::titleFields()` names the tag of each field by the title's kind, so rule 3 asks the right one.
- The writer takes nothing from its own file. `pick()` leaves it out, and `NfoPlanner` keeps the tag with the
  source recorded for it.

Rule 3 reads an answer as a row of the title, the season, or the episode that the source holds now. The row of a
connection that is off, of one whose sync failed, and of one that does not answer stays and goes on counting. Where
a media manager's or a media server's row is gone, as after Clear Connection Data, nothing answers, so nothing is
removed. A metadata provider's tag goes with its row, because a provider's data may stand only while it is fetched
again, and `MetadataProviderExpiry` deletes a row at 180 days. `NfoWriteOptions::$expiring` names those sources.

- A tag of people is asked for apart. It goes only where its source names others of the title or the episode.
- `written_sources_json` records the source of each tag. A stored value keeps the one its file was written with.
- A tag whose source is not recorded, as after a lost database, stays unless a provider is left out.
- A run that leaves a provider out drops what that provider gave and keeps what others gave. The media
  servers' and the media managers' own text stays, whoever they had it from.

`NfoLoopTest` holds the rules, and each was proved against Plex 1.43.3, Jellyfin 10.11.11, and Emby 4.9.5 on
2026-11-25 with the rule and without it. With Plex alone, the titles, seasons, episodes, and cast of 7 titles held
the same 366 values before the files were written and after Plex read them.

### Compare

A row of a dry run carries the report code `FileReport::CODE_NFO_COMPARE`, where the run would write the file or
somebody else wrote it. The task monitor then offers `GET /partials/tasks/{id}/nfo-compare?path=`.

- `NfoCompareReader` plans the file again with the run's options, so the dialog shows the values and the file of
  now and nothing is stored for it. It refuses any run but a dry run of this task.
- The path is the video or the `tvshow.nfo` the run names. `NfoTargets` finds it in the library, so no other file is read.
- A file somebody else wrote is planned as Replace would write it, or as Fill Missing Tags would where the run
  fills. The dialog then says What Fill Missing Tags would write, and each tag of theirs is unchanged.
- `NfoComparedTag` says what becomes of each tag. The source of a value stands beside its new value.

### Two writers

`App\Nfo\OtherWriters` knows who else writes the same names. Each would replace the other's file, and Tabularr
then leaves theirs alone.

- Sonarr and Radarr do while their Kodi metadata is on. `ServarrNfoWriter` reads `GET /api/v3/metadata`: the
  consumer `XbmcMetadata`, enabled, with `seriesMetadata`, `episodeMetadata`, or `movieMetadata` on.
- Lidarr does while the same consumer has `albumMetadata` on, which `GET /api/v1/metadata` says. Its
  `artistMetadata` writes `artist.nfo`, which Tabularr does not write, so it counts for nothing.
- Jellyfin and Emby do where a library's `MetadataSavers` holds `Nfo`. `JellyfinFamilyNfoSavers` reads
  `GET /Library/VirtualFolders`. A library without that list saves as `SaveLocalMetadata` says.
- Run Task asks as Write NFO Files is opened, and names in one line those that write for the chosen files: a
  media manager that holds a chosen title, and a library that holds a chosen file.
- The run asks, and the connection monitor asks once an hour while Tabularr has written files. The answer is
  the connection's `writes_nfo` property, which Status reads. A service that does not answer keeps the one
  it gave.

### Media servers read the files

Refresh Media Servers, on by default, has the servers read what a run wrote once the run is over. The run
asks nothing itself, so no request holds it.

- The run writes each title it wrote a file for into an `NfoReadLedger` under `runtime/nfo-reads-owed/`, and
  holds the file's lock until `afterRun()`. A dry run, a run with the option off, and a run that wrote nothing
  leave no ledger. A run whose process ends leaves its lock free, so what it wrote is asked for too.
- `NfoReadDuty` in the background runner takes each ledger whose lock is free. It sends one request a pass
  through `RequestPacer::paceNow()`, under the gap Scan Requests use, and asks each server once per title. Two
  connections to one server ask it once.
- The servers are those of the title's library path that take this app's changes by their Scan Requests
  choice and have a `MediaServerNfoReader`.
- Plex is asked for a metadata refresh of the movie or the show by its rating key in each library whose agent
  is Plex NFO Movie, Plex NFO Series, or a custom agent that holds one of them, because a metadata refresh
  reads the files and a library scan does not (Plex 1.43.3). A show's metadata refresh reads its episodes'
  files too. Where Plex holds no item of the title in such a library, a library scan of the folder adds it
  with what its NFO file says (Plex 1.43.6.11212, 2026-12-16). A library on any other agent is not asked.
- No request is forced, because Plex turns `force=1` into a metadata refresh of every item in the library.
  A movie that lies directly in a library's own folder, which no library scan of a folder below it reaches,
  answers `NfoReadAnswer::Held`, and once the run's last title is asked, `afterLedger()` sends each library
  that reads NFO files one library scan of its whole library, however many such movies asked for it. On a
  library of 150 movies on Plex NFO Movie, that library scan added the new movie with the title and plot of
  its NFO file, walked the 151 folders and skipped the 150 it knew, and queued, matched, and analyzed the
  new movie alone, so no other item's metadata was refreshed (Plex 1.43.6.11212, 2026-12-17). A folder that
  is or holds one of a library's own folders is not scanned in that library, because `PlexFolderRefresh`
  leaves out every library scan that would walk a whole library, while every other library that holds the
  title is, as MEDIA_SERVERS.md "No request reads a whole library" says.
- Jellyfin and Emby are told the folders of the written files in one `/Library/Media/Updated` request, as of
  any changed file, when the server holds the title and reads its folder alone. Where that folder is another
  library's own folder, Emby can read it in that library alone, so each library that holds the title is also
  sent one library scan of the whole library after the last title of the run. Where no other library holds
  the title, the library over its folder is sent one library scan of that folder then, which reads that
  title alone. A title it does not hold, one in a library's own folder, and in Jellyfin a movie, which it reaches only through its whole library, answer
  `NfoReadAnswer::Held`: the reader sends each library one library scan of the whole library after the last
  title of the run, from `afterLedger()`, and the duty counts those titles as asked only then, so a runner
  that stops first asks them again. Each server reads the files about a minute later. Both read a file only where its modification time is
  later than their last save of the item, so a file written while they refresh that title is read at its next
  change or at a full refresh, and neither a second notice nor a plain item refresh reads it (Jellyfin 10.11.11,
  Emby 4.9.5, 2026-11-26). Plex has no such window.
- A server that does not answer is asked again every five minutes. After a day a warning names it and the
  number of titles it was not asked about, and says that a metadata refresh of each of those titles reads them.
- A series that `SeriesWriters` holds for another task, such as Set Episode Order in Media Servers, is not asked about until
  that task lets it go, because a refresh in the middle reads a file whose numbers the other task is changing.
  The duty holds the series itself while it asks. After a day of waiting a warning names the series.
- The run's closing line names the servers asked, or says that none holds the titles.
- An album is written into no ledger. Plex and Emby read no `album.nfo`, and `JellyfinFamilyNfoReader` asks of
  movies and series alone, so Jellyfin reads an album's file at its own next scan or refresh.

### Keeping files current

Rewrite Own Files Only writes no new file and touches no file Tabularr did not write, so a run over every
library opens only the files `nfo_files` knows as Tabularr's. A library path where it knows none, as after a reinstall,
has the mark of each candidate read, so the files an earlier installation of this home wrote are kept current and recorded,
and from then on the path opens no other. A file whose mark no longer holds is skipped. In a file
somebody else wrote it keeps the tags a fill added current and adds none.
An album's own file counts as a series file does, by its path.

- Run Task offers the schedule that keeps written files current once a library holds one and no schedule of
  the task exists: a preset Rewrite Own Files and a schedule Keep NFO Files Current, on the 15th of every month at 03:00,
  over the library paths that hold written or filled files. `NfoScheduleOffer` adds it, and nothing runs until a person
  clicks Add Monthly Schedule.
- The daily provider refresh fetches each provider's rows again before 150 days, and the monthly run writes
  what changed. A provider that stops answering loses its rows at 180 days, and the next monthly run takes its
  text out, so text that is no longer fetched stands in a file for at most about seven months.

### Fill Missing Tags

Files Written by Others has three answers: Leave Alone, Fill Missing Tags, and Replace. `NfoFiller` adds to somebody
else's file the tags it lacks, and every byte that is there stays: the encoding, the byte order mark, the line ends,
the comments, the tags Tabularr does not know, their order, and what follows the last block, such as a URL.

- The new tags go before each block's closing tag, on lines of their own with the block's own indent and line
  ends, or on its line where the block holds everything on one. A closing tag in a comment or in CDATA is no block's.
- A fill adds a title's title, original title, plot, tagline, runtime, content rating, genres, countries, collection,
  premiere, year, status, studio, and poster addresses, and an episode's title, plot, runtime, air date, and picture
  address. It adds no ID, because Plex keeps watched state by them, and no person, because the file's own say who is in it.
- An album's block gains its title, genres, type, `review`, `releasedate`, year, `label`, and `studio`, and never an
  `albumArtistCredits`, which names a person and an ID, or a MusicBrainz ID. `label` and `studio` hold one value, as
  do `review` and `plot`, so `NfoFiller` adds one of a pair only where the block holds neither as somebody else's.
- A file the field reader cannot read whole, one in UTF-16 or another encoding whose bytes are not ASCII below 128,
  and one whose encoding cannot hold a value are left alone, and the result says why. So is a locked one.
- The old file is copied to the trash first, as under Replace.
- `nfo_files.filled_json` records each tag a fill added, with its source and its exact text. A later run finds that
  text, changes it with its source, and takes it out where its source answers and holds none, or is left out. Where
  the text is no longer there, somebody edited the tag, and it is theirs from then on. A tag the fill took out stays
  in the record with no text, because Jellyfin and Emby keep a value whose tag left. Once its source gives it again
  it is added again, and once somebody writes the tag it is theirs.
- The file stays somebody else's: no hash of Tabularr's is kept, and its own tags are the NFO source as any file's are.
- A filled tag somebody takes out is added again by the next run that fills, because the file lacks it then.
  Rewrite Own Files Only and Leave Alone add none.
- A file that moves keeps its record. A rename of a video moves its NFO file along, as Rename Files and Sonarr
  do. A scan that reads the file at its new path takes the record of the file whose bytes it holds, and so does
  the next run that fills, among the title's files. A gone filled file keeps the hash of its bytes and its title
  for that, and a file that comes back at its old path is read whole again.
- A scan that reads a filled file whose bytes changed keeps in the record only the tags `NfoFiller::standing()`
  still finds as written, so an edited tag is the person's from that scan on.
- A file Tabularr writes in place of a filled one, under Replace, holds no filled tag, and the record goes.

A filled tag counts as a written file's does. `NfoFilledMask` keeps it out of the NFO source, and out of each media
server row whose server reads the file, which `MediaServerNfoEcho::readsPredicate()` decides per row as for rule 2.
An album's file counts only for a server whose `readsAlbumNfo` holds, Jellyfin alone, so an Emby album row keeps
its own values. Either of `label` and `studio` filled masks the studio, because the merge reads `label` first and
Jellyfin reads `studio`. `NfoOwnRow` gives it last, with the source the record names, and never as an ID. A server that reads the file
answers nothing of a filled tag, so rule 3 waits for the tag's own source. `NfoFillTest` holds the rules, and each
was proved through Plex 1.43.3, Jellyfin 10.11.11, and Emby 4.9.5 on 2026-11-26 with the rule and without it.
`NfoAlbumFillTest` holds them for albums, proved through Jellyfin 10.11.11 on 2026-11-26 with the rule and without it.

A file with filled tags stays where no library path reads NFO files, as a written one does, so its tags count last
there too. In such a path a scan does not notice somebody's edit of a filled tag or a move of the file. The next run
of the task that fills does.

### Poster addresses

Write Poster Addresses, off by default, writes the public address of each poster TMDB or TheTVDB has: the title's as
`<thumb aspect="poster">`, each season's in `tvshow.nfo` as `<thumb aspect="poster" type="season" season="1">`, and
an episode's picture as `<thumb>`. `NfoPosterAddresses` takes them from `ProviderArtworkSources` in the order
Metadata Priority ranks the providers, and `MetadataProviderArtwork::publicAddress()` of each provider builds the
address on its own public image host from a path that host serves, so no address names a media server, a media
manager, or Tabularr, and none holds a key. A provider left out takes its addresses along, and a provider's
addresses leave with its rows as its text does.

What the servers do with them, measured on 2026-11-26 with images from a server in the lab:

| Server | Reads | A changed address | A poster a person chose |
|---|---|---|---|
| Plex 1.43.3 | the title's, each season's in `tvshow.nfo`, and the episode's | selected at the item's refresh | kept, and the new address only listed |
| Jellyfin 10.11.11 | the title's and the episode's, not a season's in `tvshow.nfo` | only where all images are replaced | kept, through a full refresh too |
| Emby 4.9.5 | none | none | kept |

So the option replaces no poster a person chose in any of them.

## The reader

`NfoFileReader` opens a file and hands its bytes to `NfoParser`, which returns an `NfoDocument`.
The document holds a state, and for a file that was read its blocks, one per root element.

| State | When |
|---|---|
| `read` | The file gave a block, or it holds only addresses and one of them is an ID. |
| `unreadable` | The file is meant as XML and breaks a rule or a limit. `NfoProblem` names which, with the line. |
| `not_nfo` | The file is no XML. The text art that comes with a release is the usual one, and no warning is due. |
| `wrong_root` | The root is none of the six, or a second root differs from the first. |
| `too_large` | The file is larger than the limit, and was not read. |

A file that cannot be opened, that is no regular file, or that changed while it was read is a
failed `Result` and has no state. A caller tries it again at the next scan.

- The roots are `movie`, `tvshow`, `season`, `episodedetails`, `album`, and `artist`. Only `episodedetails` may
  repeat, because a video with several episodes has one block for each.
  `multiepisodenfo` and any other wrapper is a wrong root.
- The encoding is the byte order mark's, else the declaration's, else UTF-8, else Windows-1252.
  UTF-16 needs its mark, and a declared encoding the reader does not know refuses the file.
- An address of IMDb, TMDB, or TheTVDB after the XML, or alone in the file, is an ID. TMDB numbers
  movies and shows apart, so an address of the other kind is none, and a file of addresses alone
  says which kind it speaks of. A file of addresses alone says nothing of an album or an artist.
- The tags of an album and an artist are told by their name in any case, because Kodi writes `musicBrainzArtistID`
  and the others `musicbrainzartistid`. `NfoMusicReader` takes those no other root has.
- A tag the app keeps nothing of is passed over. Its name is counted, unless it is one of Kodi's
  own, so a tag worth keeping is found by evidence.

## The bounds

The files come from downloads, so the reader is a security surface. It is written in PHP, because
the bundled runtime has no XML extension, and because a reader with no document type support has no
entity attacks to defend against.

| Bound | Value |
|---|---|
| Names opened | Full paths alone, so a name PHP would read as an address is refused. |
| Links | One that leads out of every library and work folder is not read. The walk asks the rule only for a file its own `lstat` calls a link. A read takes the path's own entry before the open and refuses a handle that is another file, so a link put in a file's place later is asked too. |
| File types opened | Regular files. A walk notes no other, by the stat it has, so a pipe, a device, or a link to one is never opened. One put in a file's place later is refused by its open handle, and the open does not wait for a pipe's other end. A file that says it is empty is not read, as one of `/proc` does. |
| File size | 1 MiB |
| Document type declaration | Refuses the file |
| Entities | The five of XML, and references to characters XML allows. A reference to any other character refuses the file. Any other ampersand is text. |
| Characters not seen | What XML forbids is dropped from the file, and control characters and those that turn the text's direction from a value. A value of one line and a tag's name lose every character that draws nothing, and a line separator is a space. |
| Tags | 20,000 in a file, 16 deep, 32 attributes on one |
| Episodes | 100 in a file |
| Text | 16,384 characters for a plot and 512 for any other value. A longer value is left out. |
| Lists | 100 entries, and 500 people of one kind. The rest is left out. |
| Network | None. An address in a file is never opened, and the addresses of images are not kept. |

- The reader takes one pass and never goes back, and its patterns are possessive, so the time is
  bounded by the bytes. Of the largest files the limits allow, the slowest took 0.16 s and the
  largest held 19 MB on 2026-11-24. A usual file takes under 1 ms.
- The bounds hold once the file is open. A network share that stops answering holds the open or the
  read as long as it stays silent, which is the caller's to bound.
- A file rewritten in place to the same size within the same second reads as unchanged to a caller
  that compares size and modification time.
- A value is the file's text, unescaped. A view escapes it, and SQL binds it, as any other text.
- `NfoHostileInputTest` holds the time and the memory on the largest files the limits allow, and
  runs 3,800 damaged fixtures.

## The values

`NfoBlock` lists every value. The rules that are not plain are these.

- Two IDs of one kind that differ drop that kind. `NfoIds::combinedWith()` does the same for a
  block's IDs and the IDs of the addresses. An ID that names no kind is kept only when it is
  written as IMDb's, because one tool writes TMDB's where another writes TheTVDB's.
- A rating is kept only under a site's name, and is brought to that site's own scale.
- A show's `season` and `episode` are totals, and `-1` is no number.
- A block whose `episodenumberend` is past its `episode` is Jellyfin's one block for several
  episodes. Its titles and plot are joined from theirs and are left out. Emby joins the sort titles
  of a file's episodes, so an episode's sort title is not read.
- A show's `episode_order` is the active group of its `episode_groups`, else its `displayorder`. `episode_group` and
  `episode_group_name` are the active group alone.
- An `mpaa` may list several ratings, each with its country, as in `Germany:FSK 16 / USA:R`.
- `lockdata`, `tmm_locked`, and `lockedfields` mark the file as one its tool may not change.

`tests/Fixtures/Nfo` holds a file of every kind from Sonarr 4 and 5, Radarr 6 and 7, Lidarr 3, Jellyfin,
Emby, and tinyMediaManager, and `NfoFixturesTest` pins what each gives. The album and the artist of Kodi follow
what its source writes, and Emby has none.
