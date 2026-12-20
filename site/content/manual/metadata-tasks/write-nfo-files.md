---
title: Write NFO Files
description: Write NFO Files puts a small file beside each movie and episode, and one in each series and album folder, that tells Plex, Jellyfin, Emby, and Kodi what it is, with the names, summaries, and IDs Tabularr shows.
order: 5
covers:
  - task:7587aec0
  - src/Nfo/Writing
  - src/Nfo/OtherWriters
  - src/Connections/Servarr/Services/ServarrNfoWriter.php
  - src/Connections/Jellyfin/Services/JellyfinFamilyNfoSavers.php
  - src/Tasks/User/Metadata/WriteNfoFiles.php
  - src/Web/Presenters/NfoCompare
  - src/Web/Services/Files/NfoCompareReader.php
  - src/Web/Views/partials/nfo-compare-modal.php
  - src/Web/Views/partials/_nfo-diff.php
  - src/MediaServer/NfoReads
  - src/Connections/Plex/Notify/PlexNfoReader.php
  - src/Connections/Jellyfin/Notify/JellyfinFamilyNfoReader.php
  - src/Web/Services/NfoScheduleOffer.php
  - src/Core/Files/NfoWriteGate.php
  - setting:library.allow_nfo_writing
help:
  - task:7587aec0
  - dialog:compare-nfo-file
---

## When to use it

Reach for it when a media server should show what Tabularr shows: the names, summaries, ratings, and IDs you settled on, without the server looking each video up again.

## What it does

<!-- fold What is an NFO file? -->

An NFO file is a small text file beside a video, or in an album's folder, that says what it is: its title, its summary, its IDs, and its cast. Kodi began them, and Plex, Jellyfin, and Emby can read them too. You can open one with any text editor.

<!-- /fold -->

The task writes one file for each video, one for the series, and one for each album:

| Video | File |
|---|---|
| `Lanternfish (2019)/Season 01/Lanternfish - S01E01.mkv` | `Lanternfish (2019)/Season 01/Lanternfish - S01E01.nfo` |
| The series it belongs to | `Lanternfish (2019)/tvshow.nfo` |
| `Paper Harbor (2011)/Paper Harbor (2011).mkv` | `Paper Harbor (2011)/Paper Harbor (2011).nfo` |
| The tracks of `Kelp/First Light (2001)` | `Kelp/First Light (2001)/album.nfo` |

```xml title="Lanternfish - S01E01.nfo"
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<!-- Written by Tabularr, which writes it again while nobody changes it. 5e554d503d2ef4392ad1cce2085f09a1 -->
<episodedetails>
  <title>Deep Water</title>
  <season>1</season>
  <episode>1</episode>
  <plot>The boat leaves the harbor.</plot>
  <uniqueid type="tvdb" default="true">99900001</uniqueid>
  <aired>2019-04-02</aired>
</episodedetails>
```

A video that holds two episodes gets one file with both. An album's file holds its title, artists, date, year, genres, type, summary, label, and MusicBrainz IDs, and its tracks get none. No `artist.nfo`, no list of tracks, and no image is written. *Write Poster Addresses* adds the address of a movie's or a series' poster.

```xml title="album.nfo"
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<!-- Written by Tabularr, which writes it again while nobody changes it. 0e6a8bac77014f62f4b9a4b09c9f6478 -->
<album>
  <title>First Light</title>
  <albumArtistCredits>
    <artist>Kelp</artist>
    <musicBrainzArtistID>11111111-1111-4111-8111-111111111111</musicBrainzArtistID>
  </albumArtistCredits>
  <genre>Ambient</genre>
  <type>EP</type>
  <review>Recorded at night.</review>
  <releasedate>2001-02-03</releasedate>
  <year>2001</year>
  <label>Northlight</label>
  <studio>Northlight</studio>
  <musicbrainzalbumid>33333333-3333-4333-8333-333333333333</musicbrainzalbumid>
  <musicbrainzreleasegroupid>22222222-2222-4222-8222-222222222222</musicbrainzreleasegroupid>
  <musicbrainzartistid>11111111-1111-4111-8111-111111111111</musicbrainzartistid>
</album>
```

The label stands twice, as `label` for Kodi and as `studio` for Jellyfin, and so does the artist's ID.

The values are the ones in the media table and in the media panel, so a source you ranked first in [Metadata Priority](/manual/settings/metadata#metadata-priority) comes first here, and so does a choice you made for one title. A tag that no source has a value for is left out.

### The episode each file names

A video's file names the episode the video holds. Where Sonarr has the video, that is the episode Sonarr has it on, whatever number the video's name holds. Plex reads an episode's NFO file only when its numbers match the video's name, so give such a video its new name first, with [Rename in Sonarr](/manual/media-table/episode-orders#files-named-for-other-episodes-than-sonarrs).

A video that Sonarr doesn't have is the episode at its number in Sonarr's order, with one exception for a series whose files are named in another order. Take `Wonderfalls - S01E03 - Karma Chameleon.mkv`, named in the DVD order, while Sonarr numbers the episodes in the order they aired and has another episode at S01E03. The name holds the title of another episode of the series, so the file names the episode Karma Chameleon, with its summary and air date. This happens only when no media server shows a third episode for the video.

Sonarr's episode stays in these cases:

- A media server alone never takes the place of Sonarr's episode, because Plex numbers a video whose name holds no title in TMDB's order once it no longer reads TVDB.
- A name that holds another episode's title only by chance stays on Sonarr's episode. `Show - S01E03 - Pilot Program.mkv` stays on the episode Sonarr calls The Pilot Programs, because its words are close to that title.
- A name stays on Sonarr's episode whenever another video is already the episode it seems to name.

## How it works

<!-- task:summary 7587aec0 -->

1. It takes the series of the videos first, then each video. A `tvshow.nfo` is one row of the run, named after the series, and so is each video. An album's `album.nfo` is one row, named after the album, in place of its tracks.
2. It gathers the title's values and compares them with the file already there.
3. It leaves alone a file that already says the same.
4. It leaves alone a file it did not write, or adds the tags it lacks under *Fill Missing Tags*. It knows its own files by the line at the top, which names this installation of Tabularr and the computer and data folder it runs from, and holds a fingerprint of the whole file, so changing a single letter makes the file someone else's. A reinstall on the same computer keeps its files. A copy of Tabularr on another computer, even one set up from a backup or a settings file of this one, leaves them alone.
5. It writes the rest. A file is never left half written, even when the power goes out during the write.
6. Once the run is over, the media servers that hold the titles read the files it wrote. The last line of the run names them.

Run it again whenever you like, or put it on a schedule under {page:Settings.Schedules}. Only files whose values changed are written again.

### Keep the files current

Once Tabularr has written files, and while {setting:library.allow_nfo_writing} is on, the options offer *Add Monthly Schedule*. It adds a schedule, Keep NFO Files Current, that runs the task with *Rewrite Own Files Only* on the 15th of every month at 03:00 over the libraries that hold the files. Nothing runs until you add it, and {page:Settings.Schedules} changes or removes it.

<!-- fold Why a schedule? -->

TMDB's terms let an app keep their data for six months. Tabularr asks TMDB and TVDB again for every title well before then, and the monthly run writes into the files what changed. When a provider stops answering for a title, Tabularr drops what it had of it at six months, and the next monthly run takes that text out of the files too.

<!-- /fold -->

### Compare a file before a run writes it

Choose *Dry Run* in the options and start the task. Each file the run would write has *Compare* in the task monitor, and so has each file somebody else wrote, so you see what *Replace* would change before you choose it.

| Mark | Meaning |
|---|---|
| Changed | The tag would say something else. The words that differ are marked. |
| Added | The file does not have the tag. |
| Removed | The tag would leave the file, because the source it came from has no value for it any more. |
| Kept | No source gives the tag now, and it stays. [What a tag keeps](#what-a-tag-keeps) says why. |
| Unchanged | The tag stays as it is. These are folded at first. |

*From* and *Kept, from* under a value name the source it comes from. Compare reads the values and the file as they are now, so it can differ from the result line of an older run. It writes nothing, and neither does the dry run.

### Read a file a run wrote

In [the task monitor](/manual/tasks/task-monitor) of a finished run, the view button on the row of a movie or an episode, or *Written* followed by the file's name in its *Files* menu, opens the NFO file the run wrote beside it, and the row of a series' `tvshow.nfo` or an album's `album.nfo` opens that file. It shows the file as it is now, read only, and says so when it changed after the run wrote it.

### What a tag keeps

A file you write for Plex and that Plex then reads would otherwise feed itself: Plex gives its value back to Tabularr, and an old summary would never leave. So Tabularr takes nothing from a media server that only repeats a file. What stands in the file itself comes last: any source that answers takes its place, in the media table and in the file.

With Plex alone, the media table stays as it was. The *Sources* tab of a title names what comes from a file, because no other source has it.

A tag goes only when the source it came from answers and has no value for it any more. A media manager or a media server that is off, gone, or cannot be reached takes nothing out of a file, and neither does a sync that failed. The result lists such tags as Kept. What TMDB or TVDB gave goes once Tabularr no longer holds it, after six months without an answer, because their data may be kept only as long as they are asked again.

A file you edit or delete gives the media table nothing from the next library scan on.

### Undo

Delete the files, and have the media server read the title again. A file that replaced another has the old one in [the trash](/manual/tasks/trash), and [File History](/manual/tasks/file-history) lists both.

## What it needs

<!-- task:needs 7587aec0 -->

{setting:library.allow_nfo_writing} on the {page:Settings.Scanning} page has to be on, which it is unless you turn it off. While it is off, the task does not run, and its tile in [Run Task](../tasks/run-task.md) says why before you can press *Run*. That holds whether it is started by:

- you
- a schedule or a trigger
- another app, through the API

No library path has to read NFO files for the task to write them.

Jellyfin, Emby, and Kodi read the files as they come. Plex reads them only in a library whose agent is Plex NFO Movie or Plex NFO Series, and reads a changed file only at a metadata refresh of the movie or the series, which *Refresh Media Servers* does for you. [Plex after TVDB](/guides/connections/plex-after-thetvdb) says how a library is switched, and how to try it first.

Of an `album.nfo`, Kodi reads every tag. Jellyfin reads the summary, the label, and the MusicBrainz IDs, and the genres, the date, and the year only where the tracks' own tags have none. It takes the title and the artists from the tracks. Plex and Emby read none of it.

## Options

<!-- task:options 7587aec0 -->

### NFO File Name for Movies

It names the file of each movie after its video, or `movie.nfo`, and Plex, Jellyfin, Emby, and Kodi read either name. It changes nothing of a series, because a series always gets `tvshow.nfo` in its folder and each episode a file named after its video, which are the only names those players read for a series and its episodes.

### Files Written by Others

Sonarr, Radarr, Lidarr, Jellyfin, Emby, and other programs write files of the same names, and so may you. *Leave Alone* keeps every one of them. *Fill Missing Tags* adds only the tags a file lacks, such as a plot or a studio, and keeps every other byte of it as it was. *Replace* writes another. *Fill Missing Tags* and *Replace* both move the old file to the trash first.

<!-- fold What does Fill Missing Tags add? -->

It adds a title's name, plot, tagline, runtime, content rating, genres, countries, collection, dates, status, and studio, and an episode's title, plot, runtime, and air date. To an album's file it adds the title, genres, type, summary, date, year, and label. It never adds an ID, because Plex keeps what you watched by the IDs, and never an album's artists, whose credit holds one. It never changes a tag that was there. Comments, tags Tabularr does not know, the order, the line ends, and the text after the last tag all stay.

An album's file names its label twice, as `label` for Kodi and `studio` for Jellyfin, and its summary as `review` or `plot`. A file that names one of them already gets neither from the fill, because the value is the file's own.

A tag it added follows its source: it changes when the source does, and goes when the source has no value any more. Edit one and it is yours. Delete one and the next run under *Fill Missing Tags* adds it again, because the file lacks it, while *Leave Alone* and *Rewrite Own Files Only* add nothing. A file that moves with its video, as a rename does, keeps the tags it added as its own. Jellyfin reads an album's file back, and what it read of an added tag never counts as a source, so a value cannot keep itself in the file. A file it cannot read whole and one in UTF-16 are left alone, and the result says why.

<!-- /fold -->

> [!CAUTION]
> A file you edited by hand is one of them. Under *Replace* your edits go to the trash with it. To keep one for good, add `<lockdata>true</lockdata>` to it. No option touches a locked file.

### Provider to Leave Out

The files hold text and IDs of TMDB or TVDB where those gave them. Choose one to write the files again without what it gave: the next source fills each tag, and one that no other source answers goes. What your media managers and media servers hold stays, whoever they had it from. An album holds nothing of either, so its file stays as it is.

### Write Changed IDs

Plex keeps what you watched by the ID in the file. When the ID a source gives changes, the file keeps the one it was first written with, so nothing turns unwatched. Turn this on when the old ID is wrong.

An album's file always holds the MusicBrainz IDs of now, because no player keeps anything by them.

### Refresh Media Servers

The option is on by default and sits in the *Advanced* section. Once the run is over, each media server that holds a title the run wrote for reads the new files:

- Plex is asked for a metadata refresh of that one movie or series, in a library whose agent reads NFO files. A library on another agent is not asked. A metadata refresh of a series reads the files of its episodes too.
- Where Plex does not hold the title yet, it is asked for a library scan of the title's folder, which adds the title with what its NFO file says. A movie without a folder of its own shares its folder with other movies, so Plex only looks there for new files, and the other movies stay as they are.
- Jellyfin and Emby are sent a library scan of the folders of a title they already hold, other than a movie in Jellyfin. Where such a title's folder is also the whole folder of another library in Emby, Emby can read it in that other library alone, so the library that holds the title is also sent one library scan of the whole library after the last title of the run. Where no other library holds the title, the library over its folder is sent one library scan of that folder after the last title of the run, which reads that title alone.
- A title that Jellyfin or Emby does not hold yet, a movie kept loose in a library's own folder, and in Jellyfin any movie reach the server only through a library scan of the whole library, so each such library is sent one library scan of the whole library after the last title of the run, however many titles asked for it. Where the title's folder is one of the library's own folders, the library scan reads that folder alone.
- A movie kept loose in a library's own folder, which Plex does not hold yet, reaches Plex only through a library scan of the whole library too, so each such library is sent one after the last title of the run, however many movies asked for it. That library scan adds the movies with what their NFO files say and leaves every other title's information as it is.

No server is asked to read an album's file. Plex and Emby read no `album.nfo`, and Tabularr does not yet ask Jellyfin to read one.

A server is asked only when {page:Settings.Connections} lets it take Tabularr's changes under *Scan Requests*. Each server is asked once per title, a second apart, and the run does not wait for any of it.

A server that does not answer is asked again every five minutes. A server paused because it answers as another server, as [Connections](../settings/connections.md#a-media-server-that-answers-as-another-server) says, is asked again the same way. After a day, {page:Settings.Events} names it, and *Refresh All Metadata* of its library reads the files instead. A series that another task is working on, such as [Set Episode Order in Media Servers](/manual/system-tasks/set-episode-order-in-media-servers), is asked about once that task is done.

### Write Poster Addresses

The option is off by default. Each file names the address of the poster TMDB or TVDB has of its title, its seasons, or its episode, and a player that reads the file fetches the picture from there. The address is on the provider's public image host, never on your media server or on Tabularr, and holds no key.

Plex shows the poster of the title, of each season, and of each episode that the file names, and follows a new one at its next refresh. Jellyfin shows the title's and the episode's when it has none yet. Emby reads none. No server replaces a poster you chose with one from the file.

### Rewrite Own Files Only

The run writes no new file and leaves every file somebody else wrote, also under *Replace*. Only files this installation of Tabularr wrote, an album's among them, and the tags *Fill Missing Tags* added, are brought up to date. The monthly schedule above uses it. After you reinstall Tabularr on the same computer, its first run finds the files the earlier install wrote by the line at their top.

## What it skips

<!-- task:skips 7587aec0 -->

## What overrides it

<!-- task:overrides 7587aec0 -->

Nothing is written into a library path that is read only, or while {setting:library_read_only} is on. A title folder that is a link, such as a symbolic link or a Windows junction, gets a file only where it leads into a library that may be written, and the result of one that leads elsewhere says where it leads.

## Pitfalls and quirks

### Other apps can replace the files

Sonarr and Radarr write the same files while "Kodi (XBMC) / Emby" is on there, on their "Settings" page under "Metadata", and Lidarr while "Album Metadata" is checked in it. Lidarr's `artist.nfo` is no file Tabularr writes. Jellyfin and Emby save them in each library that has "Nfo" checked under "Metadata savers". Their file would take the place of Tabularr's, and Tabularr then leaves it alone. The options name those that write for the files you chose, and so does {page:Settings.Status} once the task has written files. Turn it off there, or leave those titles to them.

### A library that indexes NFO files

Tabularr lists an NFO file as it does any other file of a library, and each rewritten one is a new file in its history. Add `nfo` to {setting:library.exclude.ignore_extensions} to keep them out. What they say is read and written all the same.

### A series named in absolute numbers

A video named by its number in the whole series, such as `Hajime no Ippo (2000) - 076 - The Boxer's Fist.mkv`, gets a file only while Sonarr manages the series, because Sonarr knows which episode each number is. The file says season 1 and the video's number, episode 76 here, because Plex reads the name that way. A video in a season folder, such as `Season 02`, gets that folder's season instead. Without Sonarr such a video names no episode, and the result says *It has no season and episode number*. The number is three digits right after the series name. A video that already numbers its episode another way, by a date or as `1x05`, is not read this way, so the title in `The Daily Show - 2019-05-01 - 100 Days In.mkv` is not taken for episode 100. A number of four digits is not read either, because it cannot be told from a year.

### A series with a .plexmatch

Plex does not read the NFO file of an episode that a [.plexmatch](/manual/metadata-tasks/write-plexmatch-files) names. The result of the series says so.

### A folder of several albums

A folder whose tracks name more than one album gets no `album.nfo`, because one file would speak for all of them. The result says *Its folder holds more than one album*. The discs of one set count as one album, by their MusicBrainz release group or by a name that differs only in its disc number.

A track that lies in the artist's folder itself has no album folder of its own, and gets none either.

### Two video files of one name

`Lanternfish.mkv` and `Lanternfish.mp4` in one folder share one file name for their NFO file, so they share the file.

### Two installations on one share

A server and a desktop that both run Tabularr on the same library each leave the other's files alone, because the line at the top names the installation that wrote the file. The result says *Another Tabularr installation wrote its NFO file*, and a scan reads that file as it reads any other app's. Leave the files to one of them. Under *Replace* on both, each run of one moves the other's file to the trash and writes its own.

### The database is restored or lost

A restored backup keeps the installation's name, so its files stay its own. A new installation, or one whose database was lost, has another name, so it leaves the files written before alone as somebody else's. *Replace* takes them over.

## Examples

A dry run over a few titles.

| File | Result |
|---|---|
| `tvshow.nfo` of Lanternfish (2019) | Would write tvshow.nfo with 14 tags |
| Lanternfish S01E01 | Would write the file with 8 tags |
| Lanternfish S01E02 | Would change Plot, add Directors |
| Lanternfish S01E03 | Its NFO file was written by someone else |
| Paper Harbor (2011) | Its NFO file is locked |
| Harbor Lights S02E05 | Nothing names it |
| `album.nfo` of First Light (2001) | Would write album.nfo with 12 tags |
| `album.nfo` of Soundtracks | Its folder holds more than one album |
