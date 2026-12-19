---
covers:
  - src/Library/Merge
  - src/Library/MetadataChoices
  - src/Config/Model/MetadataSource.php
  - src/MediaServer/Support/MediaServerWinningRow.php
  - src/MediaInfo/Parsing/MusicTagNormalizer.php
  - src/MediaInfo/Parsing/MultiValueSplitter.php
  - src/MediaInfo/Parsing/ReleaseKindVocabulary.php
  - src/Tasks/System/RebuildTitleMetadataSystemTask.php
  - src/Web/Services/RebuildTitleMetadataTaskLauncher.php
  - src/MetadataProvider/Repositories/MetadataProviderTitleRepository.php
  - src/Library/Artwork
  - src/Web/Services/MetadataChoiceEditor.php
  - src/Web/Services/MetadataChoiceRequests.php
  - setting:metadata.source_precedence
  - setting:metadata.field_precedence
---

# Metadata sources

A title's name, year, IDs, ratings, and the rest come from the sources that know it: the media
managers, its NFO files, each media server, each metadata provider, and the file's own tags. Each source writes its own satellite
rows, and `MetadataMergeService` materializes one canonical value per field from them, in the
order the user ranks the sources. A source never writes a canonical value itself.

## The sources

`MetadataSource` names the rankable sources, and its values are the vocabulary of
`metadata.source_precedence`. A merge, an explanation, or a pick reads that setting once at its
start and hands the order to every row it merges, because a merge of a long series holds
thousands of rows and a read for each made one settings line most of a debug log.

| Source | Value | Reads |
|---|---|---|
| Sonarr, Radarr, Lidarr | `servarr` | `mediamanager_titles`, `mediamanager_entries` |
| NFO files | `nfo` | `nfo_titles`, `nfo_entries`, the rows `is_winner` marks, and the rows of `nfo_volumes` that `speaks` marks |
| Each media server type | Its type, such as `plex` | `mediaserver_titles`, `mediaserver_volumes`, `mediaserver_entries`, scoped by `service` |
| Each metadata provider type | Its type, such as `themoviedb` | `metadataprovider_titles`, scoped by `service` |
| MediaInfo | `mediainfo` | `mediainfo_music_tags`, the music tags of the files |

- The media managers are one source, because Sonarr, Radarr, and Lidarr never hold the same
  title.
- Each media server is its own source, because Plex, Jellyfin, and Emby can hold the same title
  at once. One shared source could not say "Plex first, Jellyfin fills the gaps".
- NFO files are a source once a library path reads them, and have no connection. While none does,
  Metadata Priority leaves them out and the merge joins nothing of them. [NFO_FILES.md "As a metadata
  source"](NFO_FILES.md#as-a-metadata-source) has their rules.
- A file Tabularr wrote comes last, under every source that answers, and a media server row that repeats
  one gives nothing. A tag Fill Missing Tags added to somebody else's file does the same, tag by tag,
  while the file's other tags keep the NFO files' place.
  [NFO_FILES.md "The loop"](NFO_FILES.md#the-loop) has that rule.
- A Plex item in a library whose agent holds the Tabularr Metadata Provider gives nothing in the fields
  the provider sends, because Plex shows there what the provider sent it.
  `MediaServerProviderEcho` builds that rule into the merge's reads, and
  [MEDIA_SERVERS.md](MEDIA_SERVERS.md) "An item that repeats the Tabularr Metadata Provider" has it.
- The shipped order is `servarr`, `nfo`, the media servers in catalog order, the metadata providers in
  catalog order, then `mediainfo`.
  `MetadataSourcePrecedence` is the one reader and writer of the setting. It drops a value that
  names no source and inserts any source a saved list omits, after the last listed source the
  shipped order ranks ahead of it. A media server added later therefore ranks rather than
  vanishing from the merge. An ID's own order takes NFO files after the media servers, and
  the collection's takes them after the metadata providers.
- Within one source, the winning row is the lowest `connection_id`. For a metadata provider it is
  the lowest connection that is on and not deleted, so a provider with no connection on gives
  nothing, as [METADATA_PROVIDERS.md "Which connection's row
  counts"](METADATA_PROVIDERS.md#which-connections-row-counts) says. For a media server,
  `MediaServerWinningRow` breaks the tie inside one connection, and a season, episode, or file
  row follows the item that wins its title, as
  [MEDIA_SERVERS.md](MEDIA_SERVERS.md#a-title-in-several-libraries) describes.
- A media server item that matched another work feeds the merge nothing. The merge judges the
  items of its titles first, as
  [MEDIA_SERVERS.md](MEDIA_SERVERS.md#an-item-that-matched-another-work) describes.

## The merge rule

For each canonical field, the first source in precedence order that holds a value wins the
field. A field with its own order in `metadata.field_precedence` follows that order instead. A
list is never merged from several sources. Genres and countries are JSON lists, and a source
contributes one only when its list is not empty. Radarr, TMDB, and an NFO file put a movie in one
collection at most. A title's `collection` is the first of theirs in that order, so a file's set fills
only what Radarr and TMDB leave empty. A media server lists collections, often ones a
person or a tool such as Kometa made, so none gives a title's by default. Where Field Order uses one,
its first collection counts. Jellyfin and Emby give none, so only Plex can.

- The merge is local and makes no request. It is idempotent and writes a row only when a value
  changes, so `updated_at` stays honest.
- It runs at the end of every sync over the titles that sync touched. Saving the precedence
  setting launches `RebuildTitleMetadataSystemTask` over every title, through
  `RebuildTitleMetadataTaskLauncher`, so changing the order never needs a re-sync. The save does not
  merge inline, because a whole-library merge takes tens of seconds and would hold the session
  lock that every other page of the browser waits on. A merge that runs keeps the order it read for
  the titles it has passed, so a save during one queues another, and a second save joins that one.
- A source writes its satellite rows first and the merge runs after. No sync writes a
  descriptive value to `media_titles` inside its own loop.
- A JSON list the merge reads, an episode match's proofs or IDs or an NFO file's address IDs,
  reads as an empty list when it is malformed, through `MetadataMergeService::jsonList()`,
  because SQLite's `json_each()` fails the whole statement on one malformed row.
- A duration of zero counts as missing, because Lidarr reports 0 for every track it has no
  length for, and a zero would otherwise beat the seconds MediaInfo measured.
- An IMDb or TMDB rating of zero counts as missing too, because Radarr sends 0 for a film nobody
  rated and neither site rates below 1, so the next source's rating fills the field.
  `MetadataMergeService::UNRATED_AT_ZERO` names the two. A Rotten Tomatoes or Metacritic score of
  zero is a score.
- Some fields keep their current canonical value when no source holds one: `tvdb_id`,
  `tmdb_id`, `imdb_id`, `tvmaze_id`, `title`, `release_year`, `artist`, `release_kind`, and the
  MusicBrainz IDs. A missing ID is not a deletion: Radarr sends no `tvdb_id`, and that must not
  clear an ID the scanner read from the folder. A music title whose only source is MediaInfo
  keeps the title, year, and artist the scanner gave it.
- A title or original title that holds a folder's ID token, such as `{tmdb-413576}` or
  `[imdbid-tt0133093]`, never wins the field, because it is a folder name a source kept rather
  than a name. A media server that cannot match a movie names it after its folder, as on
  2026-11-29 a lab Jellyfin with no way to TMDB named the new item of a replaced movie file
  `1 1 (2018) {tmdb-413576}`. The next source's name wins,
  and a title whose only name holds a token takes its folder's name as the scanner reads it, with
  the year and the tokens left out. `FolderIdParser::holdsToken()` tells such a name.
- A media server's title or original title that only repeats the raw name of the title's folder,
  such as `Fargo (1996)` for the folder `Fargo (1996)` or `Fargo (1996) {tmdb-275}`, never wins
  the field either, because Jellyfin names a film or a show that way when it has no metadata for
  it, and Rename Files would then add the year a second time. The comparison leaves out the
  folder's ID tags, the case, and the spacing. A name equal to the title the scanner reads from
  the folder, such as `Fargo`, keeps its place, and so does every name a server took from real
  metadata, and a film kept loose, whose path is its file, never matches. A stored name that
  repeats the folder gives way to the folder's title when the title merges again.
  `MetadataMergeService::repeatsTitleFolder()` tells such a name.
- A server's name that repeats the folder still counts when the server's row of the title carries a
  TheTVDB, TMDB, or IMDb ID that the folder's own ID tags do not give, because the server then took
  the name from metadata and not from the folder. A series whose real name ends in a year, as
  `Doctor Who (2005)` does on TheTVDB, in a folder of that same name, keeps that name from such a
  server. An ID the folder names proves nothing, because a server with no metadata still reads the
  folder's ID tag, so `Doctor Who (2005) {tvdb-78804}` with TheTVDB ID 78804 alone gives way.
  `MetadataMergeService::serverMatchedTitle()` tells such a row.
- An episode's name that only numbers it, such as `Episode 5`, gives way to a real one of any source and stands
  where there is none, as [NFO_FILES.md "As a metadata source"](NFO_FILES.md#as-a-metadata-source) says.
- A season's or an episode's summary goes with its last source, also where the row is deleted,
  because nothing but the merge writes one. Its name, date, and runtime stay. A summary column
  holds the `shared_strings` ID of the winning source's own text, so the merge stores no text, and
  an ID the sweep removed between the read and the write is written as none.
- A title, season, or episode whose summary alone changed is written without its name, so a
  merge that fills summaries leaves the search index alone.
- A source's own row holds exactly what the source sent, `NULL` included. No canonical value is
  copied into a satellite row, because that would credit a source with a value it never gave.
- `release_kind` is closed to one vocabulary by `ReleaseKindVocabulary`, whichever source won.

The merge writes descriptive fields only. Identity, which is `title_path`, the volume and entry
numbers, and every ID column of the chain, belongs to the scanner and the identity chain that
[MEDIA_IDENTITY.md](MEDIA_IDENTITY.md) describes. The name, the year, the artist, and the IDs
land on `media_titles`, and the other descriptive values on `media_title_details`.

## What each source gives

| Canonical field | Media managers | NFO files | Media servers | MediaInfo |
|---|---|---|---|---|
| `title` | `title` | `title` | `title` | `album` |
| `release_date` | `release_date`, Radarr's premiere | `release_date` | `originally_available_at` | |
| `release_year` | `year` | `year` | `year` | |
| `original_language` | Yes | | | |
| `status`, `duration` | Yes | Yes | | |
| `certification` | `certification` | The one of the title's country | `content_rating` | |
| `genres_json`, `studio` | Yes | Yes | Yes | |
| `rating_imdb`, `rating_tmdb`, `rating_rt_critic` | Yes | Yes | Yes | |
| `rating_rt_audience` | | Yes | Yes | |
| `rating_metacritic` | Yes | Yes | | |
| `summary_id`, `original_title` | Yes | Yes | Yes | |
| `tagline` | | Yes | Yes | |
| `collection` | `collection`, Radarr's | Yes | The first of `collections_json`, not used by default | |
| `countries_json` | | As codes | | |
| `tvdb_id`, `tmdb_id`, `imdb_id`, `tvmaze_id` | Yes | Yes | Yes | |
| `artist` | `artist_title` | `artist` | `artist_title` | The album performer |
| `release_kind` | `sub_type` | `album_type` | | The release type |
| `musicbrainz_artist_id`, `musicbrainz_release_group_id` | Yes | Yes | | Yes |
| `musicbrainz_release_id` | | Yes | | Yes |

An entry's name, release date, and summary come from the media managers, the NFO files, the media
servers, and the metadata providers, and its duration from the same without the media servers. A
volume's name and summary come from the NFO files, the media servers, and the metadata providers. A season's and an episode's fields follow the main order, because a field's own
order is the title's alone. A metadata provider's episode gives its values to the entry the episode
map joins it to, whatever its number, as
[METADATA_PROVIDERS.md "The episode map"](METADATA_PROVIDERS.md#the-episode-map) describes. Sonarr's
name, date, and plot of an entry give nothing where a match of the map carries `Sonarr Differs`,
which only a file Sonarr does not manage has, whose own name names another episode than the one
Sonarr has at its number, while a file Sonarr manages always takes Sonarr's. The metadata
providers then come before the media servers for the entry's name, date, and plot, because a server
that shows the file at its number shows the episode Sonarr put it on.

A metadata provider gives `title`, `release_date`, `release_year`, `original_language`, `status`,
`duration`, `certification`, `genres_json`, `studio`, `rating_tmdb`, the three external IDs,
`summary_id`, `tagline`, `original_title`, `collection`, and `countries_json`, the origin countries as
ISO 3166-1 alpha-2 codes. TMDB alone of them gives a collection, of a movie. A row matched by search gives no original title, as it gives no title, until a person
confirms it, and gives its collection as it gives its genres. Its original and alternate titles go to
`media_title_names` under its connection, where search reads them. The facts
[METADATA_PROVIDERS.md "Facts kept for the media table"](METADATA_PROVIDERS.md#facts-kept-for-the-media-table)
lists, such as the networks and the budget, stay on the provider's row and reach no canonical field.

One column map serves every media server, because the servers differ in how often they fill a
column and in their ID formats, not in which column means what. A column only Plex fills, such
as the ratings, is still listed for every server: an empty column falls through to the next
source, so the uniform map is safe.

A source joins the merge with its rows alone: an entry in each field map it fills, its joins, and
its row ID in `hasAnySourceRow()`. A list that does not decode is logged under the source's own name
unless `jsonListIsNonEmpty()` names its table. The canonical columns stand, so a new source needs no change of
their schema. The two lists of a title's canonical columns, `TITLE_COLUMN_TYPES` and
`DETAIL_COLUMN_TYPES`, are what the merge reads and writes.

An upgrade that adds a canonical column owes a merge of the library as a `canonical-merge` row of
the owed work ledger `scan_owed_work_items`, under job ID 0. The next scan repays it from the rows the sources already wrote, with no request to
any of them.

Every media server is joined on every merge. Joining only the servers that had synced would
silently drop a server whose library registry row was pruned, and an unused join costs one
empty index seek per title.

## The sources a title's details came from

Where the merge picks the winner of each title field, it counts how many of the title's fields each
source won, and writes them to `media_title_details.metadata_sources_json` as a JSON object such as
`{"radarr":14,"themoviedb":6,"plex":2}`. `MetadataSourceCounts` writes and reads it. The detail
band's Metadata line and the Media Table's Metadata Sources column and filter read it, as
[METADATA_PROVIDERS.md "Provider artwork and credits"](METADATA_PROVIDERS.md#provider-artwork-and-credits)
describes.

- The source that won the most fields comes first. Sources that won as many stand in the order the
  title merged with, its first source ahead of `metadata.source_precedence`.
- A media manager is stored under its own connection type, `radarr`, `sonarr`, or `lidarr`, never
  `servarr`, because another manager of movies or series is a source of its own to a reader. Every
  other source is stored under its value: `nfo`, `plex`, `jellyfin`, `emby`, `themoviedb`, `thetvdb`,
  and `mediainfo`.
- The count covers the descriptive fields the merge writes to `media_titles` and
  `media_title_details`. The IDs, `first_source`, `metadata_choices_json`, and the column itself are
  not counted, and neither are a title's seasons and episodes, which merge in a step of their own
  where counting would cost reads. Artwork is not a merged field.
- A field counts for the source whose value the title holds: a manager's Original Language that
  outranks a provider's English counts for the manager, and the title a person's Use Original Title
  takes counts for the source of the original title. A value a field keeps because no source gives
  one, the path's value after a source's data went, and a value only a file Tabularr wrote gives
  count for no source.
- A title no source gave a counted field stores nothing, so the band shows no line.
- A media manager's details are its upstream's, so wherever the stored sources are named,
  `MetadataSourceCounts::withUpstreams()` puts Sonarr's TheTVDB, Radarr's TMDB, and Lidarr's
  MusicBrainz right after the manager, as in "Sonarr, TheTVDB, and Plex": the band's Metadata line,
  the Media Table's Metadata Sources column, a template's value of the column, and the filter's list
  of values, which offers MusicBrainz where a title stores Lidarr. A title that stores the upstream
  keeps it in its own place. The filter matches an upstream on the titles that store it and on the
  titles that store its manager, through `MetadataSourceCounts::keysNaming()`. Nothing about the
  upstream is stored, so the stored counts stay the merge's own.
- The count rides on the picks the merge makes anyway, and the value is written by the statement
  that writes the title's other details, so it adds no read and no statement. A merge of a library
  of 69,529 titles with every kind of source ran 188,524 statements before and after it. The first
  merge after V300 writes every title once, because each title's stored value changes then.

V300 adds the column and owes a merge of the library, which the next scan or Rebuild Title Metadata
repays from the rows the sources already wrote, with no request to any of them.

## Metadata providers

A metadata provider, TMDB or TheTVDB, is a source of its own in the merge, with its rows in
`metadataprovider_titles`. [METADATA_PROVIDERS.md](METADATA_PROVIDERS.md) is its contract: how a
title finds its provider ID, when it is fetched, the match by name, how a pass ends, how long
its data is kept, episode orders, and artwork.

### Field order

`metadata.field_precedence` maps a canonical title field to its own source order, which
overrides `metadata.source_precedence` for that field alone. `MetadataSourcePrecedence` completes
each order as it completes the main one, and drops an order equal to the main one. The shipped
value puts the metadata providers first for `original_language`, TMDB ahead of TheTVDB, because
Sonarr reports English for a language its list cannot map and TheTVDB reported English for 81 of
the 373 Filipino series where TMDB did for 33. A media manager's Original Language other than
English still outranks a provider's English, because a provider reports English for a title it
holds no language of, and every other case keeps the field order. A rule where the manager's
language wins whenever the audio agrees with it was measured on the third purge's library and
not adopted, because it turns 284 of the 303 titles read as Cantonese into Chinese.

The shipped value puts the metadata providers last for `tvdb_id`, `tmdb_id`, and `imdb_id`, so a
provider never outvotes the ID it was found by. It puts NFO files after the media servers for those
and for `tvmaze_id`, so a wrong file never moves an ID a server gave. One that disagrees with a provider's
own record or with the folder's name gives none, whatever the order. It puts TMDB right after the media managers for
`release_date`, ahead of the media servers. Radarr sends no premiere for 8,300 of the 36,000
movies on the third purge's library, mostly streaming and television films, and the order moves
2,084 of them from a media server's date to TMDB's. A manager's date still wins, and no series
changes, because Sonarr dates almost every series.

A `-` in a field's order parts it in two, and the field does not read the sources after it.
`MetadataSourcePrecedence::resolveFields()` answers the sources before it and `resolveUnused()` the
others. The shipped order of `collection` is the media managers, TMDB, and NFO files, and
it leaves the media servers out that way. A source whose descriptor names a field in `fieldsNotGiven`, as
TheTVDB's, Jellyfin's, and Emby's name the collection, is in no order of it. A stored order that holds it reads as one without it. A connection type the
stored order does not name follows the source it ranks behind, so a new media server is left out with
the others. A first source chosen for a title goes first for the field even where the field leaves it out.

Settings, Metadata, Field Order shows a row for every field that at least two sources give, with the
connected sources that give it and the ones it does not use after a line. A field that has its own order,
or ships with one, comes first and says why. A row says Default on its right while its order is the one the app
ships, and nothing there once changed, because the open row shows the order. Collection also says when the source first in Metadata Priority is
one whose collections are often lists, and the field uses it. A save names only the sources the page lists, so
`saveField()` keeps the side of every other one.

### Choices for one title

The install's level is `metadata.source_precedence`, `metadata.provider_language`,
`metadata.certification_country`, and `metadata.use_original_title`. Saving the last one queues Rebuild
Canonical Metadata, as saving Metadata Priority does. A settings import that moves either owes the merge
instead.

A title can have metadata choices of its own in `media_title_metadata_choices`, one row per title that
has any: `first_source`, `provider_language`, `certification_country`, and `use_original_title`, each
null until it is chosen. A series' episode order is a choice too, kept per provider in
`metadataprovider_title_choices`.

`MetadataChoiceResolver` is the one place they resolve. Each part takes the title's choice, else its
library path's, else the install's. The merge, the artwork order, the
text the Tabularr Metadata Provider answers, and what a provider is asked in all read it.

| Choice | What it changes |
|---|---|
| First source | The source goes ahead of each field's order, a field's own order included, on the title, its seasons, and its episodes. The rest of the order follows, so what it leaves empty still fills |
| Language | The providers are asked in it, and go first for the title, summary, tagline, genres, and the names and summaries of seasons and episodes |
| Certification country | The providers are asked for its certification, and go first for that field |
| Use original title | The title is the first original title in the order of the field Original Title. Nothing else follows it |

- `ChosenSourceOrders` gives each field's order. The IDs are left out, so a choice never changes which
  work a title is, and the IDs' own orders stand.
- The language and the country move the providers only where they are chosen. The install's language
  moves none, as before.
- A language and a first source stand together. The providers give the text, the first source's
  provider ahead of the others, and the first source gives the rest.
- Under a chosen language, a provider that has no translation goes behind every other source for that text.
  `UntranslatedText` tells one by a title that is the original one in another language, and by an episode or
  season that is a word and a number with no summary beside it, as TMDB's `Folge 3`.
- A first source with nothing for a field, or with no row at all, falls through.
- A search match nobody confirmed still gives no title, year, release date, or ID.
- A match on an NFO file's ID gives a title and a year, but no ID.
- A title no source gives an original title keeps its usual one. An album has none, because a source's
  original title there is a track's artist.
- MediaInfo's `album` loses a disc mark such as `(Disc 1)` or `[CD2]` through `AlbumTagName`, so every
  disc of an album gives the album's own name. A chosen language does not change an original title.
- An Original Language the first source answers stands, where a media manager's answer would
  otherwise outrank a provider's English.
- A first source that is a media server or a media manager comes first for posters too. A metadata
  provider's images still only fill a gap, and a first provider comes first among them.

`media_title_details.first_source` holds the source that goes first for the title, chosen or not, and
`metadata_choices_json` the parts a person chose for it, in the order of `MetadataChoicePart`. The merge
writes both, so they are columns and filters like its other fields, and a save that leads to a merge
keeps them in step. A title no source has a row for gets them too, and nothing else.

#### The dialog

Metadata Choices sits among the title commands and in the Edit list of files and selections. `MetadataChoiceEditor`
reads the titles, says what a change does, and saves it, and `MetadataChoicesController` serves it.

- `MetadataChoicePatch` holds the parts a person set. A part that is not set stays as each title has it, so one
  patch fits a selection. An album takes a first source that holds music and nothing else.
- Use Original Title is three segments for one title and a path, and a list for a selection. What it changes is
  said from the sources' stored original titles, so it asks nobody.
- What Changes of one title reads `MetadataMergeService::explain()`, which picks each field as a merge does and
  writes nothing. A title in another language is not stored, so the first provider that names the title is asked
  for it, one request, and the next one where it has no translation. A source ahead of the providers asks
  nobody, and neither does a selection.
- `MetadataMergeService::pickMany()` picks many titles, their seasons, and their episodes in the same few reads
  whatever their number, and `PickScope` narrows the seasons and episodes it reads. Each `PickedRow` keeps, by
  field, every source that holds a value in the field's order, so the Tabularr Metadata Provider can tell whether
  another source holds the winner's value without ranking anything itself.
- `MetadataChoicePlans` names the titles whose language, country, or episode order a save moves, and a provider is
  asked for no other. `MetadataChoiceRequests` counts what that takes: one request for each title whose row was
  asked otherwise or whose order moves, and for a series one for each 20 of its seasons at TMDB, with one for each
  of its orders where its files do not fit Aired, and at TheTVDB one for each 500 of its episodes and one for
  each season.
- A save stores the choices, merges the titles, and drops the cached images of the titles whose first source
  moved. Then it owes each provider that is due its titles and queues the provider's `Owed` pass, whose scan merges
  them again. Between the two a title shows what the provider answered before, in its old language. A refused
  task leaves them owed, and the provider's next pass of any kind fetches them. An order that cannot be stored is
  said, and the rest of the save stands.
- A provider's answer that names other images than the one before drops the title's cached provider images, in
  any pass, because a poster follows the language.
- The dialog names a library path's choice as the default of its titles.
- The episode order is kept per provider, and the dialog shows one field, so `MetadataChoiceOrders` takes back
  another provider's order with the one it saves. One series' order is changed only on its card on Episode
  Matching, so the dialog of one series shows the order Tabularr numbers it by as text beside Open in Episode
  Matching, and `MetadataChoicesController` refuses an episode order posted for one title. A series that a view
  of Episode Matching lists shows that row although no provider Tabularr can use offers an order of it, because
  the button depends on Episode Matching alone. The field's value
  stays the chosen order, which `EpisodeOrderChoices` reads for its Undo. A selection offers Aired, DVD, and
  Absolute, and each series takes the first provider in its source order that offers the order, with a first
  source saved beside it ahead. A series none offers it for keeps its own.
- An order puts its provider first, unless the first source is set in the same save. `MetadataChoicePlans` decides
  both for the preview and the save. An order of TMDB or TheTVDB chosen with Set in Tabularr in Metadata Matches
  is saved through the same `MetadataChoiceEditor::save()` by `EpisodeOrderChoices`, as an Episode
  Order patch of one series, so it does exactly what the dialog does, and its Undo saves the Episode
  Order and the First Source the dialog showed before. Taking an order back
  leaves the first source.
- A moved order is due like a moved language, so the save queues the `Owed` pass of the providers whose order moved.
- The detail panel reads `MetadataChoicePanels`, one read for a movie with no choices, and for a series one of its
  orders more.

#### Choices for a library path

A library path holds `metadata_source`, `provider_language`, `certification_country`, and
`use_original_title` in config.json, beside `episode_order`. An empty or absent key is no choice, so a config.json, a settings file, or a backup
from before them reads as it did. `LibraryPathChoices` is their one reader, and the order is read by
[the episode order chain](METADATA_PROVIDERS.md#episode-orders).

- A path of music has a first source alone, and no path takes a source that has nothing for its media type.
  Such a value stays stored and counts for nothing.
- A title's path is read only while some library path chose anything. A title belongs to the library path
  that holds its folder, the innermost one.
- What a path chose is no choice of its titles. `metadata_choices_json` leaves it out, and
  `media_title_details.first_source` shows the first source it gives.
- A change of the paths' choices owes a merge as a `canonical-merge` row of `scan_owed_work_items`. `LibrariesAndConnectionsSave` keeps a hash of
  them in `config_sync.path_choices_hash` and compares it after every save of the libraries, an import of
  them included, so the next scan merges a settings import and a restore too. The path dialog's own save also queues Rebuild Canonical
  Metadata.
- `LibraryPathMetadataPlans` finds what a save of the dialog changes. A title that chose a part itself keeps
  it. A provider is due only for a title whose language, country, or episode order the save moves, and the
  save owes it those titles and queues its `Owed` pass.
- An import and a restore owe no fetch. The daily Get Recent Changes from Metadata Providers fetches what was asked in another
  language or country, and Scan & Update a series whose order moved.

The dialog's Metadata row says what the path has, and Edit Metadata opens the fields in place of its rows.
`LibraryPathMetadataController` answers the fields, What Changes, and the row's words from the form as it
stands. The form's hidden inputs hold the values, so a save posts them without the fields open.

A choice is the person's data. A backup keeps it, no scan writes it, a deleted connection leaves it,
and a purge of the title deletes it. A title folded into another gives the kept title each part that
the kept title did not choose itself, so a first source chosen on one and a language chosen on the
other both stay. A series' episode order goes with its provider's choice, so the kept title takes the
order chosen on the other title when it chose none and its confirmed match is the same record or it
has none, and it takes the other title's confirmed match when it has none of its own.

## A source's data goes away

A title whose source lost its data is merged again so that no value only that data supplied stays.
A metadata provider's expiry and deletion, Clear Connection Data for any connection, a media server
item a merge newly judges another work, and an NFO file that says less than it did or went owe the merge.
A connection of any source turned on or off, deleted, or brought back owes a plain merge of the
titles it holds a row of, with `data_went` 0, because the merge then reads another connection's row,
or none. The save records the connection alone, and the next repayment or scan owes its titles
before it merges. "A connection that is off" below has the rule.
Any merge of a title that owes one merges it as the repayment does, so a scan or a sync that reaches
the title first gives the same values as the repayment, which then changes nothing.

A saved change of `episode_guard.specials` owes the same plain merge of each series that holds a
special a media server shows, because the wrong episode guard judges a series inside its merge, and
`RebuildTitleMetadataTaskLauncher::launchForSpecialsJudgedAgain()` queues the run of the owed
titles, so the specials are marked or cleared without waiting for a scan.

A file read first, and one that only says more, owes one too, with `data_went` 0 in the owed row while it
takes no other file's place. A plain merge settles that row, so a stored value no source gives any more stays, as after any
other read.

Each delete writes its titles to the owed work ledger as `title-merge` rows in its own transaction, and each title there
is merged through `MetadataMergeService::mergeTitlesAfterSourceRemoval()`. A plain merge leaves a
title with no source row as it is, and keeps a stored name, year, artist, or ID that no source
names. This one merges such a title too, and falls back to what the title's path gives, as a scan
writes a new title. The path names a title, a year, a depth 2 album's artist, a TheTVDB ID, and a
TMDB ID, so every other ID and the release kind clear. The title of a film kept loose in parts
takes the name its parts share, "Dune" rather than "Dune - cd1", as the scan names it, which
docs/MEDIA_IDENTITY.md "A film kept loose in parts" describes. An entry or a volume of a movie or series
that no source names any longer clears too. A music entry keeps its name and duration, and a disc its
name, because the tag refiner writes them and no table holds them to read again. Their summaries
clear. An album with no live file keeps each
field its tags could have named, because they went with the file.

`MediaTitleOwedMerges` repays the rows in Clear Connection Data, at the start of the expiry sweep of
Prune History and Logs, after each batch that sweep deletes, after the sweep of NFO files no path reads,
after every scan's final merge, and before Rebuild Title Metadata merges every title. Rebuild Title
Metadata with its option `owed_only` repays the rows and merges nothing else, which is how a save
that turns a connection on or off merges its titles. It settles a row only at the generation it read,
so a title deleted from again while it merged stays owed. A process stopped between a delete and its
merge, or a merge that failed, leaves the row for the next run.

## A connection that is off

A media manager, a media server, or a metadata provider connection that is off or deleted gives
Tabularr nothing, and its rows stay stored, so turning it on again gives its values back without a
request to its service. The merge, the Media Table's columns, filters, sorts, and Auto Tagging rules, a
rename, the library statistics, the episode guards, the episode map, the artwork sources, and the NFO
writer read a title's, a season's, an episode's, and a file's media manager row through
`MediaManagerWinningRow`, its media server rows through `MediaServerWinningRow`, and its provider rows
through `MetadataProviderWinningRow`, so the row of the lowest connection in use wins, or none does. A
read that orders the rows itself adds `MediaServerWinningRow::inUsePredicate()` or
`ConnectionInUseSql::predicate()`. The names a source gives a title follow the rule too, so the other
names on the Metadata Matches page and the search by another name leave out a connection that is off,
and so does a person's photo, which is fetched only through a connection in use. A title's people leave
out a credit of a provider or a Plex that is off, and show a provider's cast stored beside the cast of a
Plex that is off, see [CAST_PHOTOS.md "Stored credits"](CAST_PHOTOS.md#stored-credits). The Subtitle
Provider and Subtitle Score columns read what a subtitle manager such as Bazarr recorded only while its
connection is in use, so a Bazarr that is off leaves them empty as well. A title's stored added
date leaves out the dates of a connection that is off too, and a trigger works it out again for each
title the connection holds a row of when the connection is turned off, turned on, or deleted, which
[DATABASE.md](DATABASE.md) describes under `V327TitleAddedDatesFromFiles`. A file's stored added
date, the File Added field, leaves out a media server that is off as well, and its files are dated
again by the system task Rebuild File Added Dates after such a change, which DATABASE.md describes
under `V330FileAddedDatesFromServersInUse`.

A read of a connection's own rows passes `everyConnection` to a winning row builder, as the Sources tab
and the Overview in the Media Table do, so they show what a connection that is off holds and say that
its values are not used. `SourceRowReadsSkipConnectionsOffTest` reads every statement under `src/` and
fails when one reads the media manager or media server rows of a title, a season, an episode, or a file
without the rule. It names the reads that keep every connection's rows on purpose: a connection's own
sync and owed reads, which run only while it is in use, the writes back to a media server, the tag
links, the purges, the owed merges that a toggle starts, and the reads of a title's identity, such as
the moved title claims and the IDs that anchor a provider's match, which a title would lose to a search
by its name if a media manager that is off gave none.

The merge is a plain one, so a title whose every source is off keeps the values it holds, its name,
year, and IDs among them, until a source in use names others.
[METADATA_PROVIDERS.md "Which connection's row counts"](METADATA_PROVIDERS.md#which-connections-row-counts)
names the reads besides the merge that follow the rule, and the saves that owe the merge.

## Why the values are materialized

The canonical values are real columns rather than a view, because SQLite cannot index a view,
and a generated column cannot read another table. The media table filters and sorts on these
columns, so they have to be indexable. The merge's field maps fold over constants and the
connection catalog alone, which come from code, so memoizing them is safe in a FrankenPHP worker.

## Music tags

MediaInfo is a source in its own right, so a library with neither Lidarr nor a media server
still gets MusicBrainz data from files Picard tagged. `mediainfo_music_tags` holds one row per
file that carries music tags.

- `MusicTagNormalizer` folds the Vorbis, ID3, and Picard lower-case spellings of each tag onto
  one field, matching without case. It reads both the General track's top level and its
  `extra` map, and merges a value found in both rather than letting one hide the other.
- `MultiValueSplitter` is the one place tag delimiters are decided. It splits on `NUL`, `\\`,
  `;`, `//`, and on ` / `, ` | ` and ` \ ` with spaces around them. It never splits on a bare
  `/`, `|`, or `\`, so `AC/DC` and `M|A|R|R|S` survive, and never on a comma, because sort names
  read "Surname, Forename".
- A multi-value column of `mediainfo_music_tags` keeps the joined string for display, and the
  split values feed the people and genre tables.

### A song's disc and track

`MusicTagIdentityRefiner` links each song to its disc and track once MediaInfo has read its tags,
and `AlbumTrackNumbers` decides the number for a whole album at once from three sources: the
tag, the number the file name starts with, and what each media server listing the song says.

| Album | The number a song takes |
|---|---|
| Two songs' tags give the same disc and track | The file name's, for every song whose name starts with a number. The others keep the tag's |
| The tags are all different | The tag's, unless the name starts with a number, differs from the tag, and every media server listing the song agrees with the name |

- Collections built from singles cause the first row: each song keeps its single's track 1, and
  the file names number them apart. Every media server numbers them as the names do.
- `TrackFileNameNumber` reads the name as the servers do. `07 - Song` is track 7, and
  `2-07 - Song`, `207 - Song`, and `0207 - Song` are disc 2, track 7. A year such as
  `1984 - Song` states no number. A name that states only the track keeps the tag's disc.
- A song no server lists yet takes the tag's number, and a name's number that would land on
  another song's track is dropped. The rule never makes a collision of its own.
- The servers' numbers arrive after the tags on a first scan, so a server pass that numbers a
  song differently from its track asks the refiner to decide the album again. See
  [MEDIA_SERVERS.md](MEDIA_SERVERS.md#an-episode-or-a-track-the-server-numbers-differently).
- A song that moves alone takes its track with it, renumbered, so no empty track is left and
  the track's server and Lidarr rows follow the song. A song that moves onto another track
  brings its own media server rows, and that track takes the song's tag values.
- Songs that share a track and belong apart leave it one by one. Each takes a new track,
  until the last one, now alone, takes the shared track with it, renumbered, as a song moving
  alone does. Songs that leave it together for one number take it along together. No track is
  left empty and none is deleted.
- Two songs of different releases at one disc and number each keep a track of their own: the
  song of the release that holds most of the album stays on the album's own edition, and the
  other takes a track of its release's edition, as MEDIA_IDENTITY.md "Two releases in one album
  folder" says.
