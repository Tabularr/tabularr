---
title: Metadata
description: Metadata decides which source a title's details come from, the order each field follows, what TVDB and TMDB answer in, and whether Plex may ask Tabularr.
order: 5
where:
  - Settings → Metadata
covers:
  - page:Settings.Metadata
  - src/Web/Views/pages/settings/metadata.php
  - src/Web/Views/partials/settings/metadata
  - src/Web/Controllers/MetadataSettingsController.php
  - web/assets/js/app/settings-metadata-priority.js
  - setting:metadata.source_precedence
  - setting:metadata.field_precedence
  - setting:metadata.provider_language
  - setting:metadata.certification_country
  - setting:metadata.use_original_title
  - setting:metadata.match_titles
  - setting:metadata.required_movie_providers
  - setting:metadata.required_series_providers
  - setting:episode_guard.another_episode
  - setting:episode_guard.not_matched
  - setting:plex_provider.host
help:
  - page:Settings.Metadata
---

Come here to decide which source wins when two disagree about a title, such as Sonarr and Plex about its genres, and which language its names come in. The sources themselves are the connections on {page:Settings.Connections}.

*Metadata Priority*, *Field Order*, and *Custom Metadata Provider for Plex* are advanced sections, so they only show while *Show Advanced* in the page header is on.

A change on this page waits for *Save* in the page header, which saves every section at once, as on {page:Settings.General}. Until then the header says that the page has unsaved changes, and leaving the page asks first. When the saved change is a new order in *Metadata Priority* or *Field Order*, or a change to {setting:metadata.use_original_title}, the save queues {task:ea85805a} once, which brings it to every title in the background. *Reset Defaults* puts back the defaults of the settings on the page, and leaves the orders as they are, because each field has its own *Use Metadata Priority*.

Some things on the page act at once, without *Save*, because each one changes something outside the page as soon as you choose it: the *Tabularr Metadata Provider* switch opens or closes the address Plex asks, and *Show*, *Copy*, *Replace Address*, and *Add to Plex* in the *Custom Metadata Provider for Plex* section each say so beside them.

## Metadata Priority

| Setting | What it does |
|---|---|
| {setting:metadata.source_precedence} | The order the sources are asked for a title's details, highest first. For each detail the first source with a value wins, and the ones below fill in the rest. The arrows move a source, and *Save* stores the new order, which {task:ea85805a} then applies to the library in the background. |

Each source lists the details it supplies, such as the release date, the genres, or the summary. A kind of app you have no connection to isn't listed. *NFO Files* is listed once a library path reads [NFO files](libraries.md#nfo-files), second by default, and its line says how many paths do. *File Tags*, the tags that MediaInfo reads from the files themselves, comes last by default.

A season's name and summary follow the order too, as do an episode's name, date, runtime, and summary.

## Field Order

| Setting | What it does |
|---|---|
| {setting:metadata.field_precedence} | A field's own order, used instead of *Metadata Priority*. Each field is a folded row listing its sources on one line, and the fields that follow *Metadata Priority* are under *More Fields*. If a field's order only differs in a source you have no connection to, such as TMDB, the row says it matches *Metadata Priority* until that source is connected. Open a field to move its sources. A source below *Not Used* gives the field nothing, and *Use Metadata Priority* puts the field back on the main order. Each of these waits for *Save*, as the main order does. A field's own order only applies to the title, and its seasons and episodes keep *Metadata Priority*. |

Tabularr comes with some field orders of its own. TMDB comes first for a title's original language, then TVDB, because they record the language a title was made in rather than the language of its audio, and TMDB gets it right more often. TMDB comes right after the media managers for the release date. Both come last for the TVDB, TMDB, and IMDb IDs, so an ID your media manager matched is never replaced by one a provider was asked about. NFO files come after the media servers for those and for the TVmaze ID, so a wrong file never replaces an ID a server gave. A file also never replaces the ID of a match you confirmed, or the one in the folder's name. A movie's collection comes from Radarr, then TMDB, then NFO files, so a file's set only fills in what the first two leave empty. TVDB, Jellyfin, and Emby don't supply collections. Plex isn't used for them, because a Plex collection is often just a list someone made. If Plex is first in *Metadata Priority* and you let *Collection* use it, its row says so.

## Metadata Providers

| Setting | What it does |
|---|---|
| {setting:metadata.provider_language} | The language TVDB and TMDB use, picked from a list such as English (United States) or French (Canada). Type in the list to search it. After a change, the next {task:dd26fdf5} fetches every title again. |
| {setting:metadata.certification_country} | The country whose age rating TVDB and TMDB report, such as United States for TV-14 or United Kingdom for 12A. A change fetches every title again, as a language change does. |
| {setting:metadata.use_original_title} | Gives every movie and series the name it was released under, from the first source in your order that has an original title, and leaves the others as they are. Off until you turn it on. A library path's [Metadata](libraries.md#metadata-of-a-path) and a title's [Metadata Choices](../media-table/metadata-choices.md) can say otherwise. Saving a change queues {task:ea85805a}, which applies it to every title. {task:ee3206ea}, {task:edf12298}, and every other task that names files from a template use the new titles from their next run. {task:79c42c09} names the folders as Sonarr or Radarr does, so this setting does not change them. |

## Title Matching

These settings choose how Tabularr matches each movie and series to its record on TVDB and TMDB, and which wrong matches in a media server {page:ReviewMatches} lists. They do not choose which source Tabularr prefers for a title's details, which *Metadata Priority* chooses.

| Setting | What it does |
|---|---|
| {setting:metadata.match_titles} | Searches TVDB and TMDB by the folder name and year of each movie and series that no connected app, folder name, or NFO file names an ID for, and lists each one it is not sure of on {page:ReviewMatches}. When it is off, Tabularr searches neither provider by name, and *Title: No Match* lists nothing. {page:ReviewMatches} still shows in the top bar whenever something waits in one of its areas, as [Metadata Matches](../media-table/metadata-matches.md) explains. A title that no app names an ID for then gets no plot, artwork, cast, or episode order from TVDB or TMDB, while a title that an app names an ID for is fetched as before and a title matched earlier keeps its match. Turning it on again searches those titles in the next scan. The top bar of every open Tabularr page follows as soon as the setting is saved. On unless you turn it off, here or on the Features step of {page:Setup}. |
| {setting:metadata.required_movie_providers} | The provider a movie must be matched on, TMDB unless you change it, or *Both*. {page:ReviewMatches} only asks you about a movie for these providers, the *Sources* section of *Explore Library* counts the movies each of them has not matched, and a saved change shows in both at once. |
| {setting:metadata.required_series_providers} | The same for a series, TVDB unless you change it. |
| {setting:episode_guard.another_episode} | Lists the files that a media server shows as a different episode than the file holds. On unless you turn it off. |
| {setting:episode_guard.not_matched} | Lists the files that a media server hasn't matched to any episode. On unless you turn it off. |
| {setting:episode_guard.specials} | Lists the specials that a media server shows as a different episode, as *Shows Another Episode* does for a regular episode, and counts them in that server's column of the series' card under *Media Server: No Match*. A special counts only when Tabularr is sure which special the file holds and the server's episode ID, name, and date all disagree with it. Off unless you turn it on. |

The last three switches, which Tabularr calls *Media Server Matching*, decide which wrong episodes Tabularr tells you about. The first two each apply to the views of *Media Server Matching* in {page:ReviewMatches}, the notice on a series' *Order* tab, and the *Media Server Shows the Wrong Episode* event, and [Episode orders](/manual/media-table/episode-orders#media-server-matching) says how a file gets there. Both start on, and a change applies once you save the page. The number beside {page:ReviewMatches} in the top bar counts these files while the overview suggests *Media Server Matching*, so the top bar of every open Tabularr page follows a saved change at once. The Features step of {page:Setup} shows the same two switches.

*Specials Shown as Another Episode* starts off, because TVDB, TMDB, and the media servers often list specials differently, so a special a server shows under another name is often the same special. While it is off, Tabularr lists no special that a media server shows, whatever the server shows it as. Turn it on when you trust the matches of your specials, and the specials a server shows as another episode join the same views, notices, and events as a regular episode, and a series' card under *Media Server: No Match* says how many of them a server shows wrong. A special is never listed as *Not Matched*, because without the server's ID Tabularr can't tell which special the server shows. Saving a change checks the specials of every series again in the background, so the lists follow within a few moments, and turning it off again takes the specials off them. It works the same for Plex, Jellyfin, and Emby, and for TMDB and TVDB.

## Custom Metadata Provider for Plex

{setting:plex_provider.enabled} opens an address that Plex can ask for what Tabularr shows of shows, seasons, episodes, and movies, which fills in what Plex doesn't have, such as an episode it can't match. Plex can ask it for:

- titles, summaries, taglines, and genres
- an episode's directors and writers
- an episode's still image from TMDB

TVDB's text goes to Plex only when it was read with your own key. It is off until you turn it on, and [Tabularr Metadata Provider](../reference/tabularr-metadata-provider.md) explains what it answers and who can read it.

The section is marked Experimental, because Plex calls its custom providers experimental. Turning the *Tabularr Metadata Provider* on opens a dialog first, which says what can go wrong and what Tabularr needs, and names a need that is missing here, such as a TVDB connection without a key of your own. *Turn On* turns it on, and *Cancel* leaves it off.

| Row | What it does |
|---|---|
| *Tabularr Metadata Provider* | Opens or closes the address at once, without *Save*. The address stays the same when you turn it on again |
| {setting:plex_provider.host} | Tabularr's address that Plex connects to, such as `http://192.168.1.20:7676`, which *Save* stores. Left empty, it is the address the page was opened at, which the empty field shows in gray |
| *Address* | The whole address under the saved *Address for Plex*, with its secret part hidden, with *Show* and *Copy*. *Replace Address* makes a new one at once and stops the old one working |
| *Plex Libraries* | *Add to Plex* adds the address under the saved *Address for Plex* to a connected Plex at once and switches the libraries of TV shows and of movies you check to it, behind *Plex Series* or *Plex Movie*, so save a new address before you add it |
| *Last Asked* | How many seasons Tabularr has answered since the address was made, and each Plex that asked and when, with *Show Recent Requests*, or, while none has, *Add It Manually* with the steps to add it in Plex by hand. When none of a server's requests of the last seven days got text, its line is a warning that says how many got nothing and the most common reason, and, when that reason is a file Tabularr does not know while the first scan of a library has not finished, that the scan has to finish first. Requests for pictures and extras are not counted, because Tabularr answers them with nothing on purpose |
| *Left Out* | The text that isn't passed on and why, with a button that opens the connection that needs a key |
| *Recent Requests* | What each Plex server asked in the last seven days, newest first, with the name Plex asked for or the ID it asked by, and what Tabularr answered or why it answered nothing. A request from the address of a Plex that Tabularr has a connection to is listed under that connection's name. It can show one connected Plex, every other caller, one server name, or one answer |

## Pitfalls

### A new language does not show yet

After a change of {setting:metadata.provider_language} or {setting:metadata.certification_country}, the titles keep their text until the next {task:dd26fdf5} fetches every title again. Start it with *Run Task* to fetch them sooner.

### Plex never asks the Tabularr Metadata Provider

*Last Asked* shows *Add It Manually* while no Plex has asked. Plex asks only after the address is added to it, with *Add to Plex* or by hand, and only for a library switched to *Plex Series* or *Plex Movie* behind it. *Recent Requests* says why a request got no text.
