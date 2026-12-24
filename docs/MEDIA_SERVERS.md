---
covers:
  - src/MediaServer
  - src/Connections/Plex
  - src/Connections/Jellyfin
  - src/Web/Services/MediaServerFolderCheck.php
  - src/Tasks/User/Manage/AskConnectionsToRescan.php
  - task:035ebe58
  - task:73a56416
  - task:b299c95a
  - task:e2c0a608
  - task:506e6fc9
  - task:17fdcb5c
  - task:eb7dd9e5
  - task:eaed39c0
  - task:56b77da5
  - task:79e7bc1a
  - task:1708a5da
  - task:7338df0c
  - task:20c92dd9
  - task:f716a4f8
  - setting:library.media_server_notify_gap_ms
---

# Media servers

A media server plays the library: Plex, Jellyfin, and Emby. The app reads each server's view of
the titles it already tracks into satellite rows, merges them into the canonical title by
precedence, and tells a server when this app changed files it serves. Plex speaks its own
adapter, `App\Connections\Plex`, and Jellyfin and Emby share `App\Connections\Jellyfin`.
[CONNECTIONS.md](CONNECTIONS.md) has the ports, and
[LIBRARY_SCAN_CONTRACT.md](LIBRARY_SCAN_CONTRACT.md) says which scan reads which server when.

## The key a connection holds

Every media server connection holds one key, and never a password. The user gets it either way,
in the connection dialog and in Setup's Connections step alike, and the requests send it the same
way whichever way it came.

| Server | Sign-in | Pasted key | Sent as |
|---|---|---|---|
| Plex | Sign In with Plex, which finds the server's own token on plex.tv | A Plex token | `X-Plex-Token` |
| Jellyfin | An administrator's username and password, or Quick Connect | A key from Dashboard → API Keys | `Authorization: MediaBrowser Token="<key>"` and `X-Emby-Token`, of which Jellyfin 12.0 and later reads only the first |
| Emby | An administrator's username and password | A key from Settings → API Keys | The same two headers, both of which Emby reads |

A Jellyfin or Emby sign-in holds the server's session until the connection is saved, and the save
creates an API key named Tabularr from it and signs the session out, so the key is the only thing
left on the server. A connection edited without a new sign-in keeps its key. One that signs in
again stores the new key and deletes the key it held before from the server's list of API keys,
when the connection's record says that a sign-in created that key and no other connection holds
it, so a pasted key always stays. A server that keeps the earlier key leaves the save standing,
and the save's message and the Events page say where the user deletes it.
[CONNECTIONS.md "Filling the dialog"](CONNECTIONS.md#filling-the-dialog)
has the mechanics, and [SECURITY.md](SECURITY.md#stored-secrets-are-absent-until-an-explicit-reveal)
the rule that no session outlives the dialog.

## The satellite tables

| Table | One row per | Holds |
|---|---|---|
| `mediaserver_titles` | Remote item and connection, `UNIQUE(connection_id, remote_id)` | The server's title, IDs, ratings, genres, labels, and collections, and its library |
| `mediaserver_volumes` | Remote season or disc | Its title, summary, and `volume_number`, the season or disc number the server shows |
| `mediaserver_entries` | Remote episode or track | Its title, numbers, rating, and markers, an episode's TMDB, TheTVDB, and IMDb IDs, and how the server shows it wrong |
| `mediaserver_files` | Remote part, `UNIQUE(connection_id, remote_file_id)` | Whether the server finds the file, its edition and its preview thumbnails |
| `mediaserver_libraries` | Library and connection | The library's title and type, its freshness stamps, and its incremental baseline |
| `mediaserver_labels`, `mediaserver_collections` | Tag and connection | The names behind the IDs in `labels_json` and `collections_json` |

- A library scan leaves Plex's `file_exists`, `file_accessible`, and markers null. Sync Plex
  Metadata fills the two file checks with Check Files on Disk on, for episodes and tracks only
  with Fetch Episode Details on as well, and the markers with Fetch Episode Details. Plex sends
  `hasThumbnail` only on a part that has preview thumbnails, in a listing and in full metadata
  alike, measured against Plex Media Server 1.43 on 2026-11-17. An empty
  `has_preview_thumbnails` on a Plex row therefore means none, and the Missing Plex Thumbnails
  template reads it that way. A Plex marker is a fact only on a server with Plex Pass, because
  without it Plex detects no intro and no credits, and every marker reads false. Measured on
  lab guest 688 with Plex 1.43.5 on 2026-12-01, both options filled 1,567 of 1,717 episodes, and
  the other 150 were in three batches whose request ran past the 30 second limit while Plex
  read their files over NFS the first time. A batch of 50 episodes that Plex did not answer
  within the limit is therefore asked again once in the same run in batches of 10,
  `SettingsRegistry::PLEX_METADATA_RETRY_BATCH_SIZE`, and `PlexApiClient` marks such a failure
  with `ConnectionFailure::TimedOut` or `ConnectionFailure::Silent`. A batch that failed in
  another way waits for the next run.
  The first batch of 10 that times out as well ends the smaller batches of that run, because a
  Plex that answers ten episodes no sooner than fifty has stopped answering, and every later
  batch would otherwise wait six time limits in place of one.
  On lab guest 692 on 2026-12-01, with three batches of 50 held past the limit, the retry asked
  them again as 15 batches of 10, and Fetch Episode Details filled the markers of all 1,717 Plex
  episodes.
- Jellyfin's markers come from its media segments: Has Intro Marker is an `Intro` segment and Has
  Credits Marker an `Outro` one, which `/MediaSegments/{id}` answers one episode at a time.
  Jellyfin makes segments only through a plugin, such as Chapter Segments Provider from its own
  plugin catalog, which turns chapters named like an intro or credits into segments. Tabularr
  asks only a server whose `/Libraries/AvailableOptions` lists a media segment provider, because a
  false from a server that never looked would be wrong. A pass asks about each episode of the TV
  libraries it walked, or of the titles it read by ID, whose markers no read has answered yet,
  and a listing keeps an answered marker, because it says nothing about markers, so each
  episode costs one request once. A plain scan's pass asks only about the episodes of the titles
  it may update, which are the titles the scan found or changed, and leaves every other
  episode's empty markers to Scan & Update, so one new episode in a library whose markers were
  never read costs the requests of its own show and not one for every episode of the library.
  Jellyfin makes an episode's segments when its Media Segment Scan reaches the episode, which can
  be after Tabularr asked, so a pass that refreshes, which is Scan & Update, also asks again about
  each episode answered with neither segment, and keeps an episode answered with a segment. A
  pass whose segment requests fail 5 times in a row asks about no more episodes, and they keep
  their empty markers for the next pass. On lab guest 692 with
  Jellyfin 12.4 and Chapter Segments Provider 5.0 on 2026-12-01, Jellyfin's segment scan gave 360
  of 2,037 episodes an intro and 418 an outro, and the first Library Scan of a new data root then
  asked 1,717 segment requests, one for each episode of the scanned TV libraries, which answered
  the markers of 1,704 episodes, 296 with an intro and 319 with credits. The second plain scan
  asked none. Emby marks an intro only through its Premiere intro
  detection, so every chapter of an Emby episode on lab guest 687 was of type `Chapter`, and its
  markers stay null. Emby omits `LocationType`, so its `file_exists` stays null as well, and
  neither server answers `file_accessible`.
- `mediaserver_volumes.volume_number` is the season's `index` on Plex and its `IndexNumber` on
  Jellyfin and Emby. A season an episode names that the season listing leaves out is read by its
  ID in the same pass, so it gets its number as well. Jellyfin 12.4 can file an episode under one
  series item while its season belongs to another: on lab guest 692 on 2026-12-01 the episodes of
  "007 - Road to a Million" and "100 Cooks" sat under the series item of another folder, and those
  of "801 T.T.S. AIRBATS" under a stray series item, so a listing of seasons under the episodes'
  series left out the three seasons their episodes name, as three of 112 seasons on guest 687.
  Jellyfin answered one of those three by ID with nothing, so a season that has no number after
  that read takes the `ParentIndexNumber` its episodes give, and a read by ID that answers none of
  its seasons is no failed page, because a failed page would keep the library's sweep and first
  fill waiting on a season Jellyfin never answers.
- Jellyfin and Emby rate a title with `CommunityRating` and `CriticRating` and answer no IMDb or
  TMDB rating, so the per source rating columns stay empty for them.
- One family serves every media server, told apart by `service`. The expensive part of a
  source is not its sync but the plumbing: the media table's joins, filter and column groups,
  the merge joins, and the statistics. One family gives a new server every column, filter, and
  statistic with no new plumbing.
- `service` is stored on every row although `connections.type` derives it, so a filter or a
  winning-row query says `service = 'plex'` with no join. A deleted key that is added again as
  another type first loses its rows through `MediaServerSweepRepository`, and a live connection whose
  type changes keeps its row and gives up its key, so `service` never disagrees with it.
- A column holding the server's own value starts `remote_`. No column carries a service prefix,
  even one only Plex fills today, because a prefix would force a schema rename the day another
  server can fill it.
- Every remote ID is `TEXT`, which holds Plex's integers and Jellyfin's GUIDs alike. A site
  that orders by one casts it to `INTEGER` first, and the text tiebreak keeps a GUID ordering
  deterministic.
- A satellite row exists only for something the app tracks. A library whose folders do not
  overlap a library path the server serves is never walked, and an item that matches no title
  is never stored. A mirror of a server's whole database is the failure this rule prevents.
- The rows hold no per-user data, such as view counts or user ratings, because those are the
  token holder's values. They hold no artwork URL either. Artwork reaches the browser through
  the app's proxy, and a server token never does.
- An episode row keeps the IDs the server sends for that episode, and a change of one is a
  change the sync writes. Plex sends all three, Jellyfin no TMDB ID, and Emby a TMDB ID for few,
  measured on 2026-11-23. A Plex episode with a `local://` GUID is unmatched and still carries
  the IDs of the match it lost, so it stores none. The IDs come with the listings every walk
  reads, so a walk sends no request for them. They say what the server matched, which can be
  another episode than the file holds.
- `PlexItemMapper::extractExternalIds()` keeps the IDs a Plex item's own agent sent. In a library
  on NFO files, an episode or season whose file names no ID carries its show's IDs, under a GUID
  that is the show's with the season and episode behind it, and it stores none. In a custom
  agent the second provider's IDs follow the first's, with its GUID as a child. Of two IDs of one
  kind the one the item's GUID names is kept, else the first when one other provider sent the
  second. IDs of the other kinds are then dropped, because two providers that disagree may name two
  episodes. An episode whose own agent is not Plex's keeps only the IDs its GUID names or that
  come first of two, because a second provider finds an episode by its number. Measured on
  2026-11-23, Plex 1.43.3.
- `mediaserver_titles.remote_episode_order` holds the ID of the episode order a show sets for
  itself, `remote_episode_order_name` the server's own name for it, and `episode_order` the order
  in the app's `EpisodeOrder` vocabulary. `episode_order_group` is the TMDB episode group's ID
  when the order is one. All four are NULL when the show follows its library's default. Plex's
  IDs are an open list: `tmdbAiring`, `tmdbGroup-<id>`, and an ID per TheTVDB order, and one ID
  carries different names on different shows. Jellyfin and Emby answer the order as a series'
  `DisplayOrder`, which Emby returns in a listing only when its `Fields` names it, so
  `JellyfinFamilyApiClient` names it in a listing of series alone, because naming it in every
  listing would change the URL of every recorded request. Emby answers `Aired` for a series that sets
  no order, so `JellyfinFamilyItemMapper::episodeOrder()` stores an Emby `Aired` as no order.
  `episode_order_read_at` says when Tabularr last read these columns from the server, which a sync
  stamps apart from the row's values.
- `mediaserver_libraries.episode_order` holds the ID of the order a library's shows follow when they
  set none, which a Plex library's own settings hold as `tmdbAiring` or `aired`, and an empty string
  for a library that has no such setting. Plex's list of sections carries no `showOrdering`, so each
  read is one request to the section's `prefs`. A reading of a Plex server's libraries reads it again
  for each library of shows the scan holds whole, so a scan of every library reads them all. A scan
  that reaches a library of shows without holding it whole, such as a first scan of a new install
  or a scan over selected folders, reads it only while the library stores none, which
  `MediaServerLibraryRepository::librariesWithEpisodeOrder()` says, so the Episode Matching card names
  the library's order after the first scan and a later scan asks nothing new. The order is written to
  the library's row with the rest of the listing, by the walk that creates the row or by the update
  of a row that exists. `KeptOrderRepository::keep()` stores it too, from each show's `libraryOrderId` in a read
  of the Set Episode Order in Media Servers dialog, which asked the library's settings for it, and turns a
  show's `tvdbAiring` back into the library's `aired` through `ShowOrder::LIBRARY_ORDERS`. A library
  the scan does not reach, a library it reaches whose order is stored, and a library that cannot say
  keep the stored one. A show on its library's
  default follows exactly the order the library names, measured on Plex 1.43.6 on 2026-12-05: in a
  library set to Alternate, `aired`, it follows TVDB's aired order, which the show's own list then
  names "Deprecated - TheTVDB (Aired)", and in one set to The Movie Database, `tmdbAiring`, it follows
  TMDB's aired order. Plex does not choose an order by the files: files numbered by the other order
  stayed unmatched. The Episode Matching area of Metadata Matches names it as the Set
  Episode Order in Media Servers dialog does, with `ShowOrder::libraryOrderName()`, which takes the name from
  the show's own list, else Tabularr's name, so `tmdbAiring` reads as "The Movie Database (Aired)". It is NULL until a reading fills it,
  and the card then says only that the show follows its library's default. For a library of series, or of series and movies together, in
  Jellyfin or Emby the same column holds the provider the library reads its episodes from, `tmdb` or
  `tvdb`, because those servers set the provider on the library and Jellyfin gives an episode it read
  from TMDB no TMDB ID. `JellyfinFamilyEpisodeSource` works it out from the library's own list of
  metadata sources and the sources the server has installed, and `LibraryEpisodeProvider` reads it for
  the Episode Matching card and for the orders a series can be set to.
- `mediaserver_titles.remote_episode_orders_json` holds every order the server offers for the show,
  each with its ID, its name, and the TMDB order it stands for, in the shape `ShowOrder::listJson()`
  writes. It is NULL where the server offers none, as Jellyfin and Emby do. A scan writes it when it
  fills a show, and `EpisodeOrderPlanner::shows()` writes it again whenever the Set Episode Order in
  Media Servers dialog or its task reads the Plex show, because Plex adds TMDB's episode groups of a show only when
  it refreshes the show, and a plain scan writes the list again only for a show it found new or
  changed, or one in a folder the scan was asked to scan, as `MediaServerUpdateScope` says. Scan &
  Update writes it for every show. An answer with no order keeps the list.
- `mediaserver_entries.shown_episode` says how the server shows a file wrong: `another` episode, or
  `unmatched`. A merge writes it, and a sync keeps it. The Media Table shows it as the Episode Match
  column, whose values are Shows Another Episode and Not Matched.
  [METADATA_PROVIDERS.md](METADATA_PROVIDERS.md#the-wrong-episode-guard) has the rule.
- Plex answers the order among a show's `Preferences`, which `includePreferences=1` adds to a full
  metadata read, and `PlexItemMapper::episodeOrder()` maps it. The `showOrdering` attribute of an
  item is never read, because a change made through another library of the server leaves it
  stale. A walk asks for it in the batch that already reads its shows in full, so the order costs
  no request. On Plex 1.43.3 a batch of 50 shows answered each show's order as a single request
  did, 18 ms and 270 KB over the plain batch. An order change does not always move the show's
  `updatedAt`, so the change feed cannot say whose order to read. A listing carries no preferences, so a listing write keeps the stored order.
  [METADATA_PROVIDERS.md](METADATA_PROVIDERS.md#episode-orders) says which provider follows it.
- Jellyfin sends `0001-01-01T07:53:00.0000000Z` as the `PremiereDate` of an album track with no
  date. `JellyfinFamilyItemMapper` stores a `PremiereDate` or `ProductionYear` whose year is below
  1000 as no date, for Jellyfin and Emby alike, as the Lidarr reader does with Lidarr's
  placeholder.
- Jellyfin and Emby answer a `PremiereDate` as midnight of the day where the server runs, stored in
  UTC. `MediaServerCalendarDay` reads the day out of it for the Originally Available columns and
  the detail panel, so the day is the same for every reader and every server.
- The classes that speak a server's wire protocol keep its name, such as `PlexApiClient` and
  `JellyfinFamilyApiClient`. Classes that hold the shape every server shares live in
  `App\MediaServer`.

## A title in several libraries

A title can have several rows on one server, because a file can live in several libraries.
Plex holds a documentary series in TV Shows and in Documentary Shows as two items. Such a title
sits in two sections, and each of its files has two rows.

- `MediaServerWinningRow` picks the title's row per service: the lowest `connection_id`, then a
  library whose type matches the title's kind, then the lowest `remote_library_id` as a number
  and then as text, then the lowest `id`. A row that matched another work never wins. The
  choice between servers belongs to the merge, which [METADATA_SOURCES.md](METADATA_SOURCES.md)
  describes.
- The winning row reads only a connection in use, so a row of a connection that is off or
  deleted never wins in the merge, the Media Table, a rename, the statistics, or matching, and
  `inUsePredicate()` holds the same rule for a season, episode, or file row. A read of a
  connection's own rows, as the Sources tab makes, passes `everyConnection`. The rows stay stored, and the detail panel shows the row of a connection in use when
  the title has one and the off row otherwise, as METADATA_SOURCES.md
  [A connection that is off](METADATA_SOURCES.md#a-connection-that-is-off) describes.
- A season, episode, or file row follows its title. `subRowWinningIdSubquery()` ranks each row
  by the title row of its connection and library in the same order, so the Media Table, the
  merge, and artwork read every grain of a title from the one item that wins it. A row of a
  library with no used title row ranks last.
- A lone row wins without the ranking. Over the 144,000 files of the second purge's database the
  file grain's join costs about 0.9 s with that shortcut and about 1.6 s when every file is ranked.
- Every winning row lookup names its service through `servicePredicate()`, which writes
  `+p.service` so the planner finds the rows by the title, season, episode, or file they belong
  to, a handful of rows, and never by an index that leads with the service, such as the indexes of
  the date added. A service matches about a third of the table, and on a database without
  statistics for such an index the planner chose it, so a series episode's detail read every Plex
  episode and took about a minute on a library of more than 500,000 files.
  `MediaServerKeyedLookupQueryPlanTest` reads the plans on a freshly migrated database, which has
  no statistics.
- The cast comes from the same item. The sync writes people only from the item that wins the
  title, and a targeted fetch holds a title's people until every item of the title is written.
- The Library column lists every library of the title or file, joined by a comma in library
  order, at the title and file grains and in the detail panel. A Library filter matches a title
  or file any of whose libraries satisfies it. A negated one matches when none does, so
  "Library is not TV Shows" leaves out a title held in TV Shows and Documentary Shows and keeps
  one the server does not hold.
- A count per library can therefore sum to more than the total, and a breakdown that shows one
  says so in its heading. No page breaks media server items down by library yet.

## An item that repeats an NFO file

A server that reads an NFO file Tabularr wrote sends Tabularr's own values back. A row of
`mediaserver_titles`, `mediaserver_volumes`, or `mediaserver_entries` that does is marked by its ID in
`mediaserver_title_nfo_echoes`, `mediaserver_volume_nfo_echoes`, or `mediaserver_entry_nfo_echoes`, which
is Tabularr's judgment of the row rather than what the server gave, and no value of a marked row reaches
the merge. Each table hangs off its row with `ON DELETE CASCADE`. The library walk stores whether a Jellyfin or Emby library reads NFO files in
`mediaserver_libraries.reads_nfo`. Of an album, only a server whose descriptor says `readsAlbumNfo` reads
the file, which Jellyfin does and Emby and Plex do not. The same holds for a tag Fill Missing Tags added to an
album's file, which `NfoFilledMask` masks on Jellyfin's album row alone. [NFO_FILES.md "The loop"](NFO_FILES.md#the-loop) has the rule.

## An item that repeats the Tabularr Metadata Provider

Plex shows in a library whose agent holds Tabularr's metadata provider the text the provider sent, so
that text read back is no source of Plex's own. The sync keeps the IDs of those libraries on the
connection as `mediaserver.provider_agent_libraries`, and in them the merge reads none of the fields
`MediaServerProviderEcho` lists from Plex's rows, while the row's IDs and ratings still count. The row
itself stays, unlike a row that repeats an NFO file, because Plex Series or Plex Movie matched the item and its IDs
are Plex's own. `TitleCastEcho` treats Plex's cast there as an echo too, and a read of Plex,
Jellyfin, or Emby keeps a metadata provider's credits of a title whose every item of those servers
is an echo, in such a library or read from an NFO file Tabularr wrote. Only the items of a
connection in use count there, because a server that is off gives the title no cast.
[METADATA_PROVIDERS.md "What it answers"](METADATA_PROVIDERS.md#what-it-answers) has the rest.

## An item that matched another work

A server item whose IDs disagree with the title's media manager and its metadata providers
matched another work, and no reader uses it. `MediaServerAnotherWork` states the rule as SQL,
and `mediaserver_titles.matched_another_work` stores the answer.

- The references are the title's media manager rows and its metadata provider rows. A provider
  row found by a search no person confirmed is no reference. A provider row fetched by this
  server's own ID is none either, because it repeats the server's answer, and neither is one fetched by
  an NFO file's ID, because a file takes nothing from a server.
- TMDB and TheTVDB IDs are compared. A kind is compared when the item and a reference both
  hold it. The item matched another work when some kind is compared and no ID agrees, so one ID
  that agrees keeps the item.
- An IMDb ID that agrees with a reference's keeps the item too, and one that differs flags
  nothing. A server can hold a second TMDB entry for the same film, as Plex does for 24:
  Redemption (2008), while both sides name its one IMDb ID.
- The sync judges each item it writes, so a Plex item that matched another work writes no cast
  and clears the cast Plex wrote before. Provider credits stay. A title Plex holds in two
  sections takes its cast from the item that wins it, which is never one that matched another
  work. Each credit names the Plex connection whose sync wrote it, so a Plex that is off gives a
  title no cast, and a provider's cast stored beside it shows instead, as CAST_PHOTOS.md
  [Stored credits](CAST_PHOTOS.md#stored-credits) describes.
- Every merge judges the items of the titles it merges again, because a manager or a provider
  may have changed the references. It deletes the season and episode rows of an item that
  matched another work, since they carry the other work's names and dates. A walk writes none
  of them for an item already set aside, because `MediaServerEntryRepository` and
  `MediaServerVolumeRepository` insert a row only when `MediaServerAnotherWork::setsAside()`, the
  test the judge's delete uses, is false, so a walk of an unchanged library writes no row the
  judge then deletes. It also deletes the
  Plex cast of a title whose every Plex item matched another work, as the sync does, and the
  people only that cast named. A first
  scan writes Plex's cast while the media managers run beside it and before the providers, so
  the sync can judge an item before the IDs that decide it exist. A plain walk's new season or
  episode row of a title outside its scope sends the title to the merge too.
- An item newly judged another work owes its title a merge after its data went, written with the
  verdict in one transaction, as METADATA_SOURCES.md "A source's data goes away" describes. A
  title may hold an ID, a year, or a name only that item gave while nothing contradicted it, and
  a plain merge keeps such a value, so the title would keep the other work's TMDB ID.
- An item judged another work and later judged the same work again feeds the merge again, and
  its season and episode rows come back at the next plain sync. The judge empties
  `mediaserver_libraries.last_walked_at` of the item's library in the write that turns it back,
  and the incremental baseline with it, so the freshness gate reads the library as one the app's
  scope outgrew and walks it in full. The stamp trio stays, because the follow-up reads compare a
  file's time with it. An item that names no library marks every library of its connection. The
  cost is one walk of that library. Until then the episodes hold what the other sources give.
- The winning row, the merge, artwork, the detail panel, the Media Table, and its filters skip a
  flagged row. Its server column reads Another Work in the Linked filter, which counts as
  Missing elsewhere, and the "Media Server Matched Another Work" filter preset lists the
  titles. The fix belongs in the server, through its own Fix Match.

On the third purge's database the rule flags 76 items: Plex 56, Jellyfin 15, and Emby 5. Without
the IMDb ID it flagged 135, and 59 of those held the manager's or a provider's IMDb ID. Judging
the whole table takes about 1.4 s.

A Plex, Jellyfin, or Emby item newly judged another work owes its title a fetch with credits from
every usable metadata provider connection, through a `provider-fetch` row of the owed work ledger `scan_owed_work_items` whose detail is `credits`.
The provider's stored answer can be current and hold no credits, because a title with a server's
cast asks for none. The next provider pass that covers the title fetches it with credits even so,
so the title shows the provider's cast. A judgment from the sync, one from the merge, and a clear of
a server connection's data owe it. The merge's clear takes only the cast of the server whose items
all matched another work, so a title Plex and Jellyfin both hold keeps the cast of the one whose
item is the title.

## Which servers serve a path

Each library path names the media servers that serve it in `media_servers`, a list of
connection keys, the way it names its media manager. An empty list is None, and no reader takes
it to mean every server. `MediaServerPathPolicy` answers which paths a connection serves, and
the sync, the notifier, the owed reads, the folder watch status, and the no-match health
check all read it.

Library paths that cannot be read are no answer, never paths that name no server, because
`LibraryPathCache::getAll()` returns the failure and keeps only a read that worked. A sync then
ends the connection's pass before it reads the server, as a paused pass ends, so it writes no row,
neither clears nor records the no-match verdict, and the sync task's result says that Tabularr could
not read its library paths. The next sync reads the paths again. The owed reads end, record, and
move no row, the folder watch status turns Unknown, as it does when the server's libraries cannot be
read, because a status found earlier would read as what Test Connection found, the no-match health
check shows its Not checked row, and a scan leaves no media server out.

A check mark is the user's permission. The server's own library folders still narrow it, because one
path can be held only in part by a server: a library path `Videos` can hold `Videos/Movies` on
Jellyfin while only Plex holds `Videos/Chinese`. The sync's overlap gate and the owed-read
folder check keep that narrowing.

- A scan of some folders leaves out each server type that no library path over them names, see
  LIBRARY_SCAN_CONTRACT.md
  [A scan asks only the media servers its folders name](LIBRARY_SCAN_CONTRACT.md#a-scan-asks-only-the-media-servers-its-folders-name).
- A scan over selected paths reads, on each server it asks, only the titles in its paths, through
  `MediaServerSyncPipeline::syncInsideFence()`: by the server's ID, else by an ID the change feed
  gave, else, on Jellyfin and Emby, by its TheTVDB or TMDB ID through `AnyProviderIdEquals`,
  else by its name in the libraries that hold its folder. It never walks, counts, or proves a
  library complete, see LIBRARY_SCAN_CONTRACT.md
  [A scan over selected paths stays inside them](LIBRARY_SCAN_CONTRACT.md#a-scan-over-selected-paths-stays-inside-them).
  A library whose every path the scan holds is the exception: `syncFencedConnection()` reads the
  server libraries over it as a scan of every library does, through `syncDispatched()`, see
  [A scan of a whole library](LIBRARY_SCAN_CONTRACT.md#a-scan-of-a-whole-library).
- When a path is entered or changed in the library dialog, `MediaServerFolderCheck` asks every
  usable server at once which folders it holds, through `ConnectionRootFolderProbe`, and checks
  the servers that hold the path or part of it. An existing path opened unchanged shows the
  results and keeps its check marks. A server that cannot be reached is not checked.
- A media server added later joins no path by itself. Its connection dialog shows a Library
  paths step with the same check, and Add writes it into each checked path. Add also queues
  Get Latest from that server over the libraries of those paths, and the next plain scan that asks
  the server reads a library it has not settled from that server alone, see LIBRARY_SCAN_CONTRACT.md
  [A connection added after a library's first scan](LIBRARY_SCAN_CONTRACT.md#a-connection-added-after-a-librarys-first-scan).

## How the app reads a server

`MediaServerSync` calls the adapter's `MediaServerSyncAdapter` for the scan, the parallel lanes,
and the sync tasks, and `MediaServerSyncPipeline` holds what every server shares.

A plain walk passes the freshness gate. `mediaserver_libraries` stores each library's
`remote_updated_at`, `remote_scanned_at`, and `remote_content_changed_at`, opaque stamps the
server reports, and `MediaServerLibraryState::isFreshAgainst()` compares them for equality with
the stamps it reports now. Any difference, a stamp that moved back after a restore included,
or a different `uuid`, walks the library. A library that has not changed costs one listing
request and no walk.

- A new file Plex has not ingested yet leaves the stamps alone, so the walk waits until Plex
  reports the change, rather than re-walking for a gap only Plex can fill. A gap gate on
  missing satellite rows was rejected for that reason, and for files a server never indexes,
  which would walk every time.
- The stamps advance only after a complete walk of that library, with no failed page.
- Plex fills all three stamps. Jellyfin and Emby report no library version, so their stamp is
  the newest item's `DateCreated` from a one-item probe. Their walk can resume from an
  incremental baseline, `remote_saved_watermark` with `walked_entry_total`, which is why their
  Get Latest action forces a full walk.
- A walk that sweeps records the baseline. A full walk that does not sweep, as a first scan's
  pass or a read of Get Recent Changes from Managers and Servers, records it in place of an
  absent or a stored one when it saw as many distinct items as the server counts, no page failed, and the
  library holds no row this run did not see, which is a row a sweep would delete. A stored count
  that once fell behind the server therefore heals at the next full walk, rather than sending
  the library to a full walk on every run. A walk whose count differs from the server's logs
  both numbers at info, because that library is then walked whole again.
- The filtered walk counts an item as added when its `DateCreated` is after the baseline, and
  Jellyfin and Emby take `DateCreated` from the file's modified time, which an import keeps. An
  item older than the baseline also counts as added when Tabularr first stored its rows after the
  baseline, so a movie moved in with an old file time no longer sends the library to a full walk.
  LIBRARY_SCAN_CONTRACT.md
  [A plain scan removes the stale rows of a library its count check walked in
  full](LIBRARY_SCAN_CONTRACT.md#a-plain-scan-removes-the-stale-rows-of-a-library-its-count-check-walked-in-full)
  holds the rule.
- Emby shows a request that names a user only one of the items that share a
  `PresentationUniqueKey`, while the count of a library names no user and counts each of them. On a
  lab clone of Emby 4.9.5 on 2026-11-29, eight episodes of one show that Emby had all numbered
  S01E01 shared a key, and two copies of one movie with the same TMDB ID shared another, so Emby
  counted 1,186 episodes and 113 movies and listed 1,179 and 112 to the administrator. A walk that named the user saw fewer items than the count after every change of
  the count, recorded nothing, and walked the library in full on every later pass, and it never
  read the folded items. So on Emby every listing of movies, episodes, and tracks, the walk, the
  filtered walk, the episodes of one series, a batch of movies fetched by ID, and the read of
  saved items of Get Recent Changes from Managers and Servers with its counts, names no user, as
  the count does. Emby applies `MinDateLastSaved` before it folds, so the read of saved items for
  the administrator missed a change only when two items that share a key were saved since the
  last read, as when Emby refreshes a show or a movie, and it was given one of the two. On lab
  guest 616 on 2026-11-29 it was given one of two copies of a movie saved again, and a read with
  no user was given both. Only series, seasons, and albums name the administrator for their
  `ChildCount` and `RecursiveItemCount`, which a movie, an episode, or a track does not carry.
  Jellyfin 10.11.11 listed and counted the same movies and episodes with or without a user, so its
  requests name the user, but it folds series the same way. On lab guest 1095 on 2026-12-08 it had
  matched three series folders to one show, so they shared a key, and it listed and fetched only one
  of the three to the administrator while each folder's episodes named their own series. So the walk
  of a TV library, on both servers, reads by ID with no user each series its episodes name that the
  listing left out, and that series' title row lacks only the season and episode counts. A deletion still shows, because when Emby deleted the one episode of the eight it
  showed the user, the count with no user fell by one while the user's count did not move.
- A TV library whose count check fails is checked show by show in place of a full walk, through
  `JellyfinFamilySyncService::checkEachShow()`. One listing names every show with its
  `RecursiveItemCount`, which needs the administrator as the user, and each count is compared with
  the episodes Tabularr holds a file row of for the show, which
  `MediaServerTargetRepository::showEpisodeRows()` counts. Only a show whose count differs is read
  again, by its ID, in the three requests of a targeted show, the series item first, so a show the
  server no longer holds costs that one request, and the pass removes its stale rows
  when it may remove rows. A show that changed in the last five minutes waits, and the library's
  count is recorded only when every show adds up. LIBRARY_SCAN_CONTRACT.md
  [A differing count reads only the shows that differ](LIBRARY_SCAN_CONTRACT.md#a-differing-count-reads-only-the-shows-that-differ)
  holds the rule, the measurements, and when the library is walked in full instead.
- A Jellyfin movie or music library whose count check fails only because of items Jellyfin
  created and has not saved yet waits for the next run in place of a full walk, through
  `JellyfinFamilySyncService::awaitsUnsavedItems()`. Jellyfin writes a new item's row before its
  first metadata refresh stamps `DateLastSaved`, so the count holds the item while the filtered
  walk does not return it, and one listing of the newest items by `DateCreated` names the items
  created after the filtered walk's bound that the filtered walk did not return. The library
  waits when they are at least as many as the items the count holds over. The same section of
  LIBRARY_SCAN_CONTRACT.md holds the rule and the measurement.
- A plain scan of a Plex TV section whose stamps moved checks it show by show the same way, through
  `PlexSyncService::checkEachShow()`, from each show's `leafCount` and the episodes Plex updated
  since the section's stored `updatedAt`, and reads again by rating key only a show whose count went
  up, that Plex updated later than the `updatedAt` Tabularr stored for the show or the episode when
  it last read it, or that holds a file no row of Plex names yet. The episodes are asked for with
  a margin of five minutes before the newest change the last check saw, and without it when the
  section's stamps did not move since, so a scan's second check reads no show its first check read. The list of shows carries
  no folder, so one batch read of the shows Plex added or changed since gives the folders of the
  shows Tabularr holds no row of. It stores the section's
  stamps through `MediaServerLibraryWalk::checked()`, which leaves the time of the last full walk
  as it was. Scan & Update, a section that holds a title the change feed named, and a section
  whose changed shows cost more to read one at a time than a walk are still walked in full. The
  same section of LIBRARY_SCAN_CONTRACT.md holds the rule.
- A full walk that the count check started, and that saw every item the server counts but left
  rows of items the server removed, may remove those rows of that one library on a pass that
  does not sweep, when the pass asks for it, and then records the count. A plain library scan and
  Get Recent Changes from Managers and Servers both ask for it, because those rows are the
  server's own listing rather than media identity and the walk proved it saw every item. A
  library the pass did not walk in full keeps its rows. LIBRARY_SCAN_CONTRACT.md
  [A plain scan removes the stale rows of a library its count check walked in
  full](LIBRARY_SCAN_CONTRACT.md#a-plain-scan-removes-the-stale-rows-of-a-library-its-count-check-walked-in-full)
  holds the rule.
- A filtered walk whose listing is longer than one page and holds more than half of the
  library's items goes to the full walk after its first page, because the full walk reads the
  whole library in about the time the filtered walk reads that part of it, and the count check
  would send it there afterwards. While a server saved its whole library again, a filtered walk
  of two thirds of a large library's episodes took 6 minutes before the full walk read them all.
- An unfiltered music walk counts each album's tracks itself and asks for album pages without
  `ChildCount` and `RecursiveItemCount`. Emby 4.9.5.0 took 30.7 s for an album page of 500
  with them and 0.6 s without. A walk that lost a track page asks for them as before.
- The merge covers only the titles the run touched or swept, so a walk that changed three
  titles does not merge the whole connection, and a run that touched none merges nothing.
- A page that fails, or that comes back with no items while its total says more follow, is asked
  for once more after `SettingsRegistry::MEDIASERVER_PAGE_RETRY_WAIT_SECONDS`, on Plex,
  Jellyfin, and Emby, through `MediaServerSatelliteWriter::timedFetch()`. The first failure is
  logged at info with the page's offset, and only a page that fails twice counts as failed. A page
  the server refused as a request, a client error other than 408, 425, and 429, which
  `ConnectionFailure::refusesTheRequest()` reads, counts as failed at once and is not asked for
  again, because the same request gets the same answer. Jellyfin 10.11.11 and 12.4.0 answer
  HTTP 400 to every listing under a parent ID they no longer hold, and the second request got the
  same 400 each time.
- A walk with a failed page skips the stale sweep, so a partial read never deletes rows.
- A server's title row stays while the server lists the title, also after a library scan found
  every file of the title gone, as when a movie's video or a series folder went away. A movie, a
  show, or an album the server lists whose files match no file Tabularr tracks takes the title its
  stored row already links it to, through `MediaServerSatelliteWriter::storedTitleOf()`, so the pass
  writes the row again and the sweep of the rows the pass did not see keeps it. A walk whose files
  matched nothing in a library still reads that library's shows and albums when the connection holds
  a title row there, which `MediaServerSatelliteWriter::holdsTitlesIn()` answers. The row goes once
  the server no longer lists the title: the sweep of a walk that did not list it, or a read by ID
  that the server answers without it. The request a library scan sends afterwards reads the row to
  know the server holds the title, so the server gets a library scan of the title's folder and not of
  its whole library, where its rules allow one. An item that no row links to gets no row, so the sync
  still decorates the library rather than mirroring the server. The season, episode, and file rows of
  the files that went go as before: a scan removes the server's file rows of a missing file, and the
  sweep removes the season and episode rows the pass could not place on a tracked file.
- A walk places each page it failed in the library it was reading, through
  `MediaServerSyncStats::placeFailedPages()`, so a plain scan that reads a server's libraries for
  their first fill keeps open only the library whose read failed and closes the others, and the
  next scan reads that one library again and not the whole server. A failed page outside a
  library walk, such as the list of libraries or a fetch of titles by ID, keeps every library of
  the connection open. See LIBRARY_SCAN_CONTRACT.md
  [A connection added after a library's first scan](LIBRARY_SCAN_CONTRACT.md#a-connection-added-after-a-librarys-first-scan).
- A library the server no longer lists loses its row in `mediaserver_libraries` on every pass
  that is not fenced, and its rows in the satellite tables on a pass that sweeps, because no pass
  walks it again and so none of its rows is seen. `MediaServerSweepRepository::removedLibraryIds()`
  names those libraries from the satellite rows. A server that lists no library at all is more
  likely starting than emptied, so its empty list removes neither a satellite row nor a row in
  `mediaserver_libraries`, whose stamps the next pass needs to read changes only.
- Paging is by offset, so an item the server removes or adds between two pages moves the later
  items one place, and an item at the page boundary can be passed over. Every walk and every
  read of one show's or one artist's items, on Plex, Jellyfin, and Emby, starts each page after
  the first on the last item it already read, and a page that does not start with that item's
  ID, Plex's rating key or Jellyfin's and Emby's `Id`, means the listing moved. That catches one
  item removed before the boundary while another joins after it, which leaves the total as it
  was and which a check of the total misses. A page that holds fewer items than asked and ends
  before the total it sends disagrees with its own count, and counts as a move too, because a
  walk that ended on it would pass over the rest of the listing.
- An item the read has read already counts as a move too. With no order asked, Jellyfin, Emby,
  and Plex list a movie library by sort name, and Jellyfin and Emby move a renamed item at once,
  measured on a lab clone of Jellyfin 10.11.11 and Emby 4.9.5 on 2026-11-29. One rename across
  the page boundary moves the item at the boundary, which the walk sees. Two renames between two
  pages, one of an item already read that now sorts after the place and one of an item not yet
  read that now sorts before it, leave the item at the boundary where it was, so the walk reads
  the first item twice, passes over the second, and still reads as many items as the server
  counts. Only the item read twice shows that the listing moved. Plex kept its paged order
  through such renames for the whole read. The count check counts each item once as well, so a
  walk that passed over an item never adds up to the server's count.
- A Jellyfin or Emby library walk asks for its items by sort name and more keys,
  `SortName,Name,DateCreated` on Jellyfin and `SortName,Id` on Emby, and checks each page by the
  run of items at the end of the page before that share every key the walk asked for, the names
  folded to lower case. Jellyfin 10.11 ignores `Id`, and it returns the items that share every key
  asked in another order on each page, because its database keeps only the first items of the sort
  that a page reaches. Thousands of tracks can share one sort name, but items that share a sort
  name, a name, and the date they were added are as good as never more than a page holds, and
  no two Emby items share a key, because no two share an ID. On a lab clone of Jellyfin on
  2026-12-06, a music library of 7,000 tracks of one sort name was read in full this way, where a
  walk that checked by sort name alone stopped at the 8 MB bound below and left it partial. A
  music library in which many tracks share a sort name therefore put another track at the page
  boundary on every walk, at the same offset in every run, so a walk that started each page on
  the last item read saw a move there and never finished the library, measured on a lab clone of
  Jellyfin 10.11.11 on 2026-11-29 with 1,201 tracks of one sort name. Each page after the first
  starts at the first item of that run, and the run comes back on the next page as a set, in
  any order, followed by the items that sort higher. A page the run fills is asked again from the
  same place with twice as many items, up to 32 times the page size, and a longer run counts as a
  failed page. A grown page is also bounded by its bytes: the walk judges the size of the larger
  page from the bytes and the items of the page before, and a page that would pass
  `SettingsRegistry::MEDIASERVER_TIED_PAGE_MAX_BYTES`, 8 MB, counts as a failed page too, with a
  warning on the Events page, and the walk goes on with the next library. A page of 8,000
  episodes was about 18 MB of JSON and took about five times that once decoded, so a stand-in
  that gave thousands of episodes one sort name ended Finish Media Server Reads at its memory limit
  before the bound. The listing moved when the next page does not open with as many items of that
  sort name as the run held, when the page on which the run ends lacks an item of the run read
  before, or when it lists an item outside the run that the walk read already. Emby kept its order
  for movies, episodes, and tracks with or without an order asked, and Jellyfin kept it for movies
  and episodes, but every library walk on both servers pages this way, because the check passes
  on a server that keeps its order and costs only the run's items read a second time, which are
  a few per page when sort names rarely repeat. Each page after the first also asks for the item
  before the run, and the listing moved when that item no longer sorts where the walk left it, so
  an item removed before the page boundary cannot move an unread item of the run off the next
  page with every other check passing. A walk that ends also compares the distinct items it read
  with the listing's total, and reads the library again when they differ. The other reads of one
  series and every Plex read start each page on the last item read, as above.
- A read ends on a page that holds fewer items than asked and reaches its total, or that brings
  nothing new. A full page that reaches the total is followed by one more request, because a
  server that counts fewer items than it lists would otherwise end the read at its count, and
  when that count fell on the end of a page the read would have seen exactly as many items as
  the server counts and passed as a read of the whole library, whose unread items would then
  lose their rows. The items past the count are read like any others, so the count check sees
  that the walk read more items than the server counted, and records and removes nothing.
- A moved listing stops that read and is no failed page. A Jellyfin or Emby library walk reads
  the library once more: the filtered walk goes to the full walk, a full walk walks the library
  again, and only a second move in one library counts as a failed page. Every other read goes
  through `MediaServerSatelliteWriter::eachListedItem()`, which reads the one listing that moved
  once more from its start, and a second move of that listing counts as one failed page. That is
  each Plex section listing, of which a show section has three, its episodes, seasons, and
  shows, the episodes of one Plex show, the tracks under one artist folder of Plex, and the
  episodes and the seasons of one Jellyfin or Emby series. An item the first read applied is
  applied again by the second, which finds the row it wrote the first time.
- The second read does not stop at a second move. It goes on to the end of the listing from the
  page where the move showed, through `eachPage()` with `readsOnPastMoves`, so every item it
  reaches is read, and the passes after it run too, such as a show library's seasons and series
  and a music library's albums. Each page then starts after the last item read when that item is
  still on it, and is applied whole when it is not, which can apply an item twice or pass over one
  that moved, so the read still counts one failed page, removes nothing from that library, and
  does not mark it as read, and the next run reads it again. A music walk whose track listing
  moved asks the server for each album's track counts, because its own count of the tracks it
  read may be off. Before this rule the read stopped at the second move, and the rest of the
  library waited for the next run.
- A property test in `MediaServerSatelliteWriterTest` reads 3,000 listings through
  `eachListedItem()` while items join and leave between any two pages, and every read went on
  until a page reached the end of the listing as the server then counted it.
- A property test in `MediaServerSatelliteWriterTest` pages 3,000 listings while items join and
  leave at random places, through both the walk and `eachListedItem()`, and every item that
  stayed in a listing was read or the move was reported. `PlexSyncServiceTest` runs the same
  property over the walk of a Plex movie section with a sweep, and no seed removed the row of a
  movie that stayed in the section, where the walk before this rule removed one in seed 5. In the
  production run of 2026-11-28, twelve episodes removed between two pages made the whole run
  Completed with errors.
- Every paged read names its items' keys, because `MediaServerSatelliteWriter::eachPage()` takes
  no read without them, so an item added or removed before a page's end shows by the overlap as a
  moved listing, whatever the total does, and an empty page short of its own total counts as moved
  too. A page at another offset than asked counts as a failed page, because its items repeat
  another page's. Plex reports `offset` and Jellyfin `StartIndex`, and Emby reports none, so a
  page at another offset than asked counts as failed on Plex and Jellyfin.
- A Plex listing with no `totalSize` has no total, because `size` counts the page alone. The walk
  reads on until a page holds fewer items than asked and counts as partial, so its sweep deletes
  nothing. A watch history save fails on such a list, and the other readers page on to a short page.
  `PlexApiClient::hasMore()` decides it.
- The libraries an account sees on Jellyfin or Emby are believed only as a whole list.
  `JellyfinFamilyApiClient::getUserViews()` fails on an answer with no `Items` list and on one with
  fewer rows than its `TotalRecordCount`, because a watch history save takes an account with no
  library for one that watched nothing.
- A walk writes a satellite row only when a value differs, and records an unchanged row as seen
  in a TEMP table for the sweep. A sweep whose record is gone deletes nothing.
  [LIBRARY_SCAN_CONTRACT.md](LIBRARY_SCAN_CONTRACT.md#a-pass-writes-only-what-changed) has the
  mechanism.
- A plain scan's walk updates only the titles the scan found or changed, inserts any new row,
  and leaves every other title's stored rows to Scan & Update. Plex reads full metadata only
  for the titles it updates.
- A Plex listing names at most two genres, so a listing write keeps the stored genre list, and
  the enrichment batch writes the whole list.
- `last_walked_at` says when the library was last read in full, and the app-scope staleness
  check compares it with the files the app added since.
- A filtered walk that adds up still goes to the full walk when a media file Tabularr started
  tracking since `last_walked_at` holds no row of the server and may be an item the server
  saved before the stored watermark, because the filtered listing never returns such an item.
  `MediaServerTargetRepository::hasUndecoratedFilesAddedSince()` answers that. It leaves out a
  file that accompanies media, such as a subtitle, an NFO file, or an image, because none of
  them ever gets a server row. It also leaves out a file whose mtime is newer than the stored
  watermark by more than `SettingsRegistry::MEDIASERVER_WALK_NEW_FILE_CLOCK_MARGIN_SECONDS`,
  an hour, because a file written after the watermark cannot be an item the server saved
  before it, and the filtered listing holds every item saved since. The watermark is the
  server's clock and the mtime is the writer's, which the hour covers. The mtime is when the
  file was written, not when it reached the folder, so a file moved in with an old mtime keeps
  the full walk, and so does one dated later than now. A file changed in place after the
  watermark is taken as new, and the server saves its item again when it next scans the file,
  which the next filtered walk lists. A proven filtered walk whose listing started after Tabularr
  tracked such a file, which a file ID no greater than the newest one read before the listing
  says, and found no item for it keeps the file in `runtime.mediaserver_file_absences`
  with the watermark it read from, through `MediaServerTargetRepository::recordFileAbsences()`,
  and the check measures the file against that watermark until the server lists it, so the
  next walk, whose watermark the first one moved past the file's mtime, does not read the
  library in full for a file the server still has not scanned. The row goes when the server
  lists the file or the file is no longer live, and the no-match check ends every row of its
  connection. Before 2026-11-29 every new file counted, so the 9 files
  of a small scan, which Jellyfin had not scanned yet, sent four large libraries to a full
  walk that could not find them.
- On a server whose change feed the scan read up to the present, the run carries a
  `MediaServerWalkCover`, and both that check and the stamp gate's check for files Tabularr
  tracked since `last_walked_at` leave out a new file whose title the feed did not name,
  whatever its mtime, because the server has not scanned it yet. The cover keeps a file under a
  title the feed named, a file under a title the pass walks without having asked the server
  about it by an ID or a name search, and every file of a library the scan fills for the first
  time on that server. The stamp gate is shared, so the rule holds for Plex as well, and Plex
  has no filtered walk of its own to check. A scan's lanes, a feed read that stopped early, a
  server that saved most of its items again, a failed feed, and a server with no feed carry no
  cover. See docs/LIBRARY_SCAN_CONTRACT.md "A file the feed does not name is not on the server
  yet".
- `ScanFeedFollowUpDuty` in the background runner starts Get Recent Changes from Managers and
  Servers about 60 and 300 seconds after a scan that left files waiting for a server whose feed
  Tabularr reads, `SettingsRegistry::SCAN_FEED_FOLLOW_UP_DELAYS_SECONDS`, and skips a run when
  nothing waits, when a scan or the task is queued or at work, or when its time passed more than
  `SettingsRegistry::SCAN_FEED_FOLLOW_UP_WINDOW_SECONDS` ago. It keeps nothing between ticks and
  reads the last finished scan and the waiting rows each time.
- A plain pass searches for the titles it holds no item ID for, and for those whose stored item
  is gone, by name, in batches of `SettingsRegistry::MEDIASERVER_MAX_LOCATED_TITLES`, 25. It
  walks their libraries instead only when more than one batch is priced at a walk of those
  libraries or above, each title at two fetched items, or when the titles number more than
  half of `MEDIASERVER_MAX_TARGETED_ITEMS`. A title is searched for under the name Tabularr
  stores for it, and a title with no stored name under its folder's name. When the full name
  finds no folder, the part before its first colon or spaced dash and then its two longest
  words are searched for, because Jellyfin and Plex match a term as a substring of their own
  name, and a folder name has lost the colons, slashes, and apostrophes the server's name holds.
  On Emby a title with a TMDB ID is first asked for by that ID with `AnyProviderIdEquals`, and the
  names are searched only when that places nothing. Jellyfin ignores that filter, so it is asked
  by name alone.
  A title with no path, or no movie or series kind, is left out alone and keeps the walk for
  itself. A movie a search finds is placed by its file's folder or by the file itself, through
  `MediaServerTitleLocation::moviePlaces()`, because a film kept loose in a movie path has its
  file as its title path and no folder of its own. Plex is asked about the folder first and the
  file only when no folder matches. LIBRARY_SCAN_CONTRACT.md
  [A scan that dies owes the next scan its files](LIBRARY_SCAN_CONTRACT.md#a-scan-that-dies-owes-the-next-scan-its-files)
  holds the rule, where it lists the three read paths of a plain pass.
- A library path that newly names a server which already serves its library forgets that
  server's fill record of the library, through `LibraryConnectionServing`, so the next plain
  scan reads the library on that server as a first fill. A path moved from another library where
  it named the same server is not new to the server, so the library it joins takes the server's
  record of the library it left, and of its own when the server served it before, through
  `MediaServerLibraryFills::carry()`. It is a first fill only when one of those had no record.
- An owed read that waits on a library compares the same stamps, read by
  `MediaServerSyncPipeline::libraryMarks()` through the adapter's `libraryState()` with no walk
  opened. Plex's come with the listing, and the Jellyfin family's cost its probe. The adapter's
  `libraryScannedThrough()` reads one stamp as a time, Plex's `scannedAt` or the Jellyfin
  family's newest `DateCreated`, which a first fill compares with a file's mtime. It is the one
  place a stamp is compared other than for equality. The marks also give the mark of the state
  the library's last complete walk stored, which a first-fill file newer than that walk waits on. The adapter's `libraryScanStamp()` gives
  the stamp that moves when the server scans its folders. Plex's is `scannedAt`. The Jellyfin
  family's joins the end of the last completed `RefreshLibrary` run from `/ScheduledTasks`, read
  once per listing, with the library's newest `DateCreated` and item count from the probe, read
  once per library, because a library scan of one library and the path scan Sonarr and Radarr ask for
  run no task and move only the items. A move of any part both stamps give counts as a library
  scan, so a scan that changed nothing in the library is counted only when it ran the task. A failed Jellyfin family probe gives no
  library state, which an owed read takes as no answer. On a connection whose change feed the scan
  read up to the present, the feed rather than the mark decides whether such a row is read: a row
  joins the scope when the feed named its title, and a row whose mark moved but whose title the feed
  did not name only counts the server's scan, in `MediaServerOwedReads::heedFeeds()`.
  [LIBRARY_SCAN_CONTRACT.md](LIBRARY_SCAN_CONTRACT.md#a-server-that-is-not-watching-waits-on-its-librarys-next-scan)
  covers the rows.

A scoped pass fetches the titles it knows by remote ID when that costs less than walking their
libraries, which `MediaServerScopeDispatch::decide()` weighs from the descriptor's
`scopeCosts`. A scan over selected paths walks only the libraries it holds whole, so the weighing
decides the passes of a scan of every library, of the libraries a scan holds whole, and of the
tasks that read changed titles. The unit of fetch is the remote item, not the title, because a title in two
libraries costs two fetches.

- A title is fetched only when every remote item it has is a movie or a series,
  `MediaServerSyncPipeline::TARGETABLE_KINDS`. A title with any other item is walked, because a
  partial fetch must not look complete.
- A music library in scope is read by artist instead of walked. Jellyfin and Emby then check
  that every album Tabularr holds under those artists came back, and walk the library when one
  did not, except an album whose files are all newer than the server's last scan of the
  library, because the server cannot list it yet. Its files wait for the server's next scan, so
  a new album does not cost a walk of the whole library. A new album whose folder the server's
  change feed named is one the server has scanned, so it must come back, and the library is
  walked when it does not, because the server then credits it to another artist. An album that comes back short of a
  track Tabularr tracked since the library's last full walk is read once more, because Emby
  leaves a track with a guest artist out of the listing by album artist. The read is of the
  server's album that holds a track the server listed in the same folder, and the library is
  walked when the album is still short. Plex reads the albums in scope of a music section by
  their Plex IDs, which the change feed gives for each changed track and Tabularr stores for each
  album Plex listed before, and checks that the answer holds every album it asked for and no
  other. A Plex that ignores the filter answers with every track of the section, so an answer with
  an album it did not ask for, an album left out, or an album with no Plex ID yet makes the pass
  read by artist folder instead: it lists the tracks Plex holds under each folder's path, because
  Plex files a folder under the artist its tags name, which need not be the folder's name. It
  never walks the section for an album Plex did not list.
  [LIBRARY_SCAN_CONTRACT.md](LIBRARY_SCAN_CONTRACT.md#fetching-less-is-only-allowed-when-the-pass-can-prove-it-fetched-enough)
  states the rule.
- The forced fetch sweeps the rows it did not see only for the pairs of title and library it fetched, so
  a title held by two libraries keeps the other library's rows. A row with no library is never
  swept, and any failed request skips the sweep.
- A fetch whose server answers that it no longer holds a stored ID removes that one title row at
  once, in a plain pass too, through `MediaServerSweepRepository::removeGoneTitleRows()`, so the
  next read of the title does not ask for the gone ID again. Only an answer counts: a 404 from
  Plex that a request for its identity then confirms, and a read by IDs on Jellyfin and Emby that
  succeeds and leaves the ID out. A failed request, a timeout, and a server that is down remove
  nothing. The title's row of the same server in another library stays, because only its own ID
  was answered as gone, and its volume, entry, and file rows stay for a full pass's sweep. Lab
  guest 626 showed the row removed on Plex, Jellyfin, and Emby on 2026-11-29, and kept while
  Plex's read timed out and while Plex was down.
- The merge runs over exactly the fetched titles, and a fetch never advances a library's stamps.
- A scan and Get Recent Changes from Managers and Servers hand the pass the titles each
  connection's change feed named, in `MediaServerSyncRequest::$feedTitles`, with every item ID
  the feed gave each title, and they join that connection's scope alone. A walk reads
  a library that holds one of them whatever its stamp says, because Jellyfin and Emby stamp a
  library with its newest item, which an edit of an item already there leaves as it was.
- A title the name search would look for, because it has no stored ID or the server no longer
  holds the one stored, is fetched by the item IDs the change feed gave for it instead, a movie's
  own ID or an episode's series ID, from the one library of the title's kind whose folders hold
  it. A movie folder that holds two release files gives two IDs, because Jellyfin and Emby list
  it as two movie items, and both are fetched, which a name search cannot do, because it finds two
  items for one folder and stops as ambiguous. A title with two such libraries, and one whose ID the server no longer holds either, is
  searched for by name as before. A title with no kind, which a library path with no media type
  and no media manager gives, takes the kind of the one server library that holds its folder, so it
  is fetched by the feed's ID as well, but when two libraries hold the folder, or none does, or the
  one that does holds music or no kind, the title is walked, because the search by name needs a
  kind too. Plex's change feed gives a movie's own rating key, an episode's show, its
  `grandparentRatingKey`, and a track's album, its `parentRatingKey`, so a movie whose file Plex
  replaced under a new rating key is fetched by that key rather than by a walk of its section,
  and an album Plex listed for the first time is read by that key with the other albums in scope. LIBRARY_SCAN_CONTRACT.md
  [A scan reads what each media server says changed before it reads the
  server](LIBRARY_SCAN_CONTRACT.md#a-scan-reads-what-each-media-server-says-changed-before-it-reads-the-server)
  holds the rule.
- Plex's change feed, `PlexChangeFeed`, asks every movie, show, and music section with a folder that
  a library path covers, in whole or in part, for its items updated since the cursor on every read,
  one request a section while nothing changed. A section no library path covers holds no file
  Tabularr reads, so it is not asked and keeps no stamps, and once a library path covers it, it is
  asked both questions below from the cursor's moment, as a section Plex added since is.
  `RecentChangesSync` decides which folders count through `ConnectionChangeQuery::$readsFolder`,
  from the connection's path mappings in both directions, so a mapping that names only a folder deep
  inside a section still counts the section. The section is asked on every read because Plex
  moves neither the section's `updatedAt` nor its `contentChangedAt` when it refreshes an item's
  metadata, which moves only the item's own `updatedAt`. Only a section whose two stamps moved is
  also asked for its items added since the cursor, because a file Plex adds moves
  `contentChangedAt`, and that second question names the items Plex has not matched, which carry
  no `updatedAt`. A label or summary edit moves no `updatedAt`, the item's included, so the feed
  cannot name it, and the next Scan & Update reads it. Plex's album listing carries no labels, so a
  walk of a music section asks which albums carry any label, with the `label=` filter and a comma
  list of the label catalog's keys, and reads only those albums in full, as
  [TITLE_TAG_SYNC.md "Identity and catalog"](TITLE_TAG_SYNC.md#identity-and-catalog) says. A refresh or a media analysis moves the
  `updatedAt` of each item whose stored data it changed, and of no other, so a second refresh of
  935 movies whose metadata had not changed saved one. A lab Plex with its metadata agents online
  showed all of this on guest 1084 on 2026-12-08, and showed that the first read of an item by
  `/library/metadata/<id>` sets its `updatedAt` to that second, once.
- A caller with a time limit gives the pass a `MediaServerSyncRequest::$mayGoOn` check. The fetch
  asks it between batches of about `MEDIASERVER_TARGETED_STOP_BATCH_SECONDS`, 15 seconds, of items
  at the descriptor's cost, and a walk asks it between libraries. A pass told to stop fetches or
  walks nothing more, marks its stats as stopped early, and leaves the caller to read those
  titles again, as Get Recent Changes from Managers and Servers does with the part it stopped in.
- A pass notes the folders on this machine of each library whose walk answered every change of
  the library up to its start with no failed page, through
  `MediaServerSyncStats::noteWalkedFolders()`. That is a walk to its last page, and a Jellyfin or
  Emby filtered walk that read its whole listing, whether it proved itself, waits for items the
  server has not saved yet, or was followed by the check of each show. A read of the albums of some
  artists, a fenced pass, and a walk that failed a page note none. Get Recent Changes from Managers and Servers keeps
  them for the rest of its run, so a later part of the same changes reads again only the titles
  it names in other libraries and walks no library twice. LIBRARY_SCAN_CONTRACT.md
  [A run walks a library at most once](LIBRARY_SCAN_CONTRACT.md#a-run-walks-a-library-at-most-once)
  holds the rule.

Setup's First Scan step reads no item. `ConnectionLibraryFileCounts` asks each library for its
totals: Plex's `totalSize` on a one-item page per item type, and Jellyfin's and Emby's
`TotalRecordCount` with `Limit=0`. A movie library costs one request, and a series or music
library two, its files and its titles. A library with a folder outside the folders that wait for
their first scan costs none, and the servers are asked one after another only while a folder is
uncounted. The step names every server it asked. On the lab's 20 libraries Jellyfin answered all 33
requests in 1.9 s cold and 0.26 s warm, and Emby in 0.86 s and 0.26 s.

### An episode or a track the server numbers differently

A server's episode or track row attaches to the entry its numbers name when the file's item
already sits on that entry. `MediaServerSatelliteWriter::selectCanonicalEntry()` never creates
or links identity, and it never attaches a row to an entry that does not hold the file the row
describes, so no episode carries another episode's name.

- An episode or a track whose item sits alone on one entry, which holds no other item, attaches
  there whatever number either side gives it, because that entry is the episode or the song the
  server describes. The row keeps the server's own numbers, so the server's Season Number,
  Episode Number, and name columns in the Media table show what the server shows. A server
  numbers a file differently from its name when an episode NFO file gives other numbers, or when
  it sorts an anime series kept under absolute numbers into seasons.
- A file of several episodes, or an episode whose entry holds a second item, such as the second
  part of a split episode, is skipped when the server's numbers name no entry of its item,
  because the row could name only one of the episodes. Where the server gives the file no episode number
  at all, as Plex, Jellyfin, and Emby do for a file named by its air date whose date they find no episode
  of, the row names no other episode, so a file of several episodes keeps it on the first of them.
- Plex lists a file of two episodes, such as `S01E01E02`, as two leaves that share the file, and
  when the app reads that name as one episode, the second leaf's numbers name no entry of the
  file, which has a single entry. That leaf attaches there only while no row of the same connection on the
  entry names the entry's own number, and the leaf that names it by its number removes the other
  leaf's row when it arrives later, so the order of the leaves never puts the second episode's name
  or watch state on the first. A read of those rows that fails attaches nothing.
- A track's disc counts as part of its number when the server gives one, so a song stored on
  disc 1 that the server lists on disc 2 is numbered differently.
- A track's album is then decided again by `MusicTagIdentityRefiner::refineTitles()` once the
  walk ends, with the server's numbers in hand, before the merge. The rule is in
  [METADATA_SOURCES.md](METADATA_SOURCES.md#a-songs-disc-and-track). An episode's numbers change
  nothing, because a series is numbered by its file names and by Sonarr.
- A skipped row is counted, and the walk logs one INFO line per library with the count.

[Get Latest from Plex](../site/content/manual/system-tasks/get-latest-from-plex.md), Jellyfin, or Emby walks every library in scope that overlaps the app, ignores
the freshness gate, sweeps what it walked, and advances the stamps. It runs no file discovery
and no MediaInfo. The Get Latest from All Libraries task of each server pulls from every enabled connection of its type
and reapplies the metadata priority.

## Scan requests

When this app changes files, the servers that serve them hear about exactly what changed.
Bulk discovery is the servers' own job, because the app cannot know what a server has
already ingested. [CONNECTIONS.md](CONNECTIONS.md) "Scan requests" has the connection choice
and which events each choice permits.

`MediaServerNotifier` takes each changed path, finds the connections its library path names,
keeps those whose choice covers the event, raises each created or changed folder to the title folder it lies in, coalesces the paths to one
request per folder and connection, and maps each through the connection's `PathMapper`. A move
tells both ends, the old parent as deleted and the new place as created, and names the folder files
left with the folders they went to. A library scan, whether it runs as a task or from
`bin/library-scan.php`, tells of the files it found gone as it tells of the files it found new: the title folder each left is sent as deleted, once per run, and a file gone
from a library's own folder is sent as that folder's one library scan at the run's end. Every request is a library scan, never a metadata refresh, as
"Library scans and metadata refreshes" below lists. In a run that `LibraryChangeBroadcaster::beginRun()`
opened, a server is sent each library scan of a folder once, however many batches name it, and past
`SettingsRegistry::MEDIA_SERVER_NOTIFY_STORM_CAP`, 25 folders, the client's one library scan of the
whole library is held for the run's end in place of the rest, which a line at Info says once. A call
made outside a run, such as a follow-up read or Watch History put back, is a run of its own, so the
same holds for it.

| Server | Request |
|---|---|
| Plex | `PlexNotifyClient` asks for a library scan of each section whose location contains the directory, with the directory as its path. The list of sections is read again after five minutes, and at once for a path no section contains, once in those five minutes. A read that fails keeps the list until it is ten minutes old. A request checks that its section is still listed before it leaves. A path no section contains is skipped with a warning, never widened to a whole section. A folder that goes with its files while another location of the section holds a copy of one is not asked for there, and the whole section is, once, at the end of the run. No request carries `force=1`. A folder that is a section's own location, because a changed file lies directly in it, is asked for as one library scan of that location at the run's end, and so is a file a library scan finds there, which its ledger names by the file itself. A folder files left is scanned only in a section that holds none of the folders they went to, and after them. Every library scan of a folder leaves through `PlexFolderRefresh`, see "No request reads a whole library" below. |
| Jellyfin, Emby | `JellyfinFamilyNotifyClient` posts the folders of the titles the server held at its last reading, which it reads alone, in one `POST /Library/Media/Updated` of the batch, as `Created`, `Modified`, or `Deleted`, through `JellyfinFamilyMediaUpdates`. Every other folder, which the server reaches only through its whole library, is held for the run's end, where each library it lies in is sent one library scan of all its folders, once per run. The notifier tells the client which title each folder belongs to and its kind, from `mediaserver_titles`, and marks a folder a moved title went to, which the server does not hold yet. A title folder that held files before files of another title arrive in it, as when an Undo puts episodes back or another program moves episodes into a series folder, is not such a folder, so a server that held that title is sent its folder. A run reads that from the disk, and a library scan reads it from the index, as a live file in the folder that the scan did not add or find moved in, which `LibraryScanner::heldMoveDestinations()` lists. A change in place, which moves no file, leaves its title folder neither new nor gone, so that folder is sent as held whether or not Tabularr has read yet that the server holds the title, with the kind its library path holds, and Jellyfin still reaches a movie's folder through its whole library. |

### Library scans and metadata refreshes

A library scan and a metadata refresh are two different requests. A library scan reads the disk for
files that were added, moved, or removed, and is light. A metadata refresh asks the agents and
providers again, downloads images, and matches again, and is heavy. A request whose name says scan
can be a metadata refresh: Plex turns `force=1` on a library scan into a metadata refresh of every
item in the section. So every request Tabularr sends a media server is listed here with which of the
two it is, as measured, and every sentence, comment, and test about one names which it means.
`MediaServerRequestMustStayOnOneTitleRule` refuses `force`, an analysis, and a request for every
Plex section in the code that talks to media servers.

Plex measured on 1.43.6.11212, the newest public release on 2026-12-16, in a library of 230 matched
shows of two episodes each, with an embedded and an external subtitle per episode, debug logging on,
and automatic scans off. The counts are from Plex's debug log and its scanner's logs. The
evidence is in the private `verify/plex-force-investigation-and-requests-2026-12-16/`.

| Server | Request | Sent when | Which it is | What the server did |
|---|---|---|---|---|
| Plex | `GET /library/sections/{key}/refresh?path={title folder}` | A move, rename, copy, change in place, or deletion of files, a move or rename a canceled or stopped run made and had not told, files a library scan found new or gone, new episode numbers, a follow-up read, Watch History put back, a `.plexmatch` file, and an NFO file for a title Plex does not list, each under Scan Requests | Library scan | Walked the 2 folders of the title folder and nothing else, whether Plex knew the folder or not. It refreshed no metadata, except of a show it never had, which it matched: 1 show, 2 match jobs, and an analysis of the 2 new files. |
| Plex | `GET /library/sections/{key}/refresh?path={the folder a title left}` | Once, for a title folder that Tabularr renamed or moved whole, or asked Sonarr or Radarr to, and that is gone from the disk, where Plex lists every file it lists there at the title's new folder too. A minute after the run for a title with a copied video, and otherwise after a read of Plex met a file there. "The old path Plex kept" below gives each condition. | Library scan | Dropped the old path and changed nothing else: the show's and the episodes' rating keys, added dates, collections, and marks stayed, and none of the 80 other shows changed (Plex 1.43.6, lab guest 1572, 2026-12-20). |
| Plex | `GET /library/sections/{key}/refresh` | Once at the end of a run: a deletion beside a copy under another location, or past 25 folders; once at the end of a run of Write NFO Files for the NFO files of movies directly in the section's own folder | Library scan | Walked 461 folders and skipped every one, in under a second. It refreshed no metadata. In a section of 150 movies on Plex NFO Movie it added a new loose movie with its NFO file's text and queued that movie alone. |
| Plex | `GET /library/sections/{key}/refresh?path={the section's own folder}` | Once at the end of a run for each of a section's own folders that a changed file lies directly in, or that is the folder of a changed title, whether a task changed the file or a library scan found it new or gone | Library scan | In a section of one folder of 112 movies, walked 113 folders and skipped 112, added a new loose movie and matched it alone, and took a gone one away, in about 1 s, the same walk as a library scan of the whole section. In a section of two folders of 20 and 30 movies, walked 21 folders where a library scan of the whole section walked 52. A library scan whose path names the loose file itself walked that one path, added nothing, and took nothing away (Plex 1.43.6.11212, 2026-12-18). |
| Plex | `PUT /library/metadata/{rating key}/refresh` | A Confirm on Metadata Matches, for the title confirmed; an NFO file for a title Plex lists; Set Episode Order and Look for New Orders; at the end of a run, or among the requests a stopped run owes for a title folder it renamed whole, a title folder Tabularr moved or renamed, or asked Sonarr or Radarr to, whose modified time was not set, once Plex lists the title away from the folder it left, waiting at most one minute after Plex last listed one of the run's moved titles, so the titles of one run share that wait | Metadata refresh of one item | Queued that show alone: 1 show, 2 match jobs, 0.5 s. For 40 moved movies in one run, 40 queued, 40 match jobs, and every external subtitle answered 200 again. |
| Plex | `PUT /library/sections/{key}` with an agent | Add to Plex gives a library the agent | Neither | Queued nothing: no metadata refresh and no library scan. |
| Plex | `GET /library/sections/{key}/refresh?path=…&force=1`, removed | Sent until this change after the work in the first row, a Confirm on Metadata Matches included | Metadata refresh of the whole section | Queued all 230 shows for a metadata refresh, ran 460 match jobs, tried about 1,000 image downloads, and was busy 24.5 s, for one folder. |
| Plex | `GET /library/sections/{key}/refresh?force=1`, Refresh All Metadata, removed | Sent until this change by Add to Plex | Metadata refresh of the whole section | Queued all 230 shows, ran 460 match jobs, and was busy 16 s. |
| Jellyfin, Emby | `POST /Library/Media/Updated` with the changed folders of titles the server holds | The same work as the first Plex row | Library scan | Measured below. Neither server refreshed the metadata of any item it held, in any case. |
| Jellyfin, Emby | `POST /Library/Media/Updated` with every folder of one library | Once at the end of a run, for each library that holds a folder the server reaches only through its whole library: a new, renamed, or deleted title folder, a title it never had, except for a change in place of its files, a file directly in the library's own folder, in Jellyfin a movie's folder, and in Emby a title folder that is another library's own folder, for the library that holds it | Library scan | One walk of the whole library, as the table below gives for each such folder, in place of one walk for each. |
| Jellyfin, Emby | `POST /Library/Media/Updated` with the one folder of a library that is the changed title's folder or lies in it | Once at the end of a run, for a title's folder that is a library's own folder, whether the library has that folder alone or others too, where no other library holds the title, and for a new or renamed title folder and in Jellyfin a movie's folder also where another library holds it. A title folder that is gone and that another library holds is not asked for so, because the one library scan of that library reaches it | Library scan | Refreshed that one title and changed no other, for a series and a movie, also in a library whose other folder held 12 titles (lab guest 1580, 2026-12-20). |
| Emby on Windows | `POST /Library/Media/Updated` with the folder of each title whose waiting folder got its first `.ignore` file | Once, ten minutes after the background runner's first start after an update from a version that wrote no `.ignore` file, to each Emby connection whose Emby Scan Requests include Tabularr's changes and whose `/System/Info` names Windows. Jellyfin, Plex, and Emby on another system are sent nothing, and a later start sends nothing | Library scan | Measured below the next table. Emby dropped each copy and refreshed the metadata of no item. |
| Jellyfin, Emby | `POST /Items/{id}/Refresh?Recursive=true&MetadataRefreshMode=FullRefresh&ReplaceAllMetadata=false&ReplaceAllImages=false` | Set Episode Order in Media Servers and Look for New Orders, for the one series | Metadata refresh of one item with its seasons and episodes, which fills in what is missing and replaces nothing | That series alone: 4 NFS calls and 0.15 s of Jellyfin's time, 212 calls and 0.44 s of Emby's, and no item's metadata replaced. |

Jellyfin 10.11.11 and Emby 4.9.5 were measured on lab guest 1377 on 2026-12-16 and 2026-12-17, in a
library of 935 movies and in series libraries, every log at its most detailed level. What the server
walked is read from its log, which names the folder it refreshes, and from the guest's NFS calls,
because both servers read the media over NFS; a walk of the whole library cost 2,800 to 4,800 calls
there. No case moved the refresh time of an item the server already held or called a provider for
one. The evidence is in the private `verify/every-app-request-audit-2026-12-16/`.

| Path the request names | Jellyfin | Emby |
|---|---|---|
| A video of a movie the server holds | That movie, 36 calls. A new subtitle beside it was not read. | That movie, 34 calls |
| The folder of a movie the server holds | The whole library, 4,725 calls, because Jellyfin holds a movie as its video file and walks up to the library's folder. A new subtitle beside it was read. | That movie, 121 calls |
| The folder of a series the server holds | That series, 161 calls | That series, 90 calls |
| A new folder with a title the server never had | The whole library, 4,772 calls | The whole library, 2,884 calls |
| A folder renamed whole | The whole library, 3,951 calls | The whole library, 5,667 calls |
| A folder newly made with files moved into it, with the folder they left | The whole library, 3,922 calls | The folder they left and the whole library, 5,704 calls |
| A deleted video of a movie the server holds | The whole library, 3,121 calls | That movie, 45 calls |
| A deleted movie folder | The whole library, 7,259 calls | The whole library, 2,924 calls |
| A file directly in the library's own folder, which Tabularr sends only as the one library scan of the whole library at the run's end | The whole library, 3,818 calls | The whole library, 4,704 calls |
| Two new folders 1 s apart | One walk of the whole library, 3,941 calls | Two walks of the whole library, 8,173 calls |

The library scan for the first `.ignore` files was measured on 2026-12-21 on lab guests 1618, Debian
13 with Tabularr, Emby 4.10.3.0 for Linux, and a Samba 4.22 share, and 1625, Windows 11 with Emby
4.10.3.0 reading that share, in a library of 43 series and a second library whose own folder is one of
them. Tabularr before this change staged a copy in three series, and Emby for Windows listed each.
Ten minutes after Tabularr with this change started, Emby for Windows was sent one library scan naming
the three series folders and, because one of them is the second library's own folder, the library
scan of the whole first library that Emby is sent for a title folder that is another library's own
folder. Emby dropped the three copies 90 s later and
kept every other file, and Emby on Linux was asked which system it runs on and sent nothing. A second
start sent neither server anything in 12 minutes. A library scan sent as the `.ignore` file is written
does not drop the copy: Windows holds a directory lease on the share's folder, Samba does not end it
for a file written on the server's own disk, and a scan 91 s or 212 s after the file read the folder
as it was, while a scan 271 s to 6 minutes after it, and a scan at once with Samba's directory leases
off, dropped the copy. Before this change Tabularr named the folder `//host/share/Show`, which Emby
for Windows matched to no folder it holds, so it scanned its whole library instead, and it now names
it `\\host\share\Show`, as Windows does. The evidence is in the private
`verify/staged-files-reads-only-what-changed-and-a-cancel-keeps-finished-files-2026-12-21/`.

A library scan that found files gone was measured on lab guest 1521 on 2026-12-19, with Plex
1.43.6, Jellyfin 10.11.11, and Emby 4.9.5, in a library of 112 movies and one of 22 series. Plex was
sent a library scan of each title folder a file left, and of the section's own folder for a file gone
from it, Jellyfin and Emby a library scan of each title folder they hold and of the whole library for
a gone folder, a movie's folder in Jellyfin, and a file gone from the library's own folder. Each
server then stopped listing every gone file and kept the files left beside it. Past 25 title folders
in one scan no server was sent anything, as for files a scan finds new. The evidence is in the
private `verify/tray-wash-gone-file-lyric-notes-pool-2026-12-19/`.

Jellyfin seemed there to keep an episode gone from a season folder after a library scan of its
series folder, so Jellyfin was measured again on lab guest 1534 on 2026-12-19, in a library of 22
series and 1,147 to 1,186 episodes, with each server's own folder watching off, five minutes between
cases, and what Jellyfin listed read 120 s and 300 s after each request. On Jellyfin 10.11.11 an
episode gone from a season folder, a whole season folder gone, and a file gone from a series folder
with no season folders were each dropped, and no other title changed, whether the request named the
series folder, the season folder, or the gone file's own path, and so were two series' folders in
one request and a series folder followed 5 s later by a library scan of the whole library, which is
how a run sends them. On Jellyfin 12.4.0 an episode gone from a season folder was dropped in the same
way for the series folder, the season folder, and the file's own path. Jellyfin takes a gone episode
away only once its library queue reaches the refresh, though, and on the sealed lab guest that queue
was held by metadata provider calls that waited 100 s each for a host the guest could not reach, so
a removal came up to six minutes late, at the next refresh, for a series folder and for a file's own
path alike. With those calls failing at once, every removal came in the second Jellyfin refreshed
the folder, 60 s after the request. So Tabularr sends Jellyfin the series folder, as it sends Plex
and Emby. The evidence is in the private
`verify/deferred-count-gone-episode-cli-scan-lyrics-emby-dv7-2026-12-19/`.

Albums whose tracks are gone were measured on lab guest 1547 on 2026-12-19, with Plex 1.43.6,
Jellyfin 10.11.11, and Emby 4.9.5, in a music library of 180 albums and one of 2, through
`bin/library-scan.php`, the Library Scan task, and Scan & Update. For one album gone from the large
library, Plex was sent a library scan of the album's folder and stopped listing it at once, and
Jellyfin and Emby were each sent one library scan, which reads the whole library for a folder that
is gone. Emby read it 90 s after the request and Jellyfin 60 s after, and Jellyfin, whose read of a
music library asks MusicBrainz about each album, took the album away 186 s after the request. When both
albums of the small library went, Plex was sent a library scan of each album's folder, marked the
tracks unavailable, and kept listing both albums, because Plex removes nothing from a library whose
every item a scan finds gone. Each server's row of an album stayed while that server listed the
album and went at the next read after it stopped, and the scan's own read of Jellyfin and Emby,
whose files matched nothing, kept the rows. Before this was measured, an album that the scan's
ledger also named, as one whose files Read Missing MediaInfo had read, reached Plex as a changed
folder that is gone, which Plex is asked about nowhere, so Plex was sent nothing for it. Such a
title now goes as the deletion its gone files are. Emby starts its 90 s wait over when a second
request for the same library arrives before it reads, so the first read Tabularr owes a file Emby
has not listed, 60 s after a library scan, moved Emby's read of two returned albums from 90 s to
195 s after the first request when it asked for each album again. The evidence is in the private
`verify/review-put-back-across-libraries-2026-12-19/`.

Jellyfin waits its Library Monitor Delay, `LibraryMonitorDelay` in `/System/Configuration`, 60 s by
default, and Emby its `LibraryMonitorDelaySeconds`, 90 s by default, after the last library scan
request before it reads, and a server set to wait longer reads later. `JellyfinFamilyFolderReadWait`
reads the delay of each Jellyfin and Emby connection when the connection monitor reaches it, no more
than once an hour (`MEDIASERVER_FOLDER_READ_WAIT_ASK_SECONDS`), and keeps it in the connection's
`mediaserver.folder_read_wait` property. `ServerFolderReadWait` adds
`MEDIASERVER_FOLDER_READ_MARGIN_SECONDS`, 30 s, so the first owed read of a file a server has not
listed, each owed read after it, the settle a put-back of watch history waits before it compares
again, and its second library scan request come no sooner than the server's own wait and the margin.
Before this, the first owed read 60 s after the request restarted the wait of a server set to wait
longer, as it restarted Emby's 90 s.

An analyze is neither and is never sent: an analyze of a moved show, or of each moved episode, ran
one analysis per request in 0.06 to 0.24 s per item on already analyzed files and changed no
subtitle.

### What each app reads in a hidden folder

Tabularr writes a file in a hidden folder beside its place, in `.tmp/` or, while files trade names,
in a folder that ends in `.trading-names`, and an output can wait there for a decision for days. A
hidden folder alone does not keep such a file out of Plex. A library scan of the whole library and a
library scan of one folder can read different things, because Plex leaves a hidden folder out of
the list of subfolders it walks into, and a library scan that names the hidden folder itself starts
inside it. A program that watches a library for Plex, such as Autoscan, asks for exactly that scan for
every file that appears. In either scan Plex leaves out each video whose own name starts with a dot.
A subtitle file is no item of its own in Plex, which gives it to the video it is named after when it
reads that video's local media, and Plex then listed no subtitle file in `.tmp/` under either name, as
the second table below says. No app listed a file of an ending it does not know in any round, so
`TempDirectoryNames::waitingName()` puts a dot in front of every such name and `.tabularr-part` at its
end, after the file's own extension, and `WaitingNamesAreUnreadTest` holds that every name Tabularr
gives a file before it is in its place starts with the dot and ends in `.tabularr-part`.

Measured on lab guest 1596 on 2026-12-20, in libraries of 60 series with 180 episodes, 60 movies, and
40 albums, for a video, a song, a subtitle file, an NFO file, and a picture, while each was written
over more than a minute, while it waited, and after a rename inside the folder. Every round also put a
file into the title's own folder, and a server's answer counts only where it listed that file. The
evidence is in the private `verify/waiting-files-stay-out-of-media-servers-2026-12-20/`.

| App | What made it read | A media name in `.tmp/` or a `.trading-names` folder | The same name with a dot in front |
|---|---|---|---|
| Plex 1.43.6.11212 | A library scan that names the hidden folder, sent by hand, and by Autoscan 1.4.0 as its inotify trigger sends one for every file that appears | Listed 28 s after a scan sent by hand, and 39 s after a rename inside the folder that Autoscan saw | Not listed |
| Plex 1.43.6.11212 | A library scan of the title's folder, as Tabularr sends, or of the whole library | Not listed | Not listed |
| Plex 1.43.6.11212 | Its own scheduled library scan, Scan My Library Periodically | Not listed | Not listed |
| Plex 1.43.6.11212 | Scan My Library Automatically, with and without Run a Partial Scan When Changes Are Detected | Not listed | Not listed |
| Jellyfin 10.11.11 | A library scan request that names the hidden folder, the file, or the title's folder, a library scan of everything, and its real time monitoring | Not listed | Not listed |
| Emby 4.9.5.0 | The same as Jellyfin | Not listed | Not listed |
| Plex 1.43.6.11212 on Windows 11, on its own disk and on an SMB share | A library scan that names the hidden folder | Listed 2 to 10 s after the scan | Not listed |
| Plex 1.43.6.11212 on Windows 11, on its own disk and on an SMB share | A library scan of the title's folder or of the whole library, and Scan My Library Automatically | Not listed | Not listed |
| Jellyfin 12.4.0 on Windows 11, on its own disk and on an SMB share | Every request above, and its real time monitoring | Not listed | Not listed |
| Emby 4.10.3.0 on Windows 11, on its own disk and on an SMB share, a hidden folder without an `.ignore` file | A library scan that names the hidden folder, the title's folder, or the file, and a library scan of the whole library | Listed 1 to 97 s after the scan | Listed, as fast |
| Emby 4.10.3.0 on Windows 11, a hidden folder without an `.ignore` file | Its real time monitoring of an SMB share whose files were written through the share | Listed 92 s after the write | Listed, as fast |
| Emby 4.10.3.0 on Windows 11, on its own disk and on an SMB share, the hidden folder holding the empty `.ignore` file Tabularr writes | A library scan that names the hidden folder, the title's folder, or the file, and a library scan of the whole library | Not listed | Not listed |
| Emby 4.10.3.0 on Windows 11, the hidden folder holding the `.ignore` file | Its real time monitoring of an SMB share, whose files were written through the share or on the disk that serves it | Not listed | Not listed |
| Plex 1.43.6.11212 and Jellyfin 12.4.0 on Windows 11, the hidden folder holding the `.ignore` file | The requests above, and Plex's Scan My Library Automatically | Plex listed it 2 to 13 s after a library scan that names the hidden folder, as without the file, and nothing else did | Not listed |
| Plex 1.43.6.11212, Jellyfin 12.4, and Emby 4.10.3.0 on Debian 13, the library on an SMB share | The requests and the monitoring above | Plex listed it after a library scan that names the hidden folder, and nothing else did | Not listed |
| Sonarr 4.0.20 and 5.0.0, Radarr 6.3.0 and 7.0.3, Lidarr 3.1.0 | A rescan of the title, and Manual Import of the title's folder | Not listed | Not listed |
| Sonarr 4.0.20 and 5.0.0, Radarr 6.3.0 and 7.0.3 | Manual Import of the hidden folder itself, which only a person asks for | Offered | Offered |
| Lidarr 3.1.0 | Manual Import of the hidden folder itself | Offered | Not offered |

The media servers gave the same answers for the same libraries on an NFS 4.2 share, whose files were
written on the computer that serves it. Emby's own monitoring there had not listed the file in the
title's folder after 151 s either, and it is measured below.

Measured again on lab guests 1612, Debian 13, and 1613, Windows 11, on 2026-12-20, with the same
libraries, for a video and a song in `.tmp/` and in a `.trading-names` folder under the name before
the dot and under the name with the dot, on each guest's own disk and on an SMB share that 1612 serves,
written through the share and on the disk that serves it. Emby on Windows reads a name with a dot as
any other name, and it lists such a file even when Windows' Hidden attribute is set on the file, on its
folder, or on both. An empty `.ignore` file in the hidden folder keeps the folder out of it, so
`FileTransfer::createDirectory()` writes one into every `.tmp/` and every `.trading-names` folder before
the first file goes in, on every system, because the computer Emby runs on counts, and a Tabularr on
Linux can write to a share that Emby on Windows reads. Plex lists no name with a dot in front, so
Tabularr writes no `.plexignore`. `WaitingFolders` says how the file is written and taken away again.

With the `.ignore` file in each hidden folder, measured on 1613 on 2026-12-21 for a video and a song in
`.tmp/` and in a `.trading-names` folder under both names, Emby listed no waiting file on its own disk or
on the share, after a library scan that names the hidden folder, the title's folder, or the file, or one
of the whole library, and through its real time monitoring of the share, whether the files were written
through the share or on the disk that serves it, while it listed the file in the title's folder 1 to 97 s
after each request and 71 to 94 s after each write. Jellyfin listed no waiting file, and Plex listed a name
without the dot after a library scan that names the hidden folder, as it does without the `.ignore` file,
and no name with the dot. A Tabularr on 1612 that staged a copy on the disk that serves the share showed
the whole path. A version that writes no `.ignore` file left its `.tmp/` without one, and Emby on 1613
listed the copy 93 s after a library scan of the title's folder. The version that writes it, laid over that
one, gave the folder its `.ignore` file as the background runner started, and Emby listed the copy no more
88 to 93 s after the next library scan of the title's folder. A copy that version staged had its `.ignore`
file before the copy was written, no server listed it, and Accept and Reject each took the `.tmp/` away
with its file.

Emby's real time monitoring of the share on Windows listed no waiting file when the files were written on the disk
that serves the share, even without the `.ignore` file, though it listed the file in the title's folder
at once. Emby on Debian monitors an NFS 4.2 share in real time, and listed the file
in the title's folder 71 to 91 s after it was written and no file in a hidden folder. Jellyfin's real time monitoring on Debian, and Emby's of its own disk on Windows, listed
not even the file in the title's folder within 130 s, so they are not measured, and neither is a library
scan that names a file in Plex, which listed not even that file on either system. The evidence is in the
private `verify/waiting-runs-show-their-video-and-windows-servers-2026-12-20/`.

None of the apps listed, in any round, a trashed copy, whose name ends in `.trashed`, a browser upload's
staging file, whose name ends in `.upload`, or a copy to another disk, whose name ends in eight hex
characters. A lone subtitle file, NFO file, or picture in a hidden folder was listed as no item of its own
under either name, and the next table says which subtitle files Plex gave a movie while one waited in the
movie's `.tmp/`. An empty `.ignore` and an `.embyignore` in the hidden folder did not stop Plex from
listing a name without the dot, and a `.plexignore` with `*` did, but Plex lists no name with the dot in
front, so Tabularr writes no `.plexignore`.

Measured on lab guest 1676 on 2026-12-22, Plex 1.43.6.11212 on Ubuntu 24.04, in a movie library of 112
movies with Scan My Library Automatically off, and on lab guest 1672 the same day with it and Run a
Partial Scan When Changes Are Detected on. A subtitle file waited in a movie's `.tmp/` under each name,
written as `FileTransfer` writes it, into `.tmp/.tmp/` under a staging name and then renamed into
`.tmp/`, and a subtitle file named after the movie's video was put beside the video as a control. Plex's
own database was read for the subtitles of the movie after each step. The evidence is in the private
`verify/review-plan-pages-renames-ahead-and-held-files-2026-12-22/lab/plex/` and
`verify/waiting-files-end-in-an-ending-no-app-reads-2026-12-22/`.

| What Plex was asked | A subtitle file in `.tmp/` with a dot in front and `.srt` last | The same name with `.tabularr-part` after `.srt` | A subtitle file beside the video, `<video name>.en.srt` |
|---|---|---|---|
| A library scan of the title's folder, as Tabularr sends, with nothing that reads the movie, then 30 to 180 s | Not listed | Not listed | Not listed, on 1676 and for two movies on 1672 |
| The same library scan, then one read of the movie, `GET /library/metadata/{rating key}`, as a Plex client asks when a person opens it | Not listed | Not listed | Listed at once |
| One metadata refresh of the movie by its rating key, `PUT /library/metadata/{rating key}/refresh` | Not listed | Not listed | Listed within 3 s |
| Plex's own watching for 120 s, and a library scan that names `.tmp/`, as Autoscan sends, with nothing that reads the movie (1672) | Not listed | Not listed | Not measured |

A library scan of a folder whose videos did not change reads no other file in it, because Plex logs that
it skips the folder as nothing has changed, and it only stores the folder's new modified time. Plex reads
a movie's local media, the subtitle files beside its video included, in a metadata refresh of the movie,
and when the movie is read while its last metadata refresh is older than the time Plex stored for its
folder, which Plex logs as a last refresh older than the directory change time. So after a library scan
of the movie's folder, a subtitle file put beside the movie is listed as soon as anything reads the
movie, such as a person who opens it in Plex or one of Tabularr's own reads of the library, and a round
that reads only Plex's database, as the round on 1672 did, sees no subtitle until then. A read in the same second as the
last metadata refresh reads nothing, because Plex stores both times in whole seconds. Neither waiting name
in `.tmp/` was listed after a metadata refresh or after a library scan and a read. On the maintainer's
server on 2026-12-22, Plex showed an English SRT subtitle for a movie whose only subtitle file waited in
its `.tmp/` under a name with a dot in front and `.srt` last, while a subtitle file of the same movie had
waited there two days before under a name without the dot, so which of the two Plex read is not known.

An output that waited under a media name before the dot came may be listed in Plex already, as a
second version of the episode it is cut from or as the episode itself. It was measured with 60
double episodes split by the code before the dot while Autoscan ran, and accepted or rejected by the
code after it, so no file that waits has to be renamed at an update.

| What happens to the waiting file | What Plex shows then |
|---|---|
| Accept | No entry from `.tmp/` is left when the run ends, with Autoscan running or not, because the library scan that Accept sends drops it, which is a library scan of the title's folder for the first 25 folders of the run and one library scan of the whole library for the rest. An Accept of 60 splits on lab guest 1600 sent Plex 25 library scans of title folders and then one of the whole library, and Plex listed none of the 240 old entries 10 s after the run ended. The episode keeps its rating key, watched mark, rating, and added date. |
| Reject, or a run that replaces it, while Autoscan runs | The entry goes 36 to 54 s later, because Autoscan asks for a library scan of the folder that a file left too. |
| Reject after Autoscan was stopped or told to leave `.tmp/` out | The entry stays, with no file behind it, until the next library scan of the title's folder or of the whole library, which drops it within 5 s. |
| Any of them with Plex's Empty Trash Automatically After Every Scan off | The entry is marked unavailable until a person empties Plex's trash, as Plex keeps every file that went. |

A run that split 60 double episodes, whose 240 outputs waited, made Autoscan ask each server for 84 to
118 library scans of `.tmp/` folders in three runs, with its `minimum-age` at 10 s, and Plex listed none
of the outputs once their names had the dot. With a line under `exclude` of its inotify trigger that left
out `.tmp` and `.trash` it asked for none. The manual's Staged Files page gives the line,
`'/\.(tmp|trash|[0-9a-f]{8}\.trading-names)(/|$)'`, which also leaves out the `.<8 hex>.trading-names`
folder that files wait in for a moment while they trade names, and `AutoscanExcludeLineTest` holds what
it matches and what it keeps.

Reject sends Plex no library scan of its own for this, because it changes no library file, and only an
output made before the dot can have an entry.

### No request reads a whole library

A library scan of a library's own folder, or of a folder that holds one, walks everything in that
folder, so Tabularr sends one only for a rescan a person asked for, or as the one library scan a run
sends at its end where no library scan of a folder reaches its changes, or where the server reaches a
changed folder only through its library's own folder. Where a library's own folder is one title's
folder, that library scan reads that one title. Tabularr never sends a metadata refresh of a
library, whoever asks. `LibraryFolderGuard` holds the rule, and every library scan
that names a folder passes it: Plex's through `PlexFolderRefresh`, the only caller of
`PlexApiClient::refreshSectionPath()`, and Jellyfin's and Emby's through
`JellyfinFamilyMediaUpdates`, the only caller of `JellyfinFamilyApiClient::notifyLibraryUpdates()`.
`ServerScanRequestsPassTheGuardTest` keeps both so, keeps `PlexNotifyClient` and `PlexNfoReader`,
which hold it for the end of a run, the only senders of `PlexApiClient::refreshSection()`, and keeps
`JellyfinFamilyMediaUpdates::sendLibraryFolders()` to the Jellyfin and Emby notify client and NFO
reader, which hold it for the end of a run.

- A library scan of a path that is or holds the folder of any library on the server is sent only for
  a rescan a person asked for, `MediaServerNotifier::rescanOnRequest()`, or as the one library scan
  of the whole library a run sends at its end. Jellyfin and Emby read a path in whichever library
  holds it, so they are judged by the folders of every library on the server, but there a path is
  left out only where it is a library's own folder, or where it holds a library's folder and no
  library holds the path, and a title's folder that is a library's own folder is sent where another
  library of the server holds it, as the next item says. A title folder that holds another library's folder, as a series whose
  season folder is a library of its own, is sent, because both servers read it as that one title: a
  library scan of Firefly's folder, which holds a library over its Season 01 folder, refreshed only
  Firefly, one series item with its four episodes, in Jellyfin 10.11.11 and Emby 4.9.5 (lab guest
  1558, 2026-12-19). Plex
  reads a library scan only in the section it is sent to, so `PlexFolderRefresh` judges a path by the
  folders of that section alone: a library scan of a title folder sent to section 21 scanned section
  21 alone for about 2 s, and section 23, whose folder is the title's Season 01 folder, not at all
  (lab guest 1547, 2026-12-19). So a title folder that is another section's own folder is sent to
  every section that holds it below its own folder, whichever work asked, and the section over the
  folder itself gets the one library scan of its folder at the run's end. Each library then lists the
  title's new files, and no other title changes (lab guest 1580, 2026-12-20).
- A title's folder that is a library's own folder, while another library of the server holds it as one
  title among others, as a library over one series' folder beside the library over every series, is
  sent to Jellyfin and Emby, because the library that holds the title reads that title alone. So is a
  season folder that is a library's own folder while another library holds the series, because both
  servers read that season alone for it (lab guest 1580, 2026-12-20). Jellyfin 10.11.11 read the title in
  the library that holds it, 61 to 66 s after the request. Emby 4.9.5 read every path at or below that
  folder in the inner library alone, 91 s after the request, where the inner library was added after
  the other, and in both libraries where it was added before it. So Emby is sent the title's folder
  and, at the end of the run, one library scan of each library that holds the title, which reached the
  title there after 93 s and did not reach the inner library (`JellyfinFamilyMediaUpdates::librariesMissing()`).
  A movie's folder is read by Jellyfin through the whole library that holds it, as every movie's
  folder is, and by Emby as a series' folder is (lab guest 1572, 2026-12-20).
- A title's folder that is a library's own folder, or holds one, and that no other library of the
  server holds, as a library over one series alone, is reached in Jellyfin and Emby by one library
  scan of that folder at the end of the run, once however many of the title's files changed
  (`JellyfinFamilyMediaUpdates::ownFoldersAt()`). A library that has other folders too is sent that
  folder alone, because both servers then read that one title: for a library over the folders of
  Andor and of 12 other series, and one over the folders of Brick and of 12 other movies, each server
  refreshed the folder asked for, opened no folder of another title, and changed no other item. The
  same holds for a movie (Jellyfin 10.11.11 and Emby 4.9.5, lab guest 1580, 2026-12-20). Where the
  title's folder is gone from the disk, Plex, Jellyfin, and Emby each went on listing the title in
  the library whose own folder it was, as they do for a drive that is away, while every other library
  that held the title took it away. So a gone title folder that another library holds is sent as the
  one library scan of each library that holds it, and its own folder is not asked for, because
  Jellyfin answered a library scan of that gone folder by reading the whole library that holds it
  once more (`JellyfinFamilyNotifyClient::librariesReaching()`, lab guest 1580, 2026-12-20).
- A Plex section whose own folder lies inside a changed title folder, as a library over one season
  folder of a series, is reached by no library scan of the title folder, because Plex reads that scan
  in the sections it is sent to. `PlexNotifyClient` sends that section one library scan of its own
  folder, which walks only that folder, once per run however many changes lie over it, and leaves out
  the library scan of the title folder in that section, which Plex would turn down for the section's
  own folder. A title folder that is gone sends the section nothing, as it sends no other section,
  and neither does a changed file that lies directly in another library's own folder above it,
  because such a file touches no folder inside that library's folder.
- A changed file that lies directly in a library's own folder, with no title folder around it, as
  a loose film in a library of movies, or any change in a library whose own folder is one title's
  folder, is reached by no library scan of a folder below it. Plex is sent one library scan of that
  folder of the section at the run's end, once however many such files changed, whether a task
  changed the file or a library scan found it new or gone. It walks the whole library where the
  section has that folder alone, and only that folder where the section has others. A library scan
  of the file's own path does not do it, because Plex 1.43.6.11212 takes the path of a file as a
  folder, logs "Failed to create iterator to ...: Not a directory", and neither adds a new file so
  named nor takes a gone one away (2026-12-16 and 2026-12-18). A library scan's ledger names such a
  title by the file itself, so `MediaServerNotifier` asks a server that asks for title folders, as
  Plex does, for the folder that holds the file. Jellyfin and Emby are sent one library scan of the
  whole library at the end of a run that changed such a file, and of a library scan that found one,
  Jellyfin is sent the whole library and Emby the file's path (2026-12-18).
- A read of the NFO files of a movie that lies directly in a library's own folder is held the same
  way, as one library scan of each whole library at the end of the run of Write NFO Files that wrote
  them, which NFO_FILES.md "Media servers read the files" covers.
- Every other request for such a path to Plex is left out, whichever work asked: the library scan of
  a `.plexmatch` file or an NFO file in the section whose own folder the title's folder is, and in a
  section that has one folder inside another, as Plex allows, the library scan of a title folder
  between the two. Each is logged at Info with its path and the work that asked
  for it, as "Plex was not asked to scan /srv/tv, because that folder is a library's folder or holds
  one, so the whole library would be scanned. The request came from a copy of files."
- The folders are the ones the server lists, Plex's section locations through `PlexSectionIndex`
  and Jellyfin's and Emby's `Locations` of `/Library/VirtualFolders`, kept for five minutes. A path
  is compared with them as the server names it, after the path mappings, in any letter case on a
  Windows server, and with or without a trailing slash, and a section with several folders counts
  each. When the server does not list them, nothing can be checked, so the request is not sent.
- A client that builds its requests before it sends them leaves such a request out while it builds
  them, so the work that asked does not count it as sent, and the check runs again when it leaves.
- The library scan of a whole Plex section at the end of a run that removed a folder while another
  location of the section holds a copy stays, because a library scan of the folder alone would
  remove the copy's item.
- Jellyfin and Emby scan a path they do not hold from the nearest folder they hold, which for a new,
  renamed, or deleted title folder is the library's own folder, and Jellyfin does the same for the
  folder of a movie it holds, because it holds a movie as its video file. The table in "Library
  scans and metadata refreshes" gives each case. Each is a library scan, not a metadata refresh.
  Tabularr cannot ask for less there, because Jellyfin reads a new subtitle beside a movie only for
  a library scan of its folder. So `JellyfinFamilyNotifyClient` sends such a folder as one library
  scan of its whole library at the end of the run, once per library however many folders asked for
  it, through `JellyfinFamilyMediaUpdates::sendLibraryFolders()`, which only the client and
  `JellyfinFamilyNfoReader` call, and sends a folder of a title the server holds, which it reads
  alone, at once. A change in a library's own folder, such as a series folder renamed there, goes to
  the libraries whose own folder it is and to no library whose folder lies inside it, such as a
  library over another series' season folder, because the change lies in the library that holds that
  folder, and a renamed title folder that holds another library's folder goes to the library that
  holds the title folder. A title counts as held where `mediaserver_titles` links it to the connection, its folder is
  not gone, and no moved title went to it. `JellyfinFamilyNfoReader` does the same for Write NFO
  Files: a title the server reaches only through its whole library answers `NfoReadAnswer::Held`,
  and `NfoReadDuty` asks the reader once more after the last title of the run, from
  `MediaServerNfoReader::afterLedger()`, and counts the held titles as asked only then.

- A folder renamed whole keeps its modified time, which a library scan stores for the new folder, and
  Plex reads the subtitle files beside a title's videos again only in a metadata refresh of the title, or
  when the title is read while its last metadata refresh is older than that stored time, as "What each
  app reads in a hidden folder" measures. So after a library scan of a renamed folder Plex finds each
  video by its contents ("Part rename detected") and moves it to the new path, and keeps each
  external subtitle's stream with the old path: `/library/streams/{id}` answers 404, playing with it burned in answers 500, and Plex holds no
  other row for the subtitle. A second library scan, either order with the old folder, a wait of
  five minutes, a library scan of the whole section, and an analyze of the show or of each episode
  change none of it. The same rename with the folders' times set to now, files moved one by one
  into a newly made folder, and files renamed inside the folder all have Plex make new streams at
  the new path, which play (Plex 1.43.6.11212, a library of 230 shows, 2026-12-16).
- So `MediaServerNotifier::afterMoveOrRename()` sets the modified time of each folder the app moved
  or renamed, and of every folder inside it, through `FolderTimes`, before the library scan, where a
  server on the folder's library path has `ConnectionFolderTimes::LABEL` on, as a Plex connection has
  unless a person turns it off. That covers the app's own moves and renames and
  Rename Title Folders to Match Media Manager, which `MovedTitleFolder::settle()` reports here once
  Sonarr or Radarr moved the folder. A folder whose time cannot be set is named in a warning, and its
  library scan is sent all the same. A folder that Sonarr or Radarr renamed on its own reaches the
  servers only through a library scan's ledger, so it keeps its time and is sent at most a library
  scan, never a metadata refresh.
- Setting the times starts no scan of Tabularr's own folder watch: on Linux it raises an attribute
  event, which `InotifyWaitProcess` does not listen to, on macOS an attribute flag that
  `FsWatchProcess` maps to nothing, and on Windows a change of a folder entry, which
  `DirectoryChangeWatch` drops for a folder. On a Windows share, where the watch cannot tell a folder
  from a file, it is a change of the title folder the rename itself raised events for, so the
  debounce folds it into the one Tabularr Library Scan the rename starts.
- A folder whose name changes the title's words, as Pokemon to Pokémon, has Plex itself analyze the
  moved episodes in the scanner's Media Analysis stage and queue that show for a metadata refresh,
  in a library scan alone, which also reads its subtitles again. A rename that only adds an ID tag
  such as `{tmdb-60572}` does neither. That explains the seven on-the-fly analysis runs the refresh loop of
  2026-12-16 left unexplained.
- Plex empties its trash after every scan by default. A scan of the folder files left, or of a
  folder above it, before the one they went to, removes the title and adds it again: new rating keys
  and added dates, and its collections gone, while its watched marks and resume points come back on
  the new items. A scan of the folder files left after the one they went to, whether sent once that
  scan ended or right after it without a wait, changes nothing of the title, in one location of the
  section or between two, because Plex already moved each file. When Plex listed the files at both
  places under two locations of the section, as while a move between two disks runs, a scan of the
  old folder removes the title even after the new one was scanned, and the new files are missing
  until they are scanned again, but under one location it drops only the old paths (Plex
  1.43.6.11212, libraries of 79 and 12 series, 2026-12-19).
- Plex finds a moved video by its contents, so when a title folder is renamed inside one location
  and another file of that location holds the same bytes as one of its videos, a library scan of
  the new folder lists that episode at its new path and keeps the old one as well, until a library
  scan of the old folder drops the old path and changes nothing else. A move of such a title to
  another location of the section moved the file all the same.
- So a changed title folder that is gone while its library folder answers is marked `gone`, and Plex
  is asked for neither it nor the folder above it. A follow-up read asks no server about one. The
  scan that finds where the files went tells them. The one exception is the old path Plex kept, next.
- The old path Plex kept: where Tabularr renamed or moved a title folder whole, or Sonarr or Radarr did
  because Tabularr asked, `MediaServerNotifier::dropLeftFolder()` sends Plex one library scan of the
  folder the title left, only while every one of these holds. Plex lists every file it lists at the old
  folder at its counterpart under the new folder too, and at least one at the old folder. One of that
  Plex library's own folders holds both. The old folder is gone from the disk, and its library folder
  answers. A library scan sent sooner, while Plex lists a file only at the old folder, would replace
  the title's items. A folder that Sonarr or Radarr renamed on its own gets nothing of this.
- A rename without Keep Watch History reads nothing of Plex to learn that a path was kept. The run
  writes the old and the new folder down in the owed work ledger, `MediaServerLeftFolderRepository`,
  and the next read of Plex that meets a file at the old folder, as Scan & Update's read of every file
  does, marks it. `LeftFolderDuty` in the background runner then reads that one title once, 2 ms for a
  movie or a series of two episodes and 40 ms for one of 400, and asks for the library scan. A pass
  looks at one folder after another until it sent one library scan or a second went by. Where Plex
  has not listed every file at the new folder yet, the folder waits for the next read that meets a file
  there. A later rename of the title carries the earlier folder with it, a folder the title came back to is forgotten, and a
  folder no read met a file at is forgotten after `MEDIASERVER_LEFT_FOLDER_DAYS`, 45 days. Nothing Plex
  answers without reading the title tells it: its change times of a renamed item do not move, and its
  Browse by Folder goes on listing gone folders (lab guest 1572, 2026-12-20).
- A title with a copied video waits for no read. Plex keeps the old path only of a video that has an
  identical copy, and Tabularr knows of one from its own file rows: another live file of the same edge
  hash and size (`MediaServerLeftFolderRepository::holdsACopiedVideo()`), which reads neither the disk
  nor Plex. At the end of the run, once its library scans were sent, the folder that such a title left
  is due after `MEDIASERVER_LEFT_FOLDER_ASK_SECONDS`, one minute, so that Plex can finish them.
  `LeftFolderDuty` then does with it what it does with a folder that a read marked: it reads the title
  once and sends the library scan only while the old path is still there. While Plex has not listed
  every file at the new folder, the title is read again after 2, 4, 8, 16, and 32 minutes more, and
  after the sixth read (`MEDIASERVER_LEFT_FOLDER_ASKS`) the folder waits for the next read of Plex as any
  other does. A title without a copy costs Plex no request. A run past 25 folders ends with one library
  scan of the whole library, which drops every old path by itself. Measured on Plex 1.43.6.11212 with
  12 movies renamed in one run, 10 of them with a copy: the 10 were read once each, one old path was
  still there, and it was gone 93 s after the run with every rating key and added date kept (lab guest
  1773, 2026-12-23).
- A title that Plex matched to nothing gets a new item of its own at the new folder instead, and the
  item at the old folder stays beside it with the old rating key and marks. The old folder is then not
  asked for, because the library scan would take that item away, so the old path stays until a library
  scan of the whole library. All 10 such movies of a run did so (the same guest).
- A rename with Keep Watch History learns it in the put-back, which looks at the series anyway and asks
  for the same library scan once two looks in a row find every file at its new path and one at the old folder still.
- A scan that reads a folder as gone removes each movie or episode Plex listed a file of there, with
  its copies under the section's other locations: the rating key, watched marks, added date, and
  collections go, and the copy is missing until it is scanned again. With Plex's *Empty trash
  automatically* off, the next Empty Trash removes a show so and keeps a movie. The scan of the folder
  itself, the folder above it, or the location does this. Nothing is lost when the folder still exists,
  when the copy is under the same location, or when the item has no copy.
- So `MediaServerNotifier::withRemovedFolders()` names the folders that go with a run's deleted files
  and the folders of the copies `MediaServerItemCopyRepository` finds. Such a folder is gone, as
  after [Delete Title](../site/content/manual/manage-tasks/delete-title.md), or holds no file where a
  media manager is asked to rescan it, because Sonarr and Radarr can be set to delete it before Plex
  reads it. When the copies cannot be read, each section of several locations is scanned whole.
- A scan of the whole section keeps the copy and drops the deleted files. It also keeps everything
  under a location that is missing or empty at the time. On 7,000 movies it took 2 to 6 s on a local
  disk and 4 to 7 s over NFS. A scan of the kept copy's folder alone keeps it too, and leaves the deleted
  files listed.
- A run's deletions may name one section many times, so the scan is held until the run ends. A run that
  fails partway sends what it held, and the requests for the files of the title it failed in.
- A canceled run is ended with its process, so a `RemovalLedger` says what it removed and what it held,
  in a file under `runtime/media-server-owed/` that the run holds the lock of. The operating system gives
  the lock up when the process ends, however it ends. `OwedScanDuty` takes each ledger whose lock is free
  and sends what it owes, one request a pass, within the gap of `RequestPacer` and without waiting for it.
  A file is written down before it moves and a request once it left, so what a process is killed in the
  middle of is asked for again. A scan asked for twice changes nothing. A server that does not answer
  what its requests are made from, as when the whole machine was stopped, is asked again every five
  minutes for an hour. A request the server refuses is not sent again. The files deleted in the title the run was stopped in are told to the clients that answer
  `asksDifferentlyBesideACopy()`, which is Plex. Jellyfin and Emby are sent nothing for those deletions.
- A run that moves or renames files, and asks connections to rescan, writes the title folder a file
  leaves and the one it goes to in the same ledger before the move, as a `RemovalLedger::moving()` line,
  and a `movesTold()` line once every request the run sent for either folder has left, so a run stopped
  while the pacing holds a request back still owes the move. A `mediaManagersTold()` line follows once
  the run has told Sonarr and Radarr of the move, before the media servers' requests. `MoveNotice` brings
  every move of `FileTransfer` and every folder `MovedTitleFolder` moves whole to the ledger through
  `RunFolderHold`, so each task that moves or renames files is covered. A task that knows where its files
  go writes the title folders of a batch of files down before the first of them moves, as
  `RemovalLedger::planned()` lines that list each file, with one sync of the ledger, and
  `RemovalLedgerContents::withMovesMade()` leaves out a planned move none of whose files left its old
  path, so a run killed before it reached a title asks nothing about that title. `OwedScanDuty` asks
  every folder and file of a ledger through `UnreachableRootGuard`, as a request asks a share, and
  leaves a ledger whose share gives no answer for its next look, because it runs in the background
  runner, and a read of a hard NFS mount that stopped answering would hold every schedule and folder
  watch until the share answers. A run canceled or stopped before
  it told a move leaves it owed, and `OwedScanDuty` sends each server the library scans the finished
  run would have sent for it, made by the same client from the same folders: a library scan of each
  title folder, of a library's own folder, or of the whole library past 25 folders, and never
  `force=1`. A title folder the stopped run renamed whole, which its `moving()` line marks, gets what
  the finished run gives it: `MediaServerNotifier::setOwedFolderTimes()` sets the modified time of the
  new folder and every folder inside it before the library scan, where a server on its library path
  has `ConnectionFolderTimes::LABEL` on, and otherwise the folder it left goes with it as
  `untimedFrom`, so Plex is sent a metadata refresh of that one title by its rating key once it lists
  the title at the new folder, as at the end of a finished run. A folder that is not there, because the
  run was stopped before it renamed the folder, gets neither. No other owed request is a metadata
  refresh. Sonarr or Radarr is sent a `RescanSeries` or `RescanMovie` once for
  each title a stopped run moved part of, a title whose old folder still holds a file, which keeps its
  old path there: one of the folder its files left and one of the folder they went to, where a title
  of theirs holds it. That is only for the moves Tabularr made itself and had not told Sonarr and
  Radarr of, and not for those it asked Sonarr or Radarr to make. A title a stopped Move Files run moved
  whole gets its new folder and its one rescan from `StoppedMoveTitles`, which the run takes back as
  soon as it told Sonarr and Radarr itself. A title folder whose file records the run kept, which a
  `recordsKept()` line names, gets its one rescan from Finish Stopped Renames, which asks for it
  before it gives the records back. A run that asks no connection to rescan, or a dry
  run, writes no move down. A run started again after a cancel sends the requests of the titles it
  changes again, as any run does.
- A run that changes files in place, as a conversion or a subtitle fix does, and asks connections to
  rescan, asks about a title only once every file of the title is done, so `GroupCompletionTracker`
  writes the title folder down with a `RemovalLedger::changedInPlace()` line when the first of its
  files changed, and the run's own request for the title is followed by a `movesTold()` line. A run
  stopped before it asked, as one stopped between two seasons of a series, leaves the title owed:
  `OwedScanDuty` sends each server the library scan of that title folder the run sends for a change in
  place, made by the same client and named by the title folder itself, so a folder gone since is asked
  for nowhere, and Sonarr or Radarr one `RescanSeries` or `RescanMovie` of it, never a metadata refresh.
  A run that reads the stop between two batches ends as usual, and `askAboutUnfinishedTitles()` asks
  about each title it changed and did not finish with the files it changed, as the title's completion
  would have. A title the run changed nothing in is asked about nowhere, and a title whose files the
  run moves is written down by its moves alone.
- A rename that a stopped run left is finished by Finish Stopped Renames, or by a task that changes
  files and runs first. Once every file has its name, `LibraryChangeBroadcaster::afterStoppedMoves()`
  sends each media server one library scan of each folder the finish changed, as a finished rename
  does, and Sonarr or Radarr reads the title again when it manages it. No connection is asked when the
  stopped run would have asked none, or when the files keep the names they had.
- The folders files went to are named through the mappings of every connection to the same server,
  because two connections may each map one folder of one Plex library.
- A folder whose files went to two Plex libraries is not asked for in the one some of them stayed
  in. Plex drops the rest from it at its own next scan.
- Jellyfin gives a moved title a new ID in any order, because the ID is the hash of the path, and
  reads its subtitles afresh. It ignores the kind of change.
- Each server counts a scan's changed-title ledger, with the title folders of the files it found
  gone, over the folders of the libraries of every connection to it, against `SettingsRegistry::MEDIA_SERVER_NOTIFY_STORM_CAP`, 25 folders. The
  server is the one `ServerKeys` names below, so two connections to one Plex, one for each
  library root, share one cap, and so do two connections that reach one server by two addresses.
  A server whose folders with a changed video, audio, or subtitle file pass the
  cap is sent nothing on any of its connections, and one log line names them all. Skipping beats
  truncating, because a server told part of a batch is worse off than one told nothing. A task's
  own changes are exact: each folder is sent, up to the same 25 in a run, and past them Plex is sent
  one library scan of each section the rest lie in, at the run's end.
- A folder whose only changed files are NFO files or images, `ScanState::sidecarOnlyTitlePaths()`,
  takes no room under that cap. A folder that files moved out of counts the same way, by the
  files that left it, so a moved NFO file or image is NFO-only at both ends and a moved video is
  changed media at both. So a scan that found NFO files beside many series still tells
  each server of the new episodes. Jellyfin and Emby read those folders, and they have a cap of
  their own on each server, past which they are left out while the folders with changed media
  are sent. A connection whose own folders are all of that kind is then sent nothing, and the
  log names it at Info.
- Plex is never asked about those folders, because a Plex scan reads no NFO file or image. Its
  type's `changedFileCategories` names neither text nor images, which is the test for any type.
  The log says so: at Info when that leaves a connection asked nothing, and at Verbose beside the
  folders it was asked about.
- `RequestPacer` holds `library.media_server_notify_gap_ms`, 1,000 ms by default and at most
  10 s, between requests to one server, keyed on the server rather than the connection, since
  one server is often configured twice. It is not a debounce: the first request never waits,
  and nothing is merged or dropped.
- `ServerKeys` says which server each connection reaches, for the cap, the gap, and the requests
  that two connections to one server send once. An address does not say it, because one Plex can
  be added by its IP address and by its plex.direct name, or with HTTPS and without. The ID the
  server answered with, which `ConnectionProperty::PlexMachineIdentifier` and
  `ConnectionProperty::MediaServerId` record for each connection, does. Two connections are one
  server when they share a recorded ID or an address, so a connection whose ID is not recorded
  yet joins the server at its address, and two servers on one host with different ports stay two.
  `ServerKeyReader` reads the IDs at each notify and at each pass of `NfoReadDuty`, so the NFO
  reads and the notify requests to one server keep one gap.
- The gap spans task workers. The last finish time lives in a file under the data root's
  `runtime/pacing/`, and the wait and the request run under an exclusive `flock()` on it, so one
  request per server is in flight on the machine. A gap of 0 takes no lock. A lock file that
  cannot be opened paces within the process and warns once. The stored time is wall clock,
  because a monotonic clock means nothing to another process.
- Pacing waits synchronously, so nothing on the web request path may send a scan request.
  `PacingStaysOffTheWebRequestPathTest` follows every controller's constructor parameters to
  the classes behind them to prove it. [Ask Connections to Rescan](../site/content/manual/connection-tasks/ask-connections-to-rescan.md) is a task for that reason.
- Write NFO Files asks nothing while it runs. Its titles go to `NfoReadDuty` in the background runner,
  which asks each server once per title through `MediaServerNfoReader` and `RequestPacer::paceNow()`.
  [NFO_FILES.md "Media servers read the files"](NFO_FILES.md#media-servers-read-the-files) has the rest.
- A server scans after the app does, so its satellite rows for a just-changed title stay
  stale until the next read, which the follow-up reads in
  [LIBRARY_SCAN_CONTRACT.md](LIBRARY_SCAN_CONTRACT.md) cover.

## What belongs to a server

A connection is an address, and the server there can change: the connection is pointed at another one,
Plex is installed anew at the address, or a backup of the app is restored on a machine where the address
reaches another server. Each record of what the app did on a server names that server by its own ID,
Plex's `machineIdentifier` or the `Id` of Jellyfin and Emby, and nothing acts on it at another one.

| Record | Kept by | At another server |
|---|---|---|
| `mediaserver_field_locks` | connection, server, item, field | Undo Lock and Unlock leave it and say why |
| `mediaserver_order_changes` | connection, server, GUID | Undo sends nothing and says why |
| A watch history save | the save's `server_id` | Clearing is refused, adding still works, by file path |
| The put back ledger | its saves | The task waits as for a server that is away |
| `WatchWriteLog` | connection and server | The other server's file is another log |
| `runtime.connection_change_cursors` | the feed's `server` state | The read starts over |
| `plexmatch_files` | the folder | The file is the folder's, and every server reads it |

Pin to TheTVDB keeps no record of its own: it is an order change. A `.plexmatch` run that owes a read puts
back the save made before its file only where that save is of the server the connection reaches now.

## Another server at the address

A connection that answers as another server than the one its stored rows came from is paused until a
person clears or keeps that data on Settings → Connections. The rows name the earlier server's items, and
the new server has items of the same IDs. `ConnectionRepository::recordServerId()` marks the connection,
and `MediaServerPause` says why it waits wherever something would read or write.

| What | While paused |
|---|---|
| `MediaServerSyncPipeline` | Asks the server's ID first, through each adapter's `confirmServer()`, and walks, fetches, sweeps, and renames no library. The stats carry `pausedBecause()` and count as partial |
| Owed reads | `libraryMarks()` answers null, so they wait |
| Get Recent Changes from Managers and Servers | Reads no change, keeps the cursor, and names the connection in its closing line |
| Tag sends and tag reads | A send waits for its next try without spending an attempt, and the snapshot is not read |
| Lock Metadata and Unlock | `LockServers::withdrawn()` ends the run before its next request |
| Set Episode Order in Media Servers and Restore Watch History | Refused, or ended before the next write. A dry run reads |
| A rename's watch history | Nothing is renamed, and an owed put back waits |
| `.plexmatch` runs | `PlexmatchPlaces` answers the reason, so no file is written |
| NFO read requests | Asked again later, as from a server that did not answer |

A failed read of the mark pauses too. A scan request names paths, not items, and Add to Plex lists the
server's own libraries, so neither waits. *Keep Data* drops the mark, *Clear Data* drops it with the data,
and a connection that answers as the earlier server again drops it by itself.

### Forget Earlier Server

`EarlierServers` lists the servers a connection reached before the one its last read named, with what the
app keeps of each, and forgets one: `EarlierServerRepository::forget()` deletes its rows of
`mediaserver_field_locks`, `mediaserver_order_changes`, and `runtime.connection_change_cursors` in one
transaction, and the store deletes its watch history saves and its write log. It changes nothing on any
server. The server of now is refused, and a connection with no server ID offers none.
`ForgottenServer` lists the rows for the dialog, and `ForgetEarlierServerConfirmTest` holds it to the writes.

## Watch history

`App\MediaServer\WatchHistory` saves what each account of a server has watched and puts it back.
The manual's [Save Watch History](../site/content/manual/system-tasks/save-watch-history.md) and
[Restore Watch History](../site/content/manual/system-tasks/restore-watch-history.md) say what a
user sees. `MediaServerWatchHistory` is the port, and Plex and the Jellyfin family implement it.

| Class | Does |
|---|---|
| `WatchHistorySaver` | Reads each account's marks and writes a save. |
| `WatchHistoryStore` | Lists, finds, prunes, and deletes the saves under `AppDataRoot::watchHistoryDir()`, and keeps the preview and the write log. |
| `WatchHistoryRestorer` | Finds the item of each mark, decides through `WatchRestoreDecision`, writes, and reads back. The marks that differ are read again once the run wrote every account, after 2 seconds and then at waits twice as long, until every mark holds or 62 seconds passed in all, and only then does the report say that the server did not take them, because a server can take a mark seconds after it answered the write. |
| `WatchWriteLog` | Notes each write of the app before and after it, per connection, so a later run knows its own plays and ratings. |
| `WatchHistoryServers` | Names the connections that can be saved. |

### What a save is

A folder of 0700 with `marks.jsonl.gz`, `manifest.json`, and after a dry run `preview.json`, each 0600
before its first byte. The manifest is written last, so a listed save is whole, and a restore fails
when the marks do not read to the count the manifest names. It holds the server's ID and clock, the
accounts with the libraries each was read in, who was not read, and the `WatchDatabaseIdentity` of the
library database it was made from.

- A save's folder is named by the second it was made in UTC, and a second save of that second adds a
  number, `-2` and up. The writer takes one more than the highest number of that second among the
  folders there and the name in `last-save-name.txt`, which it writes after each save that finishes,
  so a save made after prune deleted the newest of that second never takes its name. A save that was
  discarded was never listed, so its name may be given again. Saves of one second list newest first
  by that number.
- A `WatchAccount` holds its access for the run. `__debugInfo()` and `__serialize()` leave it out, and
  its parameter is sensitive.
- Task logs and closing lines hold counts and account names, and the task monitor's rows counts alone. What was watched is in the save alone.
- `prune()` counts the saves of everything per server, by the save's server ID, and per choice of accounts.
  A save of titles never counts, and the newest save that holds an account stays. So does the fullest save
  of an account, the one with the most of its marks, while a newer save that stays holds less than half of
  them, because a server that lost its watch history would otherwise push out the last full save with
  saves of almost nothing.
- A mark names its title and its items by the numbers of the library database, so a save keeps the
  installation's name and the newest items of that database with the time each was made.
  `WatchDatabaseIdentityRepository::holds()` says the database is still the save's when the name is the
  same, no remembered item is numbered again with another time, the database has numbered as far as the
  save remembers, and one of the items is still there. A new database fails the name, an older backup put
  back by hand fails one of the other two, and a backup put back through Tabularr, which numbers past the
  replaced database, holds none of the items. A save that names no database does not match either.
- `WatchWriteLog` is kept per connection and server, because another server at the address has items
  of the same IDs, which the app did not write. A restore asks the server's ID first.

### What a restore may change

- It adds. `exact`, the dialog's Clear Marks Not in the Save, also clears and lowers.
- A play or a rating after the save's `serverTime` is newer and stays. That is the server's own clock,
  from its `Date` header, because a play's time is the server's. What `WatchWriteLog` says the app
  wrote is not newer, so a run that was cut off is finished by the next one.
- `exact` takes nothing away outside the libraries the save read in full. `staysWithin()` is asked
  first wherever the account sees another library, because a server may share one state.
- `exact` is refused when the server's ID is not the save's. Another server's library or series may have
  an ID the save holds.
- What no mark was put on is never cleared: a file or an item whose mark was left out, a file of a title the
  run was not asked for that the save holds under another, and an item with no file.
- Jellyfin 10.11 names an item's state by its own ID in one read and by an ID of a provider in the next, so
  what a run put back is known by the item too, and clearing passes it by. The second key says nothing
  of another library's item, so `staysWithin()` asks for the version and takes such a key for a shared
  state before 10.11 alone.
- Two marks that meet on one item add up to one, `WatchState::with()`.
- One item of a file of several episodes takes only a mark of all of them. A server that splits the file is
  seen with one item too while the app does not know the others.
- A Plex connection's own account has the ID 1 on every server, so a save holds the plex.tv ID of the person,
  and another person's account takes nothing. While plex.tv does not answer, the account carries
  `WatchAccount::$unchecked`, and a save that names a person puts nothing on it, because the token may be
  another person's by now. A save made while the account carries it records `unchecked` for that account,
  because its marks name nobody, and `WatchHistoryRestorer` puts none of them on any account, so they never
  reach whoever signs in later. An answer that names no account is no answer. plex.tv refusing the token is an
  answer, and leaves the account unnamed as before.
- On another library database the request may not choose titles, because their numbers name other titles,
  and the dialog offers none. Each mark takes the title of the file at its saved path and no item numbers,
  so it is found by its path and its episode alone.
- A restore that writes asks `Connection::allows(ConnectionChange::WatchHistory)`, and asks again before each
  batch. A connection that was turned off or pointed elsewhere ends the run too. A dry run needs no permission.
- On Plex, a restore that writes reads the server's libraries first and refuses while any library's agent has
  the app as its primary provider, naming the library, because Plex matches every item again when the
  library moves back and a mark restored meanwhile counts twice. `ProviderPrimaryLibraries` records the
  titles it finds, and [METADATA_PROVIDERS.md](METADATA_PROVIDERS.md) "A library with the app as its primary
  provider" says the rest. A read that fails refuses the restore too, because the task then cannot tell
  whether a library is in that state. A dry run still reads.
- A dry run keeps what would be taken away apart from the other changes, in `WatchRestorePreview::LOSE`, up to
  5,000 lines, because it is what a person reads before anything goes.

### Putting back after a rename

A server keeps what was watched by the episode, so a file that takes another number takes the marks
of that number. A run that gives files other numbers saves the series' history before its first
rename, and Restore Watch History After Renames makes each file's marks those of the save. Rename
Title Folders from Template and Rename Title Folders to Match Media Manager do the same with Keep
Watch History on, because Jellyfin and Emby take a renamed title folder as a new series with new
items.

- `WatchPutBackLedger` is a file under `watch-history-owed` in the runtime folder that names the
  saves and, before each rename, its two paths. The run holds its lock, and the operating system
  gives the lock up when the run ends, however it ends. The background runner queues the task for a
  ledger whose lock is free. A run that cannot write its ledger renames nothing.
- A renamed folder is one line, `WatchPutBackLedger::movingFolder()`, which the ledger reads as the
  rename of each file the server listed under the folder when the history was saved, at the path it
  has by then, and a renamed title folder's new path becomes a title of the run, so the put-back's
  library scan asks for it. Rename Title Folders from Template writes the line before it moves a
  title folder or a season folder. Sonarr or Radarr moves the folder of Rename Title Folders to Match
  Media Manager, which writes the line once it took the request, and takes it back when it finished
  with the folder still at its old path. A move it had not finished in time keeps the line, because it
  can still make it.
- Jellyfin 10.11.11 and Emby 4.9.5 take a series folder renamed whole as a new series item with new
  episode items, while Plex 1.43.6 keeps its show item. So while the server lists files of the save
  as missing, the task also reads the series the server holds at the run's title folders
  (`MediaServerWatchHistory::seriesAt()`), and the restore reads them with the saved ones. Jellyfin
  answers every series to a query by path, so the two read the list of every series of the first
  account, one request of 0.03 seconds for 163 series on the lab guest, and an ID names the same
  series for every account.
- A last rename whose new name is not on disk did not happen.
- The task waits until the server lists every file it listed before, where the file is now, no
  library of the server lists a file under a name the file left, and several answers in a row are
  alike. A library that still lists an old name has not read the rename yet, as when its library
  scan waits behind a long scan of its other series, and until it has, nothing tells whether it shows
  the series in another episode order than a library that has, so the marks are not put back through
  the library that read the rename first. A server that shows no change, or still lists an old name,
  is sent one more library scan of the series' folder. A server that lists every file where it is
  now and one at the folder its title left whole as well is sent the one library scan of that old
  folder that "No request reads a whole library" describes, because Plex keeps such a path for good. Emby acts
  90 s after the last request, and Jellyfin reads a series again a minute later and gives its
  episodes other keys, so the marks are compared again after `WATCH_PUT_BACK_SETTLE_SECONDS`, or
  after the server's own wait and its margin where it waits longer, as "Library scans and metadata
  refreshes" says. Measured on 2026-11-25.
- The task waits only for a server that Tabularr asked for a library scan of the titles, because a
  server nobody asks does not read the rename by itself. `MediaServerNotifier::askToScanTitles()`
  answers for each title with a `LibraryScanAnswer`. A server that was sent the request, or that was
  away when it was to be asked, is waited for. A title is not waited for where the connection is off,
  Scan Requests is Off, the library path does not name the server, any library of the server that holds
  the folder was left out because the folder is a library's own folder, as Plex's library over every
  series is for a series whose folder is a library of its own, no library of the server holds the
  folder, the title's folder is gone, or the server refused the request. A server that lists every file already gets its marks in
  every one of these cases.
- Emby names no key of a mark, so each item's mark is kept under the item's own ID, and a file of a
  series that two of its libraries hold stands under another key in each. That is no sign of two episode
  orders, so the marks go back by file in both libraries (Emby 4.9.5, 2026-12-20). Where one of the two
  still listed the names before an earlier rename when the marks were saved, a file was one item then and is
  two now, and each mark goes to the file's item in its own library.
- The marks of a title the server was not asked about stay owed. `WatchPutBackLedger::parked()` writes
  the saves and the titles down with the reason, the run's closing line names the server, the titles, the
  reason, and what to do, and the ledger stays. A parked ledger counts as no try and refuses no other run
  of the series. `WatchPutBackDuty` looks at once, and then no more often than every 15 minutes, whether the
  server lists every file where it is now and no library of it lists an old name, and then queues the
  task.
- A server that goes by an NFO file with the old number may show two files as one episode and list one
  of them. After `WATCH_PUT_BACK_PARTIAL_SECONDS` it is enough that it lists some of the files, and
  the marks of a file it does not list are counted as not found. Seen on Emby on 2026-11-25.
- A mark goes to its own file, by the paths alone, and the restore is exact within the series of the
  save. A play since the save is left alone.
- Two libraries over one folder that number a series in two episode orders show a renamed file as a
  different episode in each, and Plex keeps one state for an episode in every library, by its GUID, so
  marks put back by file would give an episode the marks of two files. `LibrariesInTwoOrders` finds
  such series in each answer: among the files both libraries list, one key stands at other files. The
  task then sends the series one library scan, and when the answers after it hold still and the
  libraries still disagree, it stops waiting, because no library scan changes a library's episode
  order. Those series are put back by episode, `WatchRestoreRequest::$byEpisode`:
  each saved mark goes to the item that holds the key its state was saved under, `SavedWatchMark::$stateKey`,
  in every library that shows that episode, and a library that no longer shows it gets nothing of it.
  A series whose libraries showed it in two orders when the history was saved is put back by episode
  too, though they show one order now, because a file then held the marks of one episode in one
  library and of another in the other: a file that holds a mark under one key in one library and
  under another key in another, which `SavedWatchMark::$libraryId` tells. Plex 1.43.6 numbered such a
  series in one order in both libraries after a rename on 2026-12-19, and a put-back by file gives
  Bushwhacked the two plays of The Train Job there. A mark saved before the key was kept goes to the item it
  was saved from, but only while that item shows the same episode, because Plex keeps an item for each
  number of a library, its `ratingKey`, which is never used again, and gives it another episode when
  the library's order changes. Where that item is gone or shows another episode, as when Plex made a
  new item for the file at its new number, the mark goes to the item that shows its episode now, told
  by the series title and episode title of its label, where the items that show that episode keep
  one state. A save that 0.2.0 made keeps neither the key nor the library of a
  mark, so before the put-back the task reads from the server the library of each item the save
  names, where the item is still there, in batches of `PLEX_METADATA_BATCH_SIZE`, which took one
  request of 168 ms for the 8 marks of one series and 7 requests in 0.25 seconds for all 324 episode
  items of 79 series in three libraries on Plex 1.43.6, and tells the
  episode by the mark's label, the series title, number, and episode title the library showed then,
  because the item may show another episode now. The other series of the run are put back by file,
  as above. The closing line names the libraries
  and how many marks each got back. Measured on Plex 1.43.6 on 2026-12-19, where before this each of
  three tries waited 30 minutes and put nothing back. Jellyfin 10.11.11 and Emby 4.9.5 cannot show a
  series in two orders in two libraries over one folder, because both libraries hold the same series
  item and the same episode items, one for each path, and the display order is a setting of that one
  series item: an order set through one library reads the same in the other. Measured on 2026-12-19.
- A run that takes history along saves it whole: where an account that can be read was not, as when
  plex.tv is away, nothing is saved or changed. An account no run can read is named. A series an account
  cannot see has nothing of it. Plex and Jellyfin answer 404 for one, and Emby 500 with an empty listing
  of it.
- Set Episode Order in Media Servers saves only the series of `OrderRequest::$preserve`, which the dialog fills with
  those whose change can move watch marks, as `OrderPreview::preservesWatchHistory()` decides: an episode
  changes season, a file's marks would mix, or the series is in a second library. It sets the rest without
  a save. It puts its own save back after each series and keeps a ledger meanwhile, with a line
  before each order it sends. It leaves the ledger where a server went away, an account was not put
  back, or the run was stopped or killed. A run that meets an open ledger of its series changes nothing.
- A series a server holds and lists no episode of stops a rename. One it does not hold for any account,
  `holdsSeries()`, has nothing to save there.
- The task reads a series as the first account that sees any of it, and waits up to
  `WATCH_PUT_BACK_WAIT_SECONDS` for a server that does not answer.
- A rename that begins while a ledger of its series is open takes that ledger over and saves nothing
  again, because the server shows the marks between the two runs on the wrong files. A ledger a task
  works with refuses the run.
- A run over several series reads the marks of each again right before its first change, with
  `WatchHistorySaver::saveAgain()`. The digest a save keeps of each series says whether a mark is another by
  now. Where one is, the series gets a save of its own, which the ledger's `again` line puts in the place of
  the run's. A read that fails leaves the series as it is, and the run goes on with the next.
- Restore Watch History After Renames works one server at a time. It puts back every save of the server, then waits for
  the server to settle once, and its closing line names each server once.
- Nothing is put back without the connection's permission, and then no ledger is kept.
- A save names its server. Where the connection answers as another one, the task asks it nothing and waits
  for the first as for a server that is away, up to `WATCH_PUT_BACK_WAIT_SECONDS`, and that counts as a try.
- Three tries end it, and so does a person who cancels the task. The save stays. A run that stopped
  because Tabularr stopped, as for an update or a restart, also ends as canceled, but with no
  `cancel_requested_at`, so `WatchPutBackDuty` queues the task again for its ledger rather than
  taking the stop for a person's cancel.

### One writer for a series

Set Episode Order in Media Servers, the two .plexmatch tasks, Rename Files to Episode Order, and its undo all save marks, change
the numbers a server shows, and put the marks back by file. `App\MediaServer\SeriesWriters` keeps two of them
from one series at a time. The second one leaves the series and says which task has it.

- A claim is a file under `series-writers` in the runtime folder that names the task and the series' folders.
  Its process holds the lock of a file beside it, so the claim of a run that was killed is void, and the next
  run takes the file away.
- A series is every folder a server holds as the same show, by its GUID, because Plex keeps one set of marks
  for a show in two libraries.
- Set Episode Order in Media Servers and the .plexmatch tasks hold a series for its turn. A rename holds each from its turn to
  the end of the run, because the servers are told then.
- An open put-back ledger of a series counts as its writer. A dry run claims nothing.
- Lock Titles and Summaries in Media Servers claims a series too, and Unlock does not. On 2026-11-25 a lock half a second after a
  change of order kept the old titles of 9 of 22 episodes, which Plex had not changed yet. Alone before the
  change it keeps all 22, and after it none, because the episodes are others than the last sync read.

### What the servers do

Plex 1.43.3, Jellyfin 12.0.0, and Emby 4.9.5, measured 2026-11-24.

| Fact | Plex | Jellyfin | Emby |
|---|---|---|---|
| One state for a title in two libraries | Yes, by GUID | No | Yes, by one provider ID of the movie, or of the series with the episode's numbers |
| Takes the date of a play | No | Yes | Yes |
| Count of plays | One request a play | Written | Written |
| Star rating | Yes, with when it was given | Yes, without when | None |
| Clearing a date or a rating | Unscrobble, and a rating of -1 | A request of its own, because a null leaves what is there | As Jellyfin |
| A title marked by hand | Dated now | Keeps the date it was begun at, else dated now | As Jellyfin |
| Every marked item | `lastViewedAt>>=0` and `userRating>>=0` | `Filters` per kind of mark, and a walk by date | As Jellyfin, and `Fields` must name the count and the date |

On Plex, `PlexWatchHistory::accounts()` reads the account that owns the server, every Home user, and
every friend who accepted the share, the others with the token plex.tv's `shared_servers` gives for each.
Measured 2026-11-24 with one friend: marks, counts, positions, and ratings are read and written as for the
server's own account, whose own stay as they were, and an order change moves a friend's marks as it moves
that account's. A friend's token cannot set an order (400) or refresh (403).

Emby's answer to `AnyProviderIdEquals` names more titles than share a state, because it compares any ID and
Emby one. Clearing less than it might is the safe side.

## Episode orders

`App\MediaServer\EpisodeOrders` reads which order a show follows on a media server, previews another,
sets it, and takes it back. The manual's
[Set Episode Order in Media Servers](../site/content/manual/system-tasks/set-episode-order-in-media-servers.md) says what a user sees.
`MediaServerShowOrders` is the port, which `PlexShowOrders` serves for Plex and `JellyfinFamilyShowOrders`
for Jellyfin and Emby, whose differences [Jellyfin and Emby display orders](#jellyfin-and-emby-display-orders) gives.

| Class | Does |
|---|---|
| `OrderTargetRepository` | Names the server's items of the app's series, the provider the server reads each from (`providerOf()`, by the source its library reads episodes from and the TMDB or TVDB IDs on the episodes it shows, `LibraryEpisodeProvider::sql()`), and the order the dialog's best fit sets on each, which is that provider's stored order with the most files at their own episode numbers, or its Aired order where its episodes fit and no other is stored. A series whose episodes hold neither ID is counted by TMDB's orders, because every server offers TMDB's Aired order. `EpisodeOrderPlanner::bestOf()` turns the order into the server's ID for it, and a refusal names the provider and the server. |
| `EpisodeOrderPlanner` | Reads the show in every library, answers an `OrderWish` with one of its orders, and plans the change. A plan with `fresh`, which the dialog's read of the server and the run ask for, fetches the provider's orders of a Jellyfin or Emby series first through `EpisodeOrderFetch::fetch()` with the provider the server reads it from, so the plan counts from the order as the provider lists it now, and a plan drawn from a kept read asks no provider. |
| `WatchMarkMoves` | Says where the watch marks go in a change. |
| `EpisodeOrderRunner` | Saves, sets, reads the series once, compares, and puts back, one series after another. A pin in one library saves nothing, because it moves no episode. Each series' line goes to the run's log through the `ResultHandler` as well as to the progress line, and names every file `OrderShown` counts, because the closing line names only the first series of each kind and says that the log names the rest. |
| `OrderShown` | Says what one read of the server right after the change shows: the files the server's own list of the order puts at another episode or leaves out, which the dialog named before the change and the run counts in its closing message and names in its log, and the files the server did not show as that list gives them yet, one that the list puts at another episode included, so the later reads count the series as the server ends up showing it. The task's result waits for nothing, because what it will show is known from its own list before the change. |
| `OrderFollowUps` | Reads again each series with files that waited, first in the run of Set Episode Order itself, which keeps running after its last change and reads every such series of the run together at `OrderFollowUps::SOON_READ_SECONDS`, 5, 15, 30, and 60 seconds after its change, ends a series' wait at the first read that finds the server showing every file where the order's list puts it, and ends as soon as none waits (`readSoon()`), and then in Finish Media Server Reads at the owed reads' times of `MEDIASERVER_OWED_READ_DELAYS_SECONDS`, 5 and 15 minutes after the change, from `runtime.mediaserver_order_follow_ups` (`OrderFollowUpRepository`). Between the owed reads 1 and 5 minutes after the change, Finish Media Server Reads reads the series again at `MEDIASERVER_ORDER_FOLLOW_UP_BETWEEN_READS_SECONDS`, 2, 3, and 4 minutes after it (`OrderFollowUps::readBetween()`), so a server that moves no file in the first minute and then moves them all has its counts on the card within a minute, rather than at the read 5 minutes after the change. Each asks the server for the one series. A read between counts no owed read, so the card's sentences and the time it names for the next read stay those of the owed reads, which the row's `waiting_json` keeps as `owedAt` while a read between comes first. One that finds the same files waiting, or no answer, changes nothing and tells no page, one that finds every file shown ends the wait as an owed read does, and one that finds the server moving files keeps the files that wait and has the card say the server is still applying the order. The run's read 60 seconds after the change is the first owed read, and while the run reads, `holdFirstRead()` holds that read a little past it, so Finish Media Server Reads makes it only where the run stopped first. The task runs one at a time, so the run's `$stop` ends these reads as soon as another run of Set Episode Order waits in the queue, which `TaskQueueRepository::listQueuedJobsByTaskKeys()` answers, and the next change starts at once while Finish Media Server Reads makes the held first read. A queue that cannot be read is logged once and stops no read. A lab Plex, Jellyfin, and Emby showed 17 of 18 changes at the run's own read and the last at its read 5 seconds after the change (2026-12-12). While a read is owed, the Episode Matching card's cell of that series and server, its dialog, and its warning line say the server is still applying the order and when Tabularr reads the series again, and count nothing, because `EpisodeOrderReview::applyingOrders()` reads the owed reads through `OrderFollowUpRepository::nextReads()`, which leaves out a stopped follow-up. A file the server shows as its list gives it leaves the wait. An owed read that finds the same files waiting as the read before it, which for the first owed read is the run's read 30 seconds after the change, stops the follow-up, because a server that moved none of them in that time, such as one that has not scanned a file renamed on disk, may never move them. The card then counts the files again, the series' outcome names them as a warning, and the warning is logged once with the series' title and year. The stopped mark is kept in `waiting_json` beside the files, and the later owed reads still look for them, so one that finds every file shown ends the wait with the run's own outcome, and one that finds the server moving them again has the card say Updating again. A file the server still shows otherwise after the last read is named in the series' outcome as a warning and logged, unless the read that stopped the follow-up logged the same files. Jellyfin and Emby number each episode by its file, so `ServerEpisode::isSameAs()` takes an episode they hold under no GUID of TMDB or TheTVDB for the one the list gives at its number where an ID both hold agrees, such as an IMDb ID Jellyfin keeps alone, or where its title names that episode, as the file name Emby shows for a series it matched to nothing does, or where a date within two days agrees and no ID or title names another. It compares two episodes whose GUIDs name different providers the same way, because a Jellyfin that reads TMDB shows an episode under its TVDB ID, which TMDB's list does not hold, and `ServerEpisode::withIdsOf()` gives the listed episode the IDs of the episode the file holds first, where they are one, so a title in another language does not tell them apart. The *Shows Now* column of Set Episode Order judges such an episode the same way through `ShownAs::of()`, so the dialog and the follow-up agree. Each read also has the app read the series' titles again, and a run that read a series publishes `ProviderMatchesChangedEvent` with `redraw` for it, as the run that set the order does, so an open Episode Matching page draws the series' card again with what the server shows now. A run of Finish Media Server Reads that leaves a series to read later waits in the queue through `RunWait` until the next read falls due, so the whole wait is one row of the task history. |
| `OrderChangeRepository` | Keeps the last change of each show in `mediaserver_order_changes`, which Undo writes back. |
| `OrderOutcome` | Says what a Set did of one series: the watch marks, then what `OrderShown` found. Its `kind` is a warning only for a fault of the run, while its `rowKind()`, the tone Set in Media Servers draws the row in, is a warning also when the server's list puts files at another episode, because a person has to look at those files. |
| `KeptOrderRepository` | Keeps what the dialog read of each series, and each metadata service listing, in `runtime.db`. |
| `KeptShowOrders` | Answers the port from a series' kept read, and asks the server only for what the read lacks. |
| `JellyfinFamilyShowOrders` | Reads a Jellyfin or Emby series' `DisplayOrder` and episodes, sets `DisplayOrder` through `JellyfinFamilyItemEditor`, and reads the series back. It reads Emby's episodes as no user, because Emby folds the versions of an episode into one item for a user, and the others would then read as files Emby does not hold. |

The tasks, the dialogs, Undo, the marks of the Episode Matching card, and the task log are the same for
every server: `SetEpisodeOrderSystemTask` runs `EpisodeOrderRunner` on the connection the dialog names, and
each text names the server's type through `OrderServer::typeLabel()`, such as Set Episode Order in Jellyfin.

The dialog for several series goes in two steps, which `app/set-episode-order` switches with
`data-set-order-on` on each part of the dialog. Step one, `choose`, lists the series a page at a time,
each a `<tbody>` part of its own. The dialog starts with `data-set-order-pick` "one", which hides the
boxes, so Review at the end of a row opens the step `detail`, which draws the series as the one-series
dialog does, with `row=0`, in a part outside `parts()`, and `data-set-order-one` names that series as
the one the footer's Review sends. An order tried there reads the row of the list again in that order,
so the list sends it. Choose Several turns the dialog to "several", which shows the boxes, and Review
then sends the checked series. Review opens step `confirm`, which lists the series sent from the
`<template data-set-order-confirm>` each row carries, after it draws a checked series kept from an
earlier read from that kept read, and Back from it opens the series' page again while the dialog
chooses one series. The list stays in the dialog, hidden,
while another step shows, so Back keeps its scroll and every check and choice.

- The order is read from the show's `Preferences`. The item's own `showOrdering` is stale after a change
  made through another library.
- Only an ID of the show's own list, read right before the request, is sent. Plex stores any text and
  unmatches every episode by one it does not offer.
- Every order of that list can be set, TheTVDB's included. Plex gets no new data from TheTVDB since
  December 3, 2026, and still offers its orders and sets a series to them. Some versions of Plex name
  them "Deprecated - TheTVDB (Aired)", "(DVD)", and "(Absolute)", which `ShowOrder::of()` keeps with
  the mark and `stopped` set. Plex 1.43.6 gave the mark only to a show it shows in one of TheTVDB's
  orders, and named them "TheTVDB (Aired)" for a show in The Movie Database's order, on a lab Plex
  on 2026-12-10. `ServerShow::noLongerUpdated()` is true for every Plex order whose ID starts with
  `tvdb`, whatever its name, so the dialog shows the order by Plex's name, Order Now says No longer
  updated under it, and choosing it for a series whose provider says it goes on shows
  `EpisodeOrderLine::tvdbContinuingCost()`. Nothing decides by a date:
  an order Plex removes or lists under another ID leaves the list at the next read and is no longer
  sent.
- Plex keeps an order by GUID for the whole server, so the plan covers every library that holds the GUID,
  synced by the app or not. Plex refreshes the item the request named. The runner asks for the others.
- A Plex server ignores `episodeOrder` on its own routes. `PlexMetadataClient` asks
  `metadata.provider.plex.tv` for the seasons of the order and the episodes of each, 100 rows a request,
  with the connection's token. A request names the server's ID and the IDs of the show and its seasons.
  The first page of each season is asked `SettingsRegistry::PLEX_METADATA_SERVICE_AT_ONCE` at a time,
  four, and a season longer than a page reads its other pages after.
- The preview reads no account's watch history, because a read of every account took 24.7 seconds on a
  server with 64 accounts while a web worker waited. `OrderPreview` decides whether Preserve Watch History
  is offered from the plan alone, and the Watch History Mixes filter counts the files whose marks would mix
  or move if an account had watched them. Set Order reads the accounts when it saves their watch history,
  `WatchHistorySaver` sixteen accounts to a batch and `PlexWatchHistory::readSeriesOfEach()`
  `PLEX_WATCH_ACCOUNTS_AT_ONCE`, four, requests in flight. The preview writes the time of each step of a
  series' read to the debug log through `TimedShowOrders`. CODING_STANDARDS "Expensive reads" has the rule,
  and `RequestsReadNoAccountOneByOneTest` refuses a per-account reader on a web request.
- `ShownAs` judges a file by what the media manager and the sure matches of the episode map say it holds. The merged
  name is no evidence, because the media server may have given it. A file Sonarr manages holds the episode Sonarr
  has it on, whatever its own name says, so *File Holds* gives Sonarr's title, and a server that shows the episode
  an out-of-date name gives shows the wrong episode. A file Sonarr does not manage whose own name names another
  episode than Sonarr's, which no person decided yet, is Not known, because `HeldEpisode::$disputed` holds the
  episode its name gives, and *File Holds* gives the file's own title.
- Every plan keeps the files of the series on disk that no episode of the server holds,
  `EpisodeOrderPlan::$notHeldFiles`, from the files of every series found at the server's paths and the
  series' own, and marks an episode the server lists at a path whose file is gone,
  `PlannedEpisode::$onDisk`, such as a file's old name after Rename in Sonarr, or its old folder after Sonarr
  moved the series to another library folder, before the server scans its library. A card's cell from a kept read counts such an episode as no file, so the renamed file is
  counted once, as missing, and the dialog of the files a server shows wrong lists it as *Not on disk* and
  the renamed file as *Missing*, under a sentence that says to scan the library in the server. Only a path the
  index does not know is looked at on disk, and `FilesGoneFromDisk` says whether its file is gone, by the rule a
  library scan marks a file missing by. A path in a library folder is gone only while that library folder lists
  something, because a drive or share that is not mounted leaves an empty folder behind, and never under a share
  that is away or does not answer. A path in no library folder is gone only where its own folder is on disk. A path that names a file of the
  series in another Unicode form, as a server on a Mac may list it, or in another letter case on a server on
  Windows, names a file that is there. Every
  other path says nothing, as on a connection that lacks a path mapping, so its episode counts as before and the
  series' own files are not read for it.
- Plex can show an episode under an older GUID than its service lists. `ServerEpisode::isSameAs()`
  compares the provider IDs then.
- Plex carries a mark by GUID, season by season, lowest first. A file that takes a GUID a file of a later season
  still holds leaves its marks there. `WatchMarkMoves` carries them the same way. Every mark that changed
  in 9 order changes of 3 shows was among those it named (Plex 1.43.3, 2026-11-24).
- The comparison after a change is a restore with `exact` and `seriesIds`, so it clears what the change
  moved, in these series, and leaves what was played or rated since the save.
- The change is kept before it is sent. A request that failed is checked with the server before the kept
  row is taken back.
- The dialog keeps each series' read in `runtime.mediaserver_order_reads`, by connection and title: the server's
  ID, the shows, their episodes, the time of the read, and a fingerprint of
  what one `getMetadataBatch` request with `includePreferences` answers for each show (its GUID, library,
  `updatedAt`, episode and season counts, the connection account's viewed count and last view, and
  `showOrdering` with its offered values). Each metadata service listing is kept in
  `runtime.mediaserver_order_listings` by show, order, and time. An open draws the shown page from the kept
  reads, asks the fingerprints of the page in one request, and
  forgets every read whose fingerprint or server changed, and every read whose shows are not
  the shows Plex holds of the IDs Tabularr names for the series now, which the same request answers, so a
  copy of the show that a scan found in another library, or one that left the series, reads it again. A kept
  read that lacks the listing of the order asked for is read with the series read from Plex. A listing is
  used only when it is no older than the read, so Read Again reads the listings too.
- A kept read older than `SettingsRegistry::EPISODE_ORDER_READ_STALE_SECONDS`, a week, shows as out of
  date, because the fingerprint cannot see a listing of an order the series
  does not follow, or a copy of the show added to another library that no scan has found yet. Reads and
  listings older than `EPISODE_ORDER_READ_KEEP_SECONDS` are pruned when a read is kept. The run never
  reads the kept reads: `EpisodeOrderRunner` reads every series from the server before it writes, and
  `KeptShowOrders` refuses `setOrder()` and `refresh()`. The run forgets the kept read of each series
  right before it asks the server to change its order, because the dialog sends the order a kept summary
  names for a series on a page it does not show.
- A kept read names each file by the path the server gave when it was read, and Plex's fingerprint does not
  change when a file is renamed, so a rename makes the read match no file of the series. A sync forgets the
  read of a series when `MediaServerSatelliteWriter::writeFiles()` sees a file of it at a path the read does
  not hold: `MediaServerKeptReadWatch`, which each `MediaServerSyncRun` carries, reads the paths of the
  connection's kept reads once, from `KeptOrderRepository::keptPaths()`, and tells each read out of date
  once. Rename Files in Media Manager forgets the kept reads of the series of every file it renamed, on
  every connection, through `KeptOrderRepository::forgetSeriesOf()`.
- A kept summary is what the dialog drew of a series in one order, which counts its filters and sends a
  series from a page it does not show. A summary of Closest Order of Each Series is kept under the provider and the order
  Tabularr counted as the closest when it was drawn (`OrderTarget::summaryKey()`), so a summary drawn
  before a provider fetch changed the closest order is never used: the dialog counts the series as not
  read yet and sends Closest Order of Each Series for it, which the run works out from what Tabularr
  holds then.
- A change is kept by connection, server, and GUID, because another server at the address holds the same
  GUIDs. A run asks the server's ID once, and Undo of a show whose change is another server's sends
  nothing and says so (`EpisodeOrderPlanner::ELSEWHERE`). A row from before schema 239 that named no
  server takes the one the connection noted its data came from, else the first server a run reaches.
- A run sets nothing on an item a person matched to another show since the server's last sync, so it
  never keeps a change, and never offers an Undo, under another show. `EpisodeOrderPlanner::shows()`
  asks `OrderTarget::stillHolds()` of each show it reads, which compares the TMDB and TVDB IDs the
  server gives the show now with the ones the sync stored on the series' item in
  `mediaserver_entries` (`OrderTargetRepository::rows()`). A Plex show whose GUID is now another
  `plex://` GUID was matched again, even while its IDs agree, because Plex 1.43 on the lab kept the
  TMDB and TVDB IDs of the show before until it read the new show's metadata. Otherwise one ID that
  agrees keeps the item, and IDs that all differ refuse the series, which the run's row says.
  Jellyfin and Emby number episodes by their files and give a show no GUID of its own, so their IDs
  alone tell it.
  The read the dialog keeps stores the IDs too (`KeptOrderJson`), so the dialog and the run agree.
- A sync between the new match and the set must not hide it. A Plex item that moved to another show
  Plex cannot read, as on a server that cannot reach Plex's metadata service, takes that show's GUID
  and title but keeps the IDs of the show before, so `MediaServerTitleRepository::identityKeeps()`
  keeps the stored GUID, slug, titles, and year while Plex gives a new `plex://` GUID with a new title
  or a new year and the same IDs, and `stillHolds()` then sees the move. The year counts because a
  remake often carries its original's title, so a move between the two changes only the GUID and
  the year. Plex also gives the same show a new GUID, and where its year changes with it, the write
  looks the same, so a sync settles it after the write: `SameShowCheck` reads the list of the order
  the show follows from Plex's metadata service for the new GUID, and where
  `EpisodeOrderPlanner::listsSeriesEpisodes()` finds in it episode IDs of the series, the test by
  which `listsAnotherShow()` refuses a list of another show below, the row takes the new GUID, slug, titles, and year
  (`MediaServerTitleRepository::takeShow()`), and the changes Tabularr made and the follow-ups it owes
  under the old GUID move with them, so `stillHolds()`, the run and its follow-up reads, Refresh in
  Plex, and the `.plexmatch` tasks all read the series by the new GUID. Where the list holds none of
  them, Tabularr keeps fewer than three episodes of the series of every provider, or Plex gives no
  list, the row keeps what it held and the series stays refused with its Fix Match step. Only a sync
  makes that read, and only for an item whose GUID the write held back
  (`MediaServerTitleRepository::keptGuid()`) and whose episode IDs can tell a show
  (`EpisodeOrderPlanner::tellsAShow()`, read before Plex is asked), so a page load or a preview never
  does. The sync keeps a list that names another show, and a list Plex could not give, in
  `runtime.mediaserver_same_show_checks` (`SameShowAnswerRepository`) with all the answer rests on: the
  GUID, the item's TMDB, TheTVDB, and IMDb IDs, and a digest of the episode IDs the providers list for
  the series. A later sync reads the list again only where one of them changed, or once the answer is
  `SAME_SHOW_ANSWER_DAYS` old, because Plex can change the list while the GUID stays, so no series is
  kept out for good by an old answer. A series that really moved stays held until Plex reads the new
  show or a person uses Fix Match, and without the kept answer each Get Latest read its list again,
  about 0.2 s of Plex's metadata service for each series. A failed check is still asked again at the
  next sync, and it is a warning the first time, an Info line while the same answer is kept.
  The Set Episode Order dialog a person opens makes the same test itself for a series whose item Plex
  shows under another GUID of the same agent (`OrderTarget::heldBack()`,
  `SameShowCheck::dialogSentence()`, only on a read that is not kept-only), and says what it found:
  another show with the Fix Match step, the same show that the next sync of Plex takes, or that
  Tabularr could not check, with why. It writes nothing of the series, and where it finds the same
  show it forgets a kept answer that says otherwise, so the next sync takes the GUID. A card asks Plex
  nothing, and a run asks only for the series' items, so both name another show only where a sync found
  one (`EpisodeOrderPlanner::shows()`), and say otherwise that the ID is new and that the next sync
  checks it. Where Tabularr keeps fewer than three episodes of the series of every provider no sync can
  check it, so the card, a run, and the dialog say the same: that Tabularr could not check and why, and to
  look at the series in Plex (`EpisodeOrderPlanner::tooFewToCheck()`). Jellyfin and Emby number the
  episodes by the files and hold no new ID back, so they have no such case. A new GUID under
  the same title, year, and IDs is written, as when Plex gives a show a new GUID of its own, so a sync does not see a move between two shows of one title and one year,
  and `EpisodeOrderPlanner::plan()` sees it instead: the list of an order a Plex server reads for
  the show is the new show's, and `EpisodeOrderPlanner::listsAnotherShow()` refuses the series where
  that list holds none of the episodes the providers list for the series, which Tabularr keeps
  whatever files a person holds, while the same show's list of any order holds some of them, even a
  DVD order of only the seasons that came out on DVD. A series of which Tabularr keeps fewer than
  three episodes of a provider is not judged by that provider's IDs, because a list of its own show
  may leave out every one of so few. The refusal says to choose the server's own control that
  matches the series again, such as Fix Match, where that show is wrong. Once Plex reads the new show its IDs
  change, the row takes the new show, and the sync judges the item another work. A series whose
  items of the connection the sync all judged another work is no target, so
  `OrderTargetRepository::movedAway()` names it, and the run and the dialog give the same reason.
- Every reason a run or the dialog gives names the connection by its own name (`OrderServer::name()`),
  because a person may connect two Plex servers, and the dialog's headings name the server's type.
  A Plex item merged into another show's item answers 404, which `PlexShowOrders::shows()` reads as
  a series the server no longer holds once `/identity` answers, and the reason says to set the order
  again after the connection's next sync.

### Jellyfin and Emby display orders

- A series' `DisplayOrder` names a kind of order, not a list of the provider's: Jellyfin takes `''` for
  Aired, `originalAirDate`, `absolute`, `dvd`, `digital`, `storyArc`, `production`, `tv`, `alternate`,
  `regional`, and `altdvd`, and Emby `Aired`, `Absolute`, and `Dvd`. `JellyfinFamilyItemMapper` writes the
  list each server offers into `mediaserver_titles.remote_episode_orders_json` at every sync, in the shape
  of Plex's rows (`ShowOrder::listJson()`), so every reader of the column treats the three servers alike.
  An entry names a TMDB order in `tmdb` only for Aired, and the season type it matches in `tvdb`, such as
  `dvd`. Jellyfin's `dvd` and `absolute` show TMDB's group of that type (30 Rock took its one DVD group
  on the lab), so `EpisodeOrderReview` and `OrderTargetRepository::listing()` take a TMDB DVD or Absolute
  group for them only while it is the series' one group of the kind, because which of several Jellyfin
  takes is not known, and TMDB's other types are stored as Alternate. Emby's TMDB groups are not known.
- The server numbers the episodes from the files and reads each number's episode from the provider the
  library fetches it from, so `ServerShow::$numbersByFile` is true, the show's GUID is the item ID, and the
  planner takes what each file becomes in another order from the episodes Tabularr stores of that order
  (`OrderTargetRepository::listing()`), by the provider the server reads the series from, fetched again
  first for the dialog's read of the server and for a run, because a stored copy can be old or hold a part
  of the order (19-2's TVDB DVD order held season 4 alone on the lab). A file whose number that order lists
  no episode at is `PlannedEpisode::$unlisted`: the server may still show it right from another source, so
  its result is Not known and `EpisodeOrderPlan::unlistedText()` says that Tabularr cannot tell where it
  goes, rather than that it leaves the order. A series whose
  files all fit that provider's Aired order has no stored order of it, because the orders are fetched only
  for a series that does not fit, so Aired is then listed from the provider's episodes Tabularr holds in
  Aired, with no request to the provider. Jellyfin keeps a
  watched mark on the file, so `ServerShow::$marksFollowEpisode` is false and `WatchMarkMoves` has nothing to
  carry. Emby keeps it on the episode number, which moved marks to other files on the lab, so it is true
  there and the run saves and puts back watch history as for Plex. Emby's Absolute on files of several
  seasons hid 48 of 74 files as duplicates, so `OrderPreview::absoluteMovesMarks()` and the card's panel
  warn before it.
- A partial `POST /Items/{id}` empties the fields it leaves out, so `JellyfinFamilyItemEditor::edit()`
  reads the whole item, Jellyfin through `/Items/{id}` and Emby through `/Users/{user}/Items/{id}`, changes
  `DisplayOrder`, and posts it all back. Jellyfin keeps any text and Emby drops a value it does not know
  without an error, so `setOrder()` reads the series again and fails with the order the server kept.
- Jellyfin refreshes the series by itself about 100 seconds after the change, so `setOrder()` asks for the
  refresh at once. The run reads the series once after it, as on Plex, and a file the server has not moved
  yet waits for `OrderFollowUps`.

## Metadata locks

`App\MediaServer\MetadataLocks` locks the titles and summaries a server shows now, and unlocks them, on
every Plex, Jellyfin, and Emby server that holds the series or movie.
[Lock Titles and Summaries in Media Servers](../site/content/manual/metadata-tasks/lock-titles-and-summaries-in-media-servers.md) and
[Unlock Titles and Summaries in Media Servers](../site/content/manual/metadata-tasks/unlock-titles-and-summaries-in-media-servers.md) run it, one
series or movie a row. `MediaServerMetadataLocks` is the
port, which `PlexMetadataLocks` serves for Plex and `JellyfinFamilyMetadataLocks` for Jellyfin and Emby.
Each says whether the server knows what an item is, as `LockItem::$known`: Plex by a GUID of its own,
`plex://`, and Jellyfin and Emby by an ID of a provider in `ProviderIds`. A season of theirs counts as known,
because Emby on the lab gave no season such an ID, and the lock reaches a season only through a known episode.

| Class | Does |
|---|---|
| `LockTargetRepository` | Reads which items the chosen files are, and which are wrong, as of the last sync: an episode's item from `mediaserver_entries`, and a movie's from `mediaserver_titles`. |
| `LockPlanner` | Reads the items' pages and says which fields are locked, and what is left and why. |
| `UnlockPlanner` | Says which locks go: the app's own, one run's, or all. |
| `LockWriter` | Keeps, sets, and takes away locks, and reads the items again. |
| `FieldLockRepository` | Keeps `mediaserver_field_locks`: each field the app locked, the hash of its text, the server, and the run. |
| `LockServers` | Opens the servers, and says whether the run may still write to one. |
| `MetadataLockRun` | Runs one series or movie after another over every server that holds it, and counts what it did by kind of item. Where it changed none of them, the result holds the reason of each server as a `ServerRefusal`. |

- An item is locked only while its page is an episode or a movie with the GUID the sync read and holds the
  chosen file. A run that carries out a dry run also needs the GUID, title, and summary the dry run showed.
  The dry run keeps a signature of each item in its run's results, and a mark on each series or movie it
  reached, so a series that a dry run stopped by Run for Real never reached is locked as a run with no dry
  run locks it.
- A movie is one item, which is its own series in the record: `show_remote_id` is the movie's own ID, so
  Unlock and Undo Lock find its locks as they find a series'. It has no seasons, so Lock Seasons and Series
  and Unlock Seasons and Series change nothing of it.
- A wrong episode, one with no match, a movie with no match, a field that is locked, and one that is empty
  are left. A title Plex makes up, such as Episode 5, counts as empty.
- A result counts what it did by kind of item, as "the titles and summaries of 1 series and 13 episodes",
  because the fields alone read as 14 titles. Where a field was not changed of every item, the result counts
  each field, as "14 titles and 13 summaries of 1 series and 13 episodes".
- Each request is preceded by a look at its items, and takes only the fields that are still as planned. A
  refresh or a person may have changed one since.
- A lock is kept before the server is asked, and kept again once it is seen. One the server did not take is
  forgotten after, unless the request was not answered. A run that is killed leaves a lock too many in the
  record and never one too few.
- A text that changed between the look and the request is kept as it is then, so Undo Lock reaches it, and the
  result says so. One that went empty is unlocked again.
- Each keeping is a new row, and a run forgets the rows it read. So a Lock and an Unlock of one series at the
  same time leave no lock the app does not know.
- A row of a run stands for the chosen files of its series or movie. A run keeps the files of a series or
  movie it could not finish, and what its dry run showed, so a retry of failed rows takes the same.
- Unlock takes the seasons and the series of the chosen episodes with them only while Unlock Seasons and
  Series is on, which it is unless a person turns it off. With Keep Other Locks on, a season's or the
  series' lock of the app's goes once no episode of the series keeps one. With it off, every lock of the
  seasons and the series goes once the chosen files are every episode the server has of the series.
- Plex may show two folders as one series, which the sync gives to one of their titles alone. The episodes
  then say which locks are the other's.
- A kept lock whose text differs was changed by a person or another app, because a refresh and a change of order
  leave a locked text. It stays locked, and the app forgets it. The GUID is no test, since an order change replaces it.
- A lock is kept by connection, server, item, and field. Another server at the address, by the ID the server
  gives itself, which is Plex's `machineIdentifier` and the `Id` of Jellyfin's and Emby's `/System/Info/Public`,
  has items of the same numbers, so its locks are rows of their own, and Undo Lock and Unlock leave them with
  `LockRefusal::AnotherServer`. They are reached again once that server answers at the connection.
- A connection that changes, is turned off, or loses its permission ends the run before its next request, and
  so do three series or movies in a row that fail.

### What Plex does with a lock

Plex 1.43.3, measured 2026-11-25.

- Only an item's own page names its locked fields, in `Field`. No list does, with any parameter, and no
  filter finds a locked one. `/library/metadata/{k1,k2,…}` gives many pages in one request.
- `skipRefresh=1` has Plex answer from its database: 100 pages take 30 ms, and 450 ms without it.
  `excludeElements` leaves out two thirds of the bytes. A lock shows at once.
- So a dry run costs a request for each 100 chosen episodes that are not wrong, one request after another, with one more
  for the seasons and the series when they are asked for. 4,120 episodes are 42 requests and about 1.3 s of Plex's time.
- `PUT /library/sections/{key}/all?type=4&id=…&title.locked=1` locks every item named. It answers 200 and
  changes nothing for an item of another section or type, or one that is gone. Without `id` it edits the
  whole section.
- The title of an item that has none is made up, in the language that is asked for: "Episode 5" in English
  and "エピソード 5" in Japanese, and the same for a season. A lock keeps the empty title, and no refresh
  replaces it. Nothing else on the page tells such a title from a real one, so the pages that show one are
  read in both languages.
- A refresh that goes on writes a text between two requests 100 ms apart: 9 to 11 of 622 episodes changed
  between the look and the request. What is locked once a request is answered, it leaves.
- A request that times out while Plex's database is busy is carried out when it is free, after a read that
  says the item is not locked. A restart answers 503 and no 404.
- A lock is the item's. The same show in another library shares its GUID, its order, and its watch marks, and
  none of its locks.
- A refresh and a change of order keep a locked title and summary. The GUID, the IDs, Plex's own
  images, the cast, and the directors change.

### What Jellyfin and Emby do with a lock

Jellyfin 10.11.11 and Emby 4.9.5.0, measured 2026-12-07 on lab guests whose servers reach no provider.

- An item keeps its locked fields in `LockedFields`, a list of names such as `Name` and `Overview`, written
  with that casing on both servers, and a lock of the whole item in `LockData`. A listing,
  `/Items?Ids=…&UserId=…`, answers both only when its `Fields` name `Settings`, and neither when they name
  `LockedFields`. Jellyfin's listing never answers `PresentationUniqueKey`, so the sync stores no GUID for its
  items and the lock compares two empty ones, while Emby's answers it.
- `POST /Items/{id}` replaces every field of the item with what the request holds, so a lock reads the whole
  item, adds or takes out `Name` and `Overview`, and posts it all back, which `JellyfinFamilyItemEditor` does.
  Emby answers the whole item only to `/Users/{user}/Items/{id}` and 404 to `/Items/{id}`, and Jellyfin
  answers it to both. Both answer 204. Nothing else of the item changed, `DisplayOrder` went back as it was
  read, and a watched mark and its play count stayed.
- A refresh keeps a locked title and summary, with `ReplaceAllMetadata` false and true alike.
- With an NFO file beside the video that names no locked fields, a refresh of Emby with `ReplaceAllMetadata`
  true keeps the locked text but empties `LockedFields`, so the refresh after it replaces the text. The same
  refresh after an unlock takes the NFO file's title and plot. Jellyfin read no NFO file the test wrote, so the
  lab showed its lock holding but not a refresh that replaces an unlocked text.
- A request locks one item, so a dry run still costs one listing per 100 items, and a lock one read and one
  post per item.

## The .plexmatch files

`App\MediaServer\Plexmatch` writes one `.plexmatch` into a series folder, which tells Plex the TMDB
number of each file so the files keep their names.
[Write .plexmatch Files](../site/content/manual/metadata-tasks/write-plexmatch-files.md) and
[Remove .plexmatch Files](../site/content/manual/metadata-tasks/remove-plexmatch-files.md) are the only
things that write one, and a scan never does. `PlexmatchReader` is the port, and Plex implements it.

| Class | Does |
|---|---|
| `PlexmatchDecider` | Says whether a series gets a file, in which order's numbers, and why not. |
| `PlexmatchPlanner` | Plans the lines from the episode map and the order's members, and a plan with no line says why through `PlexmatchNoLine`, which the run's row of the series names. The plan counts the files of each cause too, and the row has a line for each, while the series' card names the one cause alone. A release's sample that no media manager lists, beside a file of the same episode that one lists, is left out of the plan, so it gets no line and is no file of the run, by `ReleaseSampleRule::isNamedOrFiledAsSampleIn()` on the series' title folder. Where no media manager lists either, a sample whose length MediaInfo read as no longer than `ReleaseSampleRule::DEFAULT_LONGEST_SAMPLE_MINUTES`, beside a longer file of the same episode, is left out the same way, and a sample whose length is not known stays in the plan. |
| `PlexmatchDisk` | Says whose the file is, and writes, empties, and deletes it through `FileTransfer`. |
| `PlexmatchRepository` | Keeps `plexmatch_files`: the folder and the hash of the file, its lines, its order, and whether Plex was seen to read it. |
| `PlexmatchFinder` | Finds the app's file in a folder, also where it came along with a folder something else moved. |
| `PlexmatchRun` | Writes or removes one series after another, has Plex read each, and puts the watch history back. |
| `PlexmatchNoLineRepository` | Keeps in `runtime.mediaserver_plexmatch_no_lines` why a live run of Write .plexmatch Files found no line for a series, one row for each Plex connection that holds it, with a fingerprint of what the run planned from: the series and its episodes as the connection's last sync stored them, and the episode each file holds. The series' card shows Write .plexmatch Files off with the run's reason while the fingerprint matches, so a sync that changes the series or a new answer for a file turns it on again, and a later run that decides otherwise deletes the rows. |
| `PlexmatchOrderChange` | Empties the app's file of a series whose hints hold another order when Set Episode Order in Media Servers sets an order, because Plex keeps the numbers hints gave after the order changes, and asks Plex to scan the folder. |
| `PlexmatchSharedFolder` | Names, for the Set Episode Order dialog, the other Plex connections that read the folder of a series whose hints the set empties, and the files the hints number. Such a server shows the series in the order the hints hold, so once they are emptied it shows those files as the wrong episode, and the dialog says so beside the server it sets. It reads only what Tabularr stored. |
| `PlexmatchShownWrong` | Gives the places of the files a Plex server shows wrong, from the numbers the server's last sync stored for each file in `mediaserver_entries` (`PlexmatchSeriesRepository::listedOn()`), so Write .plexmatch Files plans with no read of the server. It reads Plex's listing, through `EpisodeOrderPlanner`, only where the sync stored the series in another order than the one Plex shows it in now, and where the stored numbers place fewer files than Plex shows wrong, as for the second of two files Plex plays as versions of one episode, whose own episode no stored row shows. |
| `PlexmatchUpkeep` | Rewrites the lines of the files the app renames itself, with their numbers where a rename to an order changes those. |
| `PlexmatchNumbers` | Says which numbers the app's file gives a series' files, and whether another one is there. |
| `PlexmatchCarry` | Takes the file along when the app moves a whole series folder. |
| `PlexmatchLeftovers` | Finds the app's files in folders that hold no video. |
| `PlexmatchStatus` | Says which files have no line yet, with no server asked. |
| `PlexmatchWarnings` | Names the media managers that replace the file. |

### Which series gets one

- Plex's own order of the series is read in the run, from its `Preferences`, with its library's
  `showOrdering` where the series sets none. A line holds the number of that order.
- A series whose files fit the order in use, and that Plex shows right, gets none. The stored
  orders and their scores decide, so a listed order the app has not counted gives none either.
- Another order Plex lists that has every file at its own number keeps no series from its file,
  because a run writes the hints of the order Plex shows the series in and never changes that
  order. A person who wants the other order sets it with Set Episode Order in Media Servers, which
  empties the file. TheTVDB's Aired order counts as one that fits only for a series that ended,
  because Plex gets no new episodes from TheTVDB, so the next one of a continuing series would not
  fit. The Episode Matching card counts the same way, through `EpisodeOrderReaches::plexmatchFacts()`.
- A library on an agent that reads NFO files gives none, because Plex reads no NFO file of a video a
  line names. So do two libraries that show the series in different orders.
- A series no Plex server lists yet, such as one Sonarr just imported, is decided by each Plex library
  whose own folder holds the series folder, on the media servers its library path names, in the
  library's `showOrdering`, because Plex adds a series in that order at its first library scan of the
  folder and reads the `.plexmatch` in the same scan (`PlexmatchPlaces::covering()`). Every rule above
  applies to those libraries. Only a library a sync has read in full counts, because only then does a
  series it does not store mean one Plex does not list, and a series Plex lists has a watch history to
  keep. A server whose last sync found the series matched to another work is left out, because it lists
  the series there. Such a library has no watch history of the series, so
  nothing is saved for it. Its library scan is sent and not waited for, because Plex answers before it
  has added the series, so the record keeps `read_owed` and the next run that asks Plex sees it read.
- A series no Plex server lists yet, or no library scan has read yet, which no metadata provider holds a
  row for, as one Sonarr just imported when the import trigger's run starts, is read first as a scan
  reads a series it finds (`NewTitleReads`). The scan's file search walks the series folder, and each
  file Tabularr does not hold yet is added through `LiveFileRegistrar::register()`, because Sonarr
  imports the files of a series one by one and starts a run for each, so the first run is handed one
  file while the others are on the disk already, and Plex places an episode only when it adds it. Then
  the media manager quick sync of the series folder reads its Sonarr row and files, and, for a series no
  scan has read, each metadata provider's `Changed` pass over that folder matches the series, fetches it,
  and fetches every order the provider offers. The run then merges the series, so the episode map judges
  its files, and plans as for any other series, every rule above kept, so the first run writes every
  line before Plex's first library scan of the folder. MediaInfo is left to the next scan. A dry run
  reads nothing, and a series Plex lists that a scan has read is not read again, so one whose orders
  failed to fetch is still skipped.
- A run that finds a file the episode map has not judged merges the series first, because a trigger
  after an import runs before the scan that does. It registers the files it was named as well.
- A file gets a line where one match is sure or a person's, the order lists that episode once, and
  the file's name says another number. A file that holds two episodes gets none.
- A line never takes a number another episode's file keeps. Plex would make the two versions of one
  episode.

### Whose the file is

- The hash of the whole file says. Other bytes are someone else's, and the app then forgets the file.
  It is read again right before it is replaced, because saving the watch history of a run takes minutes, and
  so is its record. A run that finds another run of the app wrote it meanwhile leaves it and fails the series.
  While it is replaced the record holds both hashes, so a run that ends in between leaves the app's file
  the app's. A link and a file over `PLEXMATCH_MAX_BYTES` are someone else's. The comment line is for people.
- A removal empties the file, waits until Plex shows each file at its own number, and deletes it. A
  file Plex was not seen to read stays empty with the state `emptied`, and the next run that has Plex
  scan the series deletes it. A run with *Scan Series in Plex* off sees no read, so it leaves an
  emptied file as it is and skips the series with a reason that names the run that deletes it. The
  option sends a library scan of the series folder and no metadata refresh, because that library scan
  applies a file that was written, changed, or emptied, for a series Plex holds and for one it does not
  hold yet (Plex 1.43.6.11212, 2026-12-17).
- With the watch history to save, a server that does not answer leaves the file as it is, because an
  emptied file moves what people watched at Plex's next scan.
- A written file Plex was not seen to read has `read_owed`, and the next run that asks Plex reads it. It
  puts the watch history back from the save before the file, because Plex may have read it by itself since.
- A purge of the title leaves the row with no title, because the file is still in its folder.

### When the series moves

- `MoveFiles` is what moves a series folder, a rename included, file by file. A whole series is one
  whose every episode keeps its place under one new folder that holds no video. `PlexmatchCarry`
  puts the file there before the first video arrives, and deletes the old one once no video is left,
  before any media server is told. Both rows stand until then, so a run that stops partway leaves both
  folders right, and the next run goes on from there.
- Where the file cannot be put in the new folder, no file of the series moves. The new folder is looked at
  again when the series' turn comes. A file someone else wrote there since stays, and the move goes on.
- A folder that moves by its link takes its file along, and so does one Sonarr or a person moves. The
  bytes say it is the same file, where the old folder is known to hold none anymore. A copy is someone
  else's, and so is one while the disk of the original is away, which is when the folder above it is gone or
  empty. The bytes of an emptied file say nothing, so the series there has to be the one it was emptied for.
- A file that is not the app's, or holds other lines, stays, as every file the library does not hold does.
- Where only some episodes move, the file stays and loses their lines.
- Change Media Location rewrites the folders in `plexmatch_files`.
- A file in a folder with no video, such as one whose episodes were moved by hand or deleted, is
  deleted by Remove .plexmatch Files with no server asked. The run looks in its own folders, and for
  what was left of the series it processes. A run narrowed by an option looks for the latter alone. A folder
  that cannot be read counts as one with a video, and so do one with a link that leads nowhere and one the
  library holds a video of, because its disk may be away and leave an empty folder.

### What Plex does

Plex 1.43.3, measured 2026-11-24, and Plex 1.43.6.11212 in a library of 230 shows, 2026-12-16.

- A line that begins with `#` is skipped wherever it stands, with a hint or an ID in it too.
- A library scan of the series folder, `GET /library/sections/{key}/refresh?path=`, takes an added
  line, a changed line, and an emptied file, and lists each file under the episode its line gives. A
  forced library scan gave the same and queued a metadata refresh of every show in the library, 231
  of them, so Tabularr never sends one. An idle server shows the numbers within about a second.
- A file deleted without being emptied is not taken back by a library scan.
- A moved file is another item, so `mediaserver_files` is read again before the watch history is put back.
- Two lines that trade their numbers put the watch state of both files on one. With the save and the
  restore both files kept theirs.
- A colon, a hash, quotes, brackets, two spaces, and letters of any script in a name need no escape. A
  line break does not fit, so such a file gets none.
- Two files of one episode hinted alike are two versions, and the parts of a split file stay its parts.
