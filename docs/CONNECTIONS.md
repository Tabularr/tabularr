---
covers:
  - src/Connections/Registry
  - src/Connections/Servarr/ServarrModule.php
  - src/Connections/Tdarr/TdarrModule.php
  - src/Connections/Unmanic/UnmanicModule.php
  - src/Connections/FileFlows/FileFlowsModule.php
  - src/Connections/Plex/PlexModule.php
  - src/Connections/Jellyfin/JellyfinModule.php
  - src/Connections/Servarr/Resolution/ServarrTitleResolver.php
  - src/Kernel/Definitions/ConnectionsDefinitions.php
  - src/Library/FileUse
  - src/Library/Scanner/FolderIdParser.php
  - tests/PHPStan/Rules/ConnectionTypeMustNotBeSwitchedOnRule.php
  - tests/PHPStan/Rules/ConnectionAdapterMustNotBeNamedRule.php
  - tests/Unit/Connections/ConnectionTypeInventoryTest.php
  - setting:tasks.file_use.processing_scope
  - setting:tasks.file_use.playback_enabled
  - setting:tasks.hard_link_policy
---

# Connections

A connection type is one folder under `src/Connections/` and one line in
`ConnectionsDefinitions::MODULES`. The folder holds the adapter and a module class that
declares the type and lists the services implementing its role's ports. Domain code reaches the
adapter only through those ports, so scan, sync, notify, probe, and settings code does not change
when a type is added.

Outside the folder and that line, a new type still changes the type inventory test and the lab
template. Any role therefore changes three files outside its folder, plus its SVG and the
generated icon catalog when it names an icon. "Adding a connection type" lists every step.

Each role has its own topic doc. [MEDIA_MANAGERS.md](MEDIA_MANAGERS.md) covers Sonarr, Radarr,
and Lidarr, [SUBTITLE_MANAGER_CONNECTIONS.md](SUBTITLE_MANAGER_CONNECTIONS.md) covers Bazarr,
[MEDIA_SERVERS.md](MEDIA_SERVERS.md) covers Plex, Jellyfin, and Emby, and
[METADATA_PROVIDERS.md](METADATA_PROVIDERS.md) covers TMDB and TheTVDB.
[METADATA_SOURCES.md](METADATA_SOURCES.md) covers how their data reaches a title.

## The module

Each adapter folder holds one class implementing `App\Connections\Registry\ConnectionModule`,
and it is the only class of the adapter that the composition root names.

```php
interface ConnectionModule
{
    /** @return list<ConnectionTypeDescriptor> one per connection type this adapter speaks, in dialog order */
    public static function descriptors(): array;

    /** @return list<class-string> the services that implement a connection port */
    public static function services(): array;
}
```

| Module | Types |
|---|---|
| `App\Connections\Servarr\ServarrModule` | `radarr`, `sonarr`, `lidarr` |
| `App\Connections\Bazarr\BazarrModule` | `bazarr` |
| `App\Connections\Tdarr\TdarrModule` | `tdarr` |
| `App\Connections\Unmanic\UnmanicModule` | `unmanic` |
| `App\Connections\FileFlows\FileFlowsModule` | `fileflows` |
| `App\Connections\Plex\PlexModule` | `plex` |
| `App\Connections\Jellyfin\JellyfinModule` | `jellyfin`, `emby` |
| `App\Connections\Tvdb\TvdbModule` | `thetvdb` |
| `App\Connections\Tmdb\TmdbModule` | `themoviedb` |

Both methods are static and read no configuration, filesystem, or request state, because the
catalog installs the descriptors before the container exists.

## The descriptor

`App\Connections\Registry\ConnectionTypeDescriptor` is a `final readonly` value with no service
in it, so static code, views, and SQL helpers may read it.

| Field | Required | What it decides |
|---|---|---|
| `type` | Yes | The `connections.type` string. Lowercase letters and digits, starting with a letter. `ConnectionTypes::RESERVED_TYPES` names the words it may not be: `reconcile`, `companions`, `mediainfo`, `unlisted`, and `merge`, the scan's fixed phases, `servarr`, `nfo`, and `mediainfo`, the metadata sources that are no connection type, and `all`, whose `force-populate-all` preset a media server's `force-populate-<type>` would share. |
| `role` | Yes | A `ConnectionRole` case: `MediaManager`, `SubtitleManager`, `MediaServer`, `Processing`, or `MetadataProvider`. The order of the cases is the order of the families in the connection dialog. |
| `label` | Yes | The product's name in its own casing, shown by the dialog, the scan checklist, and the column groups. |
| `defaultPort` | Yes | The vendor's port, from 1 to 65535. A stored connection and the dialog fall back to it. |
| `logo` | Yes, may be null | The mark's logo key, such as `plex`, whose files are in `web/assets/img/logos/`. Null shows the generic letter tile, in the metadata priority list too. |
| `scanRequestsDefault` | Yes, may be null | A `ScanRequests` case, or null when scanning is unsupported. Servarr declares `All`, media servers declare `Off`, and the processing types declare null. |
| `libraryKind` | No | The `MediaKind` case a media manager's library holds: `Movie`, `Series`, or `Music`. Null for the other roles. |
| `detailsSource` | No | Where a media manager's own details come from, as the key a title's stored metadata sources name it by. The detail band's Metadata line names it beside the manager, as [METADATA_SOURCES.md](METADATA_SOURCES.md#the-sources-a-titles-details-came-from) describes. Defaults to `null`. Sonarr declares `thetvdb`, Radarr `themoviedb`, and Lidarr `musicbrainz`. |
| `followsKinds` | No | The `MediaKind` cases of the media managers a subtitle manager follows, one connection of each, which the dialog offers a choice for and the connection keeps in its `follows` setting. Defaults to `[]`. Bazarr declares `Series` and `Movie`. [SUBTITLE_MANAGER_CONNECTIONS.md](SUBTITLE_MANAGER_CONNECTIONS.md#the-sonarr-and-the-radarr-a-connection-follows) has the rules. |
| `tagNoun` | No | The singular word the connection's app uses for a tag. Defaults to `tag`. |
| `rematchControl` | No | The name of a media server's own control that matches a series or a movie to its record again, which the Episode Matching area of Metadata Matches names where no episode order has the file at its own episode number. Defaults to `Identify`, as Jellyfin and Emby name it. Plex declares `Fix Match`. |
| `scanUnit` | No | The plural noun the scan counts this type's phase in. Defaults to `titles`. |
| `scanWeights` | No | A `ConnectionScanWeights` with the phase's share of the progress bar per scan shape and its measured costs, which size the bar of a scan that walks the files in time. Each weight defaults to `SettingsRegistry::SCAN_PHASE_DEFAULT_WEIGHT`. `heldAlbumMicroseconds` is a media manager's or media server's cost per held album, `owedReadMicroseconds` a media manager's cost per title its owed read pass reads in wave 2, which defaults to `ConnectionScanWeights::DEFAULT_OWED_READ_MICROSECONDS`, `titleMicroseconds` a metadata provider's cost per title it owes and fetches that is not a series, which defaults to `ConnectionScanWeights::DEFAULT_TITLE_MICROSECONDS`, `seriesTitleMicroseconds` its cost per series, which defaults to `ConnectionScanWeights::DEFAULT_SERIES_TITLE_MICROSECONDS`, and `forcedTitleMicroseconds` a media manager's cost per title of its kind in Scan & Update's forced pass, which defaults to `ConnectionScanWeights::DEFAULT_FORCED_TITLE_MICROSECONDS`. `recheckRequestsPerTitle` and `recheckRequestsPerSeries` are the requests a metadata provider sends for each title that is not a series and for each series when Deep Scan & Update asks it about every title, which the rate limiter's requests a second turn into time. A title the provider holds and does not owe costs `MetadataProviderStep::HELD_TITLE_COST_MICROSECONDS`. A Lidarr connection that measured its own pace on an earlier pass prices its new albums and its owed reads at that pace rather than at these costs, as [LIBRARY_SCAN_CONTRACT.md](LIBRARY_SCAN_CONTRACT.md) says. |
| `tableAlias` | No | A media server's SQL alias stem in the media table. Defaults to the type. |
| `apiKeyUse` | No | An `ApiKeyUse` case. `Required` makes a connection without a key unusable, `Optional` keeps it usable and still offers the field, and `None` hides the dialog's key field. Defaults to `Required`. Tdarr declares `Optional` and Unmanic `None`. |
| `headerTag` | No | The media table's short header tag. Defaults to `null`, which uses the label. |
| `metadataDescription` | No | A media server's line under its metadata priority row. Defaults to `null`, which names the fields every media server fills. |
| `remoteIdLabel` | No | The detail panel's label for a media server's item handle. Defaults to `Item ID`. |
| `internalGuidSchemes` | No | A `list<string>` of GUID schemes for internal media server handles the detail panel hides. Defaults to `[]`. Schemes match case-insensitively at the start, followed by `://`. |
| `writesCast` | No | Whether a media server's sync writes a title's cast into `media_title_people`. The merge then deletes that cast from a title whose items of the server all matched another work. Defaults to `false`. Plex, Jellyfin, and Emby declare it. |
| `incrementalWalk` | No | Whether a media server's walk resumes from an incremental baseline. Its Get Latest preset then raises `ScanGates::fullMediaServerWalk`, and the browser confirms the action first. Defaults to `false`. Jellyfin and Emby declare it. |
| `updateDescription` | No | The description of a media server's Get Latest task. Defaults to `null`, which says the server's data is refreshed and names the work the task leaves out, the other media servers among it. |
| `syncOptions` | No | A `list<MediaServerSyncOption>` of the options a media server's Get Latest from All Libraries task offers before its time limit, each the `MediaServerSyncRequest` field its adapter reads. Defaults to `[]`. Plex declares its file checks and episode details. |
| `versionRefreshes` | No | A `list<ServiceVersionRefresh>` of the refreshes a connection owes once its service reaches a version whose data the app reads. Defaults to `[]`. Sonarr declares Sonarr 5. [HEALTH.md "Owed refreshes"](HEALTH.md#owed-refreshes) has the rules. |
| `fixedBaseUrl` | No | The https base URL of a service on the internet, without a query or a trailing slash. It takes the place of the address, port, and path mapping: the connection keeps no address, the dialog hides those fields, and the connection is usable with its key alone. A metadata provider must declare one. Its host must be in `TlsVerificationPolicy::ALWAYS_VERIFIED_DOMAINS`, so Certificate Validation never turns its check off. Defaults to `null`. |
| `attributionLogo` | No | The key of the logo in `web/assets/img/logos` that a metadata provider's terms require in its credit, which `ProviderCredit` draws as the square mark every other place shows. Defaults to `null`, which credits the provider by name. TMDB declares `tmdb`. |
| `titlePages` | No | A metadata provider's page for a title on its site, per title kind, as a URL with `{id}` where the provider ID goes. The detail panel links each provider source to it. Defaults to `[]`, which links nowhere. TMDB declares its movie and tv pages, and TheTVDB its `/dereferrer/movie/{id}` and `/dereferrer/series/{id}` addresses, which redirect to the title page by ID. |
| `editPages` | No | A metadata provider's pages for editing a title, per title kind and then per section, with `{id}` or `{slug}`. The sections are the `ProviderEditPage` values: `main`, `names`, `facts`, `episode_groups`, `ids`, `ratings`, and `seasons`, and a section a provider leaves out falls back to `main`. Metadata Matches' Fix opens `main`, the table after Confirm opens the section of each row, and Compare Providers opens `ids`. No link is drawn when a token the page names is empty. Defaults to `[]`. TMDB declares `/movie/{id}/edit` and `/tv/{id}/edit` with an `active_nav_item` per section, and TheTVDB `/movies/{slug}/edit` with `/movies/{slug}/translations` for names, and `/series/{id}/edit` with `/series/{id}/translate` for names and `/dereferrer/series/{id}#seasons-official` for seasons. |
| `searchPages` | No | A metadata provider's search page, per title kind, as a URL with `{query}` where the title's name goes, encoded. Compare: Only on TVDB and Compare: Only on TMDB open it from Search TMDB or Search TheTVDB. Defaults to `[]`, which draws no button. TMDB declares `/search/movie` and `/search/tv`, and TheTVDB `/search` with the record type. |
| `addPages` | No | A metadata provider's page for adding a title, per title kind. Compare: Only on TVDB and Compare: Only on TMDB open it from Add to TMDB or Add to TheTVDB. Defaults to `[]`. TMDB declares its sign-in page with `redirect` set to `/movie/new` or `/tv/new`, because its pages for adding show nothing to a visitor who is signed out, and TheTVDB `/movies/create` and `/series/create`. |
| `seasonsPage` | No | A metadata provider's page about a series' seasons, with `{id}`. Compare Providers' Compare: Different Seasons opens it. Defaults to `null`. TMDB declares the series' edit page on its episode groups section, and TheTVDB `/dereferrer/series/{id}#seasons-official`. |
| `slugSeasonsPage` | No | A metadata provider's series page opened on its seasons, with `{slug}`. Compare: Different Seasons opens it in place of `seasonsPage` when the series' slug is kept. Defaults to `null`. TheTVDB declares `/series/{slug}#seasons`, which loads at once, where its page of every season in one order loads slowly. |
| `attributionUrl` | No | The page a metadata provider's terms require a direct link to wherever its data shows. The detail band's Metadata line then links the provider's name to that page on a title that has no page of its own there. Defaults to `null`. TheTVDB declares `https://thetvdb.com`. |
| `attributionName` | No | The name a metadata provider's credit gives, when its terms ask for a name other than the `label` every other text uses. Defaults to `null`, which credits the provider by its label. TheTVDB's label is TVDB, and it declares `TheTVDB`, because its terms give "Metadata provided by TheTVDB." as the credit. |

A metadata provider sends the key stored on its connection, else the project key the build
carries in `ProviderProjectKeys`. A released build stamps that key, so TMDB and TheTVDB declare
`ApiKeyUse::Optional` there. A checkout and a package built without the keys carry none, so they
declare `ApiKeyUse::Required` and the dialog asks for the user's own key. [PACKAGING.md "The provider
keys"](PACKAGING.md#the-provider-keys) covers the stamping.
| `scopeCosts` | No | A `ConnectionScopeCosts` with a media server's measured cost of fetching one item by ID and of walking one file, which a scoped pass weighs before fetching, and the walk cost a plain scan's bar spends on a library an earlier scan left unsettled. Defaults to the slowest measured fetch, the cheapest measured walk, and the slowest measured scan walk. [LIBRARY_SCAN_CONTRACT.md](LIBRARY_SCAN_CONTRACT.md#a-scoped-pass-fetches-known-titles-by-id-unless-a-walk-costs-less) has the measurements. |
| `updateTaskKey` | No | The task key of a media server's Get Latest task, minted once like any task key. Defaults to `null`. Each shipped media server declares one. |
| `syncTaskKey` | No | The task key of a media server's Get Latest from All Libraries task, minted once like any task key. Defaults to `null`. Each shipped media server declares one. |
| `updateTaskIcon` | No | The Font Awesome glyph of a media server's or a metadata provider's Get Latest task. Defaults to `null`, which draws `fa-photo-film` for a media server and `fa-database` for a provider. A shipped type names a glyph no other task uses, as STYLE_GUIDELINES.md "Task icons" asks, and `TaskIconRuleTest` fails on one that another task has. |
| `syncTaskIcon` | No | The Font Awesome glyph of a media server's Get Latest from All Libraries task. Defaults to `null`, which draws `fa-photo-film`. A shipped type names a glyph no other task uses, as STYLE_GUIDELINES.md "Task icons" asks, and `TaskIconRuleTest` fails on one that another task has. |
| `autoTagRulesOnWrite` | No | Whether the app's own tag editor applies its auto tagging rules before it answers. Defaults to `true`. Lidarr declares `false`, so the tag editor warns that its rules apply at the next artist refresh. |
| `changes` | No | A `list<ConnectionChange>`, the connection's permissions: what Tabularr can change in the service when one is on, such as Allow Writing Watch History. The dialog draws a switch for each under a heading such as Plex Permissions, off at first. Defaults to `[]`. Plex, Jellyfin, and Emby declare Allow Writing Watch History, and Plex Allow Setting Episode Orders, Allow Changing Library Agents, and Allow Locking Metadata. A task that makes a change only one type offers declares it in `connectionChange`, and only a connection of that type serves the task. |
| `textNeedsOwnKey` | No | Whether a metadata provider's text is handed to another program, as the Tabularr Metadata Provider hands Plex what the app shows of shows and movies, only when the connection's own key fetched it. Where such a provider wins a field without that key, the field goes only as the identical value of a source that may be handed on, and otherwise it is left out. Defaults to `false`. TheTVDB declares `true`. [METADATA_PROVIDERS.md "What it answers"](METADATA_PROVIDERS.md#what-it-answers) has the rule. |
| `stillsHandedOn` | No | Whether a metadata provider's episode stills are handed to another program at their public address on the provider's image host, as the Tabularr Metadata Provider hands them to Plex. Defaults to `false`. TMDB declares `true`, and TheTVDB does not, so TheTVDB's stills never leave the app. |
| `fieldsNotGiven` | No | The canonical title fields a source never gives, such as `collection`. Their orders and the merge leave the source out. Defaults to none. TheTVDB, Jellyfin, and Emby declare `collection`. |
| `providerFieldsNotGiven` | No | The fields of a metadata provider's own groups, keyed by grain, `title`, `volume`, or `entry`, that its provider never answers, so the column, filter, and style builders and Bulk Rename leave them out of that provider's groups. Defaults to `[]`. TMDB declares TheTVDB's air days, air time, episode order, slug, EIDR ID, US box office, and special placement, and TheTVDB declares TMDB's vote counts, ratings, production state, series type, homepage, and collection. [METADATA_PROVIDERS.md "Facts kept for the media table"](METADATA_PROVIDERS.md#facts-kept-for-the-media-table) lists them. |
| `detailFieldsNotGiven` | No | The columns of a metadata provider's Details group the provider never fills, named as `MetadataProviderDetailFields` names them, which the group leaves out. Defaults to none. TMDB declares the trailers, the awards, what a movie is based on, the official site, the YouTube, Reddit, and TikTok pages, and the showrunners, executive producers, and hosts. |
| `collectionsAreLists` | No | Whether a media server's collections are often lists a person or a tool made, which Collection under Field Order says while they are used. Defaults to `false`. Plex declares `true`. |
| `changedFileCategories` | No | The `FileTypeService` categories whose new or changed files make a scan ask the service about a title again. Defaults to `null`, every category. The media managers name video and audio, Plex subtitles too, and Jellyfin and Emby also text and images. See [LIBRARY_SCAN_CONTRACT.md "Which files make a title changed for a source"](LIBRARY_SCAN_CONTRACT.md#which-files-make-a-title-changed-for-a-source). |
| `shortName` | No | The name the type's scan lane goes by in the rows of a scan's task window and in the memory panel's Scan lane rows, which `laneName()` returns. Defaults to `null`, which uses `label`. TheTVDB declares `TVDB`, the short name beside TMDB, and every credit keeps the full name its terms ask for. |
| `readsAlbumNfo` | No | Whether a media server reads an album's `album.nfo` in a library that reads NFO files, so its album row can repeat one Tabularr wrote. Defaults to `false`. Jellyfin declares `true`, and Emby and Plex read none. |
| `apiKeyLocation` | No | An `ApiKeyLocation` naming where the service shows its API key, as steps such as `Settings → General → Security → API Key`, and that page. A page starting with `/` sits on the service, and the dialog links to it at the address entered. An https page is the provider's own site. Defaults to `null`, which shows no hint. Sonarr, Radarr, Lidarr, Bazarr, Plex, Jellyfin, Emby, FileFlows, TMDB, and TheTVDB declare one. |
| `titleQuestionAnswers` | No | Where the app answers each `TitleQuestion`, such as where names come from and how episodes are numbered, keyed by the question's value. Each answer is whole sentences that name the app and use the app's own names for its settings. Setup's Connections step shows them beside Tabularr's own answers, and `MatchingSettingsTest` holds the guide to the same words. A type that answers one question answers all of them. Defaults to none, which leaves the type out of the comparison. Plex, Jellyfin, Emby, Sonarr, and Radarr declare them. |

## Scan requests

Nothing goes out to a connection unless the user chose it. Every request that tells Sonarr,
Radarr, Lidarr, Plex, Jellyfin, or Emby about a change traces to a checkbox on the action that
sent it, or to a connection setting whose label says it sends requests. Scan Requests is that
setting. A request is best effort: it runs after the file and database work is done, a failure
is logged and never fails or retries the action, and a dry run sends nothing.

Media server connections store `scan_requests` as `off`, `app`, or `all`. Off is the default
and is left out of the connection's settings. This app's changes permits requests after file operations
and task output. All changes also permits a scan's changed-title ledger, subject to its
25-folder storm cap, which each server counts over the folders of every connection to it, and a
server is known by the ID it answered with, so two addresses of one server share the cap.
Destination folders receive Created and move-source folders receive Deleted, which Plex turns
into no request in a library its files stayed in. Both count toward the cap. A folder whose only
changed files, or only files that moved out of it, are NFO files or images takes no room under it. Jellyfin and Emby give such folders a
cap of their own, and Plex is never asked about them, because a Plex scan reads neither.
Explicit rescan actions bypass the choice. This app's
changes and All Changes also permit the one Modified request a follow-up read sends for a
title the server holds while listing none of its changed files, and the one a later read sends
for a title the server does not hold at all where a scan would have asked about it, which
[LIBRARY_SCAN_CONTRACT.md](LIBRARY_SCAN_CONTRACT.md) describes.

Every media server connection gets follow-up reads. Finish Media Server Reads reads a changed
title again three times, 1, 5, and 15 minutes after the scan, as
`SettingsRegistry::MEDIASERVER_OWED_READ_DELAYS_SECONDS` sets, and after that Get Recent Changes
from Managers and Servers reads the file once the server's change feed names it, and so does each
of the library's next two scans. The dialog has no control for them, and a
media server's Scan Requests help says what they do. A server neither asked to scan nor watching its folders skips the timed reads, and its row
waits on the library's next scan from the start. Unknown folder monitoring permits a timed row.

Media manager connections use the same choices and default to All Changes. This app's
changes permits rescans after moves, renames, deletes, and task output, folder-path sync, and
trash unmonitoring. All changes also permits `UnlistedFileRescans` when a scan finds a changed
file the manager does not list. Explicit [Ask Connections to Rescan](../site/content/manual/connection-tasks/ask-connections-to-rescan.md) tasks bypass this choice.
The `ask_connections_to_rescan` engine baseline is true and has no tier 2 mapping. Eligible
dialog boxes start checked and accept an uncheck for one action. Rename and restore keep
their own run and preference controls.

`ConnectionTypeCatalog::supportsScanRequests()` follows the descriptor's non-null scan default.
The connection dialog uses that catalog to offer the select. Saving omits the type's default
and retains other choices, including a media manager's explicit Off.

Connection properties record `watches_folders` as `yes`, `some`, `no`, or `unknown`.
Test Connection and sync library listings refresh it through `ConnectionRepository::mergeProperties()`.
Jellyfin and Emby count only libraries overlapping app paths assigned to the connection.
Plex reads its filesystem monitoring preference. A failed discovery stores unknown.
The dialog and card warn about unmonitored folders unless Scan Requests is All Changes.
Page loads make no monitoring request.

A Jellyfin or Emby connection also records `mediaserver.folder_read_wait`, the seconds its server
waits after a library scan request before it reads, which the connection monitor reads from the
server no more than once an hour, and which MEDIA_SERVERS.md "Library scans and metadata refreshes"
describes with what waits on it.

Test Connection waits at most `SettingsRegistry::CONNECTION_TEST_TIMEOUT_SECONDS`, 20 seconds,
for each request it sends, connecting included, because a person and a web worker wait on it,
while the requests of scans and tasks keep `SettingsRegistry::HTTP_TIMEOUT_SECONDS`. A test that
runs out of time says whether the service accepted the connection, which every `HttpClient`
response reports as `connected`: a service that accepted it and never answered is another program
at that port or a stuck one, and one that never accepted it is a wrong address or a stopped
program. The read of a Bazarr's own settings after a passing test keeps the default limit.

`ConnectionFailure` is the one place that says why a connection did not answer. It reads the kind
from the response, the cURL error number before an answer and the HTTP status after one, and words
it as a sentence that names the connection and its address. The Test button, the connection
monitor's outage reason on the Connections settings page, and the tasks all use it, and a client
that knows the kind carries it on its failure `Result` with `withFailureReason()`.
`refusesTheRequest()` says whether an answer refused the request itself, a 4xx status other than
408, 425, and 429, which a second request meets again, so a media server listing page the server
refused fails as an invalid argument and is not asked again, while a timeout, a 5xx, and those
three are asked again after the wait docs/MEDIA_SERVERS.md gives.
`ConnectionsNotRead` collects the connections a run could not read and words the one sentence that
leads the run's message, and `ConnectionReach` asks the connection monitor which connections it
holds unavailable, so a run sends those no request and says since when and why. The monitor holds
a connection unavailable after two failed checks in a row, whether it answered before or has never
answered since it was added or its address or key changed, because a task would otherwise wait for
the time limit of a connection that cannot answer on every run. Only a connection that answered
before writes a Lost event, and its next answer a Restored one, because the events describe changes
Tabularr saw, and one that never answered is held quietly from its first failed check.

A task that reads a connection carries `#[ReadsConnections]`, with `through:` naming the service that
holds the run's `ConnectionsNotRead` when the task hands the reading to it. `TasksThatReadConnectionsTest`
fails for a marked task that does not go through `ConnectionsNotRead`, for a task that does and is
not marked, and for a task whose constructor reaches a connection's client and is neither marked nor
listed there as reading no connection, with why.

A task whose reading happens in services far below it, or in other processes, holds a
`ConnectionRunWatch` for the run instead. The run opens it with `begin()` and closes it with
`end()`, and while it is open every Sonarr, Radarr, and Lidarr client tells it about a request that
did not answer or whose key was refused, through `ServarrFetchFailureTracker`, the media server and
metadata provider passes name each connection they left out or could not read, and `mayAsk()`
answers false for a connection that failed earlier in the run or that the monitor holds, so the
file tasks, the rescan asks, and the scan's media manager pass do not wait on it file by file.
`mayAsk()` answers true again once the monitor has seen the connection answer after the run found
it down, which `ConnectionHealthLedger::answeredSince()` reads at most every 30 seconds for each
such connection, so a run of many hours that met a short outage tells the service about the files
after it. A caller passes the title folder it asks about, and the closing line names the titles the
run did not ask a connection that answered again about, as "Lab Sonarr did not answer for part of
the run, so the run did not ask it about Alpha (2020), and asked it about the rest once it answered
again."

A connection that answers with an error of its own, such as HTTP 500, or with something Tabularr
cannot read, is asked on, because the error can be about one title, and the file's own line says what
failed. A run in which a connection answered no request without such an error names it at the end
as well, with why, and ends Completed with errors. One good answer is enough for the run to end as if
there were none. `ConnectionRunAnswers` tells the watch of each answer. It hears every request from the
app's one `HttpClient`, through `HttpAnswerListener`, so a new request to a media manager or a media
server needs nothing for it. What each answer means:

| Answer | What the watch learns |
|---|---|
| A success whose body is JSON, an image, or Plex's XML, or that is empty where the request changes or starts something | The connection answered well |
| A success with any other body, such as a sign-in page | An error: the answer could not be read |
| HTTP 500 and above, 408, 425, and 429, and a redirect that was not followed | An error of the service |
| HTTP 404 to a request that names no title, file, library, or account, such as the list of all series | An error, because nothing at the address knows the request, which a wrong address or URL base gives |
| HTTP 404 to a request that names one, and any other refusal of a request | Nothing, because a service that works answers so about one title |
| HTTP 401 and 403, and no answer | Nothing here, because the watch has those from the client |
| Any answer of a status check: `/system/status`, `/identity`, `/System/Info`, `/System/Info/Public`, or a ping | Nothing, because a service can answer it while it answers nothing else |

Such a run is no outage the connection monitor finds, so it waits for none and Settings → Status counts
it as a failed task. A task that names connections in a sentence of its own, as Lock Metadata does,
hands their config keys over in `connectionsNotReadKeys()`, and the watch leaves them out.

Get Recent Changes from Managers and Servers opens the watch over its own `ConnectionsNotRead`, so its reads of
the changed and owed titles skip a media manager the run left out or could not read. A library scan's
lanes run in processes of their own, so each lane opens a watch of its own and writes
`ConnectionRunWatch::toArray()` in its closing summary, and the scan's `LaneSupervisor` takes it into
the scan's watch with `absorb()`. A connection that gave one lane only errors and answered another
well is one that answered, so the scan decides it at its end from all of them. The run then leads its message with `sentences()`, and the marker's
`one:` and `many:` say what the run did about the connections it names, such as "nothing was read
from it".

A failed request writes one line, which becomes one row on the Events page. The client passes
`log_failure => false` to `HttpClient`, so the transfer logs nothing of its own, and words the line
with `ConnectionFailure::lineFor()`, or `requestLine()` when it knows the kind already: the
sentence above, then the method, the address, and the transfer library's words, with the address
and every credential redacted. TMDB and TVDB write one warning for each pass of requests instead,
which `MetadataProviderPass` words. A client whose failure a person reads, such as plex.tv's list
of a server's users, Plex's metadata service, Plex's clock, and a sign-in a dialog waits on, returns
`ConnectionFailure::resultFor()`: the sentence alone as the message, so no request address reaches
the page or the task message, and the request as its cause, which the log folds into the same row.
The artwork and cast photo reads return no Result, so they write the line themselves with
`ConnectionFailure::logFor()`, which leaves out a 404, an image the server does not have. The cover
read writes it once when no address it tried answered, and the media manager webhook setup and the
Plex metadata provider setup write it for each request that failed. The Test button's requests and
the probes that read no answer as an answer, `interactiveGet()` and a dialog's root folder reads,
write no line of the transfer's own either, because their caller words the outcome on the page. The
scan's read of the media managers' root folders is shown on no page, so `rootsForEach()` with
`logFailures` writes the line for each one that failed.

## What the app may change

`ConnectionChange` names each change a task makes in a connected service only when the connection
permits it. The permitted ones are `allowed_changes` in the connection's settings, a list of the enum's
values, which is left out while it is empty. `Connection::allows()` answers, and a task asks it when it starts and
not when it is queued.

A settings file and a backup never grant one. `ConnectionChange::keptBy()` is the rule of both: an import or
a restore keeps what the connection has here, and a connection it adds, or moves to another address, permits
nothing. A restore names each connection whose boxes the backup had on and it leaves off. The dialog posts a field per change, and one the form leaves out keeps what is
stored, so a page that does not draw the boxes takes nothing away.

Setup's Connections step sets Scan Requests and each permission for every connection at once,
through `SetupConnectionDefaults` and the same `LibrariesAndConnectionsSave::saveConnections()` the
dialog saves through. It changes only the connections whose type offers the choice. Where the
connections differ, the step names them under "Differs by connection" and posts a blank value,
which keeps each connection's own until the person touches the choice. The form posts only the
choices that changed on the step, so an edit made in a connection's dialog in another tab while
the step is open stays. Under Scan Requests, the checked choice shows
`FolderWatchStatus::namedWarning()` for each media server that does not watch its folders, the
dialog's own warning with the server named. The description of Scan Requests and every folder
watching warning give one example of a change from outside Tabularr, from
`ScanRequests::importExample()`: a file that a connected media manager imports, naming each one
connected, or a file the person copies in when none is, so no text names an app the person did not
connect. The connection dialog reads its warnings from `partials/settings/connections/scan-example.php`,
which the Connections page's table and Setup's list of apps carry, so a save that draws either
again also brings the warnings up to date with the connections.

## The catalog

`App\Connections\Registry\ConnectionTypes` holds the descriptors and the module names, and
`ConnectionRole::types()`, `forType()` and `allTypes()` read it.

- `Bootstrap::buildContainer()` installs `ConnectionsDefinitions::MODULES` on its first line, and
  `tests/bootstrap.php` does the same. A script that boots no container calls `install()` itself,
  as `tools/generate-service-icon-catalog-js.php` does.
- `install()` throws `LogicException` for a class that is not a module, a malformed or reserved
  type, a type two modules declare, a port outside 1 to 65535, and a media server alias that is malformed or
  another media server's.
- A read before the install throws, because an empty catalog would refuse every stored
  connection as unknown.
- `modules()` returns the installed module names. The DI providers collect each port's services
  from it, so a test that installs a fake module beside `MODULES` reaches the fake through the
  production wiring.
- The descriptors come from code and are the same on every boot, so the static state carries
  nothing between FrankenPHP worker requests.
- `MetadataSource::cases()` is `servarr`, `nfo`, one source per media server type in catalog order,
  then `mediainfo`. `MetadataSourcePrecedence` inserts a source a stored list omits after the
  last listed source the shipped order ranks ahead of it, so a new media server follows the
  listed media servers.
- `MediaServerTypes::forBrowser()` renders the media server types once, on
  `window.mediaUiBootstrap.mediaServers`, and `app/service-icons` reads them for the browser's
  media server menu rows.

`MediaColumnReferenceCatalog`, `MediaTableMetadata`, `LibraryVocabulary`, and `MetadataMergeService`
memoize folds of the catalog for the process. A test that installs another catalog resets their `…Memo`
properties before and after, as `ConnectionTypeExtensibilityTest` does.

Migration steps never read the catalog. A step keeps the type literals it was written with,
because it describes the schema at its own version.

## The ports

A port lives in the namespace of the layer that calls it. The adapter implements it and lists
the class in its module's `services()`.

| Role | Port | Namespace | Registry | Called by | Required |
|---|---|---|---|---|---|
| Every type | `ConnectionTester` | `App\Connections\Registry` | `ConnectionTesterRegistry` | `ConnectionProbe`, for the Test button and `ConnectionMonitoringDuty`, which hands the `ConnectionTestPass` version to `ServiceVersionObserver` | Yes |
| Every type | `ConnectionRootFolders` | `App\Connections\Registry` | `ConnectionRootFoldersRegistry` | `ConnectionRootFolderProbe`, for path mapping's Detect, the Libraries folder check, and the libraries Setup suggests, which read each named library through the port's `libraries()`, and `MediaServerOwedReads` | No |
| Every type | `ConnectionWebIdentity` | `App\Connections\Registry` | `ConnectionWebIdentityRegistry` | `WebUrlIdentityProbe` | No |
| Every type | `ConnectionDetector` | `App\Connections\Registry\Detection` | `ConnectionDetectorRegistry` | `ConnectionDetection`, for the dialog's finder and Setup's discovery. A `ConnectionFollowUpDetector` also names where a find leads, which a second round asks, and a server a connection already holds leads there too, although it is not listed, so the server beside a connected one stays found | No |
| Every type | `ConnectionSignIn` | `App\Connections\Registry\SignIn` | `ConnectionSignInRegistry` | `ConnectionAutofillController`, for the dialog's sign-in button | No |
| Every type | `ConnectionPasswordSignIn` | `App\Connections\Registry\SignIn` | `ConnectionPasswordSignInRegistry` | `ConnectionAutofillController`, for the username and password in the dialog and in Setup's rows | No |
| Media server | `ConnectionLibraryFileCounts` | `App\Connections\Registry` | `ConnectionLibraryFileCountsRegistry` | `UnscannedFileCounter`, for Setup's First Scan estimate and the size of a sliced scan's walk | No |
| Media server | `MediaServerSyncAdapter` | `App\MediaServer\Sync` | `MediaServerAdapters` | `MediaServerSync`, which the scan, the lanes, and the sync tasks call | Yes |
| Media server | `MediaServerNotifyClient` | `App\MediaServer\Notify` | `MediaServerNotifyClients` | `MediaServerNotifier` | Yes |
| Media server | `MediaServerIdentityRefresh` | `App\MediaServer` | `MediaServerIdentityRefreshes`, a composite | `LibrariesAndConnectionsSave::saveConnections()` | No |
| Media server | `MediaServerDeepLink` | `App\MediaServer` | `MediaServerDeepLinks` | `MediaRowEnricher::buildMediaServerLink()` | No |
| Media server | `MediaServerArtworkSource` | `App\MediaServer` | `MediaServerArtworkSources` | `MediaArtworkController`, the artwork proxy | No |
| Media server | `MediaServerCastPhotoSource` | `App\MediaServer` | `MediaServerCastPhotoSources` | `PersonPhotoController` | No |
| Media server | `MediaServerWatchHistory` | `App\MediaServer\WatchHistory` | `MediaServerWatchHistories` | `WatchHistorySaver`, `WatchHistoryRestorer`, and `WatchHistoryController`, see [MEDIA_SERVERS.md "Watch history"](MEDIA_SERVERS.md#watch-history) | No |
| Media server | `MediaServerShowOrders` | `App\MediaServer\EpisodeOrders` | `MediaServerShowOrdersRegistry` | `OrderServerFactory`, see [MEDIA_SERVERS.md "Episode orders"](MEDIA_SERVERS.md#episode-orders) | No |
| Media server | `MediaServerProviderSetup` | `App\MediaServer\ProviderSetup` | `MediaServerProviderSetups` | `PlexProviderServers` and `PlexProviderSettingsController`, see [METADATA_PROVIDERS.md "The Tabularr Metadata Provider"](METADATA_PROVIDERS.md#the-tabularr-metadata-provider) | No |
| Media server | `MediaServerMetadataLocks` | `App\MediaServer\MetadataLocks` | `MediaServerMetadataLocksRegistry` | `LockServers`, see [MEDIA_SERVERS.md "Metadata locks"](MEDIA_SERVERS.md#metadata-locks) | No |
| Media server | `PlexmatchReader` | `App\MediaServer\Plexmatch` | `PlexmatchReaders` | `PlexmatchPlaces` and `PlexmatchRun`, see [MEDIA_SERVERS.md "The .plexmatch files"](MEDIA_SERVERS.md#the-plexmatch-files) | No |
| Media server | `MediaServerNfoReader` | `App\MediaServer\NfoReads` | `MediaServerNfoReaders` | `NfoReadDuty`, see [NFO_FILES.md "Media servers read the files"](NFO_FILES.md#media-servers-read-the-files) | No |
| Media manager | `MediaManagerScanSync` | `App\MediaManager` | `MediaManagerScanSyncs` | `ScanEnrichmentRunner`, `EnrichmentLaneRunner`, `MediaManagerQuickSyncRunner` | Yes |
| Media manager | `MediaManagerPathContexts` | `App\MediaManager` | `MediaManagerPathContextChain`, a composite | `MediaManagerUpdateOptionsResolver` | Yes |
| Media manager | `MediaManagerChangeSink` | `App\MediaManager` | `MediaManagerChangeSinks`, a composite | `LibraryChangeBroadcaster` | Yes |
| Media manager | `MediaManagerWebhookReader` | `App\MediaManager` | `MediaManagerWebhookReaders` | `TriggerHookController` and Settings, Security | No |
| Media manager | `MediaManagerWebhookSetup` | `App\MediaManager` | `MediaManagerWebhookSetups` | `SetupTriggers`, for Setup's Automation step, which tests the app's webhook and adds it | No |
| Media manager | `MediaManagerDeepLink` | `App\MediaManager` | `MediaManagerDeepLinks` | `MediaRowEnricher::buildMediaManagerLink()` | No |
| Media manager | `MediaManagerArtworkSource` | `App\MediaManager` | `MediaManagerArtworkSources` | `MediaArtworkController`, the artwork route | No |
| Media manager | `MediaManagerTitleRescan` | `App\MediaManager` | `MediaManagerTitleRescans` | `MediaManagerTitles` for [Ask Connections to Rescan](../site/content/manual/connection-tasks/ask-connections-to-rescan.md) and the rename tasks, `UnlistedFileRescans` | No |
| Media manager | `MediaManagerTitleListing` | `App\MediaManager` | `MediaManagerTitleListings` | `MovedTitleClaims`, which the library scan runs before a slice's files resolve their titles, and Rename Files to Episode Order, which asks `holdsTitle()` before it renames a series | No |
| Media manager | `MediaManagerLibraryRescan` | `App\MediaManager` | `MediaManagerLibraryRescans` | `ConnectionsController`, the library rescan of the connections table | No |
| Media manager | `MediaManagerFileRenamer` | `App\MediaManager` | `MediaManagerFileRenamers` | The rename tasks, `MediaManagerRenameLauncher` | No |
| Media manager | `MediaManagerFolderRenamer` | `App\MediaManager` | `MediaManagerFolderRenamers` | [Rename Title Folders to Match Media Manager](../site/content/manual/rename-tasks/rename-title-folders-to-match-media-manager.md) and Shorten the Title Folder of [Shorten Long Paths for Windows](../site/content/manual/rename-tasks/shorten-long-paths-for-windows.md) | No |
| Media manager | `MediaManagerSeriesTypeSource` | `App\MediaManager` | `MediaManagerSeriesTypeSources` | `SeriesTypes`, for [Rename from Template](../site/content/manual/rename-tasks/rename-from-template.md) and the maintenance run, see [MEDIA_MANAGERS.md "The series type"](MEDIA_MANAGERS.md#the-series-type) | No |
| Media manager | `MediaManagerSeasonFolderSource` | `App\MediaManager` | `MediaManagerSeasonFolderSources` | [Move Episodes into Season Folders](../site/content/manual/manage-tasks/move-episodes-into-season-folders.md), which asks Sonarr's Use Season Folders of a series before it moves an episode | No |
| Media manager | `PlexmatchConsumer` | `App\MediaManager` | `PlexmatchConsumers` | `PlexmatchWarnings`, for [Write .plexmatch Files](../site/content/manual/metadata-tasks/write-plexmatch-files.md) | No |
| Media manager, media server | `NfoOtherWriter` | `App\Nfo\OtherWriters` | `NfoOtherWriters` | `NfoOtherWriterStatus`, see [NFO_FILES.md "Two writers"](NFO_FILES.md#two-writers) | No |
| Media manager | `MediaManagerTitleRemover` | `App\MediaManager` | `MediaManagerTitleRemovers` | [Delete Title](../site/content/manual/manage-tasks/delete-title.md) | No |
| Media manager | `MediaManagerTitleAdder` | `App\MediaManager` | `MediaManagerTitleAdders` | [Add Titles Back to Media Manager](../site/content/manual/connection-tasks/add-titles-back-to-media-manager.md) | No |
| Media manager | `MediaManagerTitleEditor` | `App\MediaManager` | `MediaManagerTitleEditors` | Edit Title in the detail panel, see [MEDIA_MANAGER_TITLE_EDIT.md](MEDIA_MANAGER_TITLE_EDIT.md) | No |
| Media manager | `MediaManagerTrashUnmonitor` | `App\MediaManager` | `MediaManagerTrashUnmonitors` | `TrashUnmonitorCoordinator`, for [Move to Trash](../site/content/manual/manage-tasks/move-to-trash.md) and a restore | No |
| Media manager | `MediaManagerTitleTagger` | `App\MediaManager` | `MediaManagerTitleTaggers` | [Add Release Group Tags](../site/content/manual/connection-tasks/add-release-group-tags.md) | No |
| Media manager | `MediaManagerReleaseProfileEditor` | `App\MediaManager` | `MediaManagerReleaseProfileEditors` | [Add Locking Tags](../site/content/manual/connection-tasks/add-locking-tags.md), see [MEDIA_MANAGERS.md "Release profiles and locks"](MEDIA_MANAGERS.md#release-profiles-and-locks) | No |
| Media manager | `MediaManagerFileLanguageEditor` | `App\MediaManager` | `MediaManagerFileLanguageEditors` | [Set Audio Languages in Media Manager](../site/content/manual/connection-tasks/set-audio-languages-in-media-manager.md) | No |
| Media manager | `MediaManagerFileReader` | `App\MediaManager` | `MediaManagerFileReaders` | [Find Untracked Episode Files](../site/content/manual/find-tasks/find-untracked-episode-files.md), [Find Upgradable Format Score](../site/content/manual/find-tasks/find-upgradable-format-score.md), [Show Custom Format Score](../site/content/manual/find-tasks/show-custom-format-score.md) | No |
| Media manager | `MediaManagerFilenameLayoutSource` | `App\MediaManager` | `MediaManagerFilenameLayoutSources` | The maintenance task, `ConnectionsController` on a save, `VersionTagSettingsController` for Pull | No |
| Media manager | `MediaManagerReleaseEditor` | `App\MediaManager` | `MediaManagerReleaseEditors` | `MediaManagerReleases`, which `ReleaseEditService` calls for Release Info | No |
| Media manager | `MediaManagerVersionTagFormatPusher` | `App\MediaManager` | `MediaManagerVersionTagFormatPushers` | `VersionTagSettingsController`, which pushes through every service | No |
| Subtitle manager | `SubtitleDownloadHistory` | `App\MediaProcessing\Subtitles\Downloads` | `SubtitleDownloadHistories` | `SubtitleDownloadReader`, which `SubtitleDownloadDuty` and the New Subtitles page run | No |
| Subtitle manager | `SubtitleManagerFollows` | `App\MediaProcessing\Subtitles\Downloads` | `SubtitleManagerFollowsRegistry` | `SubtitleDownloadReader`, and `ConnectionsController` for a passing Test | No |
| Subtitle manager | `SubtitleManagerWebhookSetup` | `App\MediaProcessing\Subtitles\Downloads` | `SubtitleManagerWebhookSetups` | `SetupTriggers`, for Setup's Automation step, and `SubtitleManagerTriggerWebhook`, for Set in Bazarr on Settings → Triggers | No |
| Subtitle manager | `SubtitleRejection` | `App\MediaProcessing\Subtitles\Downloads` | `SubtitleRejections` | `SubtitleManagerRequestRunner`, for Delete and Blacklist on the New Subtitles page and in Edit Subtitles | No |
| Subtitle manager | `SubtitleResync` | `App\MediaProcessing\Subtitles\Downloads` | `SubtitleResyncs` | `SubtitleManagerRequestRunner`, for Ask Bazarr to Sync on the New Subtitles page and in Edit Subtitles | No |
| Metadata provider | `MetadataProviderTitles` | `App\MetadataProvider` | `MetadataProviderTitlesRegistry` | `MetadataProviderTitleSync`, which the scan's metadata provider phase runs | Yes |
| Metadata provider | `MetadataProviderArtwork` | `App\MetadataProvider` | `MetadataProviderArtworkRegistry` | `TitleArtworkResolver` for a title's poster and backdrop, `PersonPhotoController` for a photo | No |
| Media manager or media server | `RemoteTagGateway` | `App\Library\TitleTags\Remote` | `RemoteTagGatewayRegistry` | Title tag sync | No |
| Media manager or media server | `ConnectionChangeFeed` | `App\Library\RecentChanges` | `ConnectionChangeFeeds` | `RecentChangesSync`, which [Get Recent Changes from Managers and Servers](../site/content/manual/system-tasks/get-recent-changes-from-managers-and-servers.md) runs | No |
| Processing or media server | `FileUseProbe` | `App\Library\FileUse` | `FileUseInspector`, which asks every probe | The file-use check, see "The file-use sources" | No |

Two registry shapes exist.

- A keyed port extends `ConnectionPort`, whose `types()` names the types it serves. Its registry
  extends `ConnectionPortRegistry` and answers `forType()`. A type with no service gets null,
  and the caller skips it or logs it. `services()` lists each service once, for a caller that
  asks every service.
- A port whose caller holds a path or nothing rather than a type is a composite that asks every
  implementation in module order.

Release Info holds media file IDs. `MediaManagerReleases` reads each file's `mediamanager_files`
row and sends the file to the release editor of the row's type. A file with no row, or of a
type no editor serves, is unavailable in the words Release Info has always used for Lidarr.

A task holds a title path or a file path rather than a type. `MediaManagerPathRouter` asks the
`MediaManagerPathContexts` composite which connection covers the path, and the port's registry
for that connection's type. A port that resolves something first returns a handle from
`App\MediaManager\Models`, such as `MediaManagerTitle` or `MediaManagerTitleRemoval`, which the
adapter implements with its own value. The caller routes the handle back by its `type()`, so
only the adapter that made it reads it. A capability a type lacks is the absence of a service
in that port's registry, and the caller skips the title.

A `ConnectionChangeFeed` gives each change the service's own time for it in
`ConnectionChange::$stamp`, or null when the service gives none, as Jellyfin and Emby do. Get
Recent Changes from Managers and Servers reads a media server's library at most once a run, and
the stamp is what tells a change that read answered from one the service made after the read
began. A change with no stamp in a library the run read already is counted as seen only when the
read kept the change's own key for the item, which Jellyfin and Emby build from the item's etag, so
it names the version of the item the read saw. Any other such change is not counted as seen, so
the next run reads it again when the service lists it again, which it does for every change it
made after this run began reading its changes. LIBRARY_SCAN_CONTRACT.md
[A run walks a library at most once](LIBRARY_SCAN_CONTRACT.md#a-run-walks-a-library-at-most-once)
holds the rule.

`ConnectionsDefinitions::servicesImplementing()` resolves every installed module's service that
implements a port, in module order, and `keyedByType()` keys them. A type two services serve
throws when the container builds the registry. A service that autowires needs no DI entry. One
that needs an argument PHP-DI cannot autowire gets its entry in `ConnectionsDefinitions`, after
`MODULES`, and its key in `tests/Unit/Kernel/fixtures/definition-keys.txt`.

## Filling the dialog

The Add Connection dialog fills its fields from three sources, so a user types an address or a
key only when none of them knows it. `ConnectionAutofillController` serves the first and the third,
and `app/connection-autofill` runs all three in the browser.

| Source | What it fills | How |
|---|---|---|
| The finder | The type, the address, the port, and Use SSL | `POST /settings/connections/detect` asks this computer at `127.0.0.1` when the dialog opens, and a host the user types when Search is pressed. `ConnectionDetection` sends every detector's probes at once, at the types' default ports, with no credential and a 2 s connect timeout. |
| The key location | Nothing, it names the page | The descriptor's `apiKeyLocation`, shown under API Key with a link to the page. A media server's page is where a key is created, and the line says so. |
| A sign-in | The key, and for Plex the address, the port, and Use SSL | `POST /settings/connections/sign-in/start` and `/finish` for a sign-in that waits for the user's approval between the two, where only the user's click or the return page asks again. `POST /settings/connections/sign-in/password` for a username and a password, which answers at once. A canceled dialog posts `/cancel`. |

| Type | Detector | Sign-in |
|---|---|---|
| Sonarr, Radarr, Lidarr | `ServarrDetector`: `GET /login`, whose title or basic realm names the app | None |
| Jellyfin, Emby | `JellyfinFamilyDetector`: `GET /System/Info/Public` on their shared port 8096 and their https port 8920, where Jellyfin names itself in `ProductName`. One found on 8096 leads to 8097 for the other, where it runs when a host runs both | Both: `JellyfinFamilyPasswordSignIn`. Jellyfin also: `JellyfinQuickConnect` |
| Plex | `PlexDetector`: `GET /identity`, whose `MediaContainer` carries the machine identifier and the version | `PlexPinSignIn` |

Every type with a sign-in also takes a pasted key, and the dialog shows the sign-in in the Account
rows with a line that says what it stores. Plex's sits under Display Name, because it fills in the
address. A Jellyfin or Emby sign-in asks the server at the address already entered, so it sits
between the address and API Key, with Username, Password, and Sign In, and for Jellyfin Use
Quick Connect beside them.

- `PlexPinSignIn` asks plex.tv for a strong PIN and opens Plex's sign-in page on it, with the
  app's `/settings/connections/sign-in/return` as `forwardUrl`. That page tells the dialog
  through the `connection-sign-in` broadcast channel and closes. The desktop window opens the
  page in the person's web browser, which holds no Tabularr session, so it sends no return
  address, plex.tv gets no `forwardUrl` and keeps its own page open after the approval, and the
  window finishes the sign-in when it has the focus again. Finish reads the PIN's token
  and lists the account's servers from `clients.plex.tv/api/v2/resources`, each with the
  server's own token, its `clientIdentifier`, and its addresses, local first, Docker bridge addresses in `172.16.0.0/12`
  after the other local ones, secure first within each, relays and IPv6 left out. A server
  listed without a token of its own is left out rather than given the account token. A local
  address of a server the account owns is also offered over plain http, unless the server
  requires secure connections, and a shared server's local addresses are secure only.
- `JellyfinFamilyPasswordSignIn` signs in through `/Users/AuthenticateByName` and keeps the
  session in the grant, for the address it signed in at. A user who is not an administrator
  signs out at once, because only an administrator can create a key. The password goes to the
  server in that one request body and nowhere else: the browser empties the field once the
  answer comes, the log line names the type and no credential, and the session holds no copy.
  Emby also reads the client header as `X-Emby-Authorization`, and keeps a device after its
  session signs out, so Emby's sign-out deletes the session's own device by the client ID
  instead, which ends the session too. Emby answers 403 to that for a user who is not an
  administrator, so that session signs out through `/Sessions/Logout` and its device stays.
- `JellyfinQuickConnect` starts a Quick Connect code, which the user approves in Jellyfin.
  Finish signs in with the approval and keeps that session on the server, in the grant. Creating
  a key takes an administrator, so another user's approval signs out at Finish and fails. Emby
  has no Quick Connect.
- A grant of either Jellyfin or Emby sign-in holds the session in place of a key. The save
  creates an API key named after the app under `/Auth/Keys`, reads it back as the one key the
  list did not hold before, and signs the session out once the key is stored. A refused save
  deletes that key and keeps the session for the retry, so a saved connection holds exactly one
  new key and an unsaved dialog leaves none. The connection stores the key, which lasts until
  someone deletes it. `JellyfinFamilyApiKeys` reads the new key back from the server's list, and
  asks a second time when the list fails. A key it still cannot read cannot be deleted either,
  so the refused save tells the user to delete it. `UrlRedactor` keeps the key out of the log
  line of the request that deletes it, whose path names it.
- A save that stores a key a sign-in created also stores `signed_in_key_sha256`, the SHA-256 of
  that key, in the connection's settings. The record stays while the connection keeps the
  key and goes when another key takes its place, and `ConfigNormalizer` reads it only as 64 hex
  digits, so a hand edit can never make it match a key. Neither a browser nor a settings bundle
  receives it. When a later save of the same connection stores a new sign-in's key,
  `ConnectionsController` deletes the key the connection held before, through
  `ConnectionSignInSessions::deleteEarlierKey()` with the new sign-in's session, which belongs
  to an administrator, before that session signs out. It deletes the key only when the record
  matches it, so a pasted key stays even when it is named Tabularr and so does a key saved
  before the record existed, when no other connection holds the same key, when the connection
  kept its address, because a key on an earlier server is not the new server's to delete, and
  only after the save went through. A server that refuses the deletion or does not answer it
  leaves the save as it is: the save's message says that the earlier key is still in the
  server's list of API keys and where to delete it, and the same sentence is a Warning on the
  Events page. A connection row carries `key_from_sign_in`, from `Connection::browserArrayOf()`,
  so while such a connection is edited the Account row of a Jellyfin or Emby connection says
  before the sign-in that signing in again deletes that key, because a program a person copied
  it into stops connecting then. Neither the key nor its record reaches the browser.
- A Plex sign-in names Tabularr to plex.tv with a client identifier of its own, so plex.tv lists
  each sign-in as one more device named Tabularr under Authorized Devices. The connection stores
  the server's own token, which Tabularr cannot delete on the server, so a new Plex sign-in
  removes the earlier sign-in's device on plex.tv instead. The finish of a sign-in answers the
  account's token in `SignInOutcome::$accountSession`, and `ConnectionSignInSessions` keeps it in
  each grant with that client identifier, as `PlexPinSignIn` implements `SignInDevices`. A save
  that stores a granted Plex key records `signed_in_key_sha256` of the key and
  `signed_in_device`, the client identifier, which `ConfigNormalizer` reads only as 32 lowercase
  hex digits and which goes with the key as the key's record does. A later save that stores
  another sign-in's key removes the earlier device through
  `ConnectionSignInSessions::removeEarlierDevice()` with the new sign-in's account session, only
  when the record matches the earlier key and names a device, when that device is not the new
  sign-in's, and when no other connection holds the earlier key or records the same device.
  plex.tv publishes no API for its devices, so `PlexPinSignIn::removeDevice()` does what Plex
  Web does: it lists `https://plex.tv/devices.xml` and sends a DELETE to
  `https://plex.tv/devices/{id}.xml` for the device whose `clientIdentifier` matches, and it
  reads the list as JSON or from the attributes of each `Device` start tag, because the packaged
  PHP has no XML parser. It reads each attribute where the one before it ended, with its value
  between its own quotation marks, so no text inside a device's name is read as an ID, and it
  reads no list that holds a comment, a character data section, or a declaration, which counts
  as an answer it cannot read. A device plex.tv no longer lists, which a removal by hand or a sign-in to
  another account leaves, is removed by nobody and says nothing. A refusal or no answer keeps the
  save, and the save's message and a Warning on the Events page say that the earlier device is
  still listed under Authorized Devices on plex.tv and how to remove it in Plex Web.
- A Plex sign-in that no save stores removes its own device. `HeldSignIns::end()` removes the
  device of every grant that leaves the session still holding it, which a canceled dialog, an
  expired grant, an evicted one, a sign-out, and a browser session that ended all do, once for
  the grants of one sign-in, which share its device. A save calls
  `ConnectionSignInSessions::forgetGrant()` with `saved: true`, which takes the device out of the
  grants it ends, because the connection it stored records that device. A Plex sign-in that was
  still waiting when the dialog stopped waiting is asked once more through its finish, and when
  the person approved it in the meantime, the device that approval registered goes too, while a
  PIN that is still waiting or expired registered nothing and is logged for a developer only. A
  PIN the person approves after that one question keeps its device, because nothing asks again. A
  device that goes writes an Info line, and one plex.tv keeps writes a Warning on the Events
  page with where to remove it in Plex Web.
- A finished sign-in's key stays in the session through `ConnectionSignInSessions`. The browser
  receives a grant ID, which Save, Test, and Show turn back into the key only for the type and
  the addresses it was granted for, for an hour. A save that stores the key drops it with every
  other grant of the same sign-in, and a canceled dialog drops the sign-in and its grants.
  `SignInKeyAtSave` and `ConnectionPasswordSignIn` both extend `SignInSessionKeys`, which the
  grant calls to create, delete, and sign out, and the grant names which of the two signed in.
  For a grant that holds a session, Test sends the session, Show has nothing to reveal, and every
  other way the grant leaves signs the session out, through `HeldSignIns`. A Quick Connect nobody
  finished is abandoned the same way, because Jellyfin opens its session at the approval. A
  second sign-in in the same dialog cancels the one it replaces. A save whose grant is gone is
  refused. Each request drops the expired sign-ins and grants before the kernel releases the
  session lock, and ends them on their services after its response. A session keeps the newest
  eight sign-ins and the grants of the newest eight, where one sign-in's grants count as one and
  leave together. [SECURITY.md](SECURITY.md#stored-secrets-are-absent-until-an-explicit-reveal)
  has the rule.
- Every request goes through `HttpClient`, so the destination policy and the redirect rules
  hold for the finder and the sign-ins as for any connection request. The finder's probes carry
  a header, so a redirect to another server stops there.
- A cancel that names a sign-in drops the grants it left too, because a dialog closed while the
  sign-in finishes knows only the sign-in. Signing out of the app drops every sign-in and grant,
  which signs out each held session.

## Setup's Connections step

The guided setup's first step, `/setup/connections`, finds the apps on this computer and
connects them in its own rows. `SetupConnectionsController` serves its three requests, and
`SetupConnections` reads and writes what they show. Every save goes through the requests the
dialog sends, so each check the dialog makes holds here too.

- Discovery is `POST /setup/connections/discover`, which the step sends once the page is up and
  again after any save. It asks `ConnectionDetection::detectOn()` about the hosts
  `DiscoveryHosts` names, every probe at once. The first is this computer, at `127.0.0.1`. In a
  container, which `APP_CONTAINER_RUNTIME`, `/.dockerenv`, or `/run/.containerenv` shows, the
  second is the computer that runs it: `host.docker.internal`, then `host.containers.internal`,
  where the name resolves to no public address, and otherwise the default gateway in
  `/proc/net/route`. `getent` looks each name up in a child that ends after 1 s, so a DNS server
  that does not answer holds the step 1 s for each name. The gateway counts only behind the
  bridge the container runtime makes, which `/sys/class/net` shows. On the host's own network, a
  macvlan, or an ipvlan the gateway is the router, and it is not asked. No other host is searched,
  so discovery never scans the network.
- An app a connection already holds is left out of the found rows. It matches on the type, the
  port, and the host, and `127.0.0.1`, `localhost`, and `::1` count as one host. Plex, Jellyfin,
  and Emby report an ID of their own, so discovery also asks the server of each enabled connection
  of theirs, through `ConnectionDetector::idProbe()` and with no credential, and leaves out a
  found server with the same ID. A server found at two hosts is one row. With nothing
  connected and nothing found, the step shows its empty state and Add Connection.
- A connected app reads Connected only while `ConnectionHealthLedger::answering()` names it, and
  Not Answering while it is an outage. One the monitor has not asked yet carries no state.
- The rows are drawn again only while no row connects, so each refusal reaches its row.
  `app/setup-connections` carries over what a row holds by its type and its address as drawn: the
  typed values, the sign-in or key form, the refusal, and the caret. A typed key stays a value in
  the page, and only its row's Connect sends it. A password is never carried over.
- A metadata provider saved in the dialog draws its own row again, and nothing else of the step.
  `app/setup` takes the row's fields as what the settings hold, so Save shows only other changes.
- A found Sonarr, Radarr, or Lidarr row posts its key to `/settings/connections/test`, then
  `/settings/connections/upsert`, which are the dialog's Test and Save. It posts a blank
  `_prev_id`, as the dialog does for a new connection, so a connection another tab added under
  the same name refuses it rather than being written over. A line under the row names where the
  app shows its key, or for Jellyfin and Emby where one is created, with a link to that page. An
  app found on this computer is linked at the host the browser reached the app by, since the
  browser may run on another computer.
- A found Plex, Jellyfin, or Emby row shows its sign-in, which the form's `data-connect-with`
  names, then the line with OR in its middle that `OrDivider` draws, then the key field with its
  own Connect, as the connection dialog shows its Account row, the same line, and API Key. Each
  Connect names its way in `data-setup-connect`, and Enter takes the way of the field it was
  pressed in, so neither field is required. A key the row takes is tested and saved as a Sonarr
  row's is. Every key field, here and in the dialog, is read-only until it is focused, which
  `app/fill-guard` holds, because some browsers fill a saved password into a password field
  although it says `autocomplete="new-password"`, and no browser fills a read-only field.
- A found Plex row shows the dialog's sign-in label in place of the key. It opens the dialog's
  Plex form on the found address and starts `PlexPinSignIn` inside the same click, so the browser
  lets plex.tv open. The dialog then picks the server whose `clientIdentifier` matches the
  machine identifier `/identity` reported, or else the first server the account owns, and lists
  every address when there is more than one.
- A found Jellyfin or Emby row posts its username and password to the dialog's
  `/settings/connections/sign-in/password`, for the row's address, and empties the password
  field. The row then posts the grant to Test and Save, whose save creates the key and signs the
  session out, as in the dialog. The step adds no request of its own that names a host a user
  typed. A Test or a Save that fails, or leaving the page before the Save, cancels the grant,
  which signs out, so a row that never connected leaves no session and no key. Use Quick Connect
  on a Jellyfin row opens the dialog on the row's address and starts `JellyfinQuickConnect`
  there.
- TMDB and TheTVDB are rows with a switch, and Provider Language, `metadata.provider_language`,
  is the row under them. `POST /setup/connections/save` writes the providers first, so a refused
  one leaves the language as it was. A provider with no
  connection starts on in a first run when the build carries its key, and the step's commit
  then creates a keyless connection through `LibrariesAndConnectionsSave::saveConnections()` and
  queues its first fetch, as Add Connection does. Turning a provider off disables its
  connection and keeps it. A build with no key shows Add, which opens the dialog on that provider,
  and on a provider whose connection holds no key, the row says it needs one.

## The file-use sources

`FileUseInspector` asks every `FileUseProbe` an installed module lists, after the two local
probes. A probe answers `Free`, `InUse` with a cause and a reason, or `Unknown`. A run with Skip
files in use on defers a file any probe calls in use, a reader included, and processes it on a
later run. `Unknown` defers nothing, and a run reports it once as a warning.
[FILE_USE.md](FILE_USE.md#the-inspector) describes each probe.

| Source | Probe | In use when | A source that does not answer |
|---|---|---|---|
| Tdarr | `TdarrQueueProbe` | The staged list holds the file, or `table1` does at the queued level | `Unknown` |
| Unmanic | `UnmanicQueueProbe`, on `EncoderQueueProbe` | A worker holds its task, or its task is still `in_progress` or `processed` while Unmanic copies the output back, or the pending list holds it at the queued level | `Unknown` |
| FileFlows | `FileFlowsQueueProbe`, on `EncoderQueueProbe` | A runner holds it, or at the queued level it is unprocessed, on hold or outside its library's schedule | `Unknown` |
| Plex | `PlexPlaybackProbe`, on `PlaybackProbe` | `/status/sessions` lists its part, paused included | `Free`, logged once at verbose |
| Jellyfin and Emby | `JellyfinFamilyPlaybackProbe`, on `PlaybackProbe` | `/Sessions` lists it as `NowPlayingItem.Path`, paused included | `Free`, logged once at verbose |

- The Encoder Queue Check, `tasks.file_use.processing_scope`, is Off, Files in Progress, or In
  progress and queued. The levels nest. A queued file is safe to change, because the encoder
  processes the changed file later, so the queued level is for whoever wants the queue left
  alone.
- Every usable connection of an encoder type is asked, Tdarr included, and a verdict names
  the connection that holds the file or did not answer.
- Check media server playback, `tasks.file_use.playback_enabled`, is on by default. A media
  server that does not answer counts as playing nothing, because an interrupted stream costs
  less than a warning on every run.
- Every remote path goes through the connection's path mappings, through
  `PathMapper::toLocalCandidates()` in a `RemotePathSnapshot`. The snapshot keeps the last
  good set through an outage and backs off after a failure.
- The files in progress refresh every 30 s, `FILE_USE_ENCODER_IN_PROGRESS_TTL_SECONDS`. The
  queue refreshes every 5 minutes for Unmanic and FileFlows and on `tdarr_cache_ttl` for Tdarr,
  and playback every 15 s. The check just before a write is at most that old.
- A rename of a file Plex is direct playing keeps the open stream going, and every new range
  request answers 404 until the old name comes back. A player that seeks or reconnects then
  fails, which the playback check prevents. Measured in the lab on 2026-10-28.
- A new encoder extends `EncoderQueueProbe` with two fetchers that return remote paths, or null
  when the source did not answer. A new media server extends `PlaybackProbe` the same way.

A hard-linked file is not a probe's business, because a link never finishes and the file
would be deferred forever. `HardLinkGuard` runs before every in-place edit, whether or not
Skip files in use is on, and `tasks.hard_link_policy` chooses what happens.

| Policy | Option | An in-place edit of a file with other names |
|---|---|---|
| `copy` | Edit a copy | `FileInstaller::breakHardLink()` gives the file its own copy first, and the other names keep the original. |
| `skip` | Skip | The file is deferred as hard-linked. |
| `in_place` | Edit in place | Every name sees the change. |

A replacement breaks the link under every policy. The run summary counts the links a run broke
and the space the copies take. The replaced original waits in the library's trash and keeps
the other name's data until the trash is emptied. A Windows host reading a Samba share sees
one name for every file, so files there are edited in place.

## How Sonarr and Radarr find a title

A title's series or movie is found by the remote ID its connection stored, by the ID in its
folder name, by the record of the import that wrote its files, or by its path. A folder ID is
optional. A library whose folders carry none matches a new title through the service's history
or by path, and from then on each title is found by its stored ID.

A scan's sync pass decides for each title alone, in `ServarrItemReconcile`, the reconcile Sonarr and Radarr share.

| Step | Source | Accepted when |
|---|---|---|
| 1 | `GET /series/{id}` or `GET /movie/{id}` for the remote ID the title's own connection stored | The service answers, and it holds the item at a path that translates to the title path. A 404 falls through and counts as no failure, and so does an item at another path, because a service whose database was built again gives every ID to another item. |
| 2 | The folder ID in any spelling `FolderIdParser` reads, through `ServarrLookupClient` | The title sits under the connection's mapped roots, and the service holds the item at a path that translates to the title path. Sonarr and Radarr answer a lookup from their metadata service, also for a title they do not have, and such a record carries no ID of the service's own, so it is no match. |
| 3 | The item ID of the history records that name a file under the title's folder, from the service's history of the last `SettingsRegistry::SERVARR_HISTORY_LOOKUP_SECONDS`, a day, read a page at a time, newest first, then `GET /series/{id}` or `GET /movie/{id}` | The records under the folder name one item, and the service holds it at a path that translates to the title path |
| 4 | The connection's whole catalog, downloaded once per pass and shared by every title that reaches it | One of the title path's remote candidates is an item's path |

- Step 1 runs in the passes that allow a targeted lookup. These are the changed-title pass of
  a plain or watch scan and the forced pass of [Scan & Update](../site/content/manual/system-tasks/scan-update.md) over a subset of libraries.
  A forced pass covering every configured library path starts at step 2, including scheduled
  scans, regardless of trigger source. The quick pass, the owed read pass, and
  `syncForce()` also start at step 2.
- Step 3 runs in the same passes as step 1, and a pass that reads every library goes from step 2
  to step 4, because it downloads the catalog anyway. The lookup reads the service's history a
  page at a time, newest first, `GET /history?page=&pageSize=&sortKey=date&sortDirection=descending`,
  and `ServarrHistoryImports` indexes each file a record names as present by every folder above
  it, so an episode in a season folder names its series folder. The first title that asks reads
  the first page of `SettingsRegistry::SERVARR_HISTORY_LOOKUP_PAGE_SIZE`, 5,000 records, and a
  later title whose folder the pages read so far do not name reads the next page. The reading
  stops at a record older than `SettingsRegistry::SERVARR_HISTORY_LOOKUP_SECONDS`, a day, at the
  last page, at a page that fails, and after `SettingsRegistry::SERVARR_HISTORY_LOOKUP_MAX_RECORDS`,
  25,000 records, and a title the pages read do not name goes to step 4. A page that fails adds
  none of its records, the pages before it still name their folders, and it counts as no answer
  about the title. A folder the history names under two items, an item the service now holds at
  another folder, and an item the service no longer holds also leave the title to step 4.
  Paging matters because Sonarr 4 builds an answer whole before it sends its first byte: a day of
  100,000 imports, which `GET /history/since` answers, took about 75 seconds in the lab on
  2026-11-30, while a page of its 5,000 newest records arrived in about 5 seconds. A day of
  history at a busy library's rate is a single short page, which took 0.1 to 1 second in the lab
  on 2026-11-29, against 49 to 55 seconds for the series catalog of a large library and 15 to 129 seconds
  for its movies. `ServarrHistoryClient::eachOnPage()` decodes a page's records from the
  response stream one at a time, and the index keeps of each only its item ID and the file it
  names. A page larger than `SettingsRegistry::SERVARR_HISTORY_LOOKUP_MAX_BYTES`, 32 MB, which a
  page of 5,000 usual records at about 7 MB never reaches, leaves its titles to step 4 without an
  error. [Get Recent Changes from Managers and Servers](../site/content/manual/system-tasks/get-recent-changes-from-managers-and-servers.md)
  keeps its own read, `GET /history/since`, because it needs every record since its last run.
- Steps 2 and 3 compare paths through `PathNormalizer::servicePathKey()`, which composes to NFC.
  A title that matches only in another Unicode form or letter case yields when a title stands at
  the service's own spelling, which `ServarrTitlePath::otherSpellingsOf()` names. Linux and
  Windows keep both forms as two folders, and two titles would otherwise hold one item.
- The first lookup by folder ID in step 2 that the service does not answer turns step 2 off for
  that connection for the rest of the pass, and the pass's log says so once at notice, because a
  Radarr that cannot reach TMDB answers each lookup by TMDB ID with an error after about five
  seconds, and on lab guest 649 on 2026-11-30 a first scan spent 11 minutes on 112 of them.
  The other titles go on to steps 3 and 4, which answer without TMDB. A title whose step 2 was
  skipped and that steps 3 and 4 do not find is left unanswered rather than recorded as probed
  with no match, so its owed read stays due. The memory lasts one pass, because the passes of a
  scan can run in separate processes, so a scan asks at most one such lookup in each of its passes.
- A title no step matches is recorded as probed with no match, and nothing of a record that Sonarr or
  Radarr only looked up is kept. A pass starts with no cached lookup, through
  `ServarrLookupClient::clearCache()`, because the cache lives as long as the process and a title may
  have been added to the service or deleted there since the last pass.
- A connection that answers every lookup of a pass and matches none of at least
  `SettingsRegistry::SERVARR_NO_MATCH_WARNING_TITLES` titles logs one warning about its path
  mappings. Where it matches others, each library folder of at least that many titles of which it has
  none gets the warning, with the folder's name, because the path mapping may be wrong for that folder
  alone. A folder counts only where the pass read it whole: the service answered for every title the
  pass asked about there, and the pass asked about every title there that has a file. Lidarr's albums
  are judged the same way. For Sonarr and Radarr, `ServarrTitlesElsewhere` then looks for those
  titles by their TheTVDB or TMDB ID in the service's list, which the pass already holds. A title the
  service has under another path stays managed, and the warning names that path. Where the service has
  none of them, no warning is written, and where none has such an ID, the warning stays as it is.
  [MEDIA_MANAGERS.md](MEDIA_MANAGERS.md#the-role-and-the-adapter) has the rules.
- A record without an ID of the service's own, in its list as in a lookup, is no item it holds, so
  `ServarrBulkClient` leaves it out of the list and no title row lacks that ID.

An action finds its item through `ServarrTitleResolver`, from any path inside the title.

| Step | Source | Accepted when |
|---|---|---|
| 1 | The stored remote ID, read fresh past the item cache | The row's connection is the action's, and the service holds the item at the title's folder. A 404 falls through. |
| 2 | The folder ID, as the sync's step 2 | The same path check, and the same spelling question. An item held at another folder refuses at info, naming that folder. |
| 3 | Nothing | The action refuses with "{Connection name} has not matched "{title path}" yet." |

The resolver has no catalog step. A title reaches its step 3 only when the sync could not
match it by path, and a catalog read would ask the same question again.

Before step 1, a run that renames the title's files may have read the item a moment ago, when it kept
the files' records in Sonarr or Radarr, and `ServarrRunTitleReads` then answers with that read until
the run asks for the title's library scan. MEDIA_MANAGERS.md "Files Tabularr renames keep their records" says
why the run reads each title twice.

Every write from a title acts only on an item the service holds at that title's folder, and
`ServarrTitleHolder` answers the question. A title keeps the ID it synced, so a copy in a second
root folder, such as one left behind when the service moved its item, holds the same ID as the
folder the service holds. The sync keeps that ID, so both titles show the item's data. An action
from the copy would act on the other folder.

| Write | From a title the service holds elsewhere |
|---|---|
| Every action through `ServarrTitleResolver`: rescans, tags, file languages, file and folder renames | Refused at info, naming the folder the service holds, with `MediaManagerNoItemReason::HeldAtAnotherFolder`. A task skips the copy and reports no warning or failure for it, and so do Find Untracked Episode Files and Find Upgradable Format Score, which only read. |
| `ServarrProcessor::syncTitleFolderPath()` after a move | Only the path here moves, and nothing is owed |
| Edit Title, through `ServarrTitleEdits` | The form and the Save refuse, naming that folder |
| Delete Title, through `ServarrTitleRemovalProcessor::plan()` | A no-op that names that folder, so only the files go |
| Title tag pushes and Edit Title Tags, through `ServarrRemoteTagGateway::apply()` | Left out of the request, and the push row is refused at info naming that folder |

A title in another Unicode spelling of the service's folder holds the item only while no title
stands at the service's own spelling. Delete Title's plan fails when the read goes unanswered,
so no file moves, and a 404 leaves nothing to remove. The Sonarr trash unmonitor matches each
file by its path, so a copy's files unmonitor nothing. `ServarrWriteInventoryTest` lists every
class that can send a Sonarr or Radarr write with the check it makes, so a new one fails until it
is read against `ServarrTitleHolder`.

A title that moves while Sonarr or Radarr does not answer moves here anyway, and the service
keeps the old folder. `ServarrProcessor::syncTitleFolderPath()` then records the new folder in
the owed work ledger as a `media-manager-path` row, with the folder the title left, and logs a warning that says it is
owed. `ServarrOwedPathSender` sends it the first time the service answers: `ServarrTitleHolder`
asks before every check above, and each media manager sync asks before it reads the
connection. Without the record, the original would be refused as a copy of the folder it left.

| What the service holds when it answers | What happens to the owed folder |
|---|---|
| The item at the folder the title left, with no title standing there | Sent with `moveFiles=false`, and the write that asked goes on from the answer |
| The item at the title's folder | Dropped, because nothing is owed |
| The item at a third folder, or no item | Dropped at info, because the service moved or removed the item itself |
| The item at the folder the title left, with a title standing there again | Dropped at info, because that title holds the item and the moved one is a copy |
| A refusal of the new folder | Dropped with a warning that names the folder to set in the service |

A send the service does not answer stays owed. Episode and movie files are stored relative to
the item's folder, so they follow the new path without a rescan.

A read that sends nothing passes `sendOwedFolder: false` to `ServarrTitleResolver::resolve()`, so
the owed folder waits for the next write. `ServarrProcessor::suggestTitleDirectory()` reads that
way for Find Renamed Title Folders, and a title that owes a folder reads as held at another folder.

`ServarrFolderRenameProcessor::suggestFolder()` looks a folder's own ID up too when it differs
from the item's ID, unless the provider replaced the item's ID with it. An answer under the
folder's own ID is a live title other than the one the service holds, so the suggestion sets
`folderIdTitle`. The report lists it as Wrong title held, and `renameTitleDirectory()` refuses
it with `HoldsAnotherTitle`, because the suggested name is the other title's. An empty answer is
a deleted ID and an answer under another ID a replaced one, and neither stops a rename. A
lookup that goes unanswered fails, so no rename goes ahead unchecked.

A tag on a series reaches every release profile, indexer, and delay profile tied to it, so a copy
sends no tags either. The tag gateway reads only an item ID that another title on the connection
also keeps, once per ID per request, because a bulk push can reach thousands of titles. A title
whose ID no other title keeps is sent without a read. A read that goes unanswered keeps both
titles of the ID owed, and a 404 sends as before. The copy keeps showing the series' tags.

### Folder IDs

`FolderIdParser` reads the first ID of each provider from the folder name, in any case, and
`TitleMetadataParser` cuts the same spellings from the title name.
A TheTVDB token whose number TheTVDB never issued is read as none but still cut, because a Sonarr
that serves another source's data names the folder by a stand-in of its own, as MEDIA_MANAGERS.md
[A Sonarr that serves another source's data](MEDIA_MANAGERS.md#a-sonarr-that-serves-another-sources-data) says.

| Spelling | Example |
|---|---|
| Plex and Sonarr | `{tvdb-81189}`, `{tmdb-603}`, `{imdb-tt0133093}` |
| Jellyfin | `[tvdbid-81189]`, `[tmdbid-603]`, `[imdbid-tt0133093]` |
| Emby | `[tvdbid=81189]`, `[tmdbid=603]`, `[imdbid=tt0133093]` |

A media server reads only some spellings, and which ones depends on whether the library holds series
or movies, so a descriptor's `folderIdTags` lists the ones its server reads for each kind, each as the
text before the number, as `FolderIdParser::tagPrefixes()` gives a name's tags. When an older version
of the server reads other spellings, `earlierFolderIdTags` holds them under the version that replaced
them, and `folderIdTagsFor()` takes the version the connection was last seen at. `MediaServerFolderIds`
reads that version from `connection_versions`, and a connection with none stored counts as the newest.

| Server | A show's folder | A movie's folder |
|---|---|---|
| Plex 1.43 | `{tvdb-}`, `{tmdb-}`, `{imdb-}`, `[imdbid-]`, `[imdbid=]` | `{tmdb-}`, `{imdb-}`, `[imdbid-]`, `[imdbid=]` |
| Jellyfin 12.0 and later | TheTVDB, TMDB, and IMDb IDs in every spelling: braces, brackets, or parentheses, with or without `id`, and either separator | TMDB and IMDb IDs in every spelling |
| Jellyfin 10.11 and earlier | `[tvdbid-]`, `[tvdbid=]`, `[tmdbid-]`, `[tmdbid=]`, and the IMDb ID in every spelling | `[tmdbid-]`, `[tmdbid=]`, and the IMDb ID in every spelling |
| Emby 4.9 and 4.10 | the TheTVDB ID in braces or brackets, with or without `id`, and either separator | the TMDB ID in the same spellings, and the IMDb ID in every spelling |

Jellyfin 12.4 and 10.11 and Emby 4.9 and 4.10 were measured in the lab with one folder for each
spelling and no metadata provider in reach, so an ID on a title could only come from the folder's
name, and `MediaServerFolderIdsTest` holds what they read. Plex 1.43 was measured with folders named for
one work and tagged with another work's ID, signed in to plex.tv, because its agents match nothing
until it is. Emby takes the TMDB or IMDb ID from a show's folder too, but 4.9 went on to match the show
by its name, so the list leaves them out. That part was not tried on 4.10.

A server that finds no tag it reads matches the folder by its name and year, and a name that also has
no year can match another work. Rename Title Folders from Template therefore refuses a new name that
drops the ID a media server showing the library matches the folder by, which `droppedId()` in
`TitleFolderTemplateRename` finds by asking `MediaServerFolderIds` about the old and the new name, so a
folder that goes from `[tvdbid-81189]` to `{tvdb-81189}` is renamed under Jellyfin 12.4 and refused under
10.11. The result names an ID tag every server that would lose it reads. The options that shorten a
title ask nothing, because a person turned them on.

A folder format writes an empty tag, such as `{tmdb-}`, for a title whose ID at that site nobody knows.
`EmptyIdTag` takes it out, with the space before it, from the name Sonarr or Radarr suggests and from
the name the Naming Formats give, so a folder without the tag matches and one with it is offered the
clean name.

A media manager's descriptor names the version from which it writes plain letters in the clean titles
of its file names in `plainCleanTitlesSince`, which is 5 for Sonarr, as FILENAME_TEMPLATE_TOKENS.md says.

The app shows no other warning about folders without an ID. A title without one is found through the
history when its import is recent, or costs a share of one catalog download per pass otherwise,
and is found by its stored ID from then on, and the only remedy would be renaming the library. The no-match warning above is the one this case needs, because
a pass that matches nothing points at a path mapping the user can fix.

## How long Sonarr, Radarr, and Lidarr may take to answer

Every request to a media manager may take `SettingsRegistry::HTTP_CONNECT_TIMEOUT_SECONDS`, 10
seconds, to connect. How long the whole request may then take depends on the work the manager
does before it answers, because a manager that accepts the connection and never answers holds a
task for that long on each title it asks about.

| Request | Limit | Why |
|---|---|---|
| A read of one title or one setting: a series, movie, artist or album, its episodes, files or tracks, the tags and their detail, the auto tagging rules, release profiles, custom formats, quality profiles, naming, languages, the command queue, and `/system/status` | `SettingsRegistry::SERVARR_READ_TIMEOUT_SECONDS`, 30 seconds | The manager reads its own database and answers. The slowest such read in the lab was 3.4 seconds, as the table below shows, so a manager that is slow but working answers well within the limit, and a manager that never answers costs a task 30 seconds for each title and not two minutes. |
| A lookup by a TheTVDB, TMDB, or IMDb ID, `GET /series/lookup` and its siblings, from `ServarrLookupClient` and `ServarrTitleAddClient` | `SettingsRegistry::HTTP_TIMEOUT_SECONDS`, 120 seconds | The manager asks its metadata service before it answers, so the answer waits on a service on the internet as well. |
| A rename preview, `GET /rename`, from `ServarrRenamePreviewClient` | 120 seconds | The manager works out the new name of every file of the title before it answers, which took 21.4 seconds in the lab. |
| A command, `POST /command`, and every other `POST`, `PUT` and `DELETE` | 120 seconds | A command is queued and answered at once, but a write such as a bulk edit changes many records before it answers. `ServarrCommandWaiter` then reads the command's state, which is a read of one setting, until `SettingsRegistry::SERVARR_COMMAND_WAIT_SECONDS`. |
| A whole catalog, from `ServarrBulkClient`, and a page of history, from `ServarrHistoryClient` | 120 seconds, or the limit the caller names | The answer covers the whole library, which took 49 to 129 seconds for the largest catalogs measured, as [How Sonarr and Radarr find a title](#how-sonarr-and-radarr-find-a-title) says. |

The read limit comes from answer times measured on 2026-12-08 on the lab's Sonarr 4.0.20, the
largest series it holds, 7th Heaven with 243 episode files. Each figure is the slowest of its
runs. The quarter core columns held Sonarr to a quarter of one processor core through Docker, to
stand in for a small machine, and the rescanning columns asked while Sonarr rescanned every
series, the last of them with eight of the same request at once.

| Request | Whole core, first after a restart | Quarter core, first after a restart | Quarter core, alone, while rescanning | Quarter core, eight at once, while rescanning |
|---|---|---|---|---|
| `GET /series/4` | 0.17 s | 1.40 s | 0.09 s | 0.19 s |
| `GET /episode?seriesId=4` | 0.02 s | 0.10 s | 0.09 s | 0.19 s |
| `GET /episodefile?seriesId=4` | 0.24 s | 1.10 s | 0.60 s | 3.39 s |
| `GET /tag/detail` | 0.01 s | 0.08 s | | |
| `GET /rename?seriesId=4` | 0.21 s | 0.99 s | 2.19 s | 21.40 s |

The files of a series grow with its episodes, so a series of several thousand episodes read alone
on a quarter of a core takes several seconds and stays well within 30. Sonarr 5, Radarr 6 and
Radarr 7 answered the same reads in under 0.2 seconds on a whole core.

## The layers

| Layer | Rows | Rule |
|---|---|---|
| Foundation | `App\Core`, `App\Config`, `App\Connections\Registry` | Holds the catalog, the descriptors, and the probe ports. |
| Adapter | `App\Connections\*` | Each direct child is its own isolated unit. It implements a role's ports and never names another adapter. |

The Domain, Platform, and Foundation layers sit below the adapters and never name one.
`LayerDependencyMustPointDownRule::ALLOWED_EDGES` holds one entry, `WebKernel` building the
container, and `VOCABULARY` is empty. CODING_STANDARDS "Layers" has the whole table.

`App\Connections\Registry` also declares `ConnectionUseChange`, which `ConnectionRepository::syncFromConfig()`
tells, inside the save's transaction, the IDs of every connection the save took into use or out of it.
`ConnectionUseOwedMerges` in `App\Library\Merge` implements it and records each connection among them
in the owed work ledger as a `connection-title-merges` row, whose titles the next repayment of owed merges owes a merge, so the
registry reaches the merge without naming a layer above it.
METADATA_PROVIDERS.md ["Which connection's row counts"](METADATA_PROVIDERS.md#which-connections-row-counts)
says why.

## The type-switch rule

`ConnectionTypeMustNotBeSwitchedOnRule`, identifier `connections.typeNamed`, reports two forms in
any file under `src/` outside the module namespaces and `App\Core\Database\Migration\Steps`:

- a string literal whose whole value is a registered connection type,
- a call of `ServarrTypeMeta::forType()`.

It reads the types from `ConnectionsDefinitions::MODULES`, so a new type needs no edit to the
rule. A type inside a longer string, such as `'plex://'`, is invisible to it, and so is
JavaScript. PHPStan's result cache does not track the descriptors, so a plain run reports a type
added to a module in an unchanged file only after `vendor/bin/phpstan clear-result-cache`. The gate
drops its cache when a file the rules import differs.

Its `ALLOWLIST` names each file that still decides per type, with a reason and the ID of its row
in "What a new type does not get". A new type therefore needs no edit there, and gets none of
the per-type features those files hold.

## The adapter-name rule

`ConnectionAdapterMustNotBeNamedRule`, identifier `connections.adapterNamed`, reports a class of
an adapter folder named in any file under `src/` outside `App\Connections` and `App\Kernel`. An
import, an `extends`, an `implements`, a type, a `new`, a static call, an `instanceof`, and a
`::class` each name one, and each class is reported once per file. `App\Connections\Registry`
is no adapter, and a `{@see}` in a docblock is no name.

The layer rule allows Application and Delivery code to name an adapter, because both sit above
the Adapter layer. This rule closes that gap, so a type whose adapter speaks another API reaches
every task and page through the ports. Its `ALLOWLIST` is empty, and a row is added only with
a row in "What a new type does not get" that names the work retiring it.

## Adding a connection type

Steps 1 to 4 are the type. Steps 5 to 8 are the files outside the folder that a new type still
changes, each with the reason it stays.

1. Create `src/Connections/<Name>/` with the adapter's clients and services. Domain and web code
   reach them through ports. A service needing explicit DI arguments also gets the definition
   described in "The ports".
2. Write `<Name>Module` implementing `ConnectionModule`. Its `descriptors()` returns one
   descriptor per type, and its `services()` lists the classes that implement the role's ports.
   A media server or a metadata provider names the icons of its Get Latest tasks in
   `updateTaskIcon` and, for a media server, `syncTaskIcon`, each a glyph no other task uses,
   because `TaskIconRuleTest` fails when two tasks share one.
3. Implement the ports of the role from "The ports". Every type implements `ConnectionTester`,
   which `ConnectionsDefinitionsTest` checks.
4. Add `<Name>Module::class` to `ConnectionsDefinitions::MODULES` among its role: media managers
   first, then subtitle managers, then processing, then media servers, then metadata providers. The module order is
   the dialog order, and `ConnectionTypeCatalogTest` fails a module placed outside its role.
5. Record the type in `tests/Unit/Connections/ConnectionTypeInventoryTest`, which writes out
   today's types, roles, ports, marks, and module order so a reviewer sees the list change. A type
   with no logo adds no mark there.
6. Optionally, give the type a logo: add `<type>.svg`, `<type>-on-dark.svg`, and
   `<type>-mono.svg` to `web/assets/img/logos/`, its rule to `web/assets/css/app/logo.css`, and
   its `--<type>` and `--<type>-bg` tokens to `web/assets/css/app/tokens.css`, which `LogoTest`
   checks together. `Logo::keys()` reads the type's key from its descriptor. STYLE_GUIDELINES' Logo
   section says what the files hold. Name the key in the descriptor and run
   `php tools/generate-service-icon-catalog-js.php`, which rewrites
   `web/assets/js/app/service-icon-catalog.js`. `MetadataSourceIconTest` fails until it runs. A
   type with no logo shows the letter tile in PHP and no logo in JavaScript, and needs none of
   this. Without the tokens, detail chips use `--accent` and path manager icons use
   `--accent-icon`. Connection backgrounds keep their shared surface.
7. Mirror the tests under `tests/Unit/Connections/<Name>/`. Contract fixtures under
   `tests/Fixtures/Contracts/<type>/` are optional, recorded by
   `tools/record-integration-fixtures.php` for its supported products. A new product needs its
   own recording cases.

## What a new type gets

With those steps and no other edit, a type gets:

- title tag sync when its module lists a `RemoteTagGateway`,
- deep links to its web UI when its module lists a `MediaManagerDeepLink` or `MediaServerDeepLink`,
- acceptance as a stored connection, with its default port, and a place in the connection dialog with its
  label, port, and file change default,
- the Test button, the background connection monitor, and path mapping's Detect when it reports
  root folders, with a 429 named as throttling rather than as unreachable,
- a place in the dialog's finder and in Setup's found rows when its module lists a
  `ConnectionDetector`, a sign-in button when it lists a `ConnectionSignIn`, a username and
  password in the dialog and in Setup's row when it lists a `ConnectionPasswordSignIn`, and a
  line naming where its key is when its descriptor declares `apiKeyLocation`,
- its scan phase, quick and force, in the sequential path and as a parallel lane, with its own
  progress row, unit, and share of the bar,
- [Scan & Update](../site/content/manual/system-tasks/scan-update.md) and [Deep Scan & Update](../site/content/manual/system-tasks/deep-scan-update.md) coverage,
- for a media server, file change notifications, the identity refresh after a connection save,
  satellite rows under `service = '<type>'`, its column groups, sorts, and filters in the media
  table, the per-path media server choice in the library dialog, the Library paths step its
  connection dialog shows after it is added, its own metadata precedence
  source with its merge maps, its row in the metadata priority list with its label and icon, and
  the Ask Connections to Rescan entry of the browser's menus,
- for a media server, its Get Latest action: the `force-populate-<type>` preset, the
  `system-force-<type>` task, the `system-<type>-sync` task, the route
  `/ui/libraries/force-media-server/<type>`, and its row in a library path's Get Latest Data
  menu,
- for a media server, its coverage in the library statistics, its presence as an artwork source
  of search hits and the linked-row filter of the library health tooltip,
- for a media server whose module lists the sources, artwork in the artwork proxy and cast
  photos,
- for a metadata provider whose adapter records every answer on the `MetadataProviderPass`, the
  Settings → Status warnings for a refused key and for 429s, which
  [METADATA_PROVIDERS.md "How a pass ends"](METADATA_PROVIDERS.md#how-a-pass-ends) describes,
- for a metadata provider with a title service, its Missing view on Metadata Matches and that
  view's Search Missing, the `search-missing-<type>` preset its Get Latest task runs,
- for a media manager, the scan's first fill and the force sync, the update options of a file
  operation, the change broadcast, the Servarr precedence source, and its library kind,
- for a media manager whose module lists an artwork source, artwork as the Servarr precedence
  source and covers for its library kind on the cover route,
- for a media manager, each task capability whose port its module lists a service for:
  [Ask Connections to Rescan](../site/content/manual/connection-tasks/ask-connections-to-rescan.md) and the rescan of a title whose changed file it did not list through
  `MediaManagerTitleRescan`, the library rescan in the connections table worded from its
  library kind through `MediaManagerLibraryRescan`, the rename tasks through
  `MediaManagerFileRenamer`, [Rename Title Folders to Match Media Manager](../site/content/manual/rename-tasks/rename-title-folders-to-match-media-manager.md), [Delete Title](../site/content/manual/manage-tasks/delete-title.md)'s removal, [Move to Trash](../site/content/manual/manage-tasks/move-to-trash.md)'s
  unmonitor, [Add Release Group Tags](../site/content/manual/connection-tasks/add-release-group-tags.md), [Set Audio Languages in Media Manager](../site/content/manual/connection-tasks/set-audio-languages-in-media-manager.md), the format score and
  untracked file finders, Release Info's remote update, the version tag custom format push,
  the filename layout refresh of maintenance, a connection save, and Version Tag settings, and the
  series types through `MediaManagerSeriesTypeSource`, and Use Season Folders through
  `MediaManagerSeasonFolderSource`.

## What a new type does not get

Three things stay per type. Each has an ID, which the type-switch rule's allowlist cites for
every PHP file it names.

| ID | What stays per type | Where | Why |
|---|---|---|---|
| T14 | Version Tag settings offer filename layouts and the custom format push for Sonarr and Radarr only. | `SettingsController`, `VersionTagSettingsPresenter`, `settings-version-tag.js` | Each app has its own filename layout, so the setting is per type by nature. |
| T16 | Each type records its own contract fixtures. | `tests/Fixtures/Contracts/`, `tools/record-integration-fixtures.php` | A recording speaks one product's API. |
| T17 | Bazarr's trigger source and its New Subtitles source are the stored value `bazarr`. | `Trigger`, `NewSubtitleSource` | Triggers, task runs, and New Subtitles rows stored `bazarr` before Bazarr was a connection type, and the trigger hook reads Bazarr's own request shape. A subtitle manager webhook port, the way media managers have their webhook readers, retires it. |

## Why it has this shape

- The catalog is static and installed at boot, while a type's behavior is a DI service. The
  type list is read before the container exists, by the `ConfigNormalizer` that
  `DirectoryValidator` builds with `new`, and from static SQL helpers, views, and constant folds. A
  catalog that scanned the folder at runtime would read the filesystem, and the packaged class
  map is authoritative.
- `MediaServerService`, `ScanPhase`, and `EnrichmentLane` are value classes with one interned
  instance per value, rather than enums. A new media server is then a valid `service`, scan
  phase, and lane with no enum edit, and `===` and `match` keep working. The persisted values
  are the type strings and the preset names, so none changed.
- How a sync is reached never changes what it asks for. A plain scan with nothing new sends no
  request to any connection, a changed title reaches only that title, and [Scan & Update](../site/content/manual/system-tasks/scan-update.md) sends
  the same requests whichever path dispatched it.
- Some things are generic already and need nothing per type: the Mercure topics name no type,
  `mediaserver_*` and `mediamanager_*` are role families told apart by `service`, path
  mappings are per connection, and the health checks work per connection or per role.
- A deleted connection's key that is added again as another type keeps its ID.
  `ConnectionTypeChangePurges` first asks every `ConnectionTypeChangePurge` to delete what was
  stored under the old type, so no satellite row, tag link, or setting outlives it with the wrong
  `service`. A live connection whose type changes gives up its key instead, see
  [How a connection leaves](#how-a-connection-leaves).

## Deleting a connection's data

Everything a connection stored goes when someone deletes it, and when someone chooses Clear Data. The
two run the same deletes. `connection_data_clears` holds the connections whose deletes are not
done, and `ConnectionRepository` writes a deleted connection's row in the transaction that deletes
it, so a stopped process owes the rest.

| Part | Where |
|---|---|
| What each domain deletes | Its `ConnectionDataPurge`: `MediaServerDataPurge`, `MediaManagerDataPurge`, `MetadataProviderDataPurge`, `SubtitleDownloadDataPurge`, and `ConnectionReadPurge` |
| The short transactions | `ConnectionRows`, 20 titles or 1,000 rows a step in rowid order, and `ConnectionDataClears`, which pauses after each |
| The run | [Clear Connection Data](../site/content/manual/system-tasks/clear-connection-data.md), which conflicts with every task that writes a connection's rows |
| A run nobody started | `ConnectionDataClearDuty`, for a run that stopped or failed |

- A purge yields each step after it commits, and running it again deletes what is left.
- A step that deletes a title's, volume's, or entry's row owes its title a merge in the same
  transaction, see METADATA_SOURCES.md [A source's data goes away](METADATA_SOURCES.md#a-sources-data-goes-away).
- A server's cast is the credits in the four cast roles with no `provider_connection_id` that a
  connection of the service wrote, which `server_connection_id` names, so clearing a Jellyfin keeps
  the cast a Plex wrote. A credit that names no server, which an older Plex sync wrote, goes with a
  title the connection held only while no item of another server that writes cast feeds the title,
  and with a title no row names only while no other such server keeps its data. A title another
  connection of the service holds, in use or out of use, keeps it.
- The fill records and change cursors go too, so a cleared or re-added connection is read again
  from the start.
- The library paths, tag links and settings, trash restore records, and confirmed matches stay.
- A connection added again while its data still goes keeps its row, and is shown as clearing.
- The owed row holds the type that stored the data, so a server's cast goes although its key was
  added again as another service while the clear ran.
- The run leaves a deletion whose save has not committed, because a save that fails takes the
  deletion back.

`ConnectionRepository::recordServerId()` keeps the ID a media server answered with before another
server answered. Settings marks the connection until the data is cleared or kept on purpose, or
the first server answers again. A Servarr app names no ID, so it has no mark.

## How a connection leaves

The `connections` table is the one store of the connections, see
[DATA_DIRECTORY.md](DATA_DIRECTORY.md#the-copy-of-the-libraries-and-the-connections). A connection leaves
only by Delete Connection, whose dialog says what goes, and only a key in `$deletedKeys` of
`ConnectionRepository::syncFromConfig()` owes a clear of its data. A save that does not name a
connection leaves it as it is, so a settings import, which only adds and updates, and a restore's
import of a backup's connections remove none.

| Path | What happens to a connection's data |
|---|---|
| Delete Connection | Cleared |
| A settings import | Kept. It skips a row that gives a connection another type |
| A restore of a backup with fewer connections | The database the backup brings is the store, so its connections are the ones there are |
| A key given another type by the update's import or a restore's import of a version with two stores | The old row stays under `key@type`, out of use, with `ConnectionProperty::MissingFromConfig` set, and the new service gets a row of its own |

A row that an earlier version marked missing from config.json, or that a type change leaves under
`key@type`, keeps everything the connection stored, and no page lists it.
`StoredLibrariesAndConnections` reads only rows that are not deleted, so a stored library path never
names such a connection, and a media server or a media manager a path names is always one in use.

## The proof

| Test | What it proves |
|---|---|
| `ConnectionTypeExtensibilityTest` | `fakeserver`, installed beside `MODULES` from `tests/Support/Connections/FakeServer`, reaches config and dialog wiring, connection testing and monitoring, sequential quick and force sync, lane sync, file change notifications, identity refresh, satellite rows, column groups, and metadata merge through the real container. `MediaServerUpdateExtensibilityTest` proves its Get Latest action, preset, tasks, and routes. `MediaManagerWebActionsExtensibilityTest` proves the media manager web actions. |
| `MediaServerArtworkExtensibilityTest` | `fakeserver`, installed through `FakeConnectionModule` with an artwork source and a cast photo source, serves artwork in precedence order and a cast photo, and appears in statistics coverage, search hits, and the linked-row filter. |
| `FakeServerStaysOutOfShippedCodeTest` | No file under `src/`, `bin/`, `web/`, or `tools/` names `fakeserver`. |
| `MediaManagerWebActionsExtensibilityTest` | `fakemanager`, installed through `FakeConnectionModule` with and without each port service, gets Lidarr's answer from Release Info, the version tag push, and the connections rescan without one, and reaches the fake with one. |
| `MediaServerUpdateExtensibilityTest` | A media server installed through `FakeConnectionModule` gets its own force preset, scan-family task, Get Latest from All Libraries task, routes, and Settings → Libraries item, and an incremental walker is forced with a full walk. |
| `MetadataSourceExtensibilityTest` | A media server installed through `FakeConnectionModule` ranks before `mediainfo`, renders in the metadata priority list, has its merge prefix and reaches the browser's media server list. |
| `ConnectionTypeInventoryTest` | Today's types, ports, and marks, written out. It is what fails for a new type until step 5 is done. |
