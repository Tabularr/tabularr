---
title: TVDB and TMDB
description: Connect TVDB and TMDB and each title gains episode names, release dates, ratings, artwork, and cast that your own services lack, found by the IDs they already hold.
order: 5
where:
  - Settings → Connections
covers:
  - src/Connections/Tmdb
  - src/Connections/Tvdb
  - src/Web/Views/partials/settings/metadata/section-metadata-providers.php
  - src/Web/Views/partials/settings/metadata/section-title-matching.php
  - src/Web/Views/partials/settings/status/section-version.php
  - src/Web/Presenters/ProviderCredit.php
  - setting:metadata.source_precedence
  - setting:metadata.field_precedence
  - setting:metadata.provider_language
  - setting:metadata.certification_country
  - setting:metadata.required_movie_providers
  - setting:metadata.required_series_providers
  - task:92a9f0b3
  - task:2522e26c
  - task:dd26fdf5
---

TVDB and TMDB are public databases of movies and TV series on the internet, the same ones Sonarr, Radarr, and Plex look titles up in. A connection to each lets Tabularr ask them about your titles directly, so a title gains what your own services do not hold, and a library with no media manager or media server still gets names, dates, and posters.

## What each one adds

A provider looks a title up by an ID another source already holds, such as Sonarr's TVDB ID or Radarr's TMDB ID, and fills in what those sources do not hold.

| Provider | Adds |
|---|---|
| TVDB | Episode names, air dates, and runtimes, numbered the way Sonarr numbers your files. A title's original language, original title, country, release dates, certification, genres, and network |
| TMDB | A title's original language, original title, countries, release dates, certification, genres, and TMDB rating |

The *Countries* column on *Title* is filled by these two alone.

Each provider's own columns, under the "TMDB Title" and "TVDB Title" headings of the column list and their season and episode headings, hold more of what it knows:

- A series has its networks, the date its last episode aired, the date and number of its next episode, and whether it is still in production.
- A movie has its budget, its box office, and the collection it belongs to.
- A title has its Wikidata ID. TVDB adds its EIDR ID, the days and the time the series airs, and its default episode order. The air time is the network's own, in the time zone of its country.
- An episode has whether it ends a season or the series, and TVDB adds where a special airs among the season's episodes.
- TMDB adds the vote counts and the ratings of a title, of its seasons, and of its episodes.

Both also give a title its other names, so the search box finds a series by its original title as well as its English one. A title with no poster, backdrop, or cast from Sonarr, Radarr, or a media server takes the provider's, and a provider never replaces artwork or cast another source has.

TVDB is the one to add first for series, because its episode numbers are the ones Sonarr names your files by. TMDB numbers some series differently, and its episodes still reach the right files, because each one is matched by its name, its air date, and its place. TMDB is the one for movies, because Radarr identifies a movie by its TMDB ID. Most libraries hold both, so most people add both.

## Add the connection

Setup's *Connections* step adds both on a first run when your copy carries their keys, so you may have them already. To add one yourself:

1. Open {page:Settings.Connections} and choose *Add Connection*.
2. Choose metadata providers as the kind, then *TVDB* or *TMDB*.
3. Leave *API Key* blank and choose *Save Connection*.

A provider lives on the internet, so the dialog asks for no address and there are no path mappings to set. The next scan looks up every title it finds, which makes a first scan longer: about 12 minutes for each provider on a library of 9,200 titles.

### Keys: Tabularr's own, or yours

A released copy of Tabularr carries a key for each provider, so *API Key* is marked *Optional*, and leaving it blank uses the built-in key. A key you enter is used instead. A copy you built from the source code has no keys, so its dialog asks for your own.

Under *API Key* the dialog says where each provider shows your key, and its link, Visit themoviedb.org or Visit thetvdb.com, opens that page.

| Provider | Where you get a key |
|---|---|
| TVDB | *Dashboard → API Keys* on thetvdb.com, after a free signup. The free key works without a subscriber PIN |
| TMDB | Settings → API on themoviedb.org, after a free signup. Either the API key or the API read access token works |

<!-- fold What is an API key? -->
An API key is a password for a program rather than a person. The provider gives it out to say which app is asking, and counts that app's requests against it. Keep your own key private, as you would a password.
<!-- /fold -->

*Save Connection* tests the key first, as for any connection. After that Tabularr checks each provider every five minutes, and one that stops answering shows *Unavailable* in its row and on {page:Settings.Status}.

## Which source wins

Your own services usually know a title best, so the providers rank below them out of the box. *Metadata Priority* on {page:Settings.Metadata} ranks every source, and for each detail the first source with a value wins. The providers come after Sonarr, Radarr, Lidarr, NFO files, and the media servers, with TVDB above TMDB, and only MediaInfo below them. To see *Metadata Priority*, turn on *Show advanced* in the page header. Its arrows move a source up or down.

Four details follow an order of their own, which *Field Order* in the same place shows and changes.

| Detail | Order out of the box |
|---|---|
| Original language | TMDB first, then TVDB, then the rest, because both record the language a title was made in, and Sonarr reports English for a language that is not on its list. A media manager's language other than English still wins |
| Release date | Sonarr, Radarr, or Lidarr first, then TMDB, then the media servers. Radarr sends no premiere for many streaming and television films |
| TVDB, TMDB, and IMDb IDs | The providers last, so a provider never replaces the ID it found the title by |
| Collection | Radarr first, then TMDB, then NFO files. Plex is not used, because a collection there is often a list someone made, and Jellyfin and Emby give none |

Artwork and cast ignore that order. Sonarr, Radarr, Plex, Jellyfin, and Emby always come first, and a provider's poster or cast shows only when none of them has one. A connection that is turned off has none, so while a Plex connection is turned off, a title whose cast came from that Plex shows the provider's cast, and it shows the cast of Plex again once that Plex is turned on.

### When a title has no ID

A library path that [reads its NFO files](/manual/settings/libraries#nfo-files) gives the providers the IDs in them, for a title your other services name none for. An ID in the folder's name is tried before them, and the rest are looked up by the folder's name and year. A match Tabularr is not sure of waits on {page:ReviewMatches}, where you confirm or pick the right title, and a match you confirm is never replaced. {setting:metadata.required_movie_providers} and {setting:metadata.required_series_providers} in the *Title Matching* section of {page:Settings.Metadata} decide which provider *Metadata Matches* asks you about: TMDB for movies and TVDB for series, unless you change them.

If you would rather not answer those questions, turn {setting:metadata.match_titles} off in the same section, or on the Features step of {page:Setup}. Tabularr then looks up no title by its folder's name, so a title that none of your services, its folder name, or its NFO file names an ID for gets no details from TVDB or TMDB. {page:ReviewMatches} then shows in the top bar only while one of these waits for you:

- A title lacks a match it needs.
- A title was moved.
- A series waits for its episode order.
- A media server shows a file as the wrong episode.

## Language and country

{setting:metadata.provider_language} is the language TVDB and TMDB answer in, such as English (United States) or French (Canada). A title's name, its episode names, the plots, and a movie's collection come back in it where the provider holds a translation. A plot it holds in another language alone is left out. {setting:metadata.certification_country} is the country whose certification they report, such as TV-14 in the United States or 12A in the United Kingdom.

Both are under *Metadata Providers* on {page:Settings.Metadata}. A library path or one title can have another language or country, and [Names and Episode Numbers in Each App](names-and-episode-numbers-in-each-app.md) shows the settings beside Plex's and Sonarr's. After a change, the next {task:dd26fdf5} fetches every title again in the new language or country, which takes about 12 minutes for a library of 9,400 movies and series. To do it now, run that task yourself.

## Keep more details

*Details to Keep*, in the dialog of a TMDB or TVDB connection on {page:Settings.Connections}, decides how much of each answer Tabularr keeps. *Standard*, the default, keeps the titles, dates, genres, ratings, and episodes that the sections above describe. *Detailed* also keeps these:

- Each title's keywords, its companies, and its ratings in every country.
- Every release of a movie in every country.
- The country, the language, or the type of each of the title's other names.
- Its creators, showrunners, executive producers, and hosts.
- Its official site and its social pages.
- From TVDB only, the official lists a title is on, such as the franchise a movie belongs to, and its trailers, its awards, and what a movie is based on.

They are the columns of the "TMDB Details" and "TVDB Details" groups in the column, filter, and style builders. The *Other Names* column of the "TMDB Title" and "TVDB Title" groups lists a title's other names with *Standard* too, and adds each name's country, language, or type with *Detailed*. A filter on *Keywords*, *Companies*, *Ratings*, or *Official Lists* finds a title when one of its names matches, as a filter on genres does. The keywords, companies, ratings, and lists of 10,000 titles take about 5 MB.

Turning *Detailed* on asks the provider again about every title of that connection over the next 60 days, a share each day, rather than all at once, so the details fill in bit by bit. The *Last Fetched* column keeps showing the day each title was really fetched until it is fetched again. A keyword or a company that no title has any more after a new fetch is deleted by {task:a5f0a296} each week. Turning it back to *Standard* asks you first and says how many rows go, and {task:5e7bdd12} then deletes them while you go on working. While no connection of a provider keeps *Detailed*, its *Details* group stays grayed out in a preset that names it, with a line that says which setting brings it. Tabularr reads a title from the connection of that provider added first, so when two connections of one provider have the title and the first keeps *Standard*, the details the second keeps never show.

## Keep the data up to date

{task:dd26fdf5} runs every morning at 06:30, and {page:Settings.SystemSchedules} can change that. It asks each provider which titles changed since the last run and fetches only those, so the daily run stays small. The first run after an upgrade from a version that stored no plots fetches every title once, for its plots, a movie's collection, and its episodes' directors and writers. The upgrade that adds the networks, the budgets, the finales, and the other columns above has each title fetched once more over the following two weeks, a fifteenth of the library a day, so the new columns fill in over those days and no day asks a provider for the whole library.

TMDB's terms allow its data to be kept for six months, so the refresh fetches a title again once its data is 150 days old, and Tabularr deletes provider data older than 180 days. TVDB's data follows the same rule. A title a provider stops answering for loses that provider's data after six months, and your own services' data stays.

{task:92a9f0b3} and {task:2522e26c} fetch every title in their scope again, which suits a fix on the provider's side, such as a title you corrected on TVDB.

## The credit each service asks for

TVDB's terms ask for a credit by its name, with a direct link to thetvdb.com wherever its data shows, so each of these credits links there:

- The name "TheTVDB" in the line at the bottom right of a title's media panel that names the sources of its details, when TVDB gave the title details or the title comes from Sonarr, whose details come from TVDB.
- "Candidates from TheTVDB" on *Metadata Matches*, and in *Metadata Matches* in the media panel, while they list TVDB's candidates.
- "Metadata from TheTVDB" in each view of *Compare Providers* that lists something.
- "Metadata provided by TheTVDB" under Credits on {page:Settings.Status}.

TMDB's terms ask for a credit on an about page, so TMDB's logo and its notice that Tabularr uses TMDB's API without its endorsement stand under Credits on {page:Settings.Status}.

A provider's images carry no credit of their own, as in Sonarr and Plex, which show the same images. The rights to those images stay with their owners.

What Plex does with TVDB does not touch your TVDB connection here, because Tabularr asks TVDB itself. [Plex after TVDB](plex-after-thetvdb.md) covers what changes in Plex.

[Sonarr, Radarr, and Lidarr](sonarr-radarr-and-lidarr.md) and [Plex, Jellyfin, and Emby](plex-jellyfin-and-emby.md) cover the services a provider fills in for.
