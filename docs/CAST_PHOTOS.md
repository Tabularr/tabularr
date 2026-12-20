---
covers:
  - src/Library/Identity/PeopleRepository.php
  - src/Connections/Plex/Cover/PlexCastPhotoSource.php
  - src/Connections/Jellyfin/Cover/JellyfinFamilyCastPhotoSource.php
  - src/Connections/Jellyfin/Services/JellyfinFamilySyncService.php
  - src/Web/Controllers/PersonPhotoController.php
  - src/Web/Repositories/TitleCastRepository.php
  - src/Web/Presenters/MediaDetailCastPanel.php
  - src/Web/Views/partials/media-detail-cast-panel.php
  - src/Connections/Tmdb/TmdbArtwork.php
  - src/Connections/Tvdb/TvdbArtwork.php
  - src/MetadataProvider/MetadataProviderCredits.php
---

# Cast photos

The media detail panel shows stored actors in billing order. The band's Cast tab shows when
the title has actor credits.

A media server, Plex, Jellyfin, or Emby, is the main source of cast credits and photos. A
metadata provider, TMDB or TheTVDB, credits a title no other source credits, and gives a photo
to a person no other source has one of. An NFO file credits a title or an episode nobody else
does, and gives no photo. Radarr credits, crew panels, and person pages are outside this
contract.

## Stored credits

`people.mediaserver_person_key` and `people.photo_url` hold each actor's Plex key and the photo URL
Plex sends. The Plex key has a nonunique index. `PeopleRepository::findOrCreatePlexPerson()`
resolves the key first, then the name. A name match adopts a row that has no key yet. A row
that already holds another key is a different person with the same name, who gets a row of
their own, so two actors never share a photo. A supplied photo URL replaces a different
stored one, and a missing photo keeps it. A credit without a key never changes a keyed
person's photo. A row is written when its key or photo changes, or when no credit names the
person and the row is older than half of `SettingsRegistry::UNLINKED_PERSON_GRACE_HOURS`. Every
write stamps the real clock. A person a credit names is out of the sweep's reach, so a repeat
sync reads them and writes nothing.

A credit whose `provider_connection_id` is 0 is an NFO file's, in `media_title_people` and in `media_entry_people`. A media
server and a metadata provider replace a title's.

Every read that shows a title's people counts a credit only while each connection that wrote it is on and
not deleted, through `ConnectionInUseSql::creditCounts()`. A provider's credit names its connection in
`provider_connection_id`, and a media server's credit names the Plex, Jellyfin, or Emby connection whose
sync wrote it in `server_connection_id`, so a provider or a server that is off gives the title no cast while
its credits stay stored. A credit that names neither, which an NFO file or a music tag wrote, always counts.
`TitleCreditReadsSkipConnectionsOffTest` holds every such read to the whole rule, the counts of people in
the media table included, and a read that asks only whether the provider is on does not pass it.

A media server's cast and a provider's cast can both be stored for one title, because the cast of a server
that is off is no other source's to a provider, see [Metadata provider credits](#metadata-provider-credits), and so
can TheTVDB's cast and TMDB's. A credit is unique on its title, its person, its role, and the provider
connection that wrote it, with every source that is no provider counted as one, through the unique index
`idx_media_title_people_source_credit`, so a person two casts name is stored once by each. Schema step
272 rebuilt an older table to a key that told a provider's credit from the rest, and schema step 289
gives each provider connection its own place in the key. `creditCounts()` then counts a provider's
credit only while the title holds no credit of a media server in use and no credit that names no server,
because a media server outranks a provider, so the title shows the provider's cast while its server is off
and the server's cast once it is on. Among the providers, it counts only the credits of the title's main provider, the
provider connection in use that comes first in the title's order: the source a person chose to go first
for the title, then Metadata Priority as the merge completes it, then the lowest connection. A
provider type the saved Metadata Priority lacks ranks right after the last listed source the catalog
ranks ahead of it, which is where `MetadataSourcePrecedence` puts it. A title whose main provider has no
cast shows the cast of the next provider in that order that has one, because TheTVDB knows no cast of
many films whose cast TMDB knows, and showing nobody there would hide a cast Tabularr holds. Only a provider's credit reads the title's other credits, through the partial index
`idx_media_title_people_server_credit` of the credits no provider wrote. A read of one title or one
page of titles seeks it twice for each provider credit, and a read over the whole library, such as a
filter's suggested values or a column's population, calls `creditCountsAcrossTitles()`, which reads
from it once the titles a media server in use credits. On a large library whose media server is off, a
seek for each provider credit takes about three times as long as that list. A media server sync that lists
people takes a person both casts name as the server's credit, and deletes the provider's credit of that person, as
it deletes every provider credit in a refresh.

A media server sync takes over a credit whose `server_connection_id` is empty, off, or deleted, and leaves
one that another media server connection in use wrote, so two servers that hold a title, such as a Plex and a
Jellyfin, do not write its credits in turns (`TitleCreditChanges`). The unique index counts every credit no
provider wrote as one source, so a person both servers credit in one role is stored once, under the server
that wrote it first, and the other server's sync leaves that credit alone. So when the server that wrote a
title's credits is turned off, they are left out until another server in use that holds the title writes them
in its next sync of that title, and an empty listing deletes only the credits of its own server and of
servers that are not in use. Schema step 270 fills
the column for each title one Plex holds, and leaves it empty for a title two Plex connections hold, whose
credits count until a sync names its Plex.

A replaced cast leaves its `people` rows behind. Prune History and Logs deletes a person no credit
names once its row is `SettingsRegistry::UNLINKED_PERSON_GRACE_HOURS` old. Three writes delete
them at once. The merge's clear of a Plex cast whose item matched another work deletes the
people only that cast named, and a provider's credits replacing another connection's delete the
keyless people only the replaced credits named. Clearing a connection's data deletes the people
only its credits named, see CONNECTIONS.md
[Deleting a connection's data](CONNECTIONS.md#deleting-a-connections-data). The Plex sync writes a
title's credits after it resolves their people, so the resolve's stamp keeps every person it
holds at least half the grace from the sweep. A pass reuses a person it resolved for
`SettingsRegistry::PLEX_PERSON_CACHE_SECONDS` at most, then resolves them again. A credit write
that fails, as for a person deleted since the resolve, drops the title's people from the pass's
cache and runs once more, which creates such a person anew. A second failure is a warning on the
Events page and counts no credit.

`PeopleRepository::replaceTitlePeople()` compares a title's stored credits with the ones the
sync lists and writes only the difference: a credit no longer listed is deleted, one with
another character or billing is updated, and a new one is inserted. A repeat sync of the same
cast writes nothing.

One title can be several Plex items on one server, as one show in two sections or two editions
of a movie, and their casts can differ. Only the item that wins the title writes its people,
the same item every other field of the title reads, see
[MEDIA_SERVERS.md](MEDIA_SERVERS.md#a-title-in-several-libraries). Two items that each wrote
them would replace each other's cast on every pass and leave the replaced people with no
credit.

The app stores the photo URL Plex sends and never builds a URL from the key. A Jellyfin or Emby
photo URL is built from the person's ID and the image tag the server sends, see
[Jellyfin and Emby credits](#jellyfin-and-emby-credits).

An actor Plex bills twice, once per character, is stored once, at the first billing,
with both characters joined by a slash.

`PlexSyncService` reads cast and crew from the full metadata responses it already fetches,
so the cast adds no Plex request. `SettingsRegistry::PLEX_CAST_LIMIT` keeps the first 50
billed actors of the up to 200 Plex sends, because the billing past fifty is mostly
uncredited parts. Directors, writers, and producers remain uncapped. `media_title_people`
stores the role, character, and billing order. The section listing leaves previous credits in
place until full metadata replaces the title's credits. A failed metadata batch preserves them.

Existing titles fill in through [Scan & Update](../site/content/manual/system-tasks/scan-update.md) or a forced Plex sync. Plain scans
enrich changed titles only, as [LIBRARY_SCAN_CONTRACT.md](LIBRARY_SCAN_CONTRACT.md) requires.

## Jellyfin and Emby credits

`JellyfinFamilySyncService` reads the cast and crew of each movie and series it wrote in a pass,
after the walk, by item ID with the `People` field in batches of
`SettingsRegistry::JELLYFIN_FAMILY_TARGETED_ID_BATCH_SIZE`. The walk itself never asks for
`People`, because a server answers that field from its people table for every item it lists, and
the separate read asks only for the titles that need it. On the lab on 2026-12-08, a Jellyfin
10.11 walk of 1,143 movies and series took 0.97 to 1.38 seconds without `People` and 8.4 to 8.9
seconds with it, and reading `People` for all 1,143 by ID took 7.8 to 8.1 seconds, so the read by
ID costs about what the field in the walk would, but only for the titles a pass writes. Emby 4.9,
which held almost no people, answered both forms in under 0.4 seconds. A plain pass leaves out a title that
already shows credits, so a plain scan fills only titles with no cast yet, and Scan & Update or a
forced sync reads every title it wrote. Only the item that wins the title is read, and a title whose
every item of the connection matched another work writes an empty list, which clears that
connection's credits of the title.

`JellyfinFamilyItemMapper::people()` keeps the Actor, Director, Writer, and Producer entries in the
order the server bills them, joins the characters of an actor billed twice with a slash, and keeps
the first `SettingsRegistry::JELLYFIN_FAMILY_CAST_LIMIT` actors, 50, as Plex does. Other types,
such as GuestStar and Composer, are left out, because the cast panel and the NFO file know only
those four roles.

A Jellyfin or Emby person is found by name, because the server's person ID is no key another
connection shares. Its photo URL is `jellyfin://` or `emby://`, then the connection's ID, then
`/Items/{personId}/Images/Primary?tag={imageTag}`, which
`JellyfinFamilyCastPhotoSource::photoUrl()` builds only when the server holds a photo. The sync
replaces a person's stored photo only when the stored photo is its own connection's, belongs to a
connection that is not in use, or is missing, and never replaces a Plex key's photo, so two servers
that credit one person do not trade the photo on every pass.

## Metadata provider credits

A metadata provider's credits fill a title no media server lists people for. [METADATA_PROVIDERS.md
"Provider artwork and credits"](METADATA_PROVIDERS.md#provider-artwork-and-credits) has the rules.

- `MetadataProviderCredits` asks the provider for credits only for a title with no credit from
  another source that counts, and `PeopleRepository::replaceProviderTitlePeople()` writes them with
  `provider_connection_id`, `provider_person_id`, and `provider_photo_path`. Each connection replaces
  only the credits it wrote, so TheTVDB's cast and TMDB's are both kept, and a pass whose answer
  matches the credits its connection holds writes nothing. A credit of a media server
  that is off counts for nobody, so the provider writes its cast beside it and leaves it stored, and
  an echoed cast of such a server stays too.
- A person is found by name, as a Plex credit without a key is, and never takes a Plex key or a
  photo URL from the provider.
- A Plex, Jellyfin, or Emby server listing people for the title replaces the provider's credits on
  a Scan & Update or a sync of that server. A plain scan's pass keeps them, because replacing another
  source's cast is a refresh. A server listing none keeps them, and so does a title whose every item
  on a server in use echoes Tabularr, because the server then lists the credits Tabularr gave it: an
  item in a Plex library whose agent holds the Tabularr Metadata Provider lists the credits the
  provider sent, and an item a server read from an NFO file Tabularr wrote lists the file's, which
  held the provider's. `TitleCastEcho::predicate()`
  says which title that is.
- A cast a server read back from an NFO file Tabularr wrote, or one Plex lists in such a library,
  counts as none, so a provider's credits replace it. `TitleCastEcho` says which is one.
- The provider image expiry deletes the provider's credits past `METADATA_PROVIDER_KEEP_DAYS`
  or once their title has no answered provider row, with the people only those credits named.
- Marking a title as not on a provider deletes that provider's credits for the title at once,
  through `PeopleRepository::deleteTitleProviderCredits()`, with the people only those credits
  named.
- A failed fetch that clears a title's answer, because the record's ID moved or the answer passed
  the age limit, deletes that connection's credits of the title in the same transaction, through
  `PeopleRepository::deleteTitleProviderCreditsWithin()`, with the people only those credits named.

## Photo route

`GET /people/{id}/photo` uses the session guard and serves photos from the app's origin.
Stored upstream URLs and Plex tokens never appear in the panel markup. A photo is never
hotlinked, because the content policy refuses it and the browser would tell a third party
which titles the library holds.

A photo the cache does not hold waits for `PosterFetchLane`, which a card's poster takes, so a slow
source never holds every worker. A request that finds the lane taken is answered 503 with
`Retry-After`, and `app/picture-retry` asks again for as long as the server is busy or cannot be reached, later each time, so the panel shows the
person's initials only when the server answers that it has no photo, because no source holds one or the source
that may hold it did not answer.
While the photo waits, it is hidden, so its frame shows the initials as it does while a photo loads rather than
the browser's broken picture icon.
`PlexCastPhotoSource` fetches the photo. `?source=provider` asks the metadata providers instead,
through `MetadataProviderArtwork`, for the newest photo path a provider credit gives the person. A
connection in use comes before a newer photo of a connection that is off, and a connection that is
off is never asked, so a person whose only provider photo is such a connection's shows the photo
Tabularr already holds, or none. TMDB's photo comes from its image host at `w185` and TheTVDB's
from `artworks.thetvdb.com`, under the cache key `provider-person:{id}`. The cast panel asks it
only for a person with no photo URL from another source, and the photo carries no credit of its
own. Absolute URLs require HTTPS, the exact `metadata-static.plex.tv` host, and port 443.
Credentials, fragments, backslashes, and control characters are refused. A Plex photo of either
kind is fetched only while a Plex connection in use holds one of the person's credited titles, so
a person whose only Plex is off shows the photo Tabularr already holds, or none, and Plex's image
host is not asked. Relative paths use those connections, and the connection token travels in the
`X-Plex-Token` request header.
Redirects are disabled for both URL kinds, because an allowed origin can redirect to any host.
`JellyfinFamilyCastPhotoSource` serves a `jellyfin://` or `emby://` URL only through the connection
of that type the URL names, and only while that connection holds one of the person's credited titles
and is in use, so a URL never sends a server's API key to another server. It asks
`/Items/{personId}/Images/Primary` at `SettingsRegistry::JELLYFIN_FAMILY_PERSON_PHOTO_WIDTH_PX`,
185 pixels, the width TMDB's `w185` gives, with the image tag the URL holds.

A Plex download is kept when its bytes are a JPEG, PNG, GIF, WebP, or AVIF image, whatever
Content-Type the server wrote, up to `SettingsRegistry::PERSON_PHOTO_MAX_BYTES`, 5 MiB. A
provider photo is kept when its bytes are a JPEG, PNG, or WebP image. Each is served with the
type its bytes have. The connection timeout is three seconds and the fetch timeout is eight
seconds. `ArtworkCacheStore` uses `person:{id}` keys. A photo is asked about after 7 days, or
when the person's stored address changed. A miss is remembered until the address changes, for six hours
when every source asked answered that it has no photo, and for one hour,
`SettingsRegistry::MEDIA_ARTWORK_UNANSWERED_RETRY_SECONDS`, when one of them did not answer, because that
one may hold the photo. `ArtworkFetchDiagnostics::record()` tells the two apart, as it does for a title's
image from a media server: a 404 or a 406 says there is no photo, and a request that failed, any other
error, a redirect, and an answer that is not labeled as an image count as no answer. A provider's
photo keeps 179 days. The cast panel names each photo's version in its address, `v`, from
`PersonPhotoRepository::photoVersion()` of the address the photo comes from, which also keys the
photo route's cache. A photo whose address names a version carries a one day public cache header,
because a photo from another address gets another `v`. Any other photo is answered with an ETag and
`no-cache`, so the browser asks at every look and gets a 304 while its copy is the photo, as
`ArtworkBrowserCache` answers a title's artwork and a file's cover. Missing photos, unknown people, refused URLs, and failed fetches return 404 with
a cache header of `SettingsRegistry::MEDIA_ARTWORK_MISS_BROWSER_SECONDS`, one minute. The server
remembers the miss for longer, but a photo's address stays the same when the photo arrives, so a
browser that kept the 404 for as long would go on showing no photo.

## Cast panel

`GET /partials/title/{id}/cast` reads actors through `TitleCastRepository`.
The query orders by `sort_order`, then `person_id`, and returns the stored total.
`SettingsRegistry::DETAIL_CAST_ROWS` bounds the list at 500 actors. The pane scrolls, so it
lists the whole cast, and the bound keeps one odd title from drawing thousands of rows.
Unknown titles return 404, a failed read returns 500 without the database's message,
and existing titles without actors say "No cast stored."

The detail payload's `cast_count` counts actor credits only, so crew alone shows no Cast tab.
The Cast pane of the detail sheet loads the panel on its first open. Actors fill a grid of
columns at least 220px wide, each a 48px photo beside the linked name, with the character
muted under it. Absent or failed
photos show Unicode initials. The panel reports any stored actors past the bound.

Actor links apply an exact `title.actors` temporary filter by name.
They clear the saved filter preset and library scope so all credited titles can match.
The panel uses escaped markup, same origin photo URLs, and a delegated image error action.
