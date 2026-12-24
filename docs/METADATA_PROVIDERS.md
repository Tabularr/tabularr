---
covers:
  - src/MetadataProvider
  - src/Web/PlexProvider
  - src/Connections/Plex/ProviderSetup
  - src/MediaServer/ProviderSetup
  - src/Connections/Tmdb
  - src/Connections/Tvdb
  - src/Library/Artwork
  - src/Web/Services/TitleArtworkUrls.php
  - src/Web/Presenters/ProviderCredit.php
  - src/Web/Presenters/MetadataSourcesLine.php
  - setting:metadata.provider_language
  - setting:metadata.certification_country
  - setting:metadata.required_movie_providers
  - setting:metadata.required_series_providers
---

# Metadata providers

A metadata provider, TheTVDB or TMDB, fetches a title by an ID another source already holds. It is
a source of its own in the merge, and its rows live in `metadataprovider_titles`, one per title
and provider connection. `MetadataProviderTitleSync` runs it, inside a scan, before the scan's
final merge. A scan whose enrichment runs in lanes runs each provider as a lane of its own, beside
the media managers, the media servers, and the other provider, which fetches each title once the
sources covering it have answered, as [A provider's lane in a scan](#a-providers-lane-in-a-scan)
says.

This is the metadata provider role's contract. [CONNECTIONS.md](CONNECTIONS.md) covers the role's
ports and its place among the connection types, [LIBRARY_SCAN_CONTRACT.md "Metadata
providers"](LIBRARY_SCAN_CONTRACT.md#metadata-providers) the provider phase of a scan, and
[METADATA_SOURCES.md](METADATA_SOURCES.md) how a provider's values merge with the other sources'.

## How a title finds its provider ID

`MetadataProviderAnchors` walks a fixed order and stops at the first answer. It reads the
satellites rather than the canonical columns, so a provider never anchors a title to an ID the
merge took from the provider itself.

| Step | Answer | `match_kind` |
|---|---|---|
| 1 | A match a person confirmed, from `metadataprovider_title_choices` | `user` |
| 2 | The provider's own ID from the media managers, then the media servers in precedence order | `source_id` |
| 3 | Another scheme's ID from those sources, converted by the provider | `converted_id` |
| 4 | The title folder's ID token | `folder_id` |
| 5 | The provider's own ID from the title's NFO file | `source_id` |
| 6 | Another scheme's ID from the NFO file, converted by the provider | `converted_id` |
| 7 | The matcher, by the folder's name and year | `search` |

- Two sources naming different provider IDs keep the first and mark an ID conflict for the provider
  row, a row of `media_title_id_conflicts` for the title and the row's connection, which
  `TitleIdConflicts` reads and writes. The NFO file's ID conflict is a row of the same table, whose
  connection is 0, so the table holds Tabularr's comparison of the sources and the provider row and
  `nfo_titles` keep what their source gave.
- `match_external_id` keeps the ID a conversion rested on, so an unchanged ID is not converted
  again.
- TMDB converts a TVDB ID for a series alone, and an IMDb ID for both kinds.
- TheTVDB converts an IMDb ID and a TMDB ID for both kinds. Its `/search/remoteid` matches a
  bare number from any source, so a conversion stands only when the answer names one title of
  the kind and the fetched record links the ID it was converted from. Of the movies TheTVDB
  could not anchor on a large library, about one in eighteen TMDB IDs named one movie, and every record
  linked its ID.
- A conversion the provider answers with no title, and one of the provider's own IDs a source
  names that it no longer holds, are kept in `runtime.metadataprovider_conversion_absences`. A pass
  asks such an ID again only after `METADATA_PROVIDER_REFETCH_AGE_DAYS`, 150, or once the ID
  changes, and goes on to the title's next anchor meanwhile, so a TMDB ID TMDB deleted falls
  back to the IMDb ID. On a large library TheTVDB held no title for the IDs of about 8% of
  the movies, so each Get Latest from TheTVDB would ask those again.
- A `user` match whose fetch the provider answers with "not found" is kept there too, under the same
  key, and `MetadataProviderGoneMatches` reads it for the pages, as
  [Matching by name](#matching-by-name) describes. A request that got no answer, such as an outage,
  a refused key, or a rate limit, records nothing, and a later fetch that finds the record clears it.
- A refused key, a 401 or a 403, answers every request the pass sent at once before the pass ends, and
  says nothing of a title, so `MetadataProviderFailure::saysNothingOfTheTitle()` leaves each such title
  as an ended pass does: no failure is written to its row, its stored answer stays whatever its age,
  and it stays owed.
- A `search` match stays only while no step answers, so a source or an NFO file that names an ID later
  replaces it. A `user` match is never replaced.

## An ID from an NFO file

`NfoIdSources` gives a pass the IDs of each title's NFO file that may anchor it, and
[NFO_FILES.md "IDs"](NFO_FILES.md#ids) says which IDs the file has. They answer only where a library
path reads its NFO files, and only for a title that no source's ID and no folder token lead anywhere for.

| The ID | What follows |
|---|---|
| A media manager or media server names another ID of its kind | The ID is set aside |
| It is set aside, and no other ID of the file agrees with the manager, or with a server where the manager holds none of its kinds | The whole file is set aside, because it names another work |
| Another title's NFO file names it too | The ID is set aside for both |
| Only an address names it | The ID is set aside |
| The provider holds nothing under it | It is recorded as gone, as any source's ID is, and the next step answers. The merge gives the title no such ID |
| Its record's links contradict the manager, a server, or the file's other IDs | The record is refused as another work, unless it carries the manager's name and year |

- A contradicted ID changes nothing. No row moves, no conflict flag rises, and no request is sent. The
  detail panel's block of the source that disagrees shows it as its ID Conflict, and so does the NFO
  Title group's ID Conflict in the media table.
- The folder's token is asked first and the file's IDs after it, so a token the provider holds nothing
  under still leads on to the file. An ID both name is the folder's, whose record gives the title its IDs.
- Where the two differ in the kind the folder's anchor stands on, its row carries an ID conflict, unless
  the provider holds nothing under the file's ID. The block of a provider that stands on either ID
  shows both as its ID Conflict, and so does the NFO block. A row on the file's ID carries no flag for the token it passed by.
- A file that names another ID than the record a title stands on, or than the match a person confirmed, has ID Conflict
  too, where no source names that kind. The provider's block and the NFO block say which. A record on the folder's ID says
  what the folder's line says, and one on an ID of the file, or on a search nobody confirmed, says nothing.
- Changed IDs of a file owe no fetch to a title whose row stands on the folder's token, unless the row's
  flag may change.
- A title's other anchors try the file only while no source names a live ID of the provider's own. The
  folder's token comes before a file that agrees with it in no ID there too.
- A row on a file's ID gives the canonical merge a name, a year, and every other field, but no TheTVDB,
  TMDB, or IMDb ID. The file's own IDs fill the ones no media manager and no media server gives, as
  [NFO_FILES.md "As a metadata source"](NFO_FILES.md#as-a-metadata-source) says.
- Such a row is no reference for [an item that matched another
  work](MEDIA_SERVERS.md#an-item-that-matched-another-work), and a manager's later ID is asked as
  though the row were not there.
- A pass that searches deletes the row of a title whose file names the ID no longer, once the matcher
  has answered for it.

On a copy of a large library, with the IDs Sonarr and Radarr, Emby, Jellyfin, or Plex
hold simulated as NFO files, no title changed while the managers and servers stood. With no source
and no folder token, the managers' IDs led all but about 100 titles to TMDB's right record and none to a wrong one.
Five series lost a right record, because TMDB links them to another TheTVDB or IMDb ID. Emby's files hold
the wrong TheTVDB ID beside the right TMDB ID for some movies, which is what the file's other IDs are for.
With the servers' files, no source, and the folder tokens, a file asked before the token moved 177 titles
from the folder's record, 105 of them to a wrong one. The token asked first leaves them on the folder's
record, the right one for 98 of the 105. The other 7, and all 52 the file had right, hold a TMDB ID that
TMDB deleted, and those still go on to the file.

## Which ID wins

A media manager identifies a series by its TheTVDB ID and a movie by its TMDB ID, so a record on
that ID stands unchecked. Every other anchor may name another work: Sonarr holds TMDB IDs for
some series that name another show, Emby and Plex hold TheTVDB IDs for some movies that name
another film, and a movie whose Radarr TMDB ID is gone takes a media server's TMDB ID.
`MetadataProviderAnchorCheck` checks each record such an anchor fetched by its own TMDB, TheTVDB,
and IMDb links against the manager's IDs in the schemes other than the provider's own.

| The fetched record | What follows |
|---|---|
| One link agrees with a manager's ID | The record wins, and the conflict flag is cleared |
| Its links name only other IDs, or none | The title's next anchors are fetched, up to three, and the first record they confirm wins |
| The provider holds nothing under the ID | The ID is recorded as gone, and the next anchor is fetched |
| A converted record does not link the ID it was converted from | The conversion is recorded as a miss, and the next anchor is fetched |
| `MetadataProviderWitnesses::refuses()` refuses it as another work | The refusal is recorded for the title, and the next anchor is fetched |

A record is refused as another work when it does not carry the manager's name and year and one
of these holds:

- It stands on a media server's or an NFO file's ID, and its links contradict the manager's IDs.
- It stands on a conversion, and any link names another ID than the manager's. The link it was
  converted from always agrees, so the check reads the other one. An IMDb ID cut by its last
  digit, as TheTVDB stores some, is another ID, as it is everywhere the matcher compares IDs.

The name is compared by `TitleSimilarity::key()` of the record's title or original title, and a
record or manager with no year is judged by the name alone. A converted TheTVDB movie record whose
year is one off Radarr's carries Radarr's year, because TheTVDB often dates a film by another
release. A record on the manager's own ID is never refused: Sonarr's TMDB ID for a series is kept
with an ID conflict when its links contradict the manager, as is a folder token's record. On the
third purge's library the rule refuses 144 TheTVDB movies on Emby's or Plex's ID, 3 TMDB movies
and 1 TMDB series on a server's ID, and 17 TheTVDB conversions, and keeps 15 server records and 24
conversions that carry the manager's name and year.

When no record confirms the title, the first record that stands is kept, which is the media
manager's ID before a media server's, and it carries an ID conflict when its links contradict the
manager or the sources disagree. A stored record whose links confirm the manager is kept on later
passes while its source still names its ID, so a title whose first source is wrong is not fetched
again on every scan. A person's match is never checked. A search match whose fetched record's
links contradict the manager is refused, its attempt reads not found, and a record that links
nothing stays.

### One record, two titles

When titles the media manager tells apart hold one record and two of them each confirm it by a
link, the record names neither alone, and every holder but a person's match is refused. Otherwise
each title whose anchor `MetadataProviderAnchor::rank()` ranks below another holder's is refused.
`MetadataProviderAnchorCheck::refusedHolders()` decides both. Two titles whose manager entries
share an ID are one work, as two Radarr instances hold one film, and never refuse each other.

| Rank | Anchor |
|---|---|
| 5 | A person's match |
| 4 | The manager's own ID, a conversion, or the folder's token |
| 3 | A media server's ID |
| 2 | A media server's ID with the conflict flag |
| 1 | An NFO file's ID, converted or not |
| 0 | A search match |

Two titles that each confirm one record by their NFO files refuse each other and any search match, and
no holder another source named.

A refused title of the pass's own chunk falls to the matcher. Another title's stored row that a
stronger anchor now holds is refused for that title, owed, and worked again before the pass
ends, so the order the titles are worked in does not decide the winner. A stored record whose
links confirm the title is not kept once it was refused for the title. Holders of equal rank keep
the record.

### Refusals and the next pass

A refusal is recorded in `runtime.metadataprovider_conversion_absences` under
`MetadataProviderAnchors::refusalKey()`, the conversion key with the title's ID, because the same
ID may be right for another title. The next pass passes the ID by for that title, as it does a
gone ID, and the refusal ages out with the misses after `METADATA_PROVIDER_REFETCH_AGE_DAYS`.
`resolve()` applies the same rule to a stored row with no request, so a pass that covers a title
refuses a record an earlier package kept.

### A title whose every anchor is gone

A title whose every anchor is gone or refused is handed to the matcher in the same chunk, so its
first scan searches it, and its failed or refused row goes once the matcher answers. The title
reads not found, to review or matched, never failed beside it. A title the matcher cannot answer
yet keeps its failed row and stays owed. The refresh never searches, so it leaves such a title
owed with its failed row, and the next scan of any other kind that covers it searches it with no fetch, because
the gone or refused IDs are recorded.

### The ID columns

`media_titles` keeps the manager's TheTVDB and TMDB IDs, so a provider never anchors a title on
its own answer. The media table's TVDB ID and TMDB ID columns, and the detail panel's links, show
the ID a provider row stands on when a person confirmed it or its links confirm the manager's
IDs, through `MetadataProviderWinningRow::shownIdSql()`. Filters and sorting read the stored ID,
and the search box reads the stored ID or the winning provider row's, as
[The year, date, and IDs a person sees](#the-year-date-and-ids-a-person-sees) says. The provider block's ID Conflict line names the manager's ID when the row stands
on another, as in "Sources disagree on the ID. Sonarr names 12549."

## A provider's lane in a scan

A provider's pass needs each title's anchor, not every source's whole answer, so a scan whose
enrichment runs in lanes runs it beside its sources rather than after them.
[LIBRARY_SCAN_CONTRACT.md "A provider's lane"](LIBRARY_SCAN_CONTRACT.md#a-providers-lane) is the
rule in full.

- The lane fetches first what is already anchored, then each title once every media manager and
  media server covering it has answered, and searches by name last, once every source has
  answered.
- A source that moves a title's anchor to another record has it fetched again. A source that names
  the record the lane already fetched moves the anchor with no request, and
  [Which ID wins](#which-id-wins) still decides between anchors.
- Each provider keeps its own throttle, its own owed rows, and its own lane, so TMDB and TheTVDB
  run at the same time.
- A pass works its titles in chunks of `METADATA_PROVIDER_TITLE_CHUNK`, 300, and fetches and saves
  a chunk's episode lists `METADATA_PROVIDER_EPISODE_SLICE`, 20 series, at a time, because the lists
  of 300 long series held at once grew the TMDB lane past 900 MB, and PHP keeps a process's highest
  point until it ends. Every title of one provider ID goes in the same slice, so the ID is asked once.
- The job log's line for each provider counts the titles it fetched again because a source moved
  their anchor, and those that took a source naming the same record.
- A lane that has worked its round and has nothing due saves its rounds and its pass in
  `runtime.db` and ends its process, so it holds no memory while the media managers and media
  servers still work. The scan starts it again when a source answers, when it finds new titles, or
  when every source has answered, and the new process carries on with the same pass, the same
  counts, and the same conversions, so it asks no provider or media server again for what it
  already asked.

## When a title is fetched

A fetch is due when a title has no row, its last fetch failed, or its anchor moved. It is due when
the row or its episodes were asked in another language or country than the title would be now. A
series whose episodes were fetched in another order is due too. A forced pass fetches every title it
resolves. One distinct provider ID is fetched once per language and country, however many titles
hold it.

- The `provider-fetch` rows of the owed work ledger `scan_owed_work_items` list, per provider connection,
  the titles that connection still owes an answer, with the connection as the row's source, its
  failed tries as its attempts, and the next try as its due time. The merge writes a row for each usable connection when a
  title's tvdb, tmdb, or imdb ID changes, so an ID a sync task or a follow-up read wrote after the
  last scan reaches the provider. An ID written where the title held none is owed only to a
  connection that has not answered it, so a first scan does not end owing every title again.
  A save of connections that makes a provider usable, by adding it, turning it on, or giving it a
  key, owes that connection every movie and series title it holds no answer for and queues Get
  Latest from it. A scan's pass that does not fetch every title, such as a plain scan's, takes at most
  1,000 owed titles beyond its own scope, oldest first, puts a title of them it could not answer at the
  back of the owed list, and leaves the rest owed, as [LIBRARY_SCAN_CONTRACT.md "A metadata provider turned on after a scan"](LIBRARY_SCAN_CONTRACT.md#a-metadata-provider-turned-on-after-a-scan)
  describes, so the titles a scan found while it was off are searched. A
  recorded miss or refusal of the ID answers it in any scheme. A fetched row answers the other
  schemes, and the provider's own scheme when the row stands on the ID or on another ID whose
  record the title's other written IDs confirm, because the pass chose that record over the
  written one.
- A pass writes a row for each title the scan found before it fetches or searches, and deletes
  the row of each title it answers for. A pass that stops partway, killed or ended, leaves owed
  every title it had not answered. A title stays owed when the connection monitor held the
  provider unavailable, the pass ended first, the fetch failed for a reason other than "not
  found", or the search waited on a source. A series stays owed the same way when its episode
  list got no answer, the pass ended before it, the provider failed it for a reason other than
  "not found", or its slice of lists could not be saved, because a series whose record was saved
  without episodes would otherwise wait for a Scan & Update. Every pass of that connection works
  its rows.
- A title whose fetch or conversion failed for a reason other than "not found" stays owed even
  when the scan did not find it, as in a Scan & Update, so the next plain scan asks again. Such a
  title keeps the failure count and the wait it already has, which
  `MetadataProviderOwedFetchRepository::keepOwed()` holds. A title the provider holds nothing
  under is settled, so a plain scan does not ask again, but its failed row is due to Scan & Update.
  `MetadataProviderTitleSyncTest` replays TMDB's recorded answers and its client's 404, 500, and
  missing answer through the real adapter to show each case.
- The pass writes a line to the task log for each title it could not look up, at verbose, with
  the title's folder, the ID it asked for, the reason, and whether a later scan asks again, and
  one warning per pass that counts those titles and names the first five, so the Events page
  holds one row per pass. A "not found" or unreadable answer for one title is logged at debug,
  because that line names it. A conversion asked after the pass ended sent nothing and counts as
  no failure.
- A row with `credits` set is fetched even when the stored answer is current, and asks for
  credits when the title holds no other source's. A Plex item newly judged another work owes
  its title such a row, because its cast goes and the stored answer asked for none while it
  stood. Owing the title again keeps the flag. See MEDIA_SERVERS.md "An item that matched
  another work".
- A fetch the provider answered with a failure, such as an error status or a title without an ID,
  counts in the row's `failures` and sets `next_try_at`. The row waits
  `METADATA_PROVIDER_OWED_FETCH_RETRY_HOURS`, 1 hour, and four times longer after each further
  failure, so 1, 4, and 16 hours. The fourth such failure settles the row, and the failed title row
  leaves the title to Scan & Update. An outage, a held provider, or a pass that ended counts
  nothing, because the provider did not answer. A fetch that fails the same way every time costs
  4 requests over about 21 hours rather than one on every plain scan.
- A failed fetch keeps the last answer while the ID is unchanged, and clears it when the ID
  moved or the answer is older than `METADATA_PROVIDER_KEEP_DAYS`, 180.

## What the daily refresh fetches

Get Recent Changes from Metadata Providers, the `Refresh` pass, fetches six sets of titles. It never searches by
name, and a title whose every fetch failed holds no data to refresh, so it leaves that title to
the owed list and to Scan & Update. TheTVDB and TMDB answered "not found" for 24 and 132 such
titles in a large library on 2026-11-17.

| Set | Why |
|---|---|
| The held titles the change feed names since every held title was covered | The provider changed them |
| The held titles of one kind that changed on a day that is not listed in full for that kind | The day's list cannot name them |
| Every title fetched before the feed's window, when coverage is older than the window | The feed cannot prove them unchanged |
| Every title past `METADATA_PROVIDER_REFETCH_AGE_DAYS`, 150 | TMDB's six-month limit on keeping its data |
| The day's slice of the oldest titles within 60 days of that limit | No day refetches the whole library |
| Every title whose row or episodes were asked in another language or country, or before that was recorded | A changed setting, and an upgrade to the version that stores plots, reach the library in one refresh |
| The day's slice of the titles an upgrade marked due in `refetch_due_by` | Facts a newer version keeps reach every title over the days the upgrade gave, never in one burst |

- A title is covered through its oldest fetch, of the title or of its episodes, and through the
  feed's mark, `change_feed_through`, when that is later. The feed is read from the day of the
  earliest coverage, one day per read. A feed never read starts at the day the oldest title was
  fetched, because each title holds the provider's data as it stood then.
- The window is `METADATA_PROVIDER_CHANGE_FEED_WINDOW_DAYS`, 60. TheTVDB answers `/updates` 89
  days back, and TMDB's day reads of `/changes` reach back at least to 2020, so both read the window whole.
  A refresh 60 days late reads 61 days, fewer than 13,400 TMDB pages and about 1,900 TheTVDB pages,
  where a refetch of a large library takes several times as many requests.
- TMDB counts a list's end date in, so `TmdbTitles` asks for a day with that day as both its
  `start_date` and its `end_date`, and each day is read once and costs only its own pages. A
  window that ended on the next day read two days in every read and read each day twice: on
  2026-12-19 it listed 1,780 pages of movie changes where the day alone listed 238.
- A refresh reads every page of a day of up to `SettingsRegistry::TMDB_CHANGE_LIST_PAGE_LIMIT`,
  5,000, pages, such as the 1,704 pages of movie changes of 2026-12-20. A day whose page 1 names
  more pages, or whose page TMDB refuses with `status_code` 22, is a day that is not listed in full.
  TMDB itself serves 20,000 pages of a list, but a page is a request, so 5,000 of them take more than
  four minutes at 20 requests a second, and settling a longer day title by title is cheaper.
- `TmdbTitles` asks for a day's pages in portions of `TMDB_CHANGE_LIST_PORTION_PAGES`, 100, and keeps
  only the IDs of each portion, because the answers of 5,000 pages together took 304 MB, where a task
  worker has 128 MB. Read in portions, the longest day takes 74 MB.
- A day that has not ended is left alone when it is not listed in full. A title fetched during
  that day does not hold what changes later in it, so every refresh of the day would fetch each
  movie and ask each series again, 24 times over at one refresh an hour. The refresh says at Info that the
  day has not ended, and the feed's mark stays at the day's start, so the first refresh after
  midnight UTC reads the day again and asks about it once.
- The days that are not listed in full for one kind cost only the titles of that kind fetched
  before the last of those days ended and not fetched already by the refresh, and each such title
  costs one request a window however many such days the gap holds.
  `MetadataProviderTitles::titleChangeWindowDays()` says whether the provider asks a title of that
  kind first. TMDB fetches each such movie again once, with no ask, because a movie's fetch is one
  request with everything appended (`TmdbTitleMapper::appendsFor()`), as an ask is. TMDB asks each
  such series at its own change list, `/tv/{id}/changes`, once over each window of up to 14 days of
  such days that ended after the series' fetch, and fetches in full only the series that changed
  and the series whose answer failed, because a series' fetch is that request, one more for each 20
  seasons (`TmdbEpisodeMapper::SEASON_APPEND_CAP`), and one for each episode group it reads. A
  window starts at the first such day left and ends at the last such day within 14 days of it, and
  a series found changed, or whose answer failed, is asked no more. Both kinds of series fetch
  their episode orders again too, because the days then count as read and no later refresh asks
  about them. The series each chunk of `METADATA_PROVIDER_TITLE_CHUNK`, 300, asks found are fetched
  before the next chunk is asked, and the titles the day lists named and the movies are fetched
  before the first ask, because a pass that ends while it asks, at a Stop, a rate limit, or a time
  limit, keeps only what it wrote. The series are asked in the order of their title IDs, each chunk
  over all its windows before the next, and the last one asked is kept on the connection in the
  property `change_feed_asked`, with the day it was asked through and the series that answered they
  changed and still wait for their fetch (`ChangeFeedAsks`). The next refresh fetches those first,
  asks the series after the last one about every day, and then asks the series before it about the
  days that came since. A series whose windows were not all asked, or whose answer failed as the pass
  ended, is asked again, and asks past a day whose list failed count only through the day before it.
  Once the last series was asked, the feed's mark moves past the days asked, also when the pass ends
  later. With 1,200 series of which 60 changed, two refreshes that ended early and a whole one asked
  604, 303, and 299 times, where they asked 604, 874, and 1,168 times when each began at the first
  series again (measured with a stand-in provider on 2026-12-23). A title's list counts its end
  date out, unlike a day's list, so a window is asked to the day after its last day: on 2026-12-22
  four movies TMDB's list of 2026-12-21 named answered no change with that day as both ends, and
  their changes of that day from 2026-12-21 to 2026-12-22. TMDB takes 14 days, end counted out, and
  refuses 15 with HTTP 422, and over 14 days six series answered the same days as asked day by day
  (2026-12-22). A series' list names the changes of its seasons and episodes too. On a guest with
  28 movies and 20 series and the page limit set to 15, so that nine days of each kind could not be
  listed, a refresh sent 169 requests in 11 s, where asking each title each day had sent 280 in
  18 s, and a movie fetched again cost 51.6 ms against 48.0 ms for an ask, with no stored row
  changed besides its times.
  TheTVDB keeps no change list per title, so the days its updates cannot list in full fetch every
  title of that kind fetched before the last of them ended, and no title of the other kind. The run's line
  leads with what it does and its count, "Checking 0 of 43 series for Dec 20, 2026", or "Checking
  0 of 43 series for Dec 13, 2026 to Dec 21, 2026" over several days,
  or "Fetching 300 of 1,200 titles that changed" for the titles it fetches before the first ask,
  because the Task Dashboard's row shows two lines of it, and the task log keeps one warning that
  says why, with the day's pages and the titles it asks, the day named in one form. The line that
  reads a day's list, the line that says the run checks titles, and the line that says it fetches
  them are each written at once through `LineChange::before()`, because the work after each
  reports nothing until its first chunk ends.
- A refresh that finishes marks the feed, at its start or at the first day it could not
  read, and one that ends early marks only the days about which it asked every series. After a gap
  longer than the window it fetches the titles fetched before the window ahead of its first ask, so
  the mark leaves none of them behind. A forced pass over every library that runs to its end marks it too, and one its scan
  stops does not. A plain scan and Scan & Update never do, because they fetch only what is
  missing. Deep Scan & Update fetches every title but never marks the feed either, because its
  recheck leaves every fetch time and the feed's mark as they were, as
  [LIBRARY_SCAN_CONTRACT.md "Deep Scan & Update rechecks every source"](LIBRARY_SCAN_CONTRACT.md#deep-scan--update-rechecks-every-source)
  says. A 429 after every retry, or no answer, during a recheck leaves a title that holds an
  answer as it was, its episode list and episode orders included, because
  `MetadataProviderFailure::leavesARecheckedTitleAsItWas()` says such a failure tells nothing of
  the title, so no failure is recorded and the next Scan & Update fetches none of them again.
- A title the feed names is left out when its row was fetched after the end of the day that
  names it, because the fetch holds that day's change already. So a refresh after one that
  stopped partway reads the same days again but fetches only the titles the stopped one did not
  write, and a title fetched earlier on the day the feed names it is fetched again. A series is
  left out only when its episodes were fetched after that day ended too, because a pass writes a
  series' row before it asks for the series' episodes, and a run that stopped between the two
  has not taken in the episodes the day changed.
- A title enters the slice `METADATA_PROVIDER_REFETCH_SPREAD_DAYS`, 60, days before it passes
  150 days. Until then the change feed refetches it when the provider changes it, and a title the
  feed refetched is younger and leaves the slice's reach. A look-ahead of the whole 150 days
  refetched titles the feed would have refetched anyway, and the oldest title was about 70 days
  old in the replay below.
- `MetadataProviderRefetchSpread` sizes the slice. A title fetched on the limit's day has one
  refresh left before it passes 150 days, and each later day adds one. For every count of
  refreshes `k`, the titles with at most `k` left are divided by `k` and rounded up, and the slice
  is the largest of those, taken oldest first. One refresh a day then fetches each title before
  it passes, and a refresh that did not run raises the next slice.
- A library fetched in one day therefore takes nothing for 89 days and then 1/60 of its titles a
  day for 60 days, when the feed names none of them. A library of 8,800 TheTVDB and
  9,200 TMDB titles takes about 146 and 154 a day, about 210 and 580 requests with the feed's pages.
  The titles refetched in those 60 days come due again spread out, at up to about 98 a day.
- A replay of a large library's rows, with the feed naming about 2% of the held titles a
  day, took about 14 titles a day into the slice and never let a title pass 137 days.
- The titles an upgrade marked are sized by `MetadataProviderRefetchSpread` too, with the day of
  each mark as the day the title must be fetched by. Every title the upgrade to the version that
  keeps the facts in "Facts kept for the media table" marked is due 14 days later, so a refresh a
  day takes about a fifteenth of them. A library of 8,800 TheTVDB and 9,300 TMDB titles
  takes about 590 and 620 a day for 15 days, about 1,040 and 770 requests with their episodes, under
  a minute a day at 20 a second. A title the feed or the age refetched first leaves the marked set.
- The set asked otherwise is not spread. A refresh that stops partway leaves the rest of it for the
  next one, because each fetched row then names the language it was asked in. A title or an episode
  list that fails every time keeps its old record, so each refresh asks it once more until its data
  passes the 180 days. A title whose row stands on no ID any longer is counted and costs no request.

## Matching by name

`MetadataProviderMatchStep` searches the provider for a title no step from 1 to 6 anchors.
`metadata.match_titles`, Match Titles by Name on Settings → Metadata and on Setup's Features
step, turns the search off, which `MetadataProviderMatching` reads. While it is off,
`MetadataProviderTitleSync` sets no pass to search, so a title that nothing anchors stays on
the owed list and the next pass after it is turned on searches it. `ProviderMatchReview` then
gives both halves of Title: No Match an empty scope, so nothing waits there, and the titles that lack a
match their kind needs wait under Title Matching in their place. The top bar shows Metadata
Matches while any of its three areas, Title Matching, Episode Matching, and Media Server Matching, holds something,
which `TopbarCounts::alerts()` reads. Its count is what waits in the area the overview suggests,
the first of the three that has something waiting, and its tooltip names that area, as
`MatchesOverview::waiting()` reads them, and the link opens the overview. Settings → Metadata says
so in a sentence under Match Titles by Name, because that count can be thousands where Title: No Match
held a few. The wrong episode guard's two switches decide what Media Server Matching holds, so a
change of either refreshes every open top bar as a change of Match Titles by Name does. An anchored title is fetched as
before, a match an earlier search made is kept, and a person can still search a title by hand
from its Match block.
Every pass but the provider refresh searches. A plain scan searches the titles it found and the
titles an earlier pass left waiting, and Scan & Update and Deep Scan & Update search every title
in scope. A title stays without an ID only while a source that covers it has not answered.

- Readiness: `MetadataProviderMatchReadiness` lets a title be searched only when every usable
  media manager and media server that covers it has answered. A media manager covers the titles
  under its library path and has answered when it holds the title or recorded a probe that found
  nothing. A media server covers a title when its path names the server and one of the server's
  library folders holds the title, and it has answered when it holds the title or recorded in
  `runtime.mediaserver_title_absences` that it does not. A server records that after two scans
  of the library that do not list the title's changed file, or when the file's wait ends at its
  age limit. A library only Plex covers waits for Plex.
- Owed searches: a title that waits on a source is put on the owed list, so the next scan of
  any kind takes it up again. A verdict, an unchanged attempt, a person's decline, or an anchor
  settles it. The provider refresh never searches, so it leaves the row.
- One attempt per inputs: `runtime.metadataprovider_match_attempts` holds the last attempt per
  title and connection with a hash of `MetadataProviderMatcher::VERSION`, or for a series
  `SERIES_VERSION`, the kind, the folder's
  title and year, the episodes per season, the runtime in whole minutes, and the audio languages. A
  title whose hash is unchanged is not searched again. A title anchored by an earlier search is
  searched again when its hash changes. The version is raised with any change to the signals, the
  weights, or the retried forms, so the next pass that searches tries again every title an earlier
  matcher left in review or not found. A change to what a series alone is scored on raises
  `SERIES_VERSION`, so no movie is searched again for it. `MetadataProviderMatchRepository::record()` clears a
  title's candidates and writes its attempt and new candidates in one savepoint, so a write that
  fails partway leaves the title's earlier attempt and candidates whole rather than an attempt
  with none.
- A search match on a record that is gone: when the provider answers that it holds nothing under
  the ID of a `search` match, as after it merged or deleted the record, `MetadataProviderAnchorCheck`
  records the ID among the pass's conversion absences, and the same chunk searches the title again
  although its hash holds. `MetadataProviderMatchStep` leaves a candidate under such an ID out of
  the verdict, so the title moves to the record the provider holds now, waits in Metadata Matches, or
  reads not found and loses the row, the names, and the credits the connection wrote for it. A pass
  that does not search, such as the provider refresh, leaves the title owed, so the next scan of any
  kind searches it. A person's match on a record that is gone stays, because only the person changes it.
  `MetadataProviderAnchorCheck` records the provider's "not found" for it, and the row in Metadata
  Matches, the Match block, and the provider's panel on the Sources tab read Record Gone with the
  sentence `MetadataProviderGoneMatches::gist()` builds, such as "TMDB no longer has this record.",
  followed by `MetadataProviderGoneMatches::ADVICE`, "Use Search Match to choose another." The row and
  the panel draw the sentence in the warning color and the advice after it in the text color, and
  the Match block, which colors neither, reads both as one text from `text()`. The panel then leaves
  out its Fetch Failure fact, which would say the same thing again. The match keeps its row's earlier facts, so the provider's
  Missing view lists such a title too, beside the titles that hold no fetched row.
- A movie its media manager names by TMDB or IMDb ID, on TheTVDB, which stands on neither, is
  decided by each candidate's own links. The highest scored candidate whose details link one of
  the manager's IDs is accepted. With none, the highest scored candidate whose details link no
  other ID in a scheme the manager holds is accepted when its name and year are the manager's:
  the same comparison key of `TitleSimilarity::key()`, on its title or its original title, and
  the same year. Any other title is recorded as not found, never kept for Metadata Matches, and a
  candidate whose links name another ID is never accepted. On a large library TheTVDB's
  search had accepted 30 such movies it could not convert. The records of 16 linked
  other IDs and have no match now. Of the 14 whose records linked no ID Radarr holds, 11 carry
  Radarr's name and year and are accepted, and 3 differ in name or year and have no match.
  A movie an earlier search matched is decided again the same way when its hash changes, and
  with no pick its match is dropped: the pass deletes the row, names, and credits the connection
  wrote for it, as a person's "not on this provider" does. The manager's IDs, its name's
  comparison key, and its year are part of the attempt's hash, so a change to any of them
  searches the title again. When the runtime record of such a match is lost, the title is
  searched again, where any other search match stands in for its lost record.
- The verdict: `MetadataProviderMatcher` scores the candidates as the matcher calibration
  measured it. A top score of at least 0.85, a lead of at least 0.10 over the second and a
  title signal of at least 0.90 store a `search` match with its `match_score`. `MatchVerdict::passes()`
  holds that rule, and the matcher calibration grades through it too. `TitleSimilarity` gives a
  name that differs only in a leading article or its spaces 0.97, a name of two parts swapped, as
  `Jason Lives: Friday the 13th Part VI`, or of two neighboring words swapped, 0.95, and any other
  order of the same words 0.89, below the title floor, because a single word moved inside a name,
  as in `Man Bites Dog`, can name another title. A fuzzy score, at most 0.90, passes the floor only
  when it is above it, through `TitleSimilarity::reaches()`, so a name exactly at the floor goes to
  a person. Any other verdict
  with candidates keeps the top three in `runtime.metadataprovider_match_candidates` for Review
  matches, best first, so the `rank` column holds a candidate's place in that list. Its place in the
  provider's answer is read back from its Rank signal, which is 1 / (1 + place). Each keeps in
  `facts_json` its side of the signals, `MatchCandidateFacts`: the name
  and year it was scored against, every name the title signal compared, the runtime and season
  counts its details gave, the IDs they link, and the slug TheTVDB's search or title record
  answers, which its edit page needs. Search Match by ID or address keeps the record's slug too. A candidate stored before runtime schema 50 holds `{}` until its title is
  searched again. A search that finds nothing is recorded as not found. A detail read that got no
  answer, for any reason but "not found", leaves the title with no verdict and owed, because a
  candidate scored without its details loses the seasons and runtime signals. For the same reason
  the matcher reads the details of any candidate that leads the list unread and scores again, until
  the list is led by one whose details were read, so a fourth namesake is never accepted only
  because no runtime or season count was held against it.
- The search asks for adult titles too, and a name that finds nothing as written is searched again
  with its bracketed release tags cut from either end, as in `[YTS MX] Angels Egg`, then as the
  part before ` AKA ` and as the part after it, then with a `(XX)` country tag cut, with its
  punctuation read as spaces, with the part after ` - ` cut, and with ` and ` written ` & ` or the
  reverse. The release tags are a retry, not a cut before the first search, because a bracket can
  be the title's own, as in `[C] The Money of Soul and Possibility Control`. A bracketed year of
  19xx or 20xx, as in `Angel's Egg [1985] 1080p`, is the folder's year, read and cut from the name
  before the first search as a parenthesized one is. Each side of ` AKA ` names the whole title,
  so a name found by either is scored as searched. A provider adds its own retries through
  `MetadataProviderTitles::searchRetries()`. TheTVDB adds the name's first four words, each word
  with an apostrophe left out, because its search finds nothing for a long name or an apostrophe
  word and finds their first words. A name found by the ` - ` cut or the first words is scored as
  written. A candidate found only by the `(XX)` country tag cut is accepted only when its title
  signal is exact, through `MatchQueryForm::acceptsTitle()`, because the tag can be what tells two
  titles of the same name apart, so any other such candidate waits for a person.
- The search stops at the first form that finds candidates. The matcher calibration's sample of
  200 titles of a large library, named as their folders, measured 1.01 searches and 1.42 detail reads
  per title on TMDB, and 1.23 searches and 1.50 detail reads on TheTVDB. One search per title would
  save TheTVDB's 46 retries and lose 11 of its 171 right answers: 5 found without the year and 6
  by the first words, the ` & ` form, or the ` - ` cut.
- The matcher calibration grades an accepted pick against the provider ID its answer key holds.
  A pick for a title with no such ID is graded by its links: right when one is an ID a source
  names, wrong when they name only other IDs in the schemes the sources name, and counted apart
  as cannot be checked when they name none. So is a pick of another record of the same title: one whose details link an ID a source names,
  or a bare record with the key's name, no other link and no year on one of the two. TheTVDB
  holds some films twice, and links some records to another film's IDs. Over every movie of a
  large library it picked one wrong in about 2,000, where TMDB picked one wrong in about 950. A rescore replays the searches an earlier
  run recorded through `CachedProviderTitles` and sends none, but asks for the details of a
  candidate the record lacks, because the live matcher reads the details of a candidate that leads
  unread, and a rescore that skipped them would grade a verdict the live matcher never reaches.
- A folder name that ends in `...` or `…`, as Sonarr cuts a long one, is a cut name.
  `MatchQuery::named()` searches the part before the cut, and the title signal compares it with
  as much of each candidate's title as it keeps, through `TitleSimilarity::prefix()`.
- `MatchScorer` reads TheTVDB's ISO 639-2 language code, such as `jpn`, in the ISO 639-1 form
  the audio tracks use. It scores a candidate named with its own year, as TheTVDB names
  `Anne of Green Gables (1979)`, without that year too. TheTVDB's title record lists no episodes
  per season, so its candidates have no seasons signal.
- Not on this provider: a person's decision in `metadataprovider_title_choices`, with the folder
  name it was made under. The title is not searched again until its folder changes. The decision
  deletes the rows, names, and credits every connection of that provider wrote for the title,
  enabled or not, and owes it a merge. It holds against every source: a pass leaves the title
  without an ID even when Sonarr, Radarr, or an NFO file names one, counts it as not on the
  provider, and drops any row it holds, so only the person's own Clear Decision, Search Match, or
  Confirm replaces it. With no provider row, the header shows the media manager's ID for that
  scheme, so `DeclinedIdLinks` labels its chip as the manager's, such as Sonarr's TMDB, without the
  provider's dot, and leaves out an ID no media manager names. `MetadataProviderDeclines` reads the
  decisions for the page, and counts one only while the title's folder keeps the name it was made
  under, by the same `MetadataProviderDeclines::holds()` every pass reads, so after a rename the
  chip is the provider's own again when the pass fetches the record again. A decision names a provider type with a title service, and
  `MetadataProviderMatchDecisions` refuses any other name.

Metadata Matches, at `/metadata-matches`, lists the titles waiting with their candidates, posters,
and signals on Title: No Match, the titles Tabularr could not match by itself on a provider they
need, whose switch parts the titles a search found more than one candidate for, With Candidates
(`group=candidates`, attempts in review), from those it found nothing for, No Candidates
(`group=none`, attempts not found). The view counts both halves, and opens on the half that holds
a title, With Candidates first. The top bar links to it while titles wait, and Settings → Metadata and the
Match block link to it always. A title whose folder moved is not a matching question, so no view
lists it: a scan merges it by itself, as MEDIA_IDENTITY.md
[A title whose folder moved merges by itself](MEDIA_IDENTITY.md#a-title-whose-folder-moved-merges-by-itself)
says. A title waits on a usable connection that holds no fetched row
for it, so a connection turned off leaves the count, and a title an earlier search still
anchors stays matched. Title: No Match and the top bar count ask only about the providers
`RequiredProviders` names for the title's kind, from `metadata.required_movie_providers` and
`metadata.required_series_providers`, TMDB for a movie and TheTVDB for a series by default. Each
setting names a provider by its ID scheme, `tmdb`, `tvdb`, or `both`, and nothing stored about a
title changes with it, so both follow at once. A Missing view lists every movie and series no
connection of one provider holds a fetched row for, by title, with what keeps it there: a
decision, a failed fetch, the last attempt, or no search yet. Its Search Missing queues
`ScanGates::searchMissingMetadataProvider()` over every library, the provider's `Missing` pass
with no disk walk, under the provider's Get Latest task. Hide sets `hidden_at` on the
title's choice for that provider type, which keeps the title out of Title: No Match, that
provider's Missing view and the count. Hidden lists every hidden title still missing its
provider, over every provider, and Unhide clears the column. It lives on the choice, not the
attempt, so the 180-day expiry and a fresh search leave it, and Clear Decision keeps it. Hidden
reads the hidden choices first and looks each title up by ID, because checking every title for
a hidden choice would scan all of `media_titles`. A Missing view has to scan them, about 20 ms
on a large library. The counts of Missing, Matched, Fetch Failed, and the titles that lack
a needed match read the titles a provider holds a fetched row for once, as a list from the index
of fetched rows that V293 makes, and never look each title up in `metadataprovider_titles`, which
read a row of the table for each title, 36 to 65 ms a count on a large library and 13 to 22 ms
after. The count of Title: No Match's half with no candidates starts from the attempts that found nothing, which are few. A Matched view is the Missing view's complement: it lists every
movie and series a usable connection of the provider holds a fetched row for and no decision or
gone record keeps missing, through `matchedPage()` and `matchedCount()`, with the match tools and
the candidates a search left. Nothing in it waits, so its count is `MatchesTone::Quiet`, only the
full overview reads it, and neither a card's waiting count nor the top bar includes it. A
decision and a scan raise the events the top bar count
follows, and the page's view switch fetches `/partials/metadata-matches/refresh` on them for its
counts, the total, the groups, and the pager, so they agree with the top bar while the rows stay put.
The search field beside the view switch sends `q`, which `ReviewMatchesQuery` keeps in the address
and `TitleSearch` turns into one bound `LIKE` over the title's name, year, and folder name. Each
view's listing and its total take it, so the pager and the line above the rows follow the search,
while the view switch's counts and the top bar keep the whole views' counts.
Details draws each candidate's facts beside the title's own files through `ReviewMatchDetails`.
Each candidate's Fix opens the main page of the provider's `editPages` for its kind, and a title's
Metadata Matches dialog draws the same candidates with their Details. After Confirm on the page or
in the dialog, `ProviderMatchReview::differences()` hands `ReviewMatchDetails::differences()` the
kept candidate whose details were read, or the record a search by its ID finds, and
`provider-match-differences.php`, which both draw, lays the result out as the candidate box it
confirmed: the record's poster and its name and year where the box had them, the confirmation under
them in the success color, and the box's table in a success callout. The confirmation names the title
Tabularr knows only when its name or year differs from the record's, and the table lists only the
rows where the record and the title disagree: the title or another name the
record lacks, the year, a series' episodes and seasons, the runtime and language, and each ID the
title holds that the record lacks or holds another of. An ID of a site that the provider's record
cannot hold for the title's kind is compared nowhere on the page, because the descriptor's
`takesIds` lists the IDs its edit page has a field for, so a TMDB movie compares no TheTVDB ID.
The Seasons row of the Details says under the record's value how many of the episodes on disk
the record holds, counted season by season as the score counts them. A series' record
compares by the usual length of its stored episodes, which `ProviderRecordFacts::$runtimeOfEpisodes`
marks so the row says so, and by the record's own runtime where no episode has a length. Each row's Edit on TMDB or Edit on TVDB button opens the `editPages`
section that holds that data, named by a `ProviderEditPage` case, and
`MetadataProviderTitlePage::editUrl()` falls back to the main page when a provider declares no
section of that name. The table is computed before the confirm writes, so it compares the record
with what the title held while it waited. A record that holds nothing to compare is a no-op and
draws nothing, while a read that failed draws one line that names the provider and the reason the
failure carries, such as a `MetadataProviderFailure` from the search by ID, so a person is told the
comparison was not made. None of it writes anything to the provider.
A pass forgets the attempt and candidates of every
title steps 1 to 6 anchor, so a title a source identified since leaves the list. Confirm writes
a `user` match through `MetadataProviderMatchDecisions` and queues the folder's Get Latest from the
provider. The launch carries the title's ID and folder in the scan's `decided_titles` option, which
is engine plumbing as `scan_gates` is, and the scan ends by asking `ProviderTextRefresh` to have each
media server that takes the Tabularr Metadata Provider's text for that title send a metadata
refresh of that title's own items by their IDs on the server, through
`MediaServerProviderSetup::refreshItems()`, so the server shows the text of the new match. It is
never a library scan with `force=1` and never a metadata refresh of a library. The
notice names the record and the title with their years, says which servers refresh the title,
and says when a server's own IDs for the title name another record, because the provider's text
follows the server's match and only the server's Fix Match changes it. Each ID the page lists
is a link with a `copy-slot--room` copy button, and an ID whose own provider answered it no
longer holds it, which `MetadataProviderGoneMatches::goneIds()` reads from the answers a fetch
recorded, is marked No longer exists. The detail panel's Match block shows each provider's match state and offers Search Match, a
search by name, by ID or by the provider's address, with the same actions. A Search Match the
provider gave no answer to, by a search, a detail read, or a read by ID, answers with a line that
says why, and never with "Nothing found", which is kept for a provider that answered and holds no
such title. While the provider is asked, the form disables its Search Match button through
`hx-disabled-elt` and marks it through `hx-indicator`, so the button shows a spinner and keeps
its own look, `.btn--holds-press`, and a second press sends nothing until the answer or the reason
for no answer arrives. Each provider reads
its own addresses through `MetadataProviderTitles::addressId()`. A TMDB address names the ID. A
TheTVDB address names a slug, which `/series/slug/<slug>` or `/movies/slug/<slug>` turns into
the ID, and only a `/dereferrer/` address names the ID itself. A slug of digits is no ID:
`/series/24` is series 386167.

Compare Providers, the fourth area of Metadata Matches, lists where TMDB and TheTVDB disagree,
for users who add data to those sites. `CompareProviders` reads it through
`CompareProvidersRepository`, one query for each view and side, over what the scans keep. Missing
Titles reads the titles that one site fetched while the other found nothing for them or was marked
as not having them. Compare: Unlinked Records compares the ID each fetched record names in its `tvdb_id` or
`tmdb_id` column with the other site's match. Compare: Different Seasons compares the episode counts of each
season on both sites in `metadataprovider_volumes`, leaving out specials and seasons with no
episodes, and the TMDB orders in `metadataprovider_episode_orders`. Its buttons open the
descriptor's `searchPages`, `addPages`, `editPages`, and `seasonsPage` through
`MetadataProviderTitlePage`. A series whose TheTVDB slug is kept opens `slugSeasonsPage` instead,
TheTVDB's series page by its slug opened on its seasons, which loads at once, where the page of
every season in one order loads slowly. The page opens on the aired order with each other order a
tab beside it, because a fragment that names another order opens the aired order all the same. It
sends no request to either site, so its lists follow the next scan.

## TheTVDB's login and updates

TheTVDB's v4 API answers a request only with a login token. `TvdbClient` logs in with the key
alone, the build's project key or the connection's own, and keeps the token in
`runtime.metadataprovider_tokens` under a hash of the key, so every process reuses it until a day
before it expires a month later. A 401 drops the token and logs in once more, and a second 401
ends the pass as a refused key. A login that TheTVDB answers with 429 is not sent again at once:
the batch it was for fails as rate limited, the next batch logs in again, and three such batches
in a row end the pass. A token names its key's hash and no connection, so Clear Data and the
deletion of a TheTVDB connection delete every TheTVDB token, and each login deletes the tokens
that have expired, which are those of keys no connection holds any more. TheTVDB sends no rate limit headers, and 2,748 requests at 20 a
second drew no 429 on 2026-11-14, so its `MetadataProviderRateLimiter` keeps TMDB's 20 a second.

The 20 a second hold across every process of one Tabularr, because a scan's provider lane, a web worker
that searches for Review Matches, and the connection monitor ask the same provider, and each process
alone could take 20 a second. Each provider type has a turn file in the runtime folder's
`metadata-provider-turns` folder, and a turn locks it, reads the clock and when the next slot is free,
writes the slot after its own, and lets go before it sleeps, so a process that waits holds no other one up.
The file also keeps the times the latest 20 requests go out, because a batch goes out at once at the start
of its slots, and a batch of 12 followed 0.6 s later by a batch of 20 put 32 requests into one second
although the average stayed at 20. A batch therefore also waits until the second before it holds room for
all of its requests, and a batch of more than 20 waits for an empty second. A pass sends its requests in
batches of `SettingsRegistry::METADATA_PROVIDER_CONCURRENCY`, 10, which divides the 20, because two batches
of 12 never fit one second together, so each batch of 12 waited a whole second and every pass sent 12
requests a second. On a lab guest a Deep Scan & Update of a large movie library sent 12.6 requests a second to
each provider with batches of 12 and 20 with batches of 10.
The clock is read once the lock is held, because a time read before a wait for the lock is late by that
wait, and read again once the file is closed, so the time a slow share took is not slept again. A turn tries
the lock without blocking every 2 ms, because a blocking lock on an NFS share is retried with NFS's own
back-off, which held one turn 30.6 s on a lab guest, and after 2 s it takes its turn from its own process's
schedule. On that guest, six processes with the folder on an NFS share sent at most 21 requests in any
second, as on a local disk. A pause that
a 429 asks for holds back every process's turns as long. The times are the monotonic clock, which every
process on one machine shares, and a time further ahead than any turn can reserve, two minutes, as after
the machine restarted, is read as none. Where the file cannot be opened the limiter keeps its turns in its
own process, as it did before.

Get Recent Changes from Metadata Providers reads TheTVDB's `/updates` feed one day at a time: series and episode
updates for series, each episode naming its series, and movie updates for movies. The feed
answers 500 records a page in time order from a `since` time, so a day's read stops at the first
record past its end. It keeps 90 days, longer than the 60 a refresh reads any provider's feed for,
and a refresh further behind refetches the titles last fetched before that window, as TMDB's does.
A day whose read failed for any reason but "too large to list" stays unread: the refresh records
its feed as covered only through that day's start, so the next refresh reads the day again. An
adapter says "too large to list" with the failure reason `FeedDayUnlisted`, and with no other one,
because a page answered with a 500 or with no JSON is a read that failed, and treating it as a day
too large to list fetched the whole library again. TMDB's answer to a page past the last page it
serves, `status_code` 22, is "too large to list", because the page exists in the list and TMDB
will not serve it.

## What the connection monitor sends

The connection monitor tests each usable connection once every `CONNECTION_MONITOR_CYCLE_SECONDS`,
300, so a provider connection gets 288 probes a day for as long as the app runs. Each probe takes
a turn of the provider's `MetadataProviderRateLimiter`, the one its passes take turns from.

| Provider | Probe | Requests a day |
|---|---|---|
| TMDB | `GET /authentication` with the key | 288 |
| TheTVDB | `GET /genders` with the stored login token | 288, and a login about once a month |

`TvdbConnectionTester` reads the token `runtime.metadataprovider_tokens` holds for the key and
probes with it, so the monitor and the passes share one token. It logs in only when no token lives
or the probe answers 401 or 403, and stores the token that login issues. A token lives until a day
before it expires, a month after its login. The Test button runs the same probe.

## How a pass ends

`MetadataProviderPass` ends a pass at a refused key, at a run of requests with no answer, at a run
of answers with a status of 500 or higher, and at a run of requests still answered 429 after their
retries. An adapter calls `recordAnswer()` with every status it gets, a retried 429 included, so
the pass counts the answers and the 429s of any provider.

- A provider that is down often still answers, with a 502 or a 503 from the server in front of it,
  so `METADATA_PROVIDER_SERVER_ERROR_LIMIT`, 20, such answers in a row end the pass as a provider
  that stopped answering. The titles not yet asked stay owed with no failure counted against them,
  where a pass that asked on would have counted one failed answer for every title of the library.
  The limit is two batches, because one batch can hold a few records that the provider fails every
  time while it answers the rest. The titles that failed while such a run was open count no failure
  yet, because the run may still end the pass: `MetadataProviderPass::failuresToCount()` holds them
  until an answer below 500 closes the run, which counts them, or the run ends the pass, which drops
  them, so a provider that went down costs no title a failure. A run still open when the pass runs out
  of titles counts them, and a pass saved for a later batch saves them with it.
- A pass also stops when the database refuses to write its answers, as it does on a full disk,
  because every answer fetched after that would be lost too. That says nothing about the provider,
  so the pass's end is not recorded, and its titles stay owed.

- `MetadataProviderTitleSync` records how the pass ended in `runtime.metadataprovider_passes`,
  one row per connection, with its answers and its 429s. A pass that got no answer and ran to its
  end leaves the row as it was.
- `MetadataProviderPassHealthCheck` warns on Settings → Status about a refused key, and about a
  pass that ended on 429s or finished with at least `METADATA_PROVIDER_THROTTLED_ANSWER_WARNING`
  of them, 20.
- A warning clears after a pass that finishes below that count, when the connection's key or type
  changes, and `METADATA_PROVIDER_PASS_WARNING_HOURS` after its pass, 48.
- A provider that stops answering is the connection monitor's warning, so this check leaves it
  out.

Each pass logs one summary line per connection. Its request count is every request the pass
sent: the title and episode fetches, the matcher's searches and detail reads, the conversions,
and every page of the change feed. A title counts
as changed only when its stored answer, seasons, or episodes differ from what was held, so a run
that fetches the same answer again reports no change.

## How long provider data is kept

TMDB's API terms forbid keeping anything fetched from it for more than six months, and require
deleting all of it when the license ends. TheTVDB's terms of 2020-10-23 set no limit, and its API
guide invites a full copy, but its rows live in the same tables and take the same rules, because
every rule below works over every provider connection. These rules keep the data inside that
limit.

- The daily refresh refetches every title last fetched 150 days ago or more, which keeps an
  answering provider's data inside the limit with a month to spare. It takes the oldest titles
  a slice a day, so no day refetches a library fetched in one day. See [What the daily refresh
  fetches](#what-the-daily-refresh-fetches).
- A fetch that fails on data older than 180 days, or after the anchor moved, clears that data and
  the names the connection wrote for the title.
- Prune History and Logs runs `MetadataProviderExpiry` every day, whatever a connection's state. It
  deletes every row fetched more than `METADATA_PROVIDER_KEEP_DAYS` ago, 180, with the names its
  connection wrote, so a disabled connection or one that stopped answering keeps nothing past the
  limit.
- Deleting the connection deletes its rows, seasons, episodes, and the names it wrote.
- A connection whose type changes loses its rows, its last pass, its match attempts, the IDs it
  could not convert, and its owed fetches, through `MetadataProviderConnectionPurge`, because the new
  type would otherwise spend a request on each fetch the old type was owed.
- Deleting the connection and Clear Data also delete the matcher calibration's record of the
  provider's answers, because that record names the provider and no connection, as the login tokens
  do, so it would otherwise wait out the 180 days.
- Seasons and episodes follow the same limits: they are fetched with their title, and System
  Maintenance deletes those fetched more than 180 days ago.
- Metadata Matches candidates hold the provider's names, posters, and overviews, so System
  Maintenance deletes every attempt in review made more than 180 days ago with its candidates, and
  the next pass that searches the title writes fresh ones. It also deletes the matcher
  calibration's answers fetched and runs started more than 180 days ago, with their results.

A plot is a string of `shared_strings` a provider row names, so a deleted row leaves it behind until
the sweep of Prune History and Logs, which runs after the expiry in the same task and deletes every string no
row names any longer.

Each delete owes its titles a merge, so no canonical column keeps a value only that data supplied,
see METADATA_SOURCES.md [A source's data goes away](METADATA_SOURCES.md#a-sources-data-goes-away).
`metadataprovider_title_choices` stays, because a confirmed match and a chosen order are the
user's decisions, not the provider's data.

Artwork, photos, and credits are held to the same limit. The artwork cache serves a provider's
image for 179 days, a browser's day short of the limit, and never asks its host about it again,
because a path never changes its picture. Deleting a connection, Clear Data, and a changed type
delete every provider's cached image. Prune History and Logs also runs
`MetadataProviderImageExpiry` every day, whatever a connection's state. It deletes every
provider image file older than `METADATA_PROVIDER_KEEP_DAYS`, every provider credit written
before then or whose title has no answered row from its connection, and every person only those
credits named, with no Plex key or MusicBrainz ID. Deleting the connection deletes its credits.
A failed fetch that clears a title's answer, because the ID moved or the answer passed the age
limit, deletes the credits of that connection and the people only they named in the same
transaction as its Detailed rows, through `PeopleRepository::deleteTitleProviderCreditsWithin()`,
and the merge the title is owed drops them from its canonical people.

## Which connection's row counts

A title can hold a row of each connection of a provider, so every read that takes one row of a
provider for a title takes the row of the lowest connection of that provider that is on and not
deleted. A connection that is off or deleted gives nothing, and when no connection of a provider is
on, that provider gives the title nothing at all, so the merge, the Media Table,
the Tabularr Metadata Provider, the NFO and `.plexmatch` writers, the episode map, and the episode
orders all read the same row. `MetadataProviderWinningRow` holds the rule:
`rowIdSql()` picks a title's row, `episodesRowIdSql()` the row whose episodes were fetched,
`episodesFirstRowIdSql()` the row with fetched episodes first, and `connectionIsOn()` is the test
itself, for a read that lists rows rather than picks one. `ProviderRowPicksFollowOneRuleTest` reads
every statement under `src/` and fails when one orders the provider tables by `connection_id` or
takes their `MIN(connection_id)` without the rule.

A few reads list the rows of every connection on purpose, and the test names each of them: Metadata
Matches, the connections that hold a title for a fetch, the provider artwork sources, which apply
their own check of a usable connection, and the orders that no file was scored against yet. The test
reads SQL, so a read that orders by connection and keeps the first row of each provider in PHP has
to name the rule in its SQL too. `MediaDetailRepository::fetchMetadataProviderDetails()`, which
fills the Sources tab and the overview of each source in the Media Table, does: it orders the rows of
connections that are on first, so it shows the row the merge reads, and it still shows the lowest
row of a provider whose every connection is off, with `connection_in_use` false, so the panel says
beside it that the connection is turned off and its values are not used.

Media managers and media servers follow the same rule in the merge, which
[METADATA_SOURCES.md "A connection that is off"](METADATA_SOURCES.md#a-connection-that-is-off)
describes. `ConnectionInUseSql` in `App\Connections\Registry` holds the condition for every source:
`predicate()` tests one connection ID, `IN_USE_IDS` is the same list for SQL a constant holds, and
`creditCounts()` passes a title's credit that no provider connection wrote or one whose provider
connection is in use. A filter's suggested values and a column's population read only the source
rows of connections in use, and every read of `media_title_people` that shows a title's people, from
the Cast tab and the people columns to the NFO writer and the Tabularr Metadata Provider, skips the
credits of a provider connection that is off. A person's photo comes from a provider connection in use
before a newer one of a connection that is off, and a connection that is off is never asked for it, so a
person whose only photo is a connection's that is off shows the photo Tabularr already holds, or none.
`TitleCreditReadsSkipConnectionsOffTest` reads every
statement under `src/` and fails when one reads the credits without the rule, and names the few that
keep every credit on purpose, such as the purges and the writer that replaces a source's credits.
`SourceRowReadsSkipConnectionsOffTest` does the same for the rows of media managers and media servers.
The IDs that anchor a title's match are the one read of those rows that keeps a connection that is off,
because a title whose anchor went away is searched again by its name.

The merge stores what it chooses in `media_titles` and `media_title_details`, so a change of which
connection is on changes nothing in the Media Table until the title is merged again.
`ConnectionRepository::syncFromConfig()` therefore names every connection that a save took into use
or out of it, by turning it on or off, deleting it, or bringing it back, to the
`ConnectionUseChange` port, and `ConnectionUseOwedMerges` records each of them in
the owed work ledger as a `connection-title-merges` row, in the same transaction as the save. The record names the
connection alone, because reading every title a media server holds took over 4 seconds on a large
library, too long for the save to wait. `MediaTitleOwedMergeRepository::oweRecordedConnections()`,
which every repayment of owed merges and every scan calls first, then owes a plain merge of every
title that a metadata provider, a media manager, or a media server among them holds a row of,
through a title, a season, or an episode, in short writes outside the save. The merge asks no
source anything, because it reads the rows that are already stored. Every save that can turn a connection
on or off, on the Connections page, in Setup, from an imported settings file, or from a restored
backup, closes through `ConnectionServingSave::afterSave()`, which `ConnectionFirstFill` implements,
and a restore that brings no settings calls `queueConnectionUseRuns()` alone. Both start Rebuild Title
Metadata with its option `owed_only` when a title or a recorded connection waits, so the run merges
only the titles that wait and nothing else, once, and `ConnectionUseOwedDuty` starts that run when
a record outlives a run that stopped. They queue Rebuild File Added Dates first, for the files of a
media server so changed, which [DATABASE.md](DATABASE.md) describes under
`V330FileAddedDatesFromServersInUse`. Runtime step 73 owes the same merge once for every title that a provider
connection which is off or deleted already held when it ran, and runtime step 75 does the same for
the media managers and the media servers.

## Episode orders

A series' episodes are numbered in one of several orders, and the files on disk follow one of
them. `EpisodeOrder` names them in the app's vocabulary: Aired, DVD, Absolute, and a named
alternate. Every source maps its own words onto it: Sonarr 5's `seasonType` (`official`, `dvd`,
`alternate`), the order a Plex show sets for itself (`tmdbAiring`, `tvdbAiring`, and `aired` are
Aired, `tvdbAbsolute` is Absolute, `tvdbDvd` is DVD, and every other order is a named alternate),
the `DisplayOrder` a Jellyfin or Emby series sets (`aired` and `originalAirDate` are Aired, `absolute`
is Absolute, `dvd` is DVD, and every other order, such as `storyArc`, is a named alternate), and TMDB's
episode groups. Jellyfin leaves `DisplayOrder` out for a series that sets no order, and Emby answers
`Aired` for one, measured on all 86 series of lab guest 687 with Jellyfin 12.4 and Emby 4.10.2.0 on 2026-12-01, so an
Emby series' `Aired` counts as no order of its own, as an empty one does. Emby carries `DisplayOrder`
only when the request names it, so a listing that holds series asks for it.

The Media Table's Episode Order column of the Title group shows the order this chain resolves for each
series, once when every metadata provider that serves episodes resolves the same order and per
provider when they differ, with the step that answered in its tooltip. `TitleEpisodeOrderColumnResolver`
fills it after the page is read, so it sorts and filters nothing.

`EpisodeOrderChain` resolves the order a provider fetches a series in, first answer wins.

| Step | Answer | `episode_order_source` |
|---|---|---|
| 1 | The order a person chose in Metadata Choices or with Set in Tabularr on Metadata Matches, in `metadataprovider_title_choices` | `user` |
| 2 | On TMDB, the episode group a media server sets for the show, because it names TMDB's own group by its ID where Sonarr's order is TheTVDB's | `media_server` |
| 3 | The media manager's order, because Sonarr names the files on disk in it | `media_manager` |
| 4 | The order a media server sets for the show itself, `mediaserver_titles.episode_order`, from the item that wins the title among those that did not match another work | `media_server` |
| 5 | The active group of the `episode_groups` of the series' [NFO file](NFO_FILES.md#as-a-metadata-source), while its folder reads them: `AIRED`, `DVD`, `ABSOLUTE`, or a named `ALTERNATE` | `nfo_file` |
| 6 | The library path's stored `episode_order`, `aired`, `dvd`, or `absolute`, which the path dialog's Metadata sets | `library` |
| 7 | Aired | `default` |

A step from step 2 on does not answer when the provider's stored order it names has the series'
files counted and none of them at its own episode number, and the steps after it answer instead, so
no source moves a series to an order that fits none of its files. Plex set to TheTVDB's Absolute,
for one, names Absolute, and TMDB's Absolute from Aired has no file named `S01E01` at its number,
because an absolute order places a file by the absolute number in its name. `EpisodeOrderChain`
finds the stored order as a fetch selects the offered one and reads its counts through
`EpisodeOrderRepository::countedOf()`. A person's choice always answers, because it is theirs, and so
does Aired, because the chain ends with it anyway and passing it over would change only the source
the numbering rule below reads. An order Tabularr does not hold or has not counted answers, as for a
new series before its first pass fetched its orders, and the next pass that covers the series
fetches it again once its counts show that the order fits none of its files.

A TMDB group means nothing to TheTVDB, and TheTVDB's named orders nothing to TMDB, so there a media
server that sets one does not answer. A named order is asked for by the name the server gives in
brackets after the provider's, as `2009 Series` of `TheTVDB (2009 Series)`. A group is stored as an
alternate whatever its type, so it joins the files by season and number. A group TMDB does not offer
leaves the steps after it to answer, with the record below, and so does an NFO file's alternate, which names
no provider.

TMDB's own seasons are its Aired order, and Absolute numbers its seasons 1 and up in one run
under the name Absolute from Aired, because TMDB's community names many of its groups Absolute or
Absolute Order. Every other TMDB order is a community episode group: type 2 is Absolute, type 3 is
DVD, and the rest are named alternates. A group whose name repeats an earlier order's, ignoring
case, takes the lowest number from 2 after its name that no order of the series has, so every
place that lists a series' orders names each one apart. TheTVDB numbers a series in up to seven season types: `official` is
Aired, `dvd` is DVD, and `absolute` is Absolute, its own numbering of each, and `alternate`,
`regional`, `altdvd`, and `alttwo` are named alternates, named by the type's `alternateName`,
such as Netflix, which is the name Sonarr stores. A resolved order takes the provider's own numbering of it, else the
first group of that order, and an alternate is matched by name. A person's choice names one group
by ID. A provider that offers none of it fetches Aired instead and records
`episode_order_fell_back`.

A TMDB episode group is numbered as Plex numbers it, so a file that plays in Plex under the group
finds its episode by its numbers. The group's lists become seasons 1 and up in their `order`,
whatever the values are, and each list's episodes are numbered from 1. A list that is mostly TMDB
specials becomes season 0 and the lists after it close up, and exactly half specials keep a
season. Several lists of specials share season 0 and number from 1 each, so one number can hold
several episodes. `metadataprovider_entries.position` tells them apart, 1 for the first, and a
reader that joins by number takes the first. An empty list is no season. Measured in Plex on 54
groups of 40 shows on 2026-11-23.

`metadataprovider_volumes` and `metadataprovider_entries` hold every season and episode the
provider lists in that order, not only the ones on disk, keyed by their numbers and position. A series is
fetched again when the request its episodes were stored under differs from what the chain now
resolves, and the new order replaces the rows whole. A series whose episodes are stored in the
order the chain resolves is not fetched again when only the step that resolves it changed, as when
a person chooses the order the episodes hold already, so the pass writes the new step to the row's
`episode_order_source` without a request, because the numbering below reads it. A failed fetch
keeps rows of the same order younger than 180 days and deletes any other.

TheTVDB's official order fit 42 of the 43 Filipino series TMDB's did not, and 52 of 55 others in a
sample of 1,000, measured 2026-11-14, so TheTVDB ranks ahead of TMDB in the shipped source order
and no TMDB episode group is picked on its own. The detail panel's Order tab shows the order,
its source, and where the files stand in it, in the season table of the series' card on Metadata
Matches, and choosing another order, of TMDB or of TheTVDB, with Set in Tabularr on that card, or
for a selection of series in Metadata Choices, queues the owed pass of each provider whose order moved, which fetches the
series again in its order.

### The order Tabularr numbers a series by

Each provider stores a series' episodes in the order the chain resolves for it, and
`MetadataProviderNumberingRow::byTvdbSql()` names the one of the two stored orders that Tabularr
numbers the series by, which the groups of Episode Matching, Tabularr's icon in a card's Used By
column, and the next episode all read. TheTVDB's row numbers the series when it holds episodes and
one of these holds, and TMDB's row numbers it otherwise.

| Case | Why |
|---|---|
| TMDB's row holds no episodes, or there is none | The series has only TheTVDB's episodes |
| A person chose one of TheTVDB's orders and none of TMDB's | A person's choice wins, on either provider |
| The order came from the media manager, as TheTVDB's row says, or as TMDB's row says while TheTVDB's row holds the same kind of order, and TMDB's order came from neither a person nor a media server's TMDB episode group | Sonarr numbers the files in TheTVDB's order of the kind its series type names, so Aired from Sonarr is TheTVDB's Aired |

Both rows are the ones `MetadataProviderWinningRow::episodesFirstRowIdSql()` picks, and the rule reads
the stored `episode_order_source`. TMDB's row counts for Sonarr's source too, because a TheTVDB row
fetched before its source was recorded says `default` until a pass of TheTVDB covers the series
again, which can be months away, and the kinds must match, so TheTVDB's row holds the order Sonarr numbers the files in.

On a copy of a large library, measured 2026-12-07, the rule moves 97% of the series, whose
order came from Sonarr, to TheTVDB's aired order and 18 whose TMDB match holds no episodes, and it
leaves 168 on TMDB's order. Of the moved ones, both aired orders have every file at its number
for 92%, TheTVDB's alone for 8%, and TMDB's alone or neither for the few that are left. Without the clause that reads
Sonarr's source from TMDB's row, only half of them would move, because the other TheTVDB rows were fetched before
their source was stored.

## Plots, collections, and episode crew

A fetch keeps the provider's plot of the title, of each season, and of each episode as `summary_id`
on the row, a `shared_strings` ID, so a plot several sources hold is stored once. The title row keeps
the tagline and a movie's collection too, and an episode row its directors and writers, names in the
provider's order. Each is in the language asked, and a provider that holds none in it gives none,
because a plot in another language would hide the next source's. The merge ranks the plots and the tagline with every other
source's, as [METADATA_SOURCES.md](METADATA_SOURCES.md#what-each-source-gives) describes, and a file that
holds several episodes takes the first one's plot.

| Text | TMDB | TheTVDB |
|---|---|---|
| Title plot | In the title's answer | In the title's answer, its translations |
| Tagline | In the title's answer | In a movie's translations, and a series has none |
| Collection | In a movie's answer, its name in the language asked | None |
| Season plot | In the seasons' answer, none for an episode group | A request per season |
| Episode plot | In the seasons' answer or the group's | In the episode pages |
| Episode directors and writers | In the seasons' answer | Not fetched |

- TheTVDB's series record lists the languages each season's plot is held in, so a season is asked,
  at `/seasons/{id}/translations/{language}`, only when it lists the language and the order lists an
  episode of it. A season TheTVDB answers with an error keeps no plot. One it does not answer fails
  the series' list, so the stored list stays.
- A TMDB episode group's episodes carry no crew, so a series numbered by one asks for its seasons too,
  one request for each 20 of them. A group stands without its crew when TMDB answers that request with
  an error.
- TheTVDB's crew is on each episode's own record alone, a request per episode.

On a library of 9,400 movies and series, counted 2026-11-24, a full fetch takes about 11,400 requests of
TMDB, none of them for the plots and the crew. It takes about 11,000 of TheTVDB and at most about 4,600 more for
season plots, one for each season in the language. TheTVDB's crew would take about 78,600 more, about an
hour at 20 a second, where TMDB lists the episodes of all but a few of its 2,200 series.

## Facts kept for the media table

A fetch keeps the small facts each provider answers beside its title, season, and episode, so the
media table can show and filter them. They come from the answers a fetch already asks for, so they
add no request. `MetadataProviderTitleFacts` and `MetadataProviderEpisodeFacts` carry them from the
mappers to the repositories, and each is a column of `metadataprovider_titles`,
`metadataprovider_volumes`, or `metadataprovider_entries`, as `CurrentSchema::METADATA_PROVIDER_FACT_COLUMNS`
lists.

| Field | Column | TMDB | TheTVDB |
|---|---|---|---|
| Networks | `networks_json` | Every network of a series, in TMDB's order | The original network, then the latest one when it differs |
| Vote Count | `vote_count` | `vote_count` | None |
| Wikidata ID | `wikidata_id` | `external_ids.wikidata_id` | The `Wikidata` entry of `remoteIds` |
| EIDR ID | `eidr_id` | None | The `EIDR` entry of `remoteIds` |
| Season Count | `season_count` | `number_of_seasons` | None |
| Series Type | `series_kind` | `type` | None |
| In Production | `in_production` | `in_production` | None |
| Last Air Date | `last_air_date` | `last_air_date` | `lastAired`, when it is not after the day of the fetch |
| Next Air Date | `next_air_date` | The air date of `next_episode_to_air` | `nextAired` |
| Next Episode Season and Number | `next_season_number`, `next_episode_number` | The season and number of `next_episode_to_air` | None |
| Production Countries | `production_countries_json` | `production_countries`, as two-letter codes | A movie's `production_countries`, as two-letter codes |
| Homepage | `homepage` | `homepage` | None |
| Adult, Softcore | `adult`, `softcore` | `adult`, and a series' `softcore` | None |
| Collection ID | `collection_id` | `belongs_to_collection.id` | None |
| Budget, Box Office | `budget`, `box_office` | `budget`, `revenue` | `budget`, `boxOffice` |
| Box Office US | `box_office_us` | None | `boxOfficeUS` |
| Video Release | `video` | A movie's `video` | None |
| Default Episode Order | `default_order_kind` | None | `defaultSeasonType` |
| Episode Order Randomized | `order_randomized` | None | `isOrderRandomized` |
| Slug | `slug` | None | `slug` |
| Air Days, Air Time | `airs_days_json`, `airs_time` | None | `airsDays`, `airsTime` |
| Season Rating | `metadataprovider_volumes.rating_tmdb` | Each season's `vote_average` | None |
| Finale | `finale_kind` | `episode_type`, in the aired order only | `finaleType` |
| Production Code | `production_code` | `production_code` | None |
| Episode Rating, Vote Count | `rating_tmdb`, `vote_count` | `vote_average`, `vote_count` | None |
| Airs Before Season and Episode, Airs After Season | `airs_before_season`, `airs_before_episode`, `airs_after_season` | None | `airsBeforeSeason`, `airsBeforeEpisode`, `airsAfterSeason` |
| Movie | `is_movie` | None | `isMovie` |

- A field with one meaning across the providers is one column, so a filter on Last Air Date asks
  both providers' groups the same way. A provider's groups list only the fields it answers, because
  `ConnectionTypeDescriptor::$providerFieldsNotGiven` names the rest, so TheTVDB's groups show no
  Vote Count, Rating TMDB, or Collection, and TMDB's no Air Days.
- A word from a fixed set is stored as a small number. `SeriesType` holds TMDB's kinds of series,
  `FinaleType` the four places an episode can end, and `TvdbSeasonType` TheTVDB's episode orders,
  numbered as TheTVDB's `/seasons/types` numbers them. `FieldValueNames` gives the builders and the
  cells their names. An episode that ends nothing is Not a Finale, so a filter can tell it from an
  episode fetched before Tabularr kept this, which holds no value.
- A short list, the networks, the countries, and the air days, is a JSON list of names, which the
  filters read as `JSON_NAME_LISTS` does any other.
- `airs_time` is the network's own time of day, in the time zone of the network's country, as
  TheTVDB answers it. It is no time in the viewer's zone.
- TheTVDB's `lastAired` can be a date still to come, because TheTVDB counts an episode it has
  scheduled, such as 2027-01-03 for The Simpsons on 2026-11-29. `TvdbTitleMapper::facts()` keeps it
  only when the episode has aired by the instant of the fetch, so the column holds a day an episode
  aired or nothing, as TMDB's `last_air_date` does. An episode airs on its date at the series'
  `airs_time` in the series' country, which is the original network's country or else the series'
  original country, and a country of several time zones counts in the one furthest ahead of UTC, such
  as New York's for the United States. `TvdbTitleMapper::hasAired()` makes that comparison, so an
  episode that aired this morning in Japan counts at once, where the UTC day would have hidden it until
  the next fetch, and an American episode whose day began in UTC but that has not aired yet in New York
  waits. A series with no air time counts from the start of its day there, and one with no known
  country from the start of the day in UTC.
- A TMDB episode group lists each episode with the `episode_type` of its aired season, which says
  nothing about where the group puts it, so a DVD order that opens with an aired season finale would
  call its first episode a finale. An episode read from a group therefore keeps no finale kind, and
  its other facts stay.
- A value of the wrong shape is no value. A Wikidata ID is `Q` and digits, an EIDR ID the
  `10.5240/` form, a homepage an `http` or `https` address, an air time `H:MM` or `HH:MM`, and
  money a whole number of dollars of at least one. TheTVDB answers money as text with cents, which
  is read and rounded.
- TheTVDB's season names come from the season translation request "Plots, collections, and episode
  crew" describes, so a season TheTVDB is not asked about holds no name.
- A fact changes no merge. A row whose only change is a fact owes the title no merge, because no
  canonical field reads one.
- A homepage is no Bulk Rename token, because a web address cannot be part of a file name.

The upgrade that adds these columns marks every fetched title due within
`METADATA_PROVIDER_NEW_FACTS_SPREAD_DAYS`, 14, days, in `refetch_due_by`, and "What the daily
refresh fetches" takes a slice of them each day. A fetch of the title clears the mark, and a fetch
that fails keeps it, so the next refresh asks again.

## The episode map

A provider's episode joins a file's episode through `metadataprovider_entry_matches`, the episode
map, and never by its number alone. A file numbered S02E01 therefore takes TMDB's name, date, and
still where TMDB calls that episode S01E13.

The map holds one row per media entry and provider type: the provider's episode IDs, the proofs,
the state, and whether the provider's text joins. A file that holds two of the provider's episodes
has two IDs, and two entries the provider joins share one. It is in the main database and keyed by
the provider's type, because a person's answer cannot be made again and outlives a connection.

| State | Meaning | Its text joins |
|---|---|---|
| `sure` | Two proofs agree, or one name that tells enough, and none contradicts them | Yes |
| `review` | One proof or none, or proofs that disagree | Where the number agrees and nothing contradicts it |
| `none` | The provider lists no episode it could be | No |
| `person` | A person decided, and no pass changes it | Yes, where the person named an episode |

`EpisodeMatchRun` compares a series' entries with one provider's episodes. The entry's name and
date are the media manager's, and the file name is read for a name where the manager gives none. A
media server's name and date are never the file's, because the server may have matched the number.

A file Sonarr manages is on the episode Sonarr has it on, whatever its own name says, as "A file Sonarr
manages" below says, so none of what follows here reads its file name.

Sonarr has an episode at each number in its own order, so a file Sonarr does not manage, in a show whose
files follow another order, as a DVD order, carries Sonarr's name and date of another episode, and a
media server that numbers the file as Sonarr does shows that episode too, with its ID. Where such a
file's own name names one of the provider's episodes, Sonarr's name, else its date, names a third, and
no media server names another than those two, the run sets Sonarr's name and date aside, and also every
media server's ID of Sonarr's episode, and reads the file's name, and the match carries `Sonarr Differs`.
Those all follow the file's number, so none of them is a proof of it, while the runtime, which does
not follow the number, still counts. The merge then takes no name, date, or plot of Sonarr for that
episode, and takes the provider's ahead of every media server's, because a server that follows
Sonarr's number shows Sonarr's episode. A file whose name names nothing, and a media server alone,
never overrule Sonarr, because Plex numbers a file without a name in the order of its library, which
is TMDB's after December 3, 2026, and may be another than the file's.

Such a match is never Sure where the file's own name is unlike the name Sonarr gives the episode at
its number, because nothing but the file's name speaks for either episode.
`EpisodeMatchRun::overrule()` returns those entries as `$disputed`, and their match is a review until
a person chooses the file's episode in Choose Episodes. Mojo Swoptops keeps its Sure matches, because
each file's name is Sonarr's own name of its episode and only Sonarr's date of it differs. An
undecided match counts as Not known everywhere: the guard's `ShownEpisodeRepository::KNOWN` leaves out
a review with `Sonarr Differs`, and `HeldEpisodeRepository` names the file by the episode its own
name gives, so neither a card nor Set Episode Order judges the file by a name no one has checked.
`EpisodeMapRepository::playable()` gives Compare Episodes and Choose Episodes the file their Play
button opens.

`EpisodeMapRepository::namedOtherwiseFiles()` gives the card's warning of files named for other
episodes its count, and Rename in Sonarr, the dialog the button beside that warning opens, its files,
as `FileNamedOtherwise`. It reads the names alone, whatever the file's matches say, because the
episode Sonarr has a file on is the check: each live file Sonarr manages, which a `mediamanager_files`
row of a connection in use says, whose file name's episode title, by `EpisodeMatchRun::titleText()`,
disagrees with Sonarr's titles of the episodes the file holds, by `EpisodeTitleAgreement`. Where
Sonarr's episode rows name the file's record (`mediamanager_entries.remote_file_id`), those episodes
are the ones the file holds, so their titles are compared, and a file whose name's season and episode
numbers, such as S01E02, give none of them is named for another episode whatever its title, as a
release's own name Sonarr imported onto another episode. Rename in Sonarr gives it Sonarr's name. The
numbers in the name are compared and not the episode the file's item is on, because the sync puts the
file on Sonarr's episode whatever its name says. That one
comparison also gives the Same chips and the rename sentence of the dialog of the files a media server
shows wrong, so a cell that reads Same never stands beside an offer to rename. Two titles disagree
when their words differ. Letter case, punctuation, colons, spacing, and accents do not count, because
Sonarr's naming writes a colon as a spaced dash or a dash between dots, "&", "+", and "and" read alike
between the titles of a file of several episodes, and a part number reads alike in parentheses, after
"Part", or alone. A title cut short agrees with the title it starts, with "..." at its end or none,
because Tabularr's file name shortener writes "..." and Sonarr's {Episode Title:N} cuts a title. A file
whose name gives no title, an episode Sonarr gives no title, and a file Sonarr does not manage are
never counted. Neither is a file whose episode Sonarr gives only a placeholder title, by
`EpisodeTitleAgreement::placeholder()`: "TBA", "TBD", "TBC", one of them spelled out, "Untitled" alone,
or the word for an episode with its number, as "Episode 5", "Season 2, Episode 8", "Folge 12", or
"S01E05", in the languages `PlaceholderEpisodeName` knows, because Rename in Sonarr would write the
placeholder over a real title and Sonarr's next refresh gives the episode its title. A number alone,
as "1984", is a title. A file whose own title is a placeholder where Sonarr has a real title is
counted, because renaming it gives it the real title. `RenameInSonarr` asks Sonarr's rename preview when the dialog opens and lists each
file with the name Sonarr gives it, or keeps. Rename starts Rename Files in Media Manager on the
listed files by `media_file_ids`, and nothing on a page load asks Sonarr. When a run of that task
renamed a file, `KeptOrderRepository::forgetSeriesOf()` forgets every media server's kept read of the
file's series, because the read names the files by their old names, and a media server sync forgets a
kept read through `MediaServerKeptReadWatch` when it sees a file of the series at a path the read does
not hold, as after Sonarr renamed the file on its own.

A file's own episode title, the words after its number, or after the air date a daily series' file has in
place of a number (`AirDateName`), with the release's tags taken off, decides its match where it names exactly one of the provider's episodes, by the same name or one at least
0.85 alike, such as "The End" for "The End?", but a title that is a name and a Roman numeral, such
as Atomic Puppet's "AP vs. Disastro II", names the second of that name where another file's title
names it whole. `EpisodeMatchRun::titleTarget()` reads it. The title
also matches an episode in another season, in the specials, or in a season numbered by year, where
the file's own number names no episode in its season or the title's episode is a special, and two
files whose titles name the same episode with no part are its two halves where they are consecutive,
as "Pilot (1)" and "Pilot (2)" are, through `halfTarget()`. Such a title takes the episode from a file
that holds it only by its number or by a server, and that file is matched again. A title that names
another episode by chance does not decide, as the next paragraph says, a generic title such as
"Episode 5" names nothing, and on an order TheTVDB marks randomized a match the title proves stays
sure, because the mark doubts the order's numbers and not a name.

A title that names several episodes of the provider letter for letter, and none of them in the
file's own season, takes the one that stands beside the episode its nearest neighbor's title took,
as far from it as the two files stand apart, through `EpisodeMatchRun::byTitleBeside()`. Jersey
Shore: Family Vacation's S09E05 "Back to School" names S08E01 and S08E23, and S09E04's title took
S08E22, so the file is a copy of S08E23. A neighbor counts only where its own title is its episode's
name letter for letter in at least three words and its match is not a review, because The Great
British Bake Off names its weeks alike every season, and a title such as "Botanical Week" names too
little to point at another season's week. The pass never takes the episode from a file that holds
it, and a title whose neighbors point to none of its episodes, or to two, stays without a match for
a person to answer in Choose Episodes.

A file's name can hold the title of another episode by chance, as `Show - S01E03 - Pilot Program.mkv`
does beside an episode named "Pilot", and two checks keep Sonarr's episode for such a file. Sonarr's
episode stays where another file holds the named episode by its own name and by Sonarr alike, because
a show in another order has Sonarr's name of a third episode on that file too. It also stays where the
words of the file's name are as much like the name of Sonarr's episode as the run asks of two similar
names, because the file then names Sonarr's episode in other words. A file titled as Sonarr names its
episode keeps that episode too where Sonarr dates it as the provider dates the episode at the file's
own number and no other file's name names that episode, because a title only alike to an episode
elsewhere is then the provider naming another episode in like words: Food Wars' "The New Totsuki
Elite Ten" is TMDB's '"The Totsuki Ten" Reborn' at its number, not TMDB's special "Totsuki Elite
Ten". Where Sonarr dates the file a day off, on another episode, as on Mojo Swoptops, or another
file's name names the episode at its number, as TMDB holds two of Scare Tactics in the other order,
the title decides.

| Proof | Rests on |
|---|---|
| Server ID | A media server names the provider's episode ID, and a name or a date agrees |
| Converted ID | TMDB answers with this episode for TheTVDB's ID of the file |
| Name | The names are the same by letters and digits. A name several episodes have, or one that differs from others by a number alone, needs the date too |
| Similar Name | The names share their words, with a clear lead over the next on both sides. Names that hold different numbers or parts are not alike, and words only one side has in brackets do not count |
| Date | The dates are the same. A date alone matches where one episode holds it on each side, or as many on each side pair in order |
| Runtime | The file runs as long as the episode, and few others do |
| Place | The episode stands as far from its matched neighbors as the file does |
| Sonarr | Sonarr lists the file on this episode of TheTVDB's aired order, which makes the match sure alone |

- `Number`, `Conflict`, and `Sonarr Differs` are kept beside the proofs and are none of them. The
  number breaks a tie, and decides alone only an entry with no name and no date to compare, where no evidence of the
  title puts an episode off its own number. The provider has to hold every number of the season, and
  of every season where nothing in the title can be compared.
- "Episode 12", "第12話", "TBA", and the series' own name with a number are no names.
- A run of dates a day or a week apart on the two sides steps off the order at its ends, so a match
  by date that stands off the file's own number needs a name or an ID near it with the same step. One
  that has none goes back to its own number as a review.
- A name of three written words or more is sure alone where one episode on each side has it word for
  word, the dates do not differ, and no media server shows another episode.
- Two names of one form with other numbers, as "Notes - 01" and "Notes - 02", contradict a match that
  no name or converted ID made, unless the dates agree. Where the dates agree the match is a review.
  `EpisodeName::otherNumberThan()` holds the rule.
- A special whose name is unlike the name of the episode at its number takes none of that episode's
  text where neither date can be compared, and the match is a review with `Conflict`. Sonarr numbers
  specials as TheTVDB does and TMDB numbers them in its own way, so the special at a file's number is
  often another one. The rule holds only in a series where three files or more found their episode by
  a name, because that shows both sides name it in one language, and it never reaches a numbered
  season, whose numbers agree far more often than its names. On a large library, measured
  2026-11-29, it took the text of another special from 185 files, and about one in ten of those was
  the right special under another wording, which a person now answers.
- Names of one language that are unlike never match by a date alone. Where most episodes that a
  date alone tells have unlike names, the two sides are of two languages and the names say nothing.
- A server's ID that contradicts the file's name and date changes nothing, since it may be the
  server's mistake. That name is Sonarr's, unless the file's own name overrules it as said above for
  a file Sonarr does not manage.
  One that nothing else of the file supports is a candidate only where no other file takes the
  episode by its number.
- An episode an order lists twice is one episode.
- TheTVDB sets `isOrderRandomized`, kept as `order_randomized`, on a series whose own order it does
  not trust, such as one a streaming service shows in another order to each viewer. The mark says
  that the numbers of TheTVDB's aired order prove nothing, and says nothing against an episode's
  name or air date. On such a series a sure match on that order stays sure when a name, a similar
  name, a date, a converted ID, or Sonarr's placement of a file Sonarr manages proves it,
  `EpisodeProof::identifies()`, because Sonarr's import is where a person checked that file, and becomes a review when
  nothing but numbers proves it: the episode number, a server's ID, which the server took from the
  same file name, its place, or its runtime. `EpisodeMapBuilder::doubted()` holds that rule for
  every title whose `EpisodeMapTitle::$orderDoubted` is set. The map then counts those reviews in
  `episodes_to_review` even where they stand at their own number, so the aired order does not fit
  while one waits, the Episode Matching area does not count it as matching every episode, and no
  `.plexmatch` file pins it to TheTVDB's order, while a review whose number agrees still gives its
  text. A card of Metadata Matches says that TVDB lists the series in a random order only while such
  a file waits, which `EpisodeOrderReviewRepository::filesKnownByNumberAlone()` counts. The mark
  never makes the chain pick another order, a DVD or an absolute order of the same series is matched
  as before, and a person's answer stands. The mark is part of the map's key only where it is set,
  so the map of every other series keeps its key, and its words in the key name the rule, so a
  series built by an earlier rule is matched again at its next merge.

On a large library, measured 2026-11-23 on titles whose answer is known, with the
provider's numbers scrambled first, three in 10,000 sure matches on TMDB were not the episode at the
file's number, and most of those are joined episodes whose names say so. On TheTVDB none
was.

The run never reads every episode of a series for each file, because a daily series such as a game
show or a soap opera lists tens of thousands of episodes, and the merge matches it again each time a
scan or a sync changes it. Each search is therefore a lookup. `EpisodePhrases` finds the episode names
that a file name holds by looking up the file name's own runs of words, `EpisodeRuntimes` counts the
episodes that run as long as a file in a sorted list, and the episodes of a date, the episodes that
share a name, and the nearest neighbors that a name or an ID matched are found by their day or by a
binary search. The one place where every entry still meets every episode is the search for a similar
name, which the run skips when it would compare more than 250,000 pairs. On made-up series, measured
2026-11-29, 20,000 episodes with as many files take about a second, where reading every episode took
85 seconds. `EpisodeMatchRunScaleTest` holds both the answers and `EpisodeMatchRun::comparisons()`, the
count of what a run reads.

`EpisodeMapBuilder` runs inside the merge, over the titles the merge covers, so every scan and sync
step that changes a title's files, names, or provider list rebuilds its map, and a scan that merges
nothing builds nothing. It sends no request. `episode_map_key` of the provider row's row in
`metadataprovider_episode_map_titles` is a hash of everything the map of the title compared, so a title whose inputs are the same is left as it is. The
key starts with `EpisodeMapBuilder::keyMark()`, such as `v9:`, which names `EpisodeMapBuilder::VERSION`,
the version of the matcher that built the map, so a map an earlier matcher built is found by its key
alone. A key with no mark is older than the marks and counts as built by an earlier matcher too.

Raising `VERSION` needs no migration. After the update, `RebuildEpisodeMatchesDuty` in the background
runner finds the series whose map an earlier matcher built, through
`EpisodeMapRepository::seriesMatchedBefore()`, and starts Rebuild Episode Matches, a system task that
runs beside every other task where the memory has room for it. The task takes `REBUILD_EPISODE_MATCHES_SERIES_PER_STEP` series at a
time, builds each one's map again, which counts the matches that changed, and merges them as a scan
merges a series, so the guard, the next episode, the episodes' details, and open pages follow. It
works from what Tabularr stores and sends no request, a series whose map the current matcher built
is not in the list, and it ends before its next step when a library scan runs or waits, when a person
stops it, or at its time limit. The duty starts no run while a scan runs or waits, while a run is
unfinished, or for ten minutes after one ended, and the next run goes on with the series left, because
the list is read from the keys. Once no series is left, the duty looks again only once an hour, which
finds the maps an older backup copy brings back. On a copy of a large library whose maps
were older than version 9, measured 2026-12-12, the pass matched every series again in about three
minutes and changed 3,035 matches of 85 series, the same matches a whole Rebuild Title Metadata makes.

A test stands for an update by building `EpisodeMapBuilder` with a later version, which the code never
does, see `RebuildEpisodeMatchesSystemTaskTest`.

`EpisodeIdConversions` asks for a Converted ID in the provider's own pass, over the series whose
episodes that pass wrote: a file the map gives none of the provider's episodes, sure on a provider
whose IDs the port converts, while the provider lists an episode no file has. Every file Sonarr
manages is asked for too, whatever its match says, because the answer is the provider's link to the
episode Sonarr has the file on, which wins over a title or a date that names another episode, as "A
file Sonarr manages" below says. TMDB is the one provider that converts, from TheTVDB's IDs, by `/find`, one
request for each such episode, at most `EPISODE_ID_CONVERSIONS_PER_TITLE` of a series in one pass. An
answer that names two episodes of the series is kept as none, because it tells neither. The answer
stays on the map's row and is asked again only when the other provider's ID changes or after
`METADATA_PROVIDER_REFETCH_AGE_DAYS`. `EpisodeMapRepository::conversions()` gives the map an answer
only while it is for the episode the entry's match of the other provider is sure of, so an answer
for an episode the entry no longer holds, as after Sonarr moved the file, is no proof. Each daily
refresh then asks, through `EpisodeIdConversions::askMissing()`, the IDs of the series whose IDs no
pass ever asked and of which Sonarr manages a file (`EpisodeMapRepository::titlesNeverConverted()`),
the lowest series ID first, up to `EPISODE_ID_CONVERSIONS_PER_REFRESH`, 36,000 requests, half an hour
at TMDB's 20 a second. A library whose series were filled before the links were asked would
otherwise get them with each series' refetch, months later, and a copy of a large library needed about
nine refreshes for them. The scan merges each series a link was kept for,
because the map matches the files by the link only once it is built again. A new series gets its links
at its first fill.

What the map works out for a provider row is in a table of its own, `metadataprovider_episode_map_titles`,
one row per provider row by `provider_title_id`, because the provider row keeps only what the provider
answered and how it was asked. A provider row the map has not counted has no row there, and every
reader reads its columns as empty, as the media table's Files to Review and the other fields of the
map do through `ProviderEpisodeMapFields`. Deleting a provider row deletes its row by the foreign key.
The map counts the files outside the specials, in `episodes_at_number`, `episodes_at_another`,
`episodes_to_review`, and `episodes_without_match`, and `episodes_fit` is 1 when all are at their own
number. `episodes_at_special` counts the files of `episodes_at_another` whose episode is a special. A file whose match a person has to judge is in `episodes_to_review` alone, unless its number
joins it. A count an update added is null until the title's next merge, and the views say it is not
counted yet. A season row
is `joined` where most of the files of its number are its episodes, which is what a season's name
and poster join by. Writing or clearing a title's episode list deletes the map's row of the provider
row, so the counts and the key are empty until the next merge. A title that takes a copy of an emptied
title's provider record, as Split Apart's handover does, takes its `episodes_fit` with it, and the
next merge counts the rest for the files the title holds.

A provider whose episodes went, with its connection or at the age limit, loses its automatic rows at
the title's next merge, and a person's answers stay. The map holds IDs alone, so the 180 days do not
reach it.

A person's answer, given on the side by side list, is the `person` state. It takes its episodes before
anything else is matched and stands through every rebuild until the person clears it. A file that held
one of them is matched again, and two files with the same answer are both that episode. A file Sonarr
manages takes no answer, as "A file Sonarr manages" below says.

- An answer names one episode or several, because a file such as `S01E01-E02` holds two. The list
  of the file names the first, Add an Episode gives it a list for each further one, and every list
  sends the whole answer. `EpisodeOrderReview::answer()` keeps each episode once, those the provider
  lists in the order of its own list and after them those it no longer lists. An episode the
  provider does not list is refused unless the file's answer holds it already, so choosing another
  first episode keeps a second one the provider dropped, and it joins again when the provider lists
  it again. The row keeps the first in `provider_id` and all of them in `provider_ids_json`, as an
  automatic match of two episodes does, so the merge, the purges, the rematches, a title fold, and
  Rename Files to Episode Order keep and read every one of them alike.

- An answer belongs to its entry, the season and number, and not to the file. A file Sonarr renumbers
  keeps no answer, and the file that takes the old number takes the answer with it. The manual sends a
  person who renumbers outside the app to Clear My Choices.
- A series whose provider row moves to another record loses its answers on that provider, in the same
  transaction as the row. Each named an episode of the record before, or said a file is none of its
  episodes. An earlier connection of the provider that holds the series' episodes is the one the
  answers were given against, so they stay when a later one moves.

### Copies of an episode's file

A second video file of an episode, such as a 720p version beside a 1080p one, has a line of
versions of its own, a media item linked to the same episodes as the first's, see MEDIA_IDENTITY.md
"History by identity". `EpisodeMapRepository::filesAndCopies()` reads the items of one kind, part,
and ordered set of episodes as one, `setOfEachItem()`, and every video file of them in the order of
their rows. Where such a set holds several, the entry's file is the one whose record Sonarr's row of
one of the set's episodes names, else one Sonarr keeps a record of, else the first, because the
first file in the database need not be Sonarr's, and Sonarr's rescan keeps the record of a file it
imported onto an episode whose file was gone, on no episode, once the episode's own file is imported
again. Each other video file of the set is an `EpisodeCopy` of its entry, but only where the set
holds that one episode alone and the episode has no other set, because only then is each file the
whole episode. `EpisodeMapBuilderTest` holds that the schema step that gave each copy its own line
changed nothing this reads. A subtitle beside the file is no copy, and neither is a file beside one part of an episode
split in parts or beside a file of two episodes, nor a file Sonarr has on another episode, which
`SonarrFilePlacer` puts on that episode. A release's sample is no copy either where no media manager
lists it and one lists the entry's file, because `ReleaseSampleRule::isNamedOrFiledAsSampleIn()`
names it a sample, such as `Season 02/Naruto.Shippuden.S02E01.sample.mkv`, which the library keeps as
a second video of its episode until Remove Release Leftover Files cleans it up, so the episode stays
sure and keeps its `.plexmatch` line. Where no media manager lists either file, the sample is no copy
when MediaInfo read it as no longer than `ReleaseSampleRule::DEFAULT_LONGEST_SAMPLE_MINUTES`, the
longest sample Remove Release Leftover Files takes by default, and the entry's file as longer, and
such a sample is never the entry's own file, whichever of the two the library found first. A sample
whose length is not known, or that runs longer, is a copy as any other video of the episode, and
because the copies are part of the map's key, a length MediaInfo reads later builds the map again.

- The match rests on the entry's file alone, so a copy changes no match by itself. A copy is judged
  by the rule the entry's own file is judged by, `FileNamedOtherwise::copyNamesOther()`: its name
  numbers another episode than the one Sonarr has the entry at, `numbersOther()`, or gives another
  title than the episode's, `namesOther()`. Such a copy makes its episode a review with the
  `Conflict` proof on every order, `EpisodeMapBuilder::copyDoubts()`, so the order no longer holds
  every file, `episodes_to_review` counts it, and a media server's cell counts the copy, and each
  file of the episode Sonarr does not manage, as not known, because the match no longer proves the
  episode. `CopyNamedOtherwiseTest` holds the copy's rule against the card's warning on a file Sonarr
  manages, `FileNamedOtherwise::ofRows()`, for every name it combines.
- The episode's title is Sonarr's, because Sonarr's placement is the check. Where Sonarr gives none,
  or only a placeholder such as "TBA", it is the provider's title of the episode the entry is matched
  to in the order Tabularr numbers the series by, `MetadataProviderNumberingRow`, as the card's notice
  for a series no media manager manages compares a file. Where that order has no match of the entry, or
  only a placeholder for its title, it is the title of the other provider's match, because the copy
  puts that match in doubt too: TMDB can have no episode at a file's number where TheTVDB has one, as
  for Naruto Shippuden S02E01. That match is the one stored from the map's last build, so a series
  whose numbering order holds no match yet, as at its first build, has `EpisodeFiles::$waits` set, and
  `EpisodeMapBuilder::rebuild()` builds it once more after the build that wrote the matches.
- Two exceptions name no other episode. A copy whose title agrees with the title in the entry's
  file's name names what that file names, so two copies named alike are no doubt, even where the name
  is out of date and Sonarr gives the episode another title since, as on Ted Lasso S04E10 of a large
  library, and the two file titles are compared both ways, so either may be cut short. A
  copy whose name gives no title, or a placeholder such as "Episode 7", is no doubt either.
- A person's answer stands, so a person who chose the episode in Choose Episodes is not asked
  again. A file Sonarr manages takes no answer, so such an episode stays a review until the copy is
  renamed or deleted.
- The copies are part of the map's key only where a series has one, so the map of every other
  series keeps its key. Schema step V340 clears the key of each series a media item of which holds
  two live video files, so Rebuild Episode Matches builds those series alone again after the update
  and a copy from before it is judged then.
- Compare Episodes lists each copy in a row of its own under its episode's row, with the episode
  title the copy's file name gives, as a file Sonarr does not manage goes by, its whole file name in
  the cell's tooltip, and the episode's match, and its CSV file names the copy by its whole file
  name. Named Otherwise lists a copy named for another episode until a person answers for the
  episode.
- A media server's cell and the dialog of what a server shows wrong judge a file Sonarr keeps a
  record of on no episode, beside the file Sonarr has on the episode, by its own name, as they judge
  a file Sonarr keeps no record of, `SonarrFilePlacement::besideTheEpisodesFile()`, because Sonarr has
  only the other file on the episode.

### A file Sonarr manages

A file Sonarr manages is on the episode Sonarr has it on. Sonarr numbers its episodes by TheTVDB's
aired order and by no other, and a person checks which episode a file holds when Sonarr imports it, so
the episode Sonarr lists the file on is the file's episode, and a file name that names another episode
is out of date, which Rename in Sonarr puts right. Tabularr never says that Sonarr may have such a file
under the wrong episode, and never makes it wait for a person or calls it Not known because its name
disagrees.

- `FileEpisode::$managed` says that Sonarr manages the entry's file: the entry has Sonarr's episode
  row, and a media manager in use lists a live file of the entry, `MediaManagerWinningRow::listsFile()`.
  The Sonarr sync deletes the `mediamanager_files` rows of a series' live files that Sonarr no longer
  lists once it has read the series whole, the series, its episodes, and its files, with no request
  failed and every file record looked up, `SonarrSyncAdapter::dropFilesNoLongerListed()`. A read
  that failed, or a file record a library exclusion keeps from being looked up, deletes nothing, and
  a row whose file record Sonarr still lists stays, whatever path Sonarr gives the file, because
  Sonarr keeps a record's ID when it renames or moves the file and the scan sees the new path later. A
  file whose record Sonarr dropped while it stays on disk is then one Sonarr does not manage, so its
  own name is its evidence and Choose Episodes offers it. The file and the identity chain stay.
- The Sonarr sync keeps on each episode's row the record of the file Sonarr has on it, its
  `episodeFileId`, in `mediamanager_entries.remote_file_id`, and `SonarrFilePlacement` gives a file the
  episode whose row names its record. That is another episode than the one its file name numbers where
  Sonarr kept a release's own name (its Rename Episodes setting is off) and a person, Reorder Files, or a
  scene mapping put the file on another episode, and where the name holds no number, as a daily file named
  by its air date. The sync then puts the file itself on that episode, `SonarrFilePlacer`, so its media
  entry, the media table, Rename from Template, Write NFO Files, and the Episode Matching card agree, as
  [MEDIA_IDENTITY.md "A file on the episode Sonarr has it
  on"](MEDIA_IDENTITY.md#a-file-on-the-episode-sonarr-has-it-on) says. It does so in every sync that
  stores a series' files and episodes, and the first full read after the update puts the files of the
  whole library right. The sync takes the record off the row of an episode Sonarr lists no longer, as
  after TheTVDB gave the episode another number. A row read before Tabularr kept the record names none
  until the next Get Latest from Media Managers, which the database update leaves owed, and a file no row
  names is placed by its name.
- A file that is not on Sonarr's episode yet, because its rename or its move is newer than Sonarr's read,
  still takes that episode's numbers, `FileEpisode::sonarrSeason()` and `sonarrNumber()`, and its name and
  date. A file of several episodes has its entries paired with the episodes that name its record in the
  order of their numbers, and an entry that holds a file Sonarr has on the entry's own episode stays
  there, whatever episode another of its files is on. `SonarrFilePlacement` is the one place that reads
  this, so the matcher, the warning of files named for other episodes, Reorder Files, the wrong episode
  guard, a server's cell, and the cell's dialog agree.
- A name that numbers another episode than Sonarr's gives the file no number on any provider's order,
  before and after the file is placed, because neither the number in its name nor the number of Sonarr's
  episode is the file's own there (`FileNamedOtherwise::numbersOther()`). The card's warning reads the
  same comparison, so it still counts such a file and offers Rename in Sonarr.
- A media server numbers such a file by its name, so it shows the file as another episode, and its cell and
  dialog say so. A server that plays two files as versions of one episode, where Sonarr has them on two,
  keeps one row for both, and `ShownEpisodeRepository` counts each file of the row by its own episode.
- On TheTVDB's aired order, `EpisodeMapTitle::$sonarrOrder`, `EpisodeMatchRun::bySonarr()` gives each
  such file the episode Sonarr has it on before anything else, a person's answer included,
  and the match is `sure` with the `Sonarr` proof and whatever else agrees, Sonarr's name and date
  among them, and nothing refutes it. On TheTVDB's randomized aired order it stays sure, because the
  proof says which episode the file is, `EpisodeProof::identifies()`.
- On a TMDB order, `EpisodeMatchRun::byLink()` gives the file, sure, the TMDB episode TMDB itself
  links to the TheTVDB episode Sonarr has it on, its converted ID, with the `Converted ID` and `Sonarr`
  proofs, even where TMDB's title or date of that episode differ from Sonarr's, as TMDB's "Untitled
  Draft Ten" for Frasier's S11E10 does. Every TMDB order follows from that episode. Only a file whose
  TheTVDB episode TMDB links to no episode, or to more than one, finds its episode as on another order
  below, and its match waits for a person where the titles and dates disagree.
- On any other order, a DVD or absolute order Tabularr is set to, the file finds its episode
  by Sonarr's name and date, as a sure match of TheTVDB's episode does, and its converted ID follows
  from TheTVDB's match. The title in its file name is no evidence, so neither `overrule()`,
  `byTitleElsewhere()`, nor a title beside it moves the file, and no other file's title takes its
  episode away.
- The merge takes Sonarr's name, date, and plot for the file, as for any file Sonarr numbers alike.
- A person's answer for such a file counts for nothing. The builder sets it aside in
  `metadataprovider_entry_matches.set_aside_answer_json` as the match takes its place, and makes it
  the file's answer again once Sonarr no longer lists the file. Clear My Choices clears it with the
  rest, a title fold carries it, and a purge counts it as a person's work. Choose Episodes never lists
  such a file, and `EpisodeOrderReview::answer()` refuses one.
- A media server's cell, the dialog of what a server shows, and Set Episode Order judge the file
  against Sonarr's episode, so a server that shows the episode an out-of-date name gives shows the
  wrong episode. Where the server shows the file under IDs no match of Tabularr names, the file is
  shown right when the server's episode title is Sonarr's whole title, case, punctuation, colons, and
  spacing aside, `EpisodeTitleAgreement::shownAgrees()`, `HeldEpisode::whyNotKnown()`, and
  `ShownEpisodeRepository::markOf()`, and otherwise it is not known because of those IDs,
  never because Tabularr is not sure of its episode. A server shows whole titles, so a title that is
  only the start of Sonarr's names another episode, and a placeholder such as "Episode 3" on either
  side says only a number, so neither shows the file right.

### A file named by its air date

A daily series' file is often named by the day its episode aired, as `Show - 2024-03-06 - Title.mkv`,
where another file holds its season and episode number. A library scan reads no episode from a date, so
the scan puts such a file on no episode. In a series Sonarr manages, Sonarr's read puts it on the episode
Sonarr has it on, as [A file Sonarr manages](#a-file-sonarr-manages) says. In any other series,
`AirDateFilePlacer` puts it on the episode its date names in the order Tabularr numbers the series by,
[The order Tabularr numbers a series by](#the-order-tabularr-numbers-a-series-by), TMDB's or TheTVDB's,
whichever order that is, so the file takes that episode's season and number in it, and in an absolute
order its absolute number too. A file whose name also holds a season and an episode number goes by its
number, and a series or a file that a media manager in use lists is left to that manager.

- `EpisodeMapBuilder::rebuild()` runs the placer over its series before it reads their files, so every
  library scan and every fetch of a provider's episodes places the files it brings, and Rebuild Episode
  Matches places those of every series once after an update, because the update raised
  `EpisodeMapBuilder::VERSION`. It sends no request and reads only stored episodes, so a series whose
  episodes were not fetched yet keeps the file on no episode until they are.
- Where one episode of the order aired on that date, the file stands on it, and its match is sure by the
  date and the number it took from it, `EpisodeMatchRun::dateOfName()`.
- Where two or more episodes share the date, the episode title after the date chooses when it names one
  of them alone. Otherwise the file stands on the first of them, numbered seasons before specials, that
  holds no video and that no other file of the same placing took, so two files of one day stand on two
  episodes. The number such a file took is no proof, so its match is a review whatever the date and the
  neighbors say, the episode it stands on is the one offered, and a person chooses its episode in Choose
  Episodes. Until then the episode takes no text of the provider, because a review joins the provider's
  text only where the number is a proof, so Rename from Template skips the file with "Air date is missing".
- A date on which the order lists no episode leaves the file on no episode, and Episode Matching lists it
  under No Episode Number.
- The file moves as Reorder Files moves one, `RenumberedItems::place()`: its line takes the episode, its
  side files go along, and what the NFO file beside it says is joined to the episode, `VideoNfoRejoin`.
  The file stays on that episode when the order or the provider changes later, as any placed file does,
  and the episode map then judges it on the new order.

## How the files fit an order

`metadataprovider_episode_orders` holds each order TMDB and TVDB offer for a series, one row per
order with its provider in `service`, with the place of every episode in it and the counts of the
series' files there. A place is a season, a number, an absolute number, and the provider's episode
ID, so an order is scored through the episode map of its own provider with no name or date of its
own. The Aired row keeps the names and dates of its episodes, and another row keeps them only for an
episode whose title Tabularr holds nowhere else, such as one TheTVDB lists in a DVD order alone,
because a Jellyfin or Emby server that shows that order names the episode by it.

| Count | The file's episode |
|---|---|
| `at_number` | Has the file's own number in the order |
| `at_another` | Has another number there |
| `at_special` | Of `at_another`, is listed only among the specials |
| `needs_review` | Is for a person to say |
| `without_match` | Is not in the order, or no match is known |

- The files counted are those on disk outside the specials. A match that its number in the stored
  order supports and nothing else is a review in any order that numbers it otherwise.
- `EpisodeOrderScore` is the one rule, for an order's row, for the title row, and for each row of
  Compare Episodes. Metadata Matches and the Order tab, which draws the card's season table, read the counts of
  the last merge. Compare Episodes, and what else lists one series' orders, count the files now, so a
  list and its rows agree. A merge
  that finds no episodes of a provider deletes its matches and empties the counts read from them.
- An order fits where every file stands at its own number and none is a review or without a match.
  A review that joins at its own number stands there, so its order can fit. A score counted now
  keeps those files apart as `reviewAtNumber`. The sentence of an order counts them at the same
  episode number, as the counts a merge stores do, so a card of Metadata Matches, the Order tab, and
  Compare Episodes give one count. It then says how many are at another number and how many of
  those are specials, and ends with how many of them are still to review, such as
  "20 of 22 at the same episode number, 2 at another number, 1 of them a special, 1 to review".
  Tabularr's panel on a card says the same of the order it opens. The filters of Compare Episodes show them as
  Needs Review. On an aired order TheTVDB marks randomized the stored counts leave out the reviews
  that only their numbers prove, which [The episode map](#the-episode-map) describes.
- Set Episode Order in Media Servers counts another thing: how Plex shows each file in the order, judged by
  the IDs and names of the episode the media manager says the file holds against the episode Plex
  shows there. Compare Episodes judges by the episode Tabularr matched to the file, so a file
  Tabularr matched to a special while its media manager names a regular episode is a different
  number in Compare Episodes and stays right in Set Episode Order in Media Servers. Its words say so: a file
  "stays right" or "is not known" there, and is "at the same episode number" here.
- Every series holds every order TMDB and TVDB offer for it, whether or not its files fit Aired,
  because a person may number a series by any of them and a media server may show it in any of them.
  `EpisodeOrderLists` fetches them in each provider's own pass and asks only for what Tabularr does
  not hold:
  - A pass that fetches a series whose orders were never fetched, `episode_lists_fetched_at` empty,
    asks for each order it does not hold, so a new series has every order from the scan that finds
    it, as LIBRARY_SCAN_CONTRACT.md asks of a new item.
  - A series whose files do not fit the provider's Aired order, `NOT_FITTING` of
    `EpisodeOrderRepository`, asks for each order that is due, as the upkeep below owes it.
  - A series a media server in use shows in an order of the provider that is not held,
    `EpisodeOrderRepository::shownUnheld()`, is due on the provider's next pass, so a card never says
    that the season table has no row for the order a server shows.
  - A series the provider's change feed lists, through `changedIds()` of `TvdbTitles` and
    `TmdbTitles`, asks for each order again, as a recheck of Deep Scan & Update does. No other pass
    asks for an order Tabularr holds, Scan & Update and the age refetch included, so an airing
    show's orders follow its new episodes about once a week and an ended show's are fetched once.
  - Aired is left out of a series whose files fit it, because the members of Aired are the
    provider's episodes `metadataprovider_entries` holds already, which Set Episode Order lists
    Aired from. A series that does not fit stores Aired, because its scores and the Set Episode
    Order listing read the stored order's members.
  - A series that holds its orders costs no request, and no page load asks for one, because each
    order costs a request, and a TVDB order one for each 500 of its episodes. One call asks for
    every order of a slice, so the requests run at the client's concurrency. It builds the maps
    first. `EPISODE_ORDERS_PER_TITLE` caps them. It asks for places only, in the title's own
    language, so an episode group sends no request for the crew and a TVDB order none for its
    seasons' plots.
  - Orders are deleted with the rest of a provider's data before they are six months old, which
    empties `episode_lists_fetched_at`, so the next pass that fetches the series asks for them again.
  - A library scanned before every series held every order catches up through the Fetch Other
    Orders task, which pages through the series whose `episode_lists_fetched_at` is empty and asks
    for what each lacks.
- Each order that answers is kept whatever the others do. One goes only where the provider answers
  that it holds no such order, or where a record that lists the series' orders no longer names it. A failure,
  an empty answer, a pass that ends first, and a record without its list take nothing away.
- An order that fails keeps what it answered before, and its row holds `failure`, `failures`, and
  `next_try_at`. The wait is that of an owed fetch, `METADATA_PROVIDER_OWED_FETCH_RETRY_HOURS` and four
  times longer after each failure, 1, 4, and 16 hours, and `METADATA_PROVIDER_OWED_FETCH_FAILURE_LIMIT`
  failures end it until Scan & Update or a person asks. It is the order's own, because a scan that finds
  a title starts an owed fetch's count again. Every pass adds the series whose wait is over and asks for
  the failed orders alone. A refused key and a pass that ended count for no order.
  A wait farther ahead than the longest a failure sets is over, as [SCHEDULING.md "A clock that was set back"](SCHEDULING.md#a-clock-that-was-set-back) says.
- A person who chooses Fetch Other Orders on a card, or Look for New Orders in Set Episode Order in
  Plex, asks TMDB and TVDB for every order at once through `EpisodeOrderFetch`, each provider that
  has a connection on and an ID of the series, and reads on the Episodes tab and on the series' card
  in every Episode Matching view why an order failed. The card's season table lists only the orders Tabularr holds, so for the
  short time before a series' orders are fetched, and after a fetch failed, the card offers Fetch
  Other Orders among its actions and says the failure's reason in its note.
- The first start after an update from a version before `FetchOtherOrdersOwed::FIRST_FULL_SCAN_VERSION`,
  whose scans fetched the other orders only of a series whose files did not fit Aired, marks one run
  of the Fetch Other Orders task owed in `app_settings` (`episode_orders.fetch_owed`), from
  `WebRuntimeBootstrapper` beside the AppUpdated event. A new install records no earlier version, so
  it owes nothing. `FetchOtherOrdersCatchUpDuty` in the background runner starts the task as a
  system run with the task's own priority and time limit while the run is owed, a provider is
  connected, no run of it is unfinished, none ended in the last `REST_SECONDS`, the time in
  `episode_orders.fetch_owed_retry_at` has passed, and `EpisodeOrderFetch::countMissing()` finds a
  series due. A run that reaches its end, whoever started it, settles the mark when
  `EpisodeOrderRepository::countSeriesAwaitingAnswers()` finds no series of a connected provider
  that still waits for an answer: one whose orders were never kept, or one with an order that
  failed fewer times than `METADATA_PROVIDER_OWED_FETCH_FAILURE_LIMIT`. Otherwise it leaves the mark,
  writes the retry time `METADATA_PROVIDER_OWED_FETCH_RETRY_HOURS` ahead, and says how many series
  wait for which provider. Fetch Other Orders pages a series whose failed order's wait is over as
  well as one whose orders were never kept, and a record the provider says it does not hold marks
  the series answered (`markRecordGone()`). A run its time limit stopped leaves the mark with no
  wait, so the next one fetches the rest, and a run a person stopped settles it.
- `EpisodeOrderUpkeep` runs after each rebuild of the map. It counts the files again in the orders
  whose `score_key` is of another map, and owes a fetch to the connection of TMDB or TVDB whose row
  of a series does not fit that provider's Aired order and whose `episode_lists_fetched_at` is empty.
  That provider's next pass of any kind answers the debt, also where the stored answer is current.
- `EpisodeOrderRepository::ordersOf()` lists one provider's orders, the most files at their own
  number first, then one that a media server in use lists for the series, which it reads as
  `server_offers` from `remote_episode_orders_json`, then the fewest files to review or without a
  match, and then the aired order before an alternate and DVD. Plex names a TMDB order by TMDB's ID
  in the entry's `tmdb` and one of TVDB's by its own ID, such as `tvdbAiring`, so `ordersOf()` takes
  the provider's ID scheme. `StoredEpisodeOrder::byFit()` sorts orders counted now by the same rule,
  so the stored list and the one counted now agree.
- Closest is the order of either provider with the most files at their own number, which
  `EpisodeOrderReviewRow::closestOf()` chooses for a card and the Order tab from
  the same lines. Among orders with as many, it is first the one Tabularr or the media manager already
  uses, then one that every media server holding the series can show, then the one with the fewest
  files to review or without a match, and then the aired order. A Plex server can show an order it
  lists for the series, so Plex decides only for a series a Plex server holds, and a Jellyfin or Emby
  server can show an aired, DVD, or absolute order of the provider it reads the series' episodes
  from, because its display order names only a kind of order. The season table marks Closest, and
  the comparison picker's Closest TMDB Order stays on TMDB's closest order.
- A title matched to another record loses its orders with the record.
- `newest_episode_fits` in the map's row says whether the file of the highest season and number
  stands at its own number. A continuing series whose newest file does not will not match the next
  episode either.
- Plex lists the orders it offers for a show in its preferences, which a Plex sync keeps in
  `mediaserver_titles.remote_episode_orders_json` with TMDB's ID for each. A show Plex has not
  refreshed lists none of TMDB's. `episode_order_read_at` says when Tabularr last read the order
  Plex shows the show in, written apart from the row's values so a sync that reads the same order
  journals no change. Compare Episodes asks no media server anything, compares only, and changes
  no order, in Tabularr or on a server: it has no footer, because an order is changed on the
  series' card, by clicking the order's name and choosing an action in a panel below the table.
  Choosing the episode a file holds is Choose Episodes' work, a dialog of its own that the buttons
  under the list of the files a media server shows wrong open on the files Tabularr is not sure of,
  in the order that server shows, and that the card's Choose Episodes button beside Compare Episodes
  opens on no order on the files Sonarr does not manage that wait for a person,
  `EpisodeMapRepository::waitingUnmanaged()`, shown only while one waits. It never lists a file
  Sonarr manages. It keeps a person's answer as Compare Episodes kept it before, through
  `EpisodeOrderReview::answer()`, and changes no order either. Compare Episodes' Named Otherwise
  filter lists the files whose own names give another episode title than Sonarr does.
- The 180 days reach the orders of both providers, because TVDB's rows take the rules TMDB's terms
  set, as [How long provider data is kept](#how-long-provider-data-is-kept) says.

## The Episode Matching area

The Episode Matching area of Metadata Matches puts each series with files in one group, first rule wins.
`EpisodeOrderGrouping` holds the rules in one query, which the stored groups and each page run, so
the counts and the pages agree. The rules read the rows of TMDB and TheTVDB alike, because the area
matches a series' files to episodes in whichever order fits them, and no rule reads what a media
server shows, which Media Server Matching judges. A provider holds a series' episodes when its row
was fetched and lists at least one.

| Group | A series |
|---|---|
| Episode: Hidden | A person hid, on the row of `metadataprovider_title_choices` of either provider |
| Episode: Not Fetched | That neither provider holds episodes of, while a provider's row waits for its fetch. The row shows why the last fetch failed |
| Episode: No Episodes | That neither provider holds episodes of, where a provider lists none or a person marked the series as not on a provider |
| Episode: Missing a Match (`NotMatched`) | That neither provider matched |
| Episode: Matched (`Fits`) | Whose order Tabularr numbers it by has every episode at its episode number, whatever a media server shows |
| Episode: No Match (Wrong Order) (`Switch`) | That is not Matched, but that another order of either provider has every episode at its episode number |
| Episode: No Match (No Perfect Match) (`Needs`) | Any other |

Episode: No Match is one page that lists Wrong Order and No Perfect Match, with a switch inside the
page between the two halves, so the Matches list names it No Match and counts both, and every place
outside the list names a half after its page, such as Episode: No Match (Wrong Order), through
`MatchesViewName::half()`.

- The order Tabularr numbers a series by is the stored order of the provider row
  `MetadataProviderNumberingRow` names, TMDB's or TheTVDB's, and Matched reads that row's
  `episodes_fit`. So a series whose order fits in Tabularr but which a media server shows in
  another order is Matched, and Media Server Matching lists it.
- A series that ended and that Tabularr numbers by TheTVDB's order, which fits its files, is Matched
  like any other, on every media server and on none, so no group of its own keeps a series on
  TheTVDB's order. Pin to TVDB… stays in the right-click menu of several series, for a Plex library.
- Hide for This Series writes the hide on the TMDB row of a person's choices, or on TheTVDB's where
  TMDB is not installed, and Unhide clears it on the row of every provider.

- No Episode Number (`NoEpisodeNumber`) lists each series with a live video file that a scan gave a
  line that links no episode, because the file's name read no episode, and whose name `MediaKindEntryParsers`
  still reads no episode number from, such as `Season 01/The Lonely Pride.mkv`. A name with a number
  that names no episode, such as S08E00, is left out. `EpisodeOrderReviewRepository::unplacedSeriesFiles()`
  reads the candidates through `SharedCounts`, `EpisodeOrderReview::filesWithoutEpisodeNumber()` reads
  each name again, and every card of the series lists the files with their paths, so the series is in
  its stored group too. The overview counts it as waiting, because a person renames the file, and
  Tabularr never guesses an episode from the episode's title in a name. See
  [MEDIA_IDENTITY.md](MEDIA_IDENTITY.md#the-item-kind) for a line that links nothing.
- Set in Plex lists `mediaserver_order_changes`, and a series in it is in its other group too. See
  [MEDIA_SERVERS.md "Episode orders"](MEDIA_SERVERS.md#episode-orders). Set in Tabularr (`Chosen`)
  lists the rows of `metadataprovider_title_choices` of TMDB and TheTVDB with an
  `episode_order_chosen_at`, the newest first, and a series in it is in its other group too. Its Undo posts `refill` to `undo-use`, which
  chooses Automatic again and draws the page again in place.
- What a person reads never says an order fits. It says how many episodes the order has at the same
  episode number, the words of Same Episode Number, the order with the most is Closest, and the
  group whose order in Tabularr has every episode there is Episode: Matched. Every text about that
  count says episodes, the line under a card's title, the tooltips of Wrong Order, No Perfect Match,
  and Matched, the Episode Matching lines of the Metadata Matches overview, and a provider's panel
  and the Files on Disk panel alike, while the `.plexmatch` Files panel, which says Not needed only
  where Plex also shows every file right, speaks of the files. The code keeps the names
  `Fits` and `EpisodeOrderFit`.
- A series whose files are not counted yet is in none. The view's count leaves Episode: Not Fetched, Shows
  Right, and Hidden out. The overview counts Episode: No Match, both of its halves, as what waits in the
  area, and Episode: No Episode Number after them, and the top bar counts them while the overview suggests Episode
  Matching. Episode: No Episode Number, Episode: Missing a Match, Episode: Not Fetched, Hidden, Set in Tabularr, and Set in
  Plex show only while they hold a series.
- `EpisodeOrderGroup` lists the groups in the order a person works through them, which is not the
  order of the rules: the two halves of Episode: No Match come first.
- An Episode Matching card holds one order at a time, the card's order, which nothing remembers. A
  card opens with none, and its info callout says only what the season table cannot show, from
  `EpisodeOrderReviewRow::reason()`, `noteText()`, and `wrongOnServers()`, the same whichever order
  the card is open on. Every form of `reason()` counts episodes, as the On Disk cell does, while a
  server's line counts the files the server shows. Clicking an order's name in the
  season table draws the card again open on that order through `GET
  /partials/title/{id}/episode-order-card` with `card_order`, the order's `service|value`, and
  clicking it again draws it closed. The article carries `card_order` in its `hx-vals`, which htmx
  adds to every request sent from inside the card, so every action on the card answers with the
  card open on the same order, and `EpisodeOrderController::card()` draws it. The open card's row of
  that order takes the `is-card-order` wash, a mix of `--accent-highlight`, which
  `chooseCardOrder()` in `app/review-matches-seasons` moves the moment the name is clicked, as
  [The rules of an Episode Matching card](#the-rules-of-an-episode-matching-card) says.
- Under the table, the open card shows what its order would do in each place it reaches, which
  `EpisodeOrderReaches::of()` builds from the row alone as `EpisodeOrderReach` panels, in this
  order: Tabularr, each Plex server, each Jellyfin and Emby server, `.plexmatch` files when a Plex
  server holds the series, the files on disk, and the order's provider, so the media servers stand
  together. Each panel is Done, Working, a button, Not needed, Not possible, In use, or Change or
  Refresh in the server with its reason, names no other order, and offers a button for the card's order alone,
  and a panel with a button says what pressing it would do, from the score of the order's
  `EpisodeOrderLine`. No panel repeats what the season table shows: how many files a media server
  shows as the wrong episode is the server's cell, which opens the dialog of the files that server
  shows wrong and never Set Episode Order, and a Plex
  panel warns when the order would show fewer files right than Plex shows now, or may where only
  the files Tabularr cannot check could make it fewer (`EpisodeOrderReaches::fewer()`), as Files
  on Disk does before Rename Files to Episode Order. A server that shows
  the series in the card's order with files wrong says Set and that the server shows the series
  in this order, and the panel of a TVDB order Plex uses adds what Plex gets
  from TVDB, as its Done panel does. Such a panel offers no Set of another order, even one the
  server lists that has every file at its number. The `.plexmatch` panel asks
  `PlexmatchRule::refusal()`, the rule `PlexmatchDecider` writes by, over the facts
  `EpisodeOrderReaches::plexmatchFacts()` reads from the stored lists of each Plex server, so the
  button stands only where the task would write a file. While a Plex server is still applying the
  order Set Episode Order set, the panel of that order says Not yet with the reason
  (`EpisodeOrderReaches::updatingPlex()`), because the count Tabularr holds is the one from before the
  change, and the same holds while it has not listed renamed files of the series or gave no answer since they were renamed. The files panel is Not possible while a
  media manager manages the series, because the manager would rename the files back, and until the
  order is set in Tabularr, because a rename gives the files the numbers of the order Tabularr uses.
  A manager manages a series while its `mediamanager_titles` row holds the manager's ID of it. A row
  without that ID holds only what the manager's lookup by the folder's TVDB ID knows of a series it
  does not hold, as a library scan writes after a person deleted the series in Sonarr, so the card
  and the task read the series as free. A series manager whose row gives no episode order, such as
  Sonarr 4, numbers the series in TVDB's aired order, the only one it knows. Where the files panel
  would offer the rename, `EpisodeRenameOnCard` plans the series through
  `RenameToEpisodeOrder::planAlone()`, the plan a run of the task with its own options makes, so
  the panel is Not possible with the cause `EpisodeRenameStopWords` gives where the run would leave
  every file as it is, such as two files that would take one number, and otherwise counts the files
  the run renames. It plans only a card open on the order Tabularr numbers the series by, and reads
  the library, the map, and the series' folders, never a server or a media manager.
- Set in Tabularr in the Tabularr panel, offered on an order of TMDB and of TheTVDB alike, saves
  the order as the series' Episode Order through `MetadataChoiceEditor::save()`, the Metadata Choices
  dialog's own save, which `EpisodeOrderChoices` calls, and draws the card again open on its order
  through `EpisodeOrderController::useOnCard()`, with a toast that says what changed and an Undo
  in the panel that posts the order and the first source the series had before to `undo-use`, which
  `EpisodeOrderChoices::undoUse()` puts back. The Undo posts the choice that Set saved too, as `chosen`,
  and undoes nothing where the series has another choice by then. `EpisodeOrderReview::rowFor()` reads the one row, so
  the card stays in its place even when the series now belongs to another group, and it moves there
  when the list is loaded again. A card pressed on while closed puts its Undo over the card.
- What each media server shows of the series is
  `ShownEpisodeRepository::seriesOnServers()`, counted per connection with the same judged servers
  as Media Server Matching, so the two never disagree on a wrong file. It counts every kind whatever
  Shows Another Episode and Not Matched in Settings say, and the files a person hid, because those
  settings and Hide choose what the lists and the notifications show and never what a server
  shows. It leaves the specials out of the files, as the season table does, so a panel's count is
  the table's. A special is
  one the server shows in its season 0, as the dialog tells it, so a file Sonarr has on a special that the
  server numbers by its file name as a regular episode counts. It counts files, as the dialog of the cell lists them, each once by the worst of what
  the server shows for it: wrong before not matched, and not matched before not known. A second file of an
  episode counts beside the first, and a file of two episodes, or one that two libraries of the
  server hold, counts once. A file the server holds whose item the sync kept on no episode, as that of a
  file of two episodes the server numbers as neither, is not known and not missing
  (`ShownEpisodeRepository::filesHeldWithoutARow()`). An episode a server shows with no ID, no air date, and no title of its own,
  where it gives no episode of the series an ID, as Jellyfin does that could not look the series up,
  is not known in the cell and in the dialog alike (`ServerEpisode::tellsNothing()`). It is not matched
  where the server gives the series' other episodes their IDs, or says itself that it matched the
  episode to nothing, as Plex does. A file is missing only where it is on disk and the server holds no
  episode of it, so the cell counts the two apart, such as 7 not matched and 1 missing. `ServerCellAndDialogCountAlikeTest` feeds both the same answers. A file the guard marks nothing on counts under `unknown`, and the cell says how
  many are not known rather than All correct, where the server holds no TMDB, TVDB, or IMDb ID for
  any episode of the series, as Emby does for a series it shows by its file names alone, or where
  the server shows no ID that a proving match of the file names, `ShownEpisodeRepository::shownKnown()`.
  An episode the server shows by the same name under another ID is not known there, because only
  the ID says which episode the server holds, except for a file Sonarr manages, which is right where
  the server's episode title agrees with Sonarr's, as "A file Sonarr manages" says.
- A match proves the episode a file holds for a server's cell by `ShownEpisodeRepository::PROVED`:
  it is a person's answer, or it is Sure and joined with a Name, Similar Name, Date, Converted ID,
  or Sonarr proof. A match that waits for a person proves nothing, and neither does a Sure match whose
  proofs are only the file's number, or that and a server's ID, because the server read the same
  number from the same file name, so comparing the two checks nothing. Such a match still numbers
  the file everywhere else: in Compare Episodes, in an order's columns, in a panel's Not needed,
  and in Rename Files to Episode Order. `HeldEpisode::whyNotKnown()` carries the same rule to the
  dialog a cell opens, which lists those files as Not known with a sentence for each reason, and
  `PlexmatchSeriesRepository` takes the cell's own counts, `ShownEpisodeRepository::seriesOnServers()`,
  for the `.plexmatch` tasks, so a task never skips what the card offers it for. They write no file and
  say why while Plex shows no file wrong but some are not known (`PlexmatchRefusal::NotKnown`).
- A file of several episodes that a server shows as fewer, as Jellyfin and Emby show a double episode,
  is not known once in the cell and in its dialog, by `ShownEpisodeRepository::notRight()` and
  `HeldEpisode::SEVERAL`, and its other episodes are not missing. Only a video file holds an episode
  there, so a subtitle beside one is never a file the server misses.
- The season table of each row has a row for On Disk, each counted TMDB order, and each counted
  TheTVDB order, or TheTVDB's one order of its title row where none is stored, and each row names the
  keys of the comparison picker it answers to. Beside the seasons it says how many files each order
  has at the same episode number and, where a Plex server holds the series, whether Plex offers it. The name of each order is
  the button that opens the card on it, which changes only that order's row and the panels below
  the table, so the Compare Episodes button, its tooltip, and the warning above keep their words,
  and Compare Episodes opens on no order. `app/review-matches-seasons` marks
  the seasons where the second choice differs from the first without a request once both sides are
  chosen, because both pickers start blank, and keeps only a chosen pair in the browser. Against On Disk, a season differs only where it holds more files than the order
  lists, because a missing file is no difference in the order. The same module marks a table's box
  `is-scrolled` while it is scrolled sideways, which draws a line beside the row names that stay in
  place, so a number cut at their edge reads as cut.
- The line under a series' name says whether the series continues, how many seasons and episodes it
  has, and its TMDB and TVDB IDs.
- The Used By column puts each app's icon on the row of the order it uses, which
  `EpisodeOrderReview::users()` builds as `EpisodeOrderUser`s: Tabularr on the order it numbers the
  series by, of either provider, as [The order Tabularr numbers a series by](#the-order-tabularr-numbers-a-series-by) says, the media manager on TheTVDB's order of its series type, which
  `EpisodeOrderReviewRepository::appOrders()` reads from the winning media manager row, and each
  media server in use on the order it shows the series in. Plex shows the order its show is set to
  or else its library's, each named by the ID `ServerShow::orderIdOf()` gives a provider's order,
  and Jellyfin and Emby show the display order the series sets, a kind alone, from the provider the
  server reads the series' episodes from. `appOrders()` reads that provider as `reads_from`, by
  `LibraryEpisodeProvider::sql()`. The provider the series' library puts first counts, where the server's
  episodes of the series carry an ID that provider gives. Where no listing has said it, the IDs decide, a
  TMDB ID before a TheTVDB ID. The IDs alone would not do: Jellyfin's own TMDB source gives an episode its
  TheTVDB ID and no TMDB ID, and with both sources on, the episodes carry the IDs of both, whichever comes
  first. A library that puts TheTVDB first and whose episodes carry no TheTVDB ID reads from TMDB, because
  TheTVDB did not know the series and the next source answered. `JellyfinFamilyEpisodeSource` finds the library's provider from the
  episode sources the server has installed, `/Libraries/AvailableOptions`, and the ones the library
  uses in their order. A Jellyfin library
  that chooses no source uses those Jellyfin turns on by default, and an Emby library that chooses none asks none. Each listing keeps it in `mediaserver_libraries.episode_order`. The icon stands on that provider's row of the kind, or the aired order when the
  series sets none. A server that names neither provider stands on the first row of the kind,
  TMDB's before TheTVDB's. A
  row lists only the apps that use its order, centered side by side in the order Tabularr, then the
  media manager, then the servers by name, so the icons of apps that agree stand in one row and no
  row keeps a gap for an app that uses another order. Each icon links to the series in its app,
  which `EpisodeOrderUser::usedByHtml()` draws from the `url` and `opens` the review gives it:
  Tabularr's to `TitlePage::path()`, in place and never on the series' own Order tab, the media
  manager's from `MediaRowEnricher::buildMediaManagerLink()` with its row's slug, and each media
  server's from `buildMediaServerLink()` with its row's `remote_id`, both in a new tab, as
  Metadata Matches builds its Open in links. An app with no web address stays a plain icon. The
  tooltip keeps why the app uses the order and adds where the click goes. The table's `--pm-users-icons` is the count of
  its row with the most apps, which sizes the column so that row stays clear of the next column, and
  an app whose order has no row is listed under the table with its icon. Tabularr's tooltip
  says where its order came from in parentheses, which `EpisodeOrderReview::orderSource()` reads
  from `metadataprovider_titles.episode_order_source` in the words of `EpisodeOrderSource::tag()`.
  A media manager, a media server, or an NFO file that named only a kind of order, such as Sonarr's
  series type, says "matches Sonarr", because TMDB's order of that kind was picked to match it, and
  only a media server that named the TMDB episode group itself by its ID, which
  `episode_order_request` holds as `id:` while `episode_order_fell_back` is 0, says "from Plex". A
  library path's order says "the library's default", a person's "your choice", and an order
  fetched in place of one the provider lacks says nothing, because its source is not stored. The
  series' Order tab, the Episode Order column's tooltip, and the default line of the Metadata
  Choices dialog use the same words.
- The icons follow a Set in Tabularr or a Set in Plex the moment it is saved. Tabularr's icon
  stands on the order `EpisodeOrderChain` resolves now for the provider a person chose, TMDB or
  TheTVDB, and while that order differs from the provider row's stored `episode_order_request`,
  the fetch the choice queued has not written it yet, so the icon is the spinner,
  `EpisodeOrderUser::WAITING`. A TheTVDB order also waits while TMDB's row still holds the TMDB order
  a person chose before, because `MetadataProviderNumberingRow` numbers the series by TMDB's row
  until TMDB's owed pass has written the change to it. A fetch that
  failed after the order was set clears the stored request and says why, and the icon is the
  failure's mark, `EpisodeOrderUser::FAILED`, as long as the choice is older than the provider row's
  last change. A Plex server that the newest real run of Set Episode Order in Media Servers is setting has
  the spinner on the order the run asks for while the run waits or runs, and the failure's mark
  there when it failed and Plex does not show that order. A spinner carries `data-order-waiting`,
  and on the body event `task-run-ended`, which `app/mercure` raises when a run ends, so nothing
  polls, `app/review-matches-refill` draws each Episode Matching card that holds one again in its
  own place, open on its order, and a view with no such card again in place, and the Order tab
  draws itself again through its own `hx-trigger`. A run of Set Episode Order in Media Servers names the
  series it set with `redraw`, and the dialog raises `episode-order-cards-redraw` when its run
  ends, and both draw those cards again the same way, so no action and no live update takes a card
  off the page or loads the list again. The tab that started the run raises
  `episode-order-run-started` with its series when it queues the run, and draws their cards only
  when the dialog says the run ended, so its live update and its task's end draw nothing of them
  there and each card is fetched once. Episode: Set by You says the
  same of each order a person set, from `PersonOrderChoice::fetchState()`.
- A card and the Order tab name each run that renames or moves files of the series, or writes or removes its
  `.plexmatch` files, and has not ended, such as "Rename Files in Media Manager is running for this
  series." `SeriesRuns` reads the runs from their own records on every draw, by the folder and files a
  run was started on, so a redraw, a reload, and a second open page keep the line, and it leaves out a
  preview and a run whose start time is still ahead. The line carries the run's ID in
  `data-card-run`, and `app/review-matches-refill` draws the card again when that run ends, however it
  ends, and leaves the end of every other run alone. A start from the card or its dialogs, which are
  Reorder Files, Rename in Sonarr, Rename Files to Episode Order, and the two `.plexmatch` tasks, puts
  the line on the card with its answer, and `SeriesRuns::announce()` names the run and the series in the
  live update `run_id`, so a card in another tab gets the line too.
- A server's cell says Updating after files of the series were renamed, `EpisodeServerShows::renamed()`,
  because the names in the last read of the server are the old ones. `RenamedFileReads` finds the files:
  a rename closes a file's row and writes the next one of its line in the same second, whoever renamed
  the file, and the file counts while a timed read of it is owed, as
  [LIBRARY_SCAN_CONTRACT.md](LIBRARY_SCAN_CONTRACT.md) says of `media-server-read`, and the server lists
  it nowhere. A row that waits on the server's own library scans and one on a connection no timed read
  can confirm hold back nothing, so the cell gives its count, and it never says Updating once the last
  timed read has run. In that count a renamed file is missing on a server whose library lists it at no path
  it has now, `ShownEpisodeRepository::notListed()`, because the rows Tabularr holds of that server are of the
  old file names and would be judged against the files that have those numbers now. The dialog of the cell,
  which asks the server, says the same. The rule holds for each library of a server on its own, so
  a library that has not scanned since the rename says nothing of a file another library lists, and it holds
  for renamed files alone, so a file Sonarr replaced keeps its count until the next sync. `EpisodeGuard`
  marks no such row either, so Media Server Matching and the notifications name no file for it, and the
  count is right again with the first read that finds the file. Where the last read of a row got no answer, as from a server that is off, the cell
  says Not read yet instead, `EpisodeServerShows::unread()`, because the count of the server's last read
  knew the old file names. `RenamedFileReads::unanswered()` finds these rows, and the cell's tooltip and
  the server's line in the warning say that Tabularr could not read the server and when it tries again.
  The wait ends after `SettingsRegistry::MEDIASERVER_OWED_READ_MAX_AGE_DAYS`, and the cell still says
  Not read yet then, with no time, because no read is planned and none is of the new names: the row goes
  on in the ledger as `media-server-unanswered`, `MediaServerOwedReadRepository::keepUnanswered()`.
  The cell opens the same dialog, and it gives a count again from the first read of the series the server
  answers that began after the last rename, whichever read that is. A pass over the series or over its
  whole library ends the row through `MediaServerOwedReadRepository::answered()`. A server that was off
  lists a renamed file at its old name until it scans the folder, so while the pass does not find the
  file, that method makes the row an owed read again, due at once and with a wait of its own. The cell
  then says Updating, and the read has the server scan the folder. The dialog's own read
  counts in the cell because it is newer than the rename, and it stores nothing the lists read, so it
  makes the owed read due at once, `readAnsweredNow()`. While a run renames the files or a scan finds
  them renamed, the reads are not recorded yet, and `RenamedSeriesReads::duringRuns()` has the cell say
  that the read follows that run. The server's line in the warning and its panel say no count either,
  and `EpisodeGuard` sets no mark on the series there and takes off one set since the rename, both while
  the cell says Updating and while it says Not read yet, `RenamedSeriesReads::heldSince()`, so the
  series stays in the half of Media Server: No Match it was in and no notification names it.
  `RenamedSeriesEnds` judges the series again as each read is settled and names it in the live update
  `server_reads`, which draws the cards that hold `data-reads-waiting` and no other. The dialog the cell
  opens reads the server itself, and the cell takes that read's count unless files are missing in it.
- The result of a Set in Tabularr is a toast beside the Undo in the Tabularr panel rather than a
  line on the card. In Plex says only whether Plex offers the
  order, Offered or Not offered, and a TheTVDB row that Plex lists says Not updated, because
  Plex still offers TheTVDB's orders but has gotten no new data from TVDB since
  `EpisodeOrderLine::TVDB_LAST_UPDATE_DAY`, which its tooltip says. Which order Plex shows is the
  Plex icon's in Used By. Whether a row's order is one Tabularr can set in Plex comes only from the
  orders Plex lists for the series, `remote_episode_orders_json`, TheTVDB's included, and never
  from a date. Matches
  on Disk gives each row's count of files at their own numbers, TheTVDB's included, and its heading's
  tooltip says it counts the files on disk with the same season and episode number in that order.
- The group of each series is stored, as [Stored groups](#stored-groups) says, so the counts, each
  page, and its search read an index and never sort the library. A page reads the rows of its own
  25 series alone, and Export Table as CSV reads the rows of its group 500 series at a time. A page
  leaves out a series that a write moved to another group between the two reads, so it never lists
  a series under a group it left, except while more series are owed than a read works out, as
  [Stored groups](#stored-groups) says. The counts of Title Matching, which the overview and the top bar read,
  are stored by `ProviderMatchReview::titleFigures()` once for every worker in `SharedCounts`, which
  FILTERS.md describes, until a table they read changes, keyed by the settings and the connections
  they follow.
- The row read is the one the map reads, of the lowest connection that is on and holds episodes of the
  series, as [Which connection's row counts](#which-connections-row-counts) says.
- The side by side list reads an order's places and the map. Any file can be given any episode of the
  order, one another file holds too, and the answer merges the series at once. The list of a sure
  match opens when a person asks to change it. A merge that fails puts the matches back, and the
  dialog says why each request of it failed.

### The rules of an Episode Matching card

Every change to the card, its panels, its dialogs, and the tasks they start keeps each of these
rules. They are the law of the card, and none is reopened.

- Matching serves every metadata provider, every kind of order each one has, and every media
  server, Plex, Jellyfin, and Emby alike. Tabularr stays settable to any order a provider lists,
  TheTVDB's Aired order included, and an order a server lists stays settable for as long as the
  server lists it, whatever its date.
- A series' order changes on a card in two steps and no other way: a click on the order's name in
  the season table, then an action in a panel under the table.
- Outside its card nothing sets one series' order. The Edit submenu of the title panel's menu and of
  the right-click menu of one series' rows, the Metadata Choices dialog of one series, and each
  card of Compare: Different Seasons offer Open in Episode Matching instead, for every series and
  whether or not a media server holds it, because the button depends on Episode Matching alone. It
  opens the view of the group the series is in with the series found by its TMDB ID, else its
  TheTVDB ID, else its title and year, as `EpisodeMatchingPlace` builds it from the groups
  `EpisodeMatchingPlaces` reads, the ones the views read. A series in no group a view lists gets the
  sentence `EpisodeMatchingPlace::NOT_LISTED` in the button's place. The Metadata Choices routes refuse an
  episode order posted for one title, and the dialog shows that series' order as text, with the
  chosen order as the field's value, which Set in Tabularr reads to put an order back on Undo. What
  sets many series at once stays: Set Episode Order… and Undo All… on a group's toolbar, Undo…
  under Set in Media Servers, the right-click menu of several series, Metadata Choices of a
  selection, and the tasks.
- A panel under the season table is about its card's order only. It never names another order,
  never carries a button that sets or writes another order, never repeats what the season table or
  a warning above it already shows, counts included, because the table and the warning say it
  once, and offers no button for an order a server already shows, because that order is set there,
  so the panel says so and offers nothing for it.
- Set Episode Order changes an order and does nothing else, so nothing opens it on the order a
  server shows the series in now to show what is wrong.
- What is wrong on a server is shown by its wrong, not matched, missing, or not known cell in the
  season table, such as 21 wrong, 7 not matched, or 1 missing, and by the server's line in the warning above the table when the
  table has no row for the order the server shows. Each opens a dialog, such as Files Jellyfin Shows
  Wrong, or Files Tabularr Cannot Check in Jellyfin when every file it lists is not known, that lists each file the server shows as the wrong episode, as no episode, or as an
  episode Tabularr cannot tell, with what the server shows for it and a sentence of what puts the
  files the server shows wrong right, which names only those files, worked out from the server's
  own list of the order. It asks that one server for that one series each time a person opens it,
  whatever read is kept, and a server that lists no episode of the series holds none of its files, so
  every file is missing there and none is called right. It changes nothing, and has no button but Close. `SetEpisodeOrderController::serverShowsWrong()` draws it.
  Where renamed files are missing in that read, its sentence says to scan the library in the server,
  or, while a timed read of them waits and the cell says Updating, when Tabularr reads the series
  again, because Tabularr asked for that scan, or the server watches the folder itself.
  `ServerShowsRightSentence` names only a step that puts the files right: an order, the hints, Rename
  Files to Episode Order where the order Tabularr uses and the one the server shows number the files
  alike (`EpisodeOrderReview::numberedAlike()`), or the server's own step, which is a refresh that
  replaces all metadata in Jellyfin and Identify in Emby, because Emby's refresh looks each episode up
  by the ID it already holds.
- A click on an order's name changes only that order's row in the season table and the panels
  below the table. Nothing above the table changes: the line over the title, the title and the
  line under it, the info callout and the warnings, and Compare Episodes and Choose Episodes, which
  open on no order whichever order is clicked. The other rows of the table and what stands between
  the table and the panels stay the same too. The click washes the row of the order it opens the
  card on at once, takes the panels of the order drawn before away, and sends the order its wash
  shows, so while the card is drawn again no panel stands under another order's wash and no press
  acts for an order the wash does not show. `chooseCardOrder()` in `app/review-matches-seasons`
  does all three.
- A press acts for the order the card shows or for nothing. Write .plexmatch Files and Rename Files to
  Episode Order act for the order in use, so the press sends the card's order, and where another order
  is in use by then, as for a card left open in an old tab, `EpisodeOrderCards::outdated()` starts
  nothing and draws the card again in its own place with one sentence that says so. Every other button
  that changes something names its order in its own request.
- The panels are the actions of one order, not remedies to try, so nothing in the card's area or
  in Set Episode Order ranks a panel as the best or names a panel's action after a way or a fix. A
  panel of the clicked order and its action, `EpisodeOrderPanelAction`, are named for what they
  are. `EpisodeMatchingCardWordsTest` reads the card's and the dialog's code, styles, scripts,
  tests, this doc, and the manual pages on episode orders, and fails on a word of the old model.
- `EpisodeOrderCardRulesTest` reads the panels of every order of the cards of
  `Tests\Support\Web\EpisodeOrderCards`, cards with a copy named for another episode among them,
  and fails when a panel names another order, carries a button for another order or for the order
  its server already shows, repeats a count the card shows, or when a panel, a cell, or a line of
  the warning opens Set Episode Order on the order a server already shows.
  `EpisodeOrderCardDrawnTest` draws each of those cards open on each of its orders and fails when a
  drawn button sends another order than the clicked one, when anything but the clicked order's row
  and the panels differs from the closed card, or when Compare Episodes or Choose Episodes names an
  order. It is a class of its own because it draws the card about 15,000 times, so the merge gate
  runs it in a process of its own.
- A server's cell says All correct only when the server shows every file on disk as the right
  episode and a match proves the episode of each, or Sonarr's title agrees for a file Sonarr manages
  that the server shows under IDs Tabularr cannot link, and what Tabularr cannot tell is Not known,
  never right and never wrong. A match that is sure because Sonarr's episode title or air date
  agrees with the provider's proves the episode, although Sonarr took that episode from the number
  in the file name, because a title or a date that agrees is evidence beyond the number, so
  `ShownEpisodeRepository::PROVED` counts it and the manual says so where it explains All correct.
  The panel of the order the server shows says Done only where the
  cell says All correct. Set Episode Order counts a file right by the same rule, in the order now
  and in the order chosen (`PlannedEpisode::$uncheckedNow` and `$uncheckedThen`), and its sentence
  over the list says why each file it cannot check is Not known. A Set panel says before that read
  only where the order puts the files, never that the server shows them right, because the order's
  counts take a match that rests on a file's number alone for one at its own number.
- A panel says Not needed only where every file of its order is at its own number and none waits
  for a person, as `EpisodeOrderLine::fitsEvery()` and `EpisodeOrderScore::fits()` say. The
  counts a merge stores do not keep a review at its own number apart, so the card passes each
  line the series' files to review of its provider, `EpisodeOrderReviewRepository::filesToReview()`.
  While files wait, the Files on Disk, `.plexmatch` Files, and provider panels say Not known and
  what each cannot tell yet about its order, such as whether the files need a rename to it, and
  why, with no count and no pointer to the card above them, and leave the why out where the card's note above already says that files of
  the order wait for a person (`EpisodeOrderReviewRow::noteSaysFilesWait()`), and `fitsOnceChecked()` keeps the old question for the card's note that
  names the order matching every episode once the episodes are checked.
- A task fails rather than give a result the person would not want, so a correct result matters
  and a smaller count does not.
- Tabularr never reads every account or every item of a server on a page load or a preview,
  because those reads are slow.
- The page stays where the person left it. A dialog, a task's live update, and a result change only
  what changed, and a dialog closes back to the same card, scroll, and open folds.
- Text a person reads is understood on first reading and says only what the person needs there.
- Tabularr never marks a match Sure on the file names alone, and never renames a file under Sonarr
  by itself.

### Stored groups

Sorting every series of a large library into its group reads most of the database, and the top
bar shows the count of Episode: No Match on every page while nothing waits under
Titles. SQLite drops a connection's page cache whenever another connection commits, so while a
scan commits, each sort read the whole file again, and where the scan had pushed the database out
of the system's memory, a page took several seconds. The groups are therefore stored, and a page
reads them through an index.

- `cache_episode_order_groups` holds one row for each series: its group, its title for sorting, and
  whether it is owed a new grouping. `EpisodeOrderGroupStore` reads it, and `EpisodeOrderGrouping`
  holds the rules, which the store and each page run.
- Every write that can move a series to another group marks the series as owed in the same
  transaction, through the triggers `CurrentSchema::episodeOrderGroupStatements()` creates on the
  tables and columns the rules read. A time column marks a series only when it becomes set or
  empty, because the rules ask only whether a fetch happened, so a fetch that writes new times
  marks nothing. A change to a connection marks every series, because the rules judge each series
  by the connections that are on.
- A file added to a series that has no group yet fires no trigger, because a library scan adds
  many files and a trigger on each insert would slow it. The store keeps the highest file ID it has
  looked at in `cache_episode_order_group_marks`, and treats each series without a group that holds
  a newer file as owed.
- `EpisodeOrderGroupDuty` in the background runner looks every 2 seconds and stores the groups of
  up to 250 owed series in one transaction, for up to 300 ms a pass. After each batch that leaves
  series owed, it pauses as long as the batch took, at most 100 ms, so a page or a scan that waits
  to write takes the database between two batches.
- Each read works out the groups of the series owed since then itself, up to 50 of them, which took
  about 5 ms on a large library just after another connection committed. So after Set in Plex,
  Hide, or Choose Match, the next page counts and lists the series in its new group, even before
  the background runner has stored it.
- While more than 50 series are owed, as after a connection was turned on or off or during the
  first scan of new series, a read shows the groups stored last for the series it does not work
  out. A count then trails the database until the background runner has stored the owed series,
  which took 2 to 3.5 seconds for every series of a large library on a Linux server, and a
  page lists the series its count counts, each card drawn from what the series holds now, so a
  group never counts series its page leaves out.
- The top bar reads only what can wait, which is the few counts of Title Matching, the stored groups, and
  Media Server Matching. A Metadata Matches page reads its figures once and gives them to its own top
  bar, so one request reads them once.
- A change to the rules changes what every stored group should be, so it comes with a schema step
  that marks every series as owed. `V319EpisodeGroupsJudgeTabularrOnly` is the step that came with
  the rule that Episode Matching judges the order in Tabularr alone.

### Media Server Matching

Media Server Matching judges each media server alone, Plex, Jellyfin, and Emby alike. Its one page,
Media Server: No Match, lists each series that a server whose rows Tabularr judges, as
`ShownEpisodeRepository::judged()` says, shows with a file at the wrong episode or at none, of a kind
whose switch is on, and draws the series as its Episode Matching card, because fixing a server
means finding the order the server should show the series in. The card's server columns count the
wrong files, a click on a count opens the dialog of the files the server shows wrong, which lists them and changes
nothing, and Set in Plex, Jellyfin, and Emby in the panels of the order clicked set the order. A file a person hid does not count, and Hidden lists it with
Unhide.

- A switch inside the page parts the series in two halves, which
  `EpisodeOrderReviewRepository::serverGroups()` works out and `SharedCounts` keeps for every
  worker until a table it read changes. The read takes each provider's stored order through counted
  columns alone, and `V320MediaServerLibraryOrdersCounted` counts a Plex library's order, so a
  page of Metadata Matches reads the halves once rather than on every request.
  A series is under Wrong Order (`switch`) when a server shows a file that is no special wrong, the
  order the server shows the series in does not have every file at its episode number, and the
  server offers another order that does. Every other series is under No Perfect Match (`needs`):
  the order the server shows already has every file, no order the server offers has every file,
  only specials are shown wrong, Tabularr holds no item of the series on that server, or Tabularr
  has not read the order the server shows.
- A server that holds a series in two libraries is judged by each of its items. It shows the series
  in an order that lacks files when one of its libraries does, because the files that library shows
  are wrong whatever the other shows, and it offers an order that one of its items lists, because
  Plex keeps one order for a series on the whole server, so a Set in Plex reaches every library. A
  Plex show that sets no order of its own follows its library's default, and while no read has
  stored that default, the order it shows is not known: it neither lacks files nor has them, so the
  series goes under Wrong Order only when another library or another server puts it there. The
  card's column of the server names the order of the item the half is judged by, which
  `MediaServerOrderAnswer::judgedRow()` picks: the first that lacks files, else the first whose
  order is not known. The halves are kept under a key that names this rule,
  `EpisodeOrderReviewRepository::SERVER_GROUPS_KEY`, so no worker reads halves split by an earlier
  rule.
- What a server offers follows the card. Plex offers each order of its list, a TheTVDB order
  through `ServerShow::orderIdOf()`, and shows the one its show or its library is set to.
  Jellyfin and Emby offer the orders of `V310EpisodeOrderGroupRules::JELLYFIN_ORDERS` and
  `EMBY_ORDERS` of the provider they read the series from, a TMDB DVD or Absolute group only while
  TMDB has one group of that kind for the series. `MediaServerOrderAnswer` holds the rule.
- A series under Media Server: No Match is often Matched under Episode Matching, because the order
  in Tabularr has every file while a server shows another. A series that waits under Episode
  Matching is set there first, so its Order tab's button opens Episode: No Match.
- The Hide of a card on this page hides every file of the series that a server shows wrong, of each
  kind that is on, while the server shows it so.

## Renaming to an order

Rename Files to Episode Order gives a series' files the numbers of an order of the provider Tabularr
numbers the series by, through that provider's matches in the episode map and the order's places
alone. `EpisodeRenameOrders::serviceOf()` names the provider through `MetadataProviderNumberingRow`,
the rule every read of that order follows, so a series a person set to one of TVDB's orders, in
Metadata Choices or with Set in Tabularr on an Episode Matching card, is renamed to that order. An
order the run names, such as DVD, is that provider's order of the kind. `EpisodeRenamePlanner`
decides what each file is called and changes nothing, and the task renames in its order.

| Rule | Why |
|---|---|
| A series a media manager holds is left, and so is one whose manager holds it now or does not answer when the run asks once before it renames | It would name the files back, and the stored records say it let a series go only after its next read |
| The order is one a pass stored, and none is fetched | A run over a library sends no request |
| A series is renamed whole or not at all, unless it is renamed in part | Two numberings in one series show two episodes for one number |
| In part, a file left in place keeps every other from its number, until none changes | Two files of one number play as two versions of one episode |
| Files that hold the same episodes today may share a number | They are versions of one episode |
| Files a person chose for one episode in Reorder Files share its number as its parts, named ` - part1` and ` - part2`, the later parts from the first part's new name with its part ending, and every other pair of one number stops the series | Plex stacks names that differ only by the part index, and a pair nobody chose may be two versions or a wrong match |
| A run Join into One File asked for queues Join Video Parts on part 1 of each group once it named the group as parts, through `JoinAfterRename` | The queue keeps apart only tasks on one path, and the rename holds the series' folder while the join holds one file in it, so a join queued beside the rename would start at once and find no parts |
| A file of several episodes is renamed where they follow each other in the order | A name can say `E15-E16` and nothing else |
| A special the order does not hold keeps its name and stops nothing | An order's specials are seldom complete |
| An absolute order is season 1 | A media server plays it so |
| The new name is parsed as the scan parses it, and has to give the new numbers | A notation may take its season from the folder |

`EpisodeNumberRewriter` writes over the one number block the scan reads and keeps its spelling, and
`SeasonFolderNames` names a season's folder as the series' others are.

A file is at its old name or its new one at every moment, except one that waits in the hidden folder while
files trade names. A ring is renamed in one step through `NameTrades`, its sidecars, folders, and season
folders included, and where one file of it cannot be renamed every file of it keeps its name. The planner sorts the renames so that each name is free when
its turn comes, and each number too where the numbers allow it. A file whose place was not freed
keeps its name, because the task asks whether every file it waits for was renamed in this run, so a
file the batch engine ended without asking the task, as when a step threw, still holds its number.

`EpisodeRenameRun` carries along what belongs to the files. Each renamed file's item is pointed at
the episodes of its new name, and its matches go along, a person's answers with them. Both happen
with the rename itself, and the batch writes each renamed file to the library at once, so a run that
is ended in the middle of a series leaves the library as the disk is. Watch history is
[saved first and put back by file](MEDIA_SERVERS.md#putting-back-after-a-rename). The undo is a
Rename Files run whose plan sets `renumbers`, with the folder each file goes back to.
It leaves a file whose name another item has by now, and one whose old number another file has.

A folder named as the video with `.trickplay` after it, and one named as the video in `Subs`, are the
video's own and go along whole, by `SidecarFiles::folderMoves()`. A folder two videos of one name share
stays. No video takes a name that has such a folder, because a media server would show it for that video.

A sidecar file that could not move with its video, as when a share went away between the two, stays
at the old name, and the video that would take that name keeps its own. Finish Stopped Renames moves the sidecar once it can, and a later run moves the sidecar
to its video when the moves the rename tasks wrote down show which video left that name last, through
`RenameMoveList::videoThatLeft()`, and that video is now a file of the series at its number, the same
library item, and on disk. Only a sidecar written no later than the second the earlier run began writing
its moves follows, because one written at the old name after the video left it, such as one a video that
took the name and was deleted since left behind, is not that video's, so it stays and still keeps the next
video from the name. The later run's move list names the sidecar's move with the video at its new name,
so an undo of the later run leaves it beside its video, and an undo of the earlier run, which moves the
video back to the old name, reads those moves through `RenameMoveList::carriedOnto()` and takes the
sidecar back with it. A sidecar is never left at a name that another file comes back to that way.

The app's `.plexmatch` goes along too. With the rename of each file, its line names the new path and the
new number, and with the first one so do the lines of files that keep their names, so no two lines name
one number. The move list keeps what the lines said, and the undo writes that. A `.plexmatch` of someone
else stays, and the series' line and the closing line name the series.
The entry an undo reads is written before the rename and taken away when it fails, so a run that is
killed in between leaves one. Undo leaves out an entry whose file still has its old name alone, and
puts a file back that the library was not told of. A rename whose entry `RenameMoveList::record()`
could not write, as when the data folder's disk is full, is not made, so the file fails at its old
name and no rename stands that Undo cannot find. The undo writes each rename into the watch history
ledger after the last check that can refuse it, because the ledger counts every rename it names as
made unless the next line says it stayed.

An NFO file moves with its video and keeps the number it holds. `EpisodeRenameNfoFiles` counts them
in the folders, for at most `EPISODE_RENAME_NFO_COUNT_SECONDS`, because the library holds one only
where a path reads NFO files. A processor adds to the closing line as a `ClosingNoteInterface`.

Versions of an episode share one item, which takes the new number with the first one renamed. Where
a run ended before the second, the planner writes over the number that one's name holds.

## The next episode

`NextEpisodeUpkeep` keeps the next dated episode of a series on `media_title_details`, with how its
number on disk will stand in the order Tabularr numbers the series by, TMDB's or TheTVDB's, as
[The order Tabularr numbers a series by](#the-order-tabularr-numbers-a-series-by) names it. It runs
in the merge, sends no request, and takes up the series whose stored episode has aired.

- The number is the media manager's, because it names the file. Without one it is TheTVDB's where
  the files stand at TheTVDB's numbers, else TMDB's where the newest file stands at TMDB's.
- That order's own row of the episode is the one the map joins for its provider, else the one that
  airs that day alone.
- `next_episode_fit` is `same`, `other`, or `missing`. Next Episode and Next Episode at Same Number are columns
  and filters of a title.
- The card of a series on Episode Matching and its Order tab warn of a continuing series whose
  next episode airs within `NEXT_EPISODE_WARNING_DAYS` and fits otherwise, until a person hides it
  with the card's Hide for This Series. Nothing is notified.

## The wrong episode guard

`EpisodeGuard` runs in the merge after the map, and marks on `mediaserver_entries.shown_episode` the
files a media server shows wrong. It asks no server. The merge at the end of a run that gave files other
episode numbers leaves it out (`mergeTitles(judgeServers: false)`), because no server has read the files
under their new numbers and the reads the rename owes are recorded only after that merge.

| Kind | Rests on |
|---|---|
| `another` | An ID the server gives names another episode than a known match, its name is like none of the episode's names, and its date is more than two days from each |
| `unmatched` | The server matched the file to no episode, while the map knows its episode and one of its names says something. Plex says so with a `local://` guid. Another server says so with no ID and no date for the file, where it holds an ID for another episode of the series |

- A known match is a sure one, a person's answer, or a review whose proofs hold `Name` and no
  `Conflict`, because the file's own name names that episode exactly. Two copies of one episode both
  wait for review, as Pokémon's Season 21 copies of Season 18 do, and a server that shows a copy as
  the episode before it still shows it wrong.
- An episode's names and dates are those of its known match and Sonarr's. A file Sonarr manages is
  on the episode Sonarr has it on, so a server that shows the episode its out-of-date file name gives
  shows it wrong, as Plex set to TMDB's Blu-ray order shows Happy Endings' S01E02 as "Bo Fight" where
  Sonarr has The Quicksand Girlfriend. Where a match of a file Sonarr does not manage carries `Sonarr
  Differs`, Sonarr's are of the episode at the file's number, so a server that shows that file as
  Sonarr's episode while its own name names another shows it wrong. Such a file is `another` where
  the server's ID and name disagree, whatever its date, because the file's own name is the proof, and
  two episodes of a double episode night share a date, as Happy Endings' "Of Mice & Jazz-Kwon-Do" and
  "Dave of the Dead" do.
- All three parts have to disagree for `another`. A server's ID alone may be the server's, and an ID
  that agrees is no proof. On the lab's 12,465 files under TMDB's order, whose answer is known, it
  marked 1,217 of 1,587 wrong episodes, 3,643 of 3,993 unmatched ones, and none of 6,273 right
  ones, measured 2026-11-24. The other unmatched ones have no name to show.
- An item that repeats an NFO file Tabularr wrote gives no ID to ask a provider by, and proves nothing of
  an episode.
- An item that matched another work and a show the server itself left unmatched mark nothing. An
  episode another of the server's sources gave the right name is not `unmatched`.
- A server that holds no TMDB, TVDB, or IMDb ID for any episode of a series is not judged on that
  series, because a server that shows files by their file names alone gives nothing to compare.
  `ShownEpisodeRepository::suspects()` leaves such a server out, and `seriesOnServers()` counts its
  files as not known, so its cell never says All correct. It is the same for Plex, Jellyfin, and Emby.
- A special marks nothing while `episode_guard.specials` (`EpisodeGuard::SPECIALS_SETTING`), Specials
  Shown as Another Episode in the same section, is off, which it is by default. While it is on a
  special is judged as `another` by the same three parts, but only against a match that is sure or a
  person's answer and joined, because the providers and the servers list specials too differently for
  a review the file's name names to settle one. A special is never `unmatched`, because a server that
  gives no ID does not say which special it shows. A marked special counts under `specials` in
  `ShownEpisodeRepository::seriesOnServers()`, so the card can say a server shows only specials wrong.
  The guard judges a series inside its merge, so a saved change of the setting owes a merge of each
  series with a special on a media server, through
  `RebuildTitleMetadataTaskLauncher::launchForSpecialsJudgedAgain()`, which marks those specials or
  takes their marks off. It is the same for every metadata provider and media server.
- A server that is off or gone is in no count, list, or event, and the Episode Matching area reads nothing
  of what it showed. The guard leaves its rows, so its marks stand with the events that named them.
- A server turned on waits too, through `connections.episodes_unread_since`, because its rows are what it
  showed before it was off. `MediaServersReadAgain` ends the wait and judges the server at the end of a
  sync that walked it whole without a failure, or of a scan after which every library it serves is
  settled in `runtime.mediaserver_library_fills`. A file an event named before is not named again. The
  Episode Match column and filter show the stored marks of any server.
- A mark goes when the server agrees, and a mark that changes is shown and announced again. Hiding a
  file stamps `mediaserver_entries.shown_episode_hidden_at`, which keeps it off the view until then
  and lists it under Files on Hidden, newest first, where Unhide clears the stamp. Hidden's count
  adds those files to the hidden titles.
- `episode_guard.another_episode` and `episode_guard.not_matched`, in the Wrong Match in Media
  Server section of Settings → Metadata, turn a kind off on the view, the Order tab, and in
  notifications. The marks themselves are kept, so the column and the filter
  answer, and turning a kind on shows it at once.
- `EpisodeMismatchNotifier` raises `episode.mismatch` at the end of a scan and of a media server
  sync, one event per media server for the files no event has named. A file marked less than an hour
  ago waits for the next one, because a server that has not matched a new file yet shows it wrong.
- The event is kept before its files count as named. `shown_episode_event_id` holds the event's ID from
  before the event is written to `runtime.notification_deliveries` until `shown_episode_notified_at`
  is set. The two databases have no common transaction, so a process that ends in between leaves the
  ID, and the next one writes the same event under it. A target that holds the event gets no second
  one.

## The Tabularr Metadata Provider

The app answers Plex's metadata provider API as the second source behind Plex Series for TV shows and
behind Plex Movie for movies, with what the app shows of each show, season, episode, and movie, so an
episode Plex cannot match gets the title, date, and summary the app knows for it. It is off until a
person turns it on, under Settings, Metadata, where a dialog says what can go wrong and what is needed
before the switch turns on. [SECURITY.md](SECURITY.md#the-tabularr-metadata-providers-address)
has who may read it. Measured on Plex 1.43.3 on 2026-11-24.

### What it answers

`PlexProviderDocuments` gives Plex text, a title's credits, and an episode's still, because Plex Series
and Plex Movie behind it give the IDs, the other images, and the ratings.

| Item | Fields | Read from |
|---|---|---|
| A show | `title`, `originallyAvailableAt`, `year`, `summary`, `tagline`, `originalTitle`, `contentRating`, `Genre`, `studio`, `Country`, `Collection`, `duration`, `Role`, `Director`, `Writer`, `Producer` | The title's row of the merge, and `media_title_people` for the credits. `originalTitle` only where it differs from the title answered, letter case aside. `duration` is the title's runtime in milliseconds. `Role` lists `{tag: name, role: character}` for each actor, and the other three `{tag: name}`, in the order the Media Table shows them |
| A movie | The same as a show | The title's row of the merge, at the address of movies |
| A season | `title`, `index`, `summary` | The season's row of the merge. `SeasonName` keeps a name only where it says more than the number, so "Season 2", "Specials", "Miniseries", and the same in other languages give Season N or Specials |
| An episode | `title`, `index`, `parentIndex`, `originallyAvailableAt`, `year`, `summary`, `Director`, `Writer`, `thumb`, `Image` | The episode's row of the merge, and `metadataprovider_entries` for the crew and the still. `Director` and `Writer` list `{tag: name}`, as Plex's own API lists people, at most 20 of each, from the first provider in rank that names any. TheTVDB stores no episode crew. `thumb` is the episode's still at its public address, and `Image` lists it once as a `snapshot`, the way Plex's own example provider gives TMDB's stills. The still comes from the first provider in rank whose descriptor sets `stillsHandedOn`, which only TMDB does, so TheTVDB's stills are never given |

Each field is the merge's own winner, read with `MetadataMergeService::pickMany()`, so the answer is
what the Media Table and the detail panel show, whichever source won it, under
`metadata.source_precedence`, a field's own order, and a title's choices. `HandOnRule` decides for each
field whether the winner may be passed on and ranks nothing itself:

- A provider whose descriptor sets `textNeedsOwnKey`, which TheTVDB's does, is passed on while its
  connection holds a key of its own, and only from a row `own_key` or `episodes_own_key` says that key
  fetched.
- A provider's row of a match the app is not sure of, one by name alone or one whose IDs disagree, is
  not passed on, and neither is an episode the episode map is not sure of. The Not Sent by Tabularr column
  gives an episode its own reason, `LeftOutReason::EpisodeNotSure`, "Tabularr is not sure which episode
  this file is", and a show or a movie keeps `NotSure`.
- A title's credits follow the rule of their source as a whole. Credits a provider wrote, whose
  `provider_connection_id` names its connection, go as the provider's title row may go, credits an NFO
  file gave go as the file's, and credits a media server wrote go as the server's, except where
  `TitleCastEcho` says they repeat what the app gave the server, which leaves them out as no source.
  Each role left out is one `LeftOut`, Actors, Directors, Writers, or Producers.
- A value no source holds any longer, or one only a file the app wrote holds, is not passed on, because
  where it came from is not known.
- Where the winner may not be passed on and a source that may holds the identical value, trimmed of
  spaces at its ends and with lists compared as sets, the value goes as that source's. Otherwise the
  field is left out, Plex keeps its own text, and another source's different value never takes its place.

The answer names each field it leaves out as a `LeftOut`. The Recent Requests list says how many were left
out for TheTVDB's own key, and the Media Table's Not Sent by Tabularr columns of the Plex Title, Plex
Season / Disc, and Plex Episode / Track groups name them, from one `SeriesTexts::leftOutOf()` call for a
page of rows. A page of 200 episode rows
took about 20 ms on a copy of a large library on 2026-11-29, and 1,000 rows about 100 ms.

What Plex 1.43.3 does with them, measured on a lab Plex on 2026-11-29:

- Plex takes each field from the first provider of the agent that has it. Behind Plex Series, a field
  of the app's shows only where Plex Series has none, such as a tagline Plex Series lacks.
- Plex shows a season's `title` only while the library's `useSeasonTitles` preference, Use season
  titles in Edit Library's Advanced tab, is on. With it off, every season is Season N, though Plex
  still takes the season's `summary`. Plex Series gives TMDB's season names itself.
- Plex takes `Director` and `Writer` as it takes its own lists, and replaces the list of a provider
  below.
- Plex asks a provider behind Plex Series only about a show Plex Series matched, so a show it cannot
  match gets nothing from the app.
- Plex asks a provider behind Plex Series only about the seasons Plex Series matched. A season Plex
  Series lacks entirely, such as a fourth season of a show it lists three seasons of, keeps a
  `local://` guid, Season N, and Episode N, and Plex asks the app nothing about it, not on Refresh
  All Metadata, a refresh of the season alone, a new season's first file, or Fix Match. Its log says
  only "error refreshing metadata for local://" and the item's ID. The app answers such a season when
  it is asked, so the guide says what a person can do instead. Measured on a lab Plex on 2026-11-29.
- Plex takes an episode's still as it takes a field, from the first provider of the agent that has one
  it can download, keeps it in the item's bundle, and offers it in the Poster tab of Edit. So behind
  Plex Series the app's still shows on an episode Plex Series cannot match, and with the provider
  dragged above Plex Series it replaces Plex Series' still on every episode. Plex fetches the picture
  from TMDB's image host itself, and the app sends no byte of it.
- A still a person chose stays through Refresh All Metadata, behind Plex Series and with the provider
  dragged above it. On a lab Plex on 2026-11-29, each upload and each picture chosen from those Plex
  offered set the item's `thumb` lock, and every refresh after it left the choice in place: an upload
  through five refreshes, and two offered pictures through the four after they were chosen.

- Plex asks for a series and then a season at a time, with the path of one file. `SeriesTexts` finds
  the series by that path alone, and by a key the app gave before, so a title or an ID finds none.
- A path that two shows hold finds none. One show in two libraries, by an ID both hold, is one.
- A season is answered in the files' own numbers, from `metadataprovider_entry_matches`. An entry
  counts where its state is `sure` or `person` and it is joined.
- The series' own match has to be a person's, or one by an ID with no conflict. A match by name
  alone answers nothing.
- When Plex is the source the app shows, the app sends Plex's text back to it. Plex ranks above TMDB
  and TheTVDB in `metadata.source_precedence` at first, so Plex shows the providers' text only where a
  person put them above Plex, or a title's choices do. Measured on a lab Plex on 2026-11-29.
- Plex's text in a library whose agent holds the provider is what the provider sent, so Plex's sync
  reading it back would keep a value after its source went. Each sync reads which libraries those are,
  `PlexProviderAgentLibraries` from the agent of each section, and `ProviderAgentLibraries` keeps their
  IDs on the connection as `mediaserver.provider_agent_libraries`. Add to Plex reads them the same way
  once it has given libraries the agent, through `ProviderAgentLibraries::read()`, because
  `ProviderTextServers` finds the servers a Confirm on Metadata Matches asks to refresh a title from
  that list, so a title confirmed before Plex's next sync still reaches Plex. There the merge reads none of the
  fields the provider sends from Plex's rows, `MediaServerProviderEcho` lists them, and Plex's cast is
  an echo, as it is for an NFO file the app wrote. So TMDB's date of a title marked Not on TMDB, or
  TheTVDB's text sent under a person's key that is gone, leaves the Media Table at the next merge and
  Plex at its next refresh. Plex cannot say which of a field's values came from the app and which from
  Plex Series or Plex Movie, so in such a library Plex's own value of a field the provider sends counts
  for nothing either, and the IDs, the ratings, and the fields the provider never sends still count. A
  library that joins or leaves the list owes the merges of its titles, and one that joins owes the
  providers a reading of the titles' credits, because Plex's cast no longer answers for them. A read of
  Plex keeps a provider's credits of a title whose every Plex item is in such a library, because Plex
  lists there the credits the provider sent, and Plex's copy in their place would be left out of the
  next answer and lost at Plex's next refresh. It keeps them too where every Plex item was read from
  an NFO file Tabularr wrote, whose cast was the provider's, and `TitleCastEcho::predicate()` says when.
- The text is the merge's, which reads each provider's lowest connection that is on, so a series
  whose lower connection is off answers what the next connection fetched, as the Media Table shows
  it, and a provider with no connection on gives nothing. An episode's directors, writers, and still
  come from every connection of the provider that is on and holds the episode, the lowest first, which
  `SeriesTextRepository::episodeConnections()` lists, because the connection the title's row comes
  from may hold no episodes where a higher one does. A connection that names no crew of an episode
  leaves it to the next. [Which connection's row counts](#which-connections-row-counts) says which
  row the title reads.
- An episode name that is a number alone, as "Episode 12" is, gives way to a name of the next provider,
  and a season name that says no more than its number gives way to the next provider's in the same way.
- The order Plex names is not read. Every order is the one order there is, because an order
  answered with nothing unmatches the show.
- No document holds an external ID, and a show, a season, and a movie hold no image, because Plex
  Series and Plex Movie give theirs. Plex itself adds the provider's GUID to the Guid IDs of a series and of a matched episode,
  and drops it when the agent is taken away.
- `/images` of an episode lists its still, and of a show or a season nothing.

### The provider of movies

Plex Media Server 1.43.3 refuses a provider that declares movies and shows as a secondary provider behind
Plex Series or Plex Movie, and answers "The secondary provider's metadata types are not compatible with
the primary provider in the group". So the address answers shows, seasons, and episodes, and the same
address with `ProviderAddress::MOVIES_PATH`, `/movies`, after it answers movies alone, under the
identifier with `.movies` after it. Each refuses the other's kind, and a movie's key asked at the
address of shows answers nothing. Plex keeps the types a provider declared when it was added, so a
provider added before the split stays refused in an agent of movies until it is deleted in Plex. The
provider and the agent of each kind have a name of their own, `ProviderAddress::SHOWS_TITLE` and
`ProviderAddress::MOVIES_TITLE`, Tabularr Metadata Provider (TV Shows) and Tabularr Metadata Provider
(Movies), which `PlexProviderAnswers` gives the provider's document, so Plex lists no two of the same
name, and no name starts with Plex.

On a lab Plex on 2026-11-29, a refresh of one movie and Refresh All Metadata of three movies each kept
Plex busy for about a second and asked the provider twice per movie, once for its extras and once for
the movie. With the provider dragged above Plex Movie and TMDB first in the order, a movie took TMDB's
summary and date from the app, a field left out for TheTVDB's own key kept Plex Movie's value, a locked
summary kept the person's text, and watched marks, ratings, and chosen posters stayed through adding the
agent and taking it away.

### The keys Plex keeps

A refresh of one show asks by the key Plex stored and does not match again. So `PlexProviderItemKey`
holds the title's ID and a signature over the ID and the row's `created_at`, with `series` or `movie`
in the signed text, so a show's key never passes for a movie's. It means the same series
for as long as the row lives, an ID given out again in a new database does not answer, and nobody finds
a series by counting up. The signing key stays when the address is replaced.

### The identifier differs by address

Plex keeps asking the address it first learned for an identifier, after an edit of the provider and
after it was deleted and added again, until it restarts. It refuses an edit to an address that names
another identifier. So the identifier is made from the secret part, and a new address is a new provider,
which Plex asks at once. `PlexProviderSetup` puts it in the old one's place.

### Adding it to Plex

`PlexProviderSetup` needs the connection's Allow Changing Library Agents permission. For each kind of
checked library it makes the agent Tabularr Metadata Provider (TV Shows), whose primary is Plex
Series, or Tabularr Metadata Provider (Movies), whose primary is Plex Movie, puts the provider of that
kind behind it, and reads the order back before it touches a library. An agent is found by its name
first, the name of its kind or a name an earlier Add to Plex gave it, which is Tabularr Series or
Tabularr Movie, Tabularr, or Plex and Tabularr, and among those the one that holds the provider wins.
Only when no agent has such a name is it found by the provider it holds, which is an agent of Tabularr's
that a person renamed. The name comes first because a person may put the provider into an agent of their
own beside other providers, and Plex lists the agents in the order they were made, so a library checked
in Add to Plex would otherwise take the person's agent and its other providers whenever the person made
that agent first, which lab guest 783 showed on Plex 1.43.6. Such an agent is used, not made again, and
takes its kind's name with `PUT /media/providers/metadata/group/{id}?title=`, which Plex 1.43.5 answers
by renaming the agent in place, so its ID and every library on it stay. A name a person gave the agent
in Plex stays, and a Plex that refuses the rename keeps a working agent, so the refusal is only logged.
Plex keeps the name a provider's address served when the provider was added, and on Plex 1.43.5 it read
the name again neither in a refresh nor after a restart. So a provider that Plex lists under a name other
than its kind's is read again with `PUT /media/providers/metadata/{id}?uri=` and the address Plex holds,
which is Plex Web's edit of a provider and keeps the provider's ID and its place in every agent. Adding
the same address again is refused with 409, because the identifier exists.
A library already on that agent cannot be checked, because checking it only set the agent again, and a
replaced address reaches the agent without one. A request that names such a library anyway leaves it
as it is, as the agent made already is, so Plex neither sets the agent again nor refreshes the whole
library, and the report names it neither changed nor failed. A provider a person
dragged above Plex Series keeps its place, because Plex keeps an agent's primary provider and the drag
changes only which text wins. The provider of a new address is put behind the provider of the replaced
one before that one is taken out, so it stands above Plex Series where a person had dragged the old one
there, and behind Plex Series otherwise. Plex Media Server 1.43.3 puts a provider an agent does not hold
yet at the end of the agent whatever place the request names, and moves a provider the agent holds, so
Tabularr sends the request twice. The two values `agent` and `metadataAgentProviderGroupId` keep a library's
name, folders, language, and settings. No metadata refresh follows: Tabularr never asks Plex for a
metadata refresh of a library, and Plex queued none for the agent change on a library of 230 shows
(Plex 1.43.6.11212, 2026-12-16), so each title takes the provider's text at its own next metadata
refresh, and a Confirm on Metadata Matches asks for one of the title confirmed. When Plex refuses the agent of one kind, its checked libraries stay as they were with Plex's
answer as their reason and the other kind goes on, so the report names the libraries that took the agent.
The refusal is the whole answer only when no library took it.

`ProviderLibraryStand` says how each library of TV shows or movies stands, and only the first two can be
checked.

| Stand | The library's agent |
|---|---|
| `server` | Plex Series or Plex Movie, also with no group or one Plex no longer lists, which a library kept from before Plex's agents has until it is saved in Edit Library |
| `added` | The app's agent of its kind. `providerAhead` says the provider was dragged above Plex Series or Plex Movie |
| `provider_primary` | Its `agent` starts with `tv.plex.agents.custom.tabularr.`, so the group's primary is the app and Plex matched every item again under the app's IDs |
| `other` | Another agent of Plex's new kind, such as Plex NFO Series, named by its title |
| `old` | One of Plex's old agents, with no group, named by what `/system/agents` calls it, such as "Plex's old TheTVDB agent" or "Personal Media Shows", or "another agent" when Plex names none |

### A library with the app as its primary provider

Plex gives a library its agent's primary identifier as `agent`, so the sync's listing of the sections,
the Add to Plex dialog, and Restore Watch History each tell such a library without another request.
`ProviderPrimaryLibraries` keeps their titles on the connection as
`mediaserver.provider_primary_libraries`, writes a warning line, which the Events page shows, when a
library first has the app as its primary, and an info line when it moves back. The sync keeps them, and
so does Add to Plex, which reads Plex again after it changed the libraries, and after a refusal only
when `PlexProviderSetup::add()` asked Plex to give the agent to a library before it refused, which the
refusal says with `ProviderSetupFailure::LibrariesChangedFirst`, because that library may have changed.
A refusal before any library was asked changed none, so a Plex that cannot be reached is not waited for
a second time. The dialog's listing of the libraries is
a GET, so it only reads and keeps nothing.
`ProviderPrimaryHealthCheck` reads the kept titles for Settings, Status, because a check may not call
a server, and the warning clears at the next reading after the move back. Restore Watch History reads
the server when it starts and refuses to write while any library has the app as its primary, because
Plex matches the items again at the move back and a restored mark would count twice. It refuses as well
when that read fails, because it then cannot tell. A dry run still reads. `ProviderPrimaryWords` holds every sentence these surfaces say.

### The requests Plex makes

`PlexProviderController` keeps each request it answers in `runtime.mediaserver_provider_requests`
through `ProviderRequestLog`, a refusal for 413 included: the time, the ID and the name the server gave,
what was asked by the app's title ID, season, and episode, every episode of a match for a file of more
than one in `episodes_json`, the name Plex gave for a match, the ID it
asked by in `asked_id`, the outcome, how many items were answered, and the caller in `connection_key`.
The ID is the item key without its signature, or the GUID that Plex sent with a match, so the list's
Name or ID column says what Plex wanted even when the app does not have it. It keeps no address, secret, token, or
body. One debug line through the Result path says the same. An insert keeps the newest
`PLEX_PROVIDER_REQUESTS_KEPT` rows of its caller, and Prune History and Logs deletes rows older than
`PLEX_PROVIDER_REQUEST_DAYS`. The section's Recent Requests list reads them newest first, a page at a
time, filtered by caller or server and by outcome. The list's row starts hidden, and Show Recent
Requests in the status row opens it, because a person who set up the provider rarely needs it.

### Callers

Anyone who has the address can ask it and can give any server ID and name in the request's headers, so
nothing in a request tells Plex apart from another caller. The address the request came from does,
because a caller cannot choose it. `PlexProviderCallers::ofThisRequest()` resolves it through
`ClientAddress` with `security_trusted_proxies`, as sign-in does, and compares it with the host of each
usable Plex connection, so a request whose address matches a connection's host is that connection's
request, and `connection_key` holds the connection's key. A request whose address cannot be read, or that
a proxy nobody listed forwarded (`ClientAddress::isKnown()`), and any request from another address is
another caller's, with an empty `connection_key`. When the connection's host and the request's address
both name this machine, through `ThisMachineNames`, they match, because a Plex on the machine Tabularr runs
on reaches it from loopback or from any of this machine's addresses.

A request never looks a host name up, because a lookup waits for as long as the system's resolver does,
which held a web worker for the resolver's whole timeout and every page that worker served after it. The
background runner's `PlexProviderHostLookupDuty` looks up the host names of the Plex connections while the
provider is on, and writes their addresses to `plex-provider-hosts.json` in the runtime folder, which
`PlexProviderHostAddresses` reads for a request at most once every five seconds. The duty looks every name
up again once a minute, and a name that it has not looked up yet, such as the host of a connection saved a
moment ago, within five seconds. Until the first lookup answers, a request from that Plex is another
caller's. The lookup asks the system's resolver, which reads the hosts file and gives IPv4 addresses, and
then asks for the name's AAAA records, which give its IPv6 addresses, so a Plex whose name has only IPv6
addresses counts as its connection too. An IPv6 address that only the hosts file gives is not found, so
such a Plex is known when its connection names the address itself.

A Plex in a container on Docker's bridge network, or on another network that lives inside this machine,
asks from its own address on that network, which no connection names, because Tabularr reaches that Plex
at a port this machine publishes. `ServerNetworks::containerBlocks()` reads those networks from this
machine's interfaces, the `docker`, `br-`, `podman`, `cni`, `lxcbr`, `lxdbr`, `incusbr`, and `virbr`
bridges, at most once a minute, and leaves out a bridge's link-local block, because every network card of
this machine holds the same `fe80::/64`, so a machine of the local network that asks from its own
link-local address would fall inside it. A request from one of them belongs to the connection that names this
machine and whose server answered with the ID the request gives in `X-Plex-Client-Identifier`, because only
a container or a virtual machine on this machine can send from such a network. A request from one of them
that gives no recorded ID is another caller's.

Two Plex servers on one machine have one address, so the address matches both connections and cannot say
which of them asked. `connectionOf()` then takes the ID the request gives in `X-Plex-Client-Identifier`
and returns the connection whose server answered with that ID when a sync or a check last asked it, which
`PlexProviderConnectedServers::idsByConnection()` reads from the connections' rows at most once a minute.
The ID chooses only between the connections at the request's own address, so it never gives a request to
a connection at another address, and a request that gives no ID or one that no connection at the address
has is the first connection's, as it was before.

Each connected Plex has its own allowance in `PlexProviderActivity`, under `callers` in its file, and
every other caller shares the one at the top of the file, so a caller that uses its allowance up is
refused while a connected Plex is still answered. The refusals kept each minute and the charge for
episodes are counted for each caller too, and so are the rows Recent Requests keeps, so another caller
pushes out only its own. The Server filter offers each connected Plex by its connection's name, then
every other caller together, then the names other callers gave, each with the first eight characters of
the ID the caller gave, because several callers can send no name or the same one. A name filters only the
other callers' rows, so a caller that gives a connected Plex's ID finds none of its rows. A Plex whose address matches
none of its connection's, such as one that reaches Tabularr through a proxy nobody listed, is another
caller and shares that allowance, and its rows in Recent Requests say that they did not come from the
address of a Plex connection.

The rate is asked before the body's size, so a body past the limit takes one request off the allowance
as any request does. A refusal for the rate, 429, is kept as a row and a debug line only while it is one
of the first `PLEX_PROVIDER_REFUSALS_KEPT_A_MINUTE` of its caller's minute, which `PlexProviderActivity`
counts over every worker, because a caller that asks without end would otherwise make the app write a row
as fast as it asks. The Server filter lists the `ProviderRequestLog::SERVERS_LISTED` other callers that
asked last, because a caller can give a new ID with every request.

An answer costs one request more against the allowance for each `PLEX_PROVIDER_EPISODES_A_REQUEST`
episodes it was made from, because its time grows with its episodes, and a page of a list counts every
episode of the list, because the whole list is read to make the page. `PlexProviderActivity::chargeEpisodes()`
takes the rest once the answer is made, so the allowance can fall below nothing and the requests after a
costly answer wait for the rate. A season of fewer episodes counts as one request. A refresh asks once
for each series and once for each season with its episodes, so on a copy of a large library, where 17%
of the seasons hold 25 episodes or more, a refresh of every series counts about 17% more requests than
it did, which Plex's pace of about 40 a second keeps well under the rate.

Last Asked keeps the lines of a few servers, because a caller can give a new name with each request. A
server keeps its line however many other names ask after it when its request came from its connection's
address, from its first request, or when its ID is one `PlexProviderConnectedServers` reads. That is the
ID each connected Plex answered with when a connection save, a sync, or a check last asked it, which is
read at most once a minute and only when a line has to make room. A line that came from a connection's
address is changed only by requests from that address, so another caller that gives the same ID adds
nothing to it. The warning that none of a server's requests got text counts the same way, with
`ProviderRequestLog::caller()`: a line that came from a connection's address counts only the requests
from that address that gave its ID, so neither another caller that gives the ID from elsewhere nor a
second server at the same address changes it, and a line from no connection's address counts every
request that gave its ID.

Last Asked shows how many seasons Tabularr answered with text since the address was made once, above the
servers' lines, because the count is kept for the address and not for one server.

An address that was replaced gets the provider's 404 from `PlexProviderGate`, which the kernel sends
after the network gate, the host names, and the body's size and before the session, `AuthGuard`, and
`CsrfGuard`, because Plex keeps asking it until Add to Plex gives it the new one and each request would
otherwise write a CSRF warning line where nobody signs in. The kernel notes the server on Last Asked
through `PlexProviderGate::noteFormerAddress()` only as it sends that 404, so a request the network gate,
the host names, or the body's size refused changes nothing on Last Asked.

| Outcome | When |
|---|---|
| `answered` | At least one show, season, or episode was in the answer |
| `not_sure` | The series is known, and nothing of what was asked is known for sure |
| `own_key_needed` | Nothing was answered while a provider's connection lacks a key of the person's own |
| `nothing_to_add` | Extras, which the provider never gives, or the pictures of an item with no still |
| `not_found` | No file, series, or item of the app's, or a path the provider does not have |
| `rate_limited`, `too_large` | Refused with 429, or with 413 or 500 for a body or an answer past its limit |

| Plex | Keeps |
|---|---|
| With the provider off, or answering 401, 404, or nothing | What it has. A series added meanwhile is matched by Plex Series |
| With the agent taken away | The text it was given |
| With an answer that is late | Its whole queue waiting, so an answer is bounded |

## Provider fields in the builders and the detail panel

Each provider type has five groups in the filter, column, and style builders, `<type>_title`,
`<type>_details`, `<type>_volume`, `<type>_entry`, and `<type>_match`, labeled with the type's name,
such as "TMDB Title", "TMDB Details", "TMDB Season", "TMDB Episode", and "TMDB Episode Match".
`MetadataProviderColumnGroups` folds them over `ConnectionRole::MetadataProvider->types()`, so a new
provider type reaches every builder, the source menus, and the field ledger with no edit of its own.
A group shows only while a connection of its type exists, and a group with no fields shows nowhere.

- The Details group holds what a connection keeps only while its Details to Keep is Detailed, which
  "Details to Keep" below describes. It reads the same title row as the title group, under an alias
  of its own such as `themoviedbd`, so every query that asks which row a group reads treats it as the
  title grain. It shows only while a usable connection of its type keeps Detailed, through the same
  `MediaServerGroupVisibility` check that hides a source with no connection, so a preset that names
  it shows it grayed out with the sentence `DetailsKept::bringsDetailsSentence()` writes, and a filter
  rule on it matches nothing and says that no connection of the type keeps Detailed details.

- The title group reads the row of the lowest connection of the type that is on, as the merge does.
- The season and episode groups read the rows the merge joins, of the lowest connection that is on
  and whose episodes are fetched: the season the map marked as the files' own, and the episode the map joins,
  with the provider's own season and number. Of several, the first.
- The episode match group reads the map's row itself, so a candidate that does not join shows too.
- `summary` reads the plot on the title, season, and episode groups, and `tagline`, `directors`, and
  `writers` the rest of what "Plots, collections, and episode crew" stores.
- `collection` on the title group is the one collection TMDB puts a movie in. It compares with the merged
  `title.collection`, so a filter can list the movies whose collection came from another source.
- `asked_language`, `asked_country`, and `own_key` on the title group say what the row was asked with.
- `linked` on the title group says whether a fetch has answered for the title, and `match_method`
  is the match's rung, Confirmed, Source ID, Converted ID, Folder ID, or Search.
- `match_state`, a filter field with no column, is Matched, Review, Not Found or Not on Provider,
  read from the provider row, the matcher's last attempt, and a person's decision.
- A provider's title, year, release date, original language, status, runtime, certification,
  studio, TMDB rating, and tvdb, tmdb, and imdb IDs compare with the canonical and satellite fields
  of the same meaning, so a filter can ask where the Plex year and the TMDB year differ.

Explore Library's Sources section gives a provider type in use a row after the media servers, which
counts the titles of the kinds the Movie Matching and Series Matching settings require that provider
for and links to those it is not `linked` to. `LibraryStatisticsCalculator` counts, for each kind
`MetadataProviderColumnGroups::titleKinds()` reads from the keys of the descriptor's `titlePages`,
movies and series for TMDB and TheTVDB and never albums, how many titles the scope holds and how many
`MetadataProviderWinningRow::linkedExists()` finds, the condition the `linked` filter compiles to, so
a row's count and its link list the same titles. The payload keeps those counts by kind, and
`MetadataProviderSourceRows` picks the kinds `RequiredProviders::kindsByType()` names each time the
panel draws, the answer Metadata Matches reads too, so the two pages agree and a saved change to
either setting shows without counting the library again. A provider Tabularr cannot ask, such as one
with no API key, gets no row, because the media table says it is not connected and its link would
list no title.

The detail panel's Sources tab lists each provider holding a row after the media servers. It
shows the match, what it was asked with, the fetched fields and lists, where the files stand in the episode order, and a
link to the title's page on the provider's site, which the type's descriptor declares in
`titlePages` per title kind. `ProviderSourceFacts` adds the facts kept for the media table, such as
the networks, the vote count, and the next episode, and the Details lists of a connection that keeps
Detailed, each under the name its column has and shown as a cell shows it. A list shows its first 20
names and a button such as Show 40 More for the rest, and a long name wraps rather than widen the pane.

## Details to Keep

A TMDB or TheTVDB connection offers Details to Keep in its dialog, with the options Standard and
Detailed, and Standard is the default. `DetailsKept` holds the setting's name, both option names, and
the sentences that send a person to it, so they change in one place. The connection stores the
choice in config.json as `details_kept`, beside `scan_requests`, and a type offers it when its
descriptor sets `keepsDetails`. Its Details group holds every field `MetadataProviderDetailFields`
lists except those the descriptor's `detailFieldsNotGiven` names, such as TMDB's official lists. A
value that is blank or unknown reads as Standard, and a save that posts no value keeps what was
stored.

Standard keeps what every connection keeps. Detailed also keeps the lists that need tables of their
own, which the provider's Details group shows. The dialog names those lists for the type it edits,
and says that the title group reads the connection of the type added first that is on, so when two
connections of one type that are on hold a title and the first keeps Standard, the second's Details never show. `ProviderAvailability::keepsDetails()` answers whether
a usable connection of a type keeps Detailed, and the builders, the filters, and the styles ask it
through `MediaServerGroupVisibility`.

### The Details tables

Each of the four lists is a lookup table and a link table from a title's provider row, keyed by
`media_title_id` and `connection_id` as the row is. `CurrentSchema::metadataProviderDetailStatements()`
creates them, and V261 adds them empty, because every connection keeps Standard until a person
chooses Detailed.

| Field | Lookup table | Link table | From TMDB | From TheTVDB |
|---|---|---|---|---|
| Keywords | `metadataprovider_keywords` | `metadataprovider_title_keywords` | `keywords`, which `append_to_response=keywords` brings | `tags` on a series, `tagOptions` on a movie, with `tagName` as the category |
| Companies | `metadataprovider_companies` | `metadataprovider_title_companies`, with a role | `networks` and `production_companies` | `companies`, a list with `companyType` on a series and a map of roles on a movie |
| Ratings | `metadataprovider_ratings`, shared by both providers | `metadataprovider_title_ratings` | `content_ratings` on a series, `release_dates` certifications on a movie, each rating with the descriptors of every release of its country that carries it, each once | `contentRatings`, with the description |
| Official Lists | `metadataprovider_lists` | `metadataprovider_title_lists` | none | `lists` with `isOfficial` |

A lookup row holds a provider's own ID once, so a keyword that ten thousand titles share is one
row, and a later answer that renames it renames it for every title. TMDB numbers its networks and
its companies apart, so network 49 and company 49 are two records, and a network's ID is stored as
`network-49` so the two never share a row. `MetadataProviderDetailLinkRows`
writes a title's links, from the answer's `MetadataProviderTitleLinks`, in the transaction that writes its row, and replaces them on each fetch, so a
fetch of a connection that keeps Standard deletes them. Every path that deletes a title's provider
rows deletes its links with them, and a connection's purge deletes them a range of titles at a time,
then every lookup row no link names, through `MetadataProviderDetailPurge`. A connection that keeps
Detailed runs neither, so Optimize Databases deletes every lookup row no link names each week as well,
through `MetadataProviderLookupSweep`, before it vacuums. Each lookup table is one delete in a
transaction of its own, so a stop between two leaves the rest to the next week. On a copy
of a large library, with about 13,400 synthetic lookup rows of which about 9,500 no link named, it
deleted them in about 30 ms, and a second run found nothing to delete.

`MetadataProviderDetailFields` lists these four with the group's other fields, and hands each of
them to `MetadataProviderDetailLinks`, which owns the SQL the column, the filter, and the value list
read. A lookup row stays when the last title that named it drops it, until the weekly sweep, a
connection's purge, or Delete Provider Details deletes it, and the value list offers a name only while
a link names its row.
A cell lists a title's names joined with `|`, in the order the provider sent them, up to
`MediaRowPresenter::LIST_CELL_VALUES`, 50, and then says how many more the title holds, such as
"and 362 more", because a series repeats its title's lists on every row. A style still reads every
name. A filter reads the set of
titles linked to a matching name from the name's side, so a rare name costs a few index seeks. On a
copy of a large library, with synthetic links at the volume real answers carry, a keyword filter that
matched about a third of the files took 389 ms where a genres filter that matched as many took
341 ms, and one that matched few files took 47 ms where the smallest genre filter took 140 ms.

### Changing Details to Keep

A save that turns Detailed on marks each of the connection's titles fetched since the start of the
refresh's spread, `MetadataProviderRefetchSpread::latestDueInstant()`, due by
`MetadataProviderRefetchSpread::detailedDueDay()` in `refetch_due_by`, which the daily refresh's
slice of titles due for new facts reads, so the refresh asks every title again within
`METADATA_PROVIDER_REFETCH_SPREAD_DAYS`, a slice a day. A title fetched before that start comes due
within the spread already, and one marked due sooner keeps its day. The day each title was fetched
stays as it is, so the Last Fetched column shows the day of a real fetch, and the delete of a row not
fetched for `METADATA_PROVIDER_KEEP_DAYS` counts from it. A row whose `fetched_at` an earlier version
of Tabularr set to the start of the spread keeps that day until its next fetch, which the spread
brings within 60 days, because the day of the fetch it replaced is kept nowhere: `updated_at` and
`episodes_fetched_at` change with other writes, and a movie has no episode fetch. A save that turns it off first shows the count `MetadataProviderDetailsSwitch::keptRows()`
gives, the links `MetadataProviderDetailPurge` counts and the Detailed rows
`MetadataProviderDetailRepository::countForConnection()` counts, then queues Delete Provider Details.
For every connection that keeps Standard, the task deletes the links a range of titles at a time,
then the Detailed rows through `MetadataProviderDetailRows::forgetConnection()` until none are left.

## Provider artwork and credits

A title with no poster, backdrop, or banner from a media manager or media server takes the
metadata provider's. Plex, Sonarr, Radarr, Jellyfin, and Emby always come first, whatever
`metadata.source_precedence` says, because the provider's images fill a gap rather than compete.
Among the providers, the images follow `metadata.source_precedence`, TheTVDB ahead of TMDB in the
shipped order. `ProviderArtworkSources` gives that order to the image proxy and to the pages, so
a title's name and its poster come from the same provider where both answer.

- A fetch keeps the provider's `poster_path`, `backdrop_path`, and `banner_path` on its row, and
  `artwork_flags` says which it holds. TMDB has no banner.
- A season keeps its poster in `metadataprovider_volumes.poster_path` and an episode its still in
  `metadataprovider_entries.still_path`. They count where the episode map joins the season or the
  episode, and an Absolute order holds no season poster.
- TheTVDB's series answer carries the series poster and each season's poster even when short.
  Its backdrop and banner come from the full record's artwork list, which a series asks for only
  with the people, and a movie answers in full anyway. A poster or banner in the title's language
  comes first, then one with no text. A backdrop prefers no text. The higher score wins among
  equals. The episode pages name each episode's still.
- `TitleArtworkUrls` is the one authority for every image of a title a page shows, as
  CODING_STANDARDS.md [Title artwork addresses](CODING_STANDARDS.md#title-artwork-addresses) says.
  It reads every source itself, a page of titles in a fixed number of queries, and the rule is
  `TitleArtworkFacts::from()`. A kind a media manager or media server in use may hold gets the
  source walk's address. A kind they all prove absent gets the address with `source=provider` when
  a usable provider holds it, and the empty frame otherwise. A media manager cannot prove a poster
  absent, so a title Sonarr or Radarr holds keeps the source walk for its poster until the cache
  records that the walk found none, and then a provider that holds one gives it.
- The artwork route answers a plain address that no media manager or media server gives an image
  for with the provider's image, from the provider's own cache key. So a title Sonarr holds without
  a poster, and a title whose Plex does not answer, show the provider's image on every page.
- Save Posters saves a title's poster after the scan or the Get Latest run that fetched it, before a
  page asks. It saves a provider's only when every media manager and media server that may hold one
  answered that it has none. [CACHING.md](CACHING.md#the-artwork-cache) holds the rule.
- A season folder shows its season's poster, and an episode file shows its season's poster with
  the episode's still at the head of the header. A media server that holds the season or the
  episode gives its own image. Otherwise the provider's shows, and the title's poster stands
  in when neither has one or the image fails to load. The proxy serves them as
  `/media/{id}/artwork?season=N` and `&episode=M`.
- `MetadataProviderArtwork` fetches the image at the size the page needs from the provider's
  image host, with no key. TMDB serves a poster at `w500`, a backdrop and a still at `w1280`, and
  a photo at `w185`, and an original, which Write Artwork Files saves, at `original`. TheTVDB
  serves each image at its one size from `artworks.thetvdb.com`. An image a page shows may be 5 MiB
  at most, and an original may be 32 MiB, as a media server's original may.
  An answer is kept only when its bytes are a JPEG, PNG, or WebP image, and it is served with
  the type its bytes have, whatever type the host wrote.
- `MetadataProviderArtwork::publicAddress()` gives the address of a stored image on that host,
  TMDB's at `original` size, for Write NFO Files to name in a file and for the Plex metadata
  provider to give Plex an episode's still. It holds no key, and a stored path that is not a plain
  image path gives none.
- The artwork cache keeps a provider's image under a key of its own, `provider_` for a title, a
  season, or an episode and `provider-person:` for a person, so nothing else reads it. A chat
  message's poster never uses one, because a message has no room for the provider's credit.
- Write Artwork Files asks the providers itself, after every media manager and media server, in
  the order the pages use, and fetches each image at its original size. With Automatic it takes a
  title's poster, background, and banner, and a season's poster, from the first source that has
  it. Each connection that failed has a line of its own in the result, under its name. When a media
  manager or media server does not answer, no provider and no album folder is
  asked in its place, because a lower source's image written into the folder would stay there as
  the title's own. A provider whose match of the title is a search match is never asked, as
  [No file is written from a search match](#no-file-is-written-from-a-search-match) says. Its
  Artwork Source option names each provider type, and a named provider is the only source asked. Run Task offers only the sources that are connected, and a schedule or a preset that names
  another runs and reports that the source has no image.
- An album, which no provider holds, takes its own folder's cover art as its poster when no media
  manager or media server gives one, which `TitleArtworkFacts::from()` answers as `Folder`, and the
  page gives the address with `source=folder`. The cover is an image named `cover` or `folder`, a
  JPEG or a PNG, in the album folder itself, and otherwise the cover embedded in the album's first
  music file, by path, whose MediaInfo records one. `ArtworkSourceRepository::folderCoversOf()`
  finds it in the library's rows, so a page opens no folder and no file.
  `CachedTitleArtwork::posterFacts()`, which the addresses of a page's posters and Save Posters both
  read, asks it only for the albums that can show one, through
  `TitleArtworkFactsReader::withFolderCovers()`: an
  album no media manager or media server may hold a poster for, and one whose miss of every source
  the cache records. So a page of albums Lidarr holds looks up none. The artwork route reads it
  once, the image file as it is and an embedded cover through ffmpeg, which copies the picture out
  without converting it, and keeps it under `folder_` in the artwork cache, named by the file and its
  edge hash, size, and modified time, so a changed cover is read again. Every question about the file
  goes through `UnreachableRootGuard`, and ffmpeg runs only on a file the share has just answered
  for, within 10 seconds, so an album folder on a share that does not answer holds no request. A
  music file that holds no picture is no fault and is logged at debug, while a file ffmpeg cannot
  read, which its decoder names in a line of its own, is warned about once in each process, with
  the file's path. An ffmpeg that `ToolAvailability` does not find is not run at all, and the
  reader warns once in each process. An ffmpeg that fails to start is not started again in that
  process for an hour, because the command runner warns about every start that fails. A movie and a series never
  read their folder's images, and nothing is written into the album folder. Write Artwork Files
  writes an album's embedded cover as its cover file, but never copies a cover image the folder
  already holds. Every `cover` or `folder` image in the folder counts as the album's existing cover
  there, whatever name the task writes, so Skip writes none beside it and Replace moves it to the
  trash, and the album keeps one cover. An embedded cover that could not be read is named in the
  result with its file, through `ArtworkFetchDiagnostics::$unreadable`, which is no error, so the
  cache keeps its miss as long as any other.
- The library band's shelf and backdrop take a title whose only artwork is a provider's. The
  statistics keep the titles, and the band asks `TitleArtworkUrls` for their images when it shows
  them, keeping for the backdrop the titles that have a wide image. Where none of them has one, as
  in a music library whose albums have only covers, the backdrop takes a title of the shelf: one
  with a wide image, or else one with a cover or a poster, drawn blurred.

A title no other source credits takes the provider's credits. The request asks for them only for
such a title, so a title Plex covers costs no byte more. A media server connection that is off credits
nobody, so a title whose cast came from a Plex that is off takes the provider's, which is stored beside
the Plex cast, and the title shows the provider's cast while that Plex is off and the Plex cast once it
is on, as CAST_PHOTOS.md [Stored credits](CAST_PHOTOS.md#stored-credits) says. The actors stop at
`METADATA_PROVIDER_CAST_LIMIT` in billing order, and the crew gives directors, writers, and
producers, the roles Plex writes.

- TMDB's series credits are its latest season's cast, because the cast of every season was 27
  times larger for a long series. The crew is the Writing department's writers among the rest.
- TheTVDB's credits are the full record's characters in TheTVDB's own sort order. A character
  credited to one episode is a guest and left out. A person who plays two characters keeps both,
  joined with a slash. The photo is the person's own, else the character's.
- A provider credit in `media_title_people` names the connection that wrote it, the provider's
  person ID, and the photo path. A person is found by name, as a Plex credit without a key is.
- One connection's answer replaces only the credits that connection wrote, so TheTVDB's cast and
  TMDB's cast of a title are stored side by side, and a second Deep Scan & Update of an unchanged title
  writes no credit row. The title shows the cast of its main provider, the provider connection in use
  that comes first in the title's order: the source a person chose to go first for the title, then
  Metadata Priority, which puts TheTVDB ahead of TMDB in the shipped order, then the lowest connection.
  A provider type a saved Metadata Priority lacks, as an order saved before the type was added does,
  takes the place the merge gives it, right after the last listed source the catalog ranks ahead of
  it, so the cast and the merge agree on the order without the order being saved again.
  That is the provider whose name and poster the title shows. A title whose main provider has no cast
  shows the cast of the next provider in that order that has one, because TheTVDB knows no cast of
  many films whose cast TMDB knows, and the title would otherwise show nobody while Tabularr holds a
  cast. A person only the replaced credits named goes with them, unless a Plex key or a MusicBrainz
  ID marks them as another source's.
- An answer that names nobody takes away only the credits its own connection gave, because TheTVDB
  knows no cast of many films whose cast TMDB knows, and the title would otherwise be left with
  nobody. A title whose cast it takes away owes a merge where its NFO file names people, so the
  file's people fill in where nobody else credits the title.
- Plex listing people for a title replaces the provider's credits on a Scan & Update or a Plex
  sync, and Plex listing none keeps them, so the two never take turns. A plain scan's pass
  keeps them, because replacing another source's cast is a refresh.
- A person with a photo from another source keeps it. A person without one takes the provider's
  newest photo through `/people/{id}/photo?source=provider`.

A provider's image carries no credit of its own, on any page, because no other app that shows
TheTVDB's or TMDB's images credits each one. Settings → About credits
both providers and carries TMDB's notice, and the detail band credits the data a provider's
terms ask a credit for. `ProviderCredit` draws each credit, with the mark a connection type
declares as its `attributionLogo`. A credit's link takes the text color and an underline under
the pointer or the keyboard, rather than the accent, which disappears into a band over artwork.

TheTVDB's terms ask for a direct link to TheTVDB.com wherever its data shows, which its
descriptor declares as its `attributionUrl`. Every credit of TheTVDB links there and gives its
full name, which the descriptor declares as its `attributionName`, while every other text a person
reads calls it TVDB, its `label`.

The detail band's bottom right names every source a title's details came from, such as "Metadata
from Radarr, TMDB, and Plex", in the order `media_title_details.metadata_sources_json` stores them,
the source that gave the most first, as [METADATA_SOURCES.md "The sources a title's details came
from"](METADATA_SOURCES.md#the-sources-a-titles-details-came-from) describes. `MetadataSourcesLine`
draws it, and a title that stores no source shows no line.

- A name links to the title's page in its source where the app knows one: the media manager's
  page, each media server's, each provider's record or the provider's page of the title's ID, and
  MusicBrainz's release group. NFO Files and File Tags have no page and are plain text.
- A name's tooltip gives its count, such as "Radarr gave 14 of this title's details.", and the word
  Metadata's tooltip says what the order means.
- A media manager's details are its upstream's: Sonarr's TheTVDB's, Radarr's TMDB's, and Lidarr's
  MusicBrainz's. A line that names the manager names its upstream too, in the upstream's own place
  when it gave details of its own and right after the manager when it did not, and the upstream's
  tooltip says "Sonarr's details come from TheTVDB." after its count. The line works this out as it
  draws, so nothing about it is stored. The Media Table's Metadata Sources column and its filter name
  the upstream the same way, as [METADATA_SOURCES.md "The sources a title's details came
  from"](METADATA_SOURCES.md#the-sources-a-titles-details-came-from) says. A media server names no upstream, because which source
  Plex, Jellyfin, or Emby used cannot be known.
- TheTVDB's name links to its page on thetvdb.com, or to the site itself where the app knows no page
  of the title, wherever the line names it, as its terms ask.

Metadata Matches and the detail panel's Match block each carry one "Candidates from TheTVDB" line
while they list TheTVDB's candidates, whether a page of the review drew them or Search Match found
them. On Metadata Matches the line sits under the view's description, because the page's heading
stays the same on every view. A candidate carries no credit of its own, as an image does not.
Compare Providers says "Metadata from TheTVDB" under the description of each view that lists
something, because every one of its views shows TheTVDB's IDs or seasons.

TheTVDB's terms license its data but not its images, whose rights stay with their owners. Sonarr
and Plex show the same artwork from TheTVDB's host, credited nowhere beside it, and the app does
the same.

## Detailed rows

A connection that keeps Detailed keeps more of each title's answer than the fields above:
a movie's releases, a title's trailers, a movie's awards and the works it is based on, the title's
official site and social pages, the language, country, and type of each other name, and the
Creator, Showrunner, Executive Producer, and Host credits. Every one of them rides the answer the
title is fetched from, so Detailed costs room in the database and no request. `TmdbTitleDetails`
and `TvdbTitleDetails` read them on every fetch into the title's `details`, and
`MetadataProviderDetailRows` decides what the title sync writes, so the two mappers change only by
the call that reaches them.

| What | Where it is kept | TMDB | TheTVDB |
|---|---|---|---|
| Releases | `metadataprovider_releases`, one row a release | `release_dates`: each country's releases with the date, the kind, the note, and the certification | A movie's `releases`: the country, the date, and the detail, with no kind |
| Trailers | `metadataprovider_trailers` | None | `trailers`: the name, the link, and the language |
| Awards | `metadataprovider_awards` | None | A movie's `awards`: the name, the category, the year, and whether it was won |
| Based on | `metadataprovider_inspirations` | None | A movie's `inspirations`: what the work is and its link |
| Links | `metadataprovider_links`, one row a title | `external_ids`: the Facebook, Instagram, and Twitter accounts | `remoteIds`: the official site and the Facebook, Instagram, Twitter, YouTube, Reddit, and TikTok pages |
| Other names | `media_title_names.country` and `name_kind`, beside its `language` | `alternative_titles`: the countries a name is used in and its type, such as `romanization` | Name translations and `aliases`: the language of each, typed `translation` or `alias` |
| People | `media_title_people`, with the roles `creator`, `showrunner`, `executive_producer`, and `host` | `created_by`, as Creator | `characters` of those four kinds |

- Each table hangs off the title's `metadataprovider_titles` row by `provider_title_id` with
  `ON DELETE CASCADE`, so a refused match, a purge, an expiry, and a removed connection take the
  rows with the provider row, and no purge names these tables. A list is keyed by the row and the
  item's place in the answer, without a rowid, so a title's items sit together.
- A fetch replaces the title's rows with the answer's, and a fetch on a Standard connection
  empties them, so a title shows no row its connection no longer keeps.
- A provider row that stays while its answer goes takes no cascade, so
  `MetadataProviderTitleRepository::saveMany()` deletes its rows itself, in the transaction that
  writes the row: when a failed fetch clears the row's answer, and when an answer moves the row to
  another record, whose own rows the sync writes after that transaction.
  `MetadataProviderDetailRows::forgetConnection()` deletes a connection's rows and its four roles'
  credits a bounded number of titles at a time, for the task that runs when Detailed is turned off.
- `ReleaseType` names TMDB's numbered kinds once: Premiere, Limited Theatrical, Theatrical, Digital,
  Physical, and TV. A release TheTVDB marks `global` keeps no country, and a country is the alpha-2
  code TMDB uses.
- An other name is kept once a title, as before. TMDB lists the same name once for each country it
  is used in, so a name keeps every country, joined by commas, and the first type TMDB names. The
  matcher reads the names from the answer, as before.
- A link, a trailer, and a work keep only an http or https address. A bare account name becomes
  the site's address for it, so TMDB's `GameOfThrones` on Facebook is
  `https://www.facebook.com/GameOfThrones`, while a YouTube handle keeps its `@`, because
  `https://www.youtube.com/@name` is the handle's page. TheTVDB names X `X (Twitter)` and YouTube
  `Youtube` among a title's `remoteIds`. A trailer without an address is left out.
- The four roles follow the credits: a title takes them only when it takes provider credits, which
  "Provider artwork and credits" decides, so a title Plex credits keeps none of them. A movie's
  record names its crew with its actors, and a series names its characters only in its long record,
  which a series asks only when it takes credits. TheTVDB lists a series' crew there after the actors,
  and rarely: one series in sixty measured on 2026-11-29, Glee, named its Creators and its Showrunner,
  while a movie such as a concert special names its Host and its Executive Producers.

Each of these is a column of the provider's Details group, which `MetadataProviderDetailFields`
declares once. A column is a list of items, one text a row, which `itemsSql()` reads through the
group's winning title row, so the cell joins them with ` | `, a filter keeps a title by one of them,
and the list of values a filter offers reads every title's. An other name or a person is one name,
which a filter compares whole. A release, a trailer, an award, and a work join several facts in one
item, such as `1999-10-15, US, Theatrical, R`, so a filter finds them by the words they contain. A
link is one address a title. A type's descriptor names in `detailFieldsNotGiven` the columns its
provider never fills, so TMDB's group leaves out the trailers, the awards, what a movie is based on,
the official site, the YouTube, Reddit, and TikTok pages, and the three roles TMDB does not name.

A filter on a Details column reads the items of every title row of the type once and keeps the set
of titles, as a genres filter does. A sample of 300 real TMDB titles and 260 real TheTVDB titles,
fetched on 2026-11-29, held about 15 releases a TMDB movie and 2 a TheTVDB movie, so the releases of
a large library take about 22 MB, and every Detailed row of this section together takes about 34 MB. On a copy of a large library filled with the sample's rows, a
filter on a common word answered its first page as fast as a genres filter, one on a value few
titles hold took about a second on its first page, and a sort by TMDB's releases took about a
second on each load of its first page.

The media table's search finds a title by these names too, as docs/FILTERS.md "The search" says.

## What a search match may give

A row whose `match_kind` is `search` gives the merge no title, original title, year, release date,
or external ID until a person confirms it. A wrong search match would otherwise reach a file name
through Rename Files and Rename Title Folders to Match Media Manager, and its date would reach
Bulk Rename's `{title.release_date}` field and the `<premiered>` element of an NFO file. Its other
fields merge as any source's do.

A database from before this rule holds the date a search match gave some titles. The update owes
each title that holds a date and that a search match holds a date for a merge, in
the owed work ledger as a `title-merge` row, and the next scan of any kind, Clear Connection Data, or Prune History
and Logs, which runs every day at 04:00, repays it with no request to a provider. The merge then
takes the guessed date off the title, and a title whose date an app, a media server, an NFO file,
or a confirmed match gives keeps that date. An NFO file Tabularr already wrote with such a date
keeps it until Tabularr writes the file again, which it does only once the match is confirmed, as
the next section says. The step also gives every title that has no `media_title_details` row an
empty one, which a new title gets with its title row, so a Release Date filter reads that table
alone and still finds a title whose date only a provider gives.

### No file is written from a search match

A search match fills what a person sees, the plot, the genres, the cast, the episode titles and air
dates, and the rest, but no file Tabularr writes takes anything from it until a person confirms it,
because a guess written into a file name, an NFO file, or an image beside the video reaches Plex,
Jellyfin, Emby, and Kodi and stays there after the guess is corrected. `SearchMatchHold` is the rule:
a title is held back when an enabled TMDB or TheTVDB connection holds a search match of it that no
person confirmed and nothing else identifies it, which means no other provider row (a confirmed match, an ID a source
gave, an ID converted from another scheme, or the ID in the folder name), no media manager or media
server row of an enabled connection, and no TMDB, TheTVDB, or IMDb ID of the title's own. A title
nothing matched at all is written as before, from its folder and its files.

Write NFO Files, Write Artwork Files, Rename from Template, Bulk Rename's Template mode, Rename Title
Folders from Template, and Rename Files to Episode Order ask `SearchMatchHolds` before they write,
and skip each file of a held title with the reason "The title's TMDB match must be confirmed first"
and the instruction to confirm it in Metadata Matches, in the Edit menu of the title's right-click
menu. The Bulk Rename dialog shows the same sentence on such a file in place of a new name.
Rename Files to Episode Order reads the hold through its plan, because `EpisodeRenamePlanner`
stops a held series with `SeriesRenameStop::matchNotConfirmed()`, and the Files on Disk panel of
an Episode Matching card reads the same plan, so on a held series the panel says under Not possible
that the provider's match must be confirmed before the files are renamed, and where, and offers no
rename the run would refuse. The match block of the Metadata Matches dialog offers Confirm on a
provider that matched the title by search, from the `searchMatchId` of
`ProviderMatchReview::states()`, and the button posts that ID to `/ui/title/{id}/provider-match`
exactly as Search Match's candidate of the same ID does, so `ProviderMatchReview::confirm()`
records the decision and queues the title's Get Latest, and nothing new decides a match. The
hold of that provider lifts at the click, because `SearchMatchHold` counts a confirmed choice in
`metadataprovider_title_choices` of the same provider ID as the person's match, so the panel, the
dialog, and every file writer agree at once, and a Get Latest that is queued, fails, or never runs
holds nothing back again. The search row stays a search row until that fetch writes it with the
`user` kind, so until then it identifies the title to no other provider, and a title another
provider still holds by an unconfirmed search match stays held by that provider. A confirmed
choice of another ID lifts nothing, and Clear Decision brings the hold back.
`SearchMatchHold::rowFeedsFilesSql()` lets a confirmed search row give a file its image the same
way. Reorder Files on a held series that no media manager manages says the same sentence as the
panel and keeps no answer, because its rename is the same run. Write
.plexmatch Files and Rename Temporary Episode Titles need a media server or a media manager, which
identifies the title, so they never meet a held title. A file writer that takes a provider's image
reads it through `TitleArtworkResolver::resolveFromProvidersForFiles()` or
`resolveSeasonFromProvidersForFiles()`, which skip a provider whose match is a search match even
for a title another provider identifies, while the pages show every provider's image.
`SearchMatchFileWritersTest` fails for a class that hands a title's data to a file without
classifying it, and for a call of the page's provider image methods outside the pages.

### The year, date, and IDs a person sees

A title whose only match is a search match has no year, no release date, and no IDs of its own, but
what a person sees still shows the provider's. `ShownTitleIdentity::titleYearSql()` reads the
title's own year, else the year of the winning row of each provider in the order the Year field has
in Metadata Priority: the field's own order, else the main order, each completed as the merge
completes an order that leaves a provider out, so TheTVDB comes before TMDB until a person puts TMDB
first. A provider the Year field does not use gives no year.

The year the providers give each title is stored in `media_title_provider_years`, one row for each
title they give one, and a statement reads it only for a title with no year of its own. Triggers that
`ProviderYears` builds keep the table in the transaction of every write that can change a year: a
provider's row that comes, goes, moves to another title, or gives another year, a provider's
connection that is turned on or off, deleted, or brought back, and a saved change of
`metadata.field_precedence` or `metadata.source_precedence`. So a saved change shows on the next page,
no writer has to know of the table, and a fetch that finds the year a row holds writes nothing. On a
library of more than 500,000 files whose titles only the providers date, the Release Year chart went
from 1,144 to 263 ms, because it also asks each title once rather than each file, and a sort of every
file by Year from 177 to 87 ms. `ProviderYearsTest` holds the table to the years worked out again after
every kind of write.

The media table's Year column with its filters,
sorts, and comparisons, the Posters view, the title page, the statistics, the New Subtitles page,
the tag editor, the watch history, and both searches read it. A search by a TMDB, TheTVDB, or IMDb
ID finds a title by its own ID or by its winning provider row's, through
`ShownTitleIdentity::idMatchSql()` and `providerTitleIdsSql()`. The TVDB ID and TMDB ID columns and
the detail panel show the ID a confirmed provider row stands on, else the title's own, else, through
`ShownTitleIdentity::idSql()`, the ID of the fetched provider row a search found that stands on an
ID of that kind, while their filters and sorts read the title's own. A year from a confirmed match,
an app, a media server, an NFO file, or the folder name is the title's own and wins over the
provider's.

`ShownTitleIdentity::titleDateSql()` reads the title's own release date, else the date of the
provider whose year the title shows: for a title with no year of its own, the provider whose year
it shows answers alone, and a title with a year of its own takes the date of the first provider
whose year is that year. So the date and the year a person sees never come from two providers, and
a title whose providers disagree, such as TheTVDB's 2017 and TMDB's 2018, shows the year of the one the
Year field puts first beside that provider's date. The date is worked out at the read. Its statement
reads the providers' order from the two settings itself, once. The Folder view's page runs one
statement for each folder it shows, so it reads the order once with `savedOrderSql()`, and
`inSavedOrder()` leaves only that order in the statement. A statement that counts or filters the files
keeps reading the settings itself, because that read is what drops a kept count when the order
changes. The media table's Release Date column with its filters, sorts, comparisons,
and styles, the Posters, Tree, and Folder views, and the title page with the detail panel's title
section read it.

The title's own columns hold none of this, so a rename, a `.plexmatch` file, an NFO file, a tag sync, a
send to an app, the History rows that tasks and the library list export read, a match, and the API still
read only the title's own year, date, and IDs. The provider's year and date are read only for a title
with none of its own, because COALESCE and IFNULL stop at the first value, so
a library whose apps date every title pays almost nothing for them. A Release Date rule keeps
SQLite filtering the titles' details before it joins the files, as a rule on a stored column does:
a positive rule tests the stored date as a column, asks a provider only for a title with no date,
and names the details row as required, and a filter's set reads `media_title_details` alone. On a
large library, a year's range took about 25 ms a request this way, against about
95 ms for the stored date alone and about 115 ms with the provider read beside it, and
`HotQueryPlansOnLiveStatisticsTest` holds the plan.

## What a provider is asked in

`metadata.provider_language` is the language a provider answers titles in, `en-US` by default.
`metadata.certification_country` is the country whose certification it reports, `US` by default.

A title's own choices, as
[METADATA_SOURCES.md "Choices for one title"](METADATA_SOURCES.md#choices-for-one-title) describes, come
before both. `MetadataProviderSyncContext::localeFor()` names a title's language and country, and the
title's requests, its stored row, and whether it is due all follow it. A search asks in the install's,
because a choice never changes which title the search finds. Each request of
`MetadataProviderTitles::titles()` and `MetadataProviderEpisodes::episodes()` carries its own
`MetadataProviderLocale`, so one call can ask one ID in two languages.

Where a provider holds nothing in the language, TheTVDB and TMDB answer a title's original name, TMDB numbers its
seasons and episodes in the language, as `Folge 3`, and TheTVDB gives an episode no name. Some of TheTVDB's
translations are English names that a volunteer entered, which nothing tells apart. Under a chosen language the merge
puts such an answer last, as
[METADATA_SOURCES.md "Choices for one title"](METADATA_SOURCES.md#choices-for-one-title) describes.

A row records what its answer was asked with. A failed fetch that keeps the last answer keeps its
record too.

| Column of `metadataprovider_titles` | Holds |
|---|---|
| `asked_language`, `asked_country` | The setting's values, not the provider's codes for them |
| `own_key` | 1 when the connection's own API key answered, 0 when the key the build carries did |
| `episodes_asked_language`, `episodes_own_key` | The same for the title's seasons and episodes, which are fetched and replaced whole |

The check that refuses a record as another work reads its name, so a record refused by its name in a
chosen language is read once more in the install's, and stands when it stands there. A stored name in
a chosen language is not judged again before the next fetch.

All are null on a row from before they were recorded, which is due. The step that added `collection`
clears `asked_language` on TMDB's movie rows, so a movie fetched before it is due once more. A key
entered later changes no row until the title's next fetch.

`LanguageUtils::nameFromProviderCode()` turns the original-language code into the name the other
sources use, and reads TMDB's `cn` as Cantonese, `sh` as Serbo-Croatian, and `xx` as no language.
TheTVDB names languages in ISO 639-2, `eng` and `tgl`, with `zhtw` for Traditional Chinese, `pt`
for Brazilian Portuguese, and `yue` for Cantonese, and countries in lowercase alpha-3, which
`TvdbCountries` turns into the alpha-2 codes the other sources use. Its table holds every alpha-3
code ICU lists for one country, and `xkx` for Kosovo, which TheTVDB uses and ICU does not, because
ISO leaves Kosovo's code to its users. A code for a group, such as `sun` for the Soviet Union, names
no single country and reads as none.

The runtime of a series is the usual length of its regular episodes, which `UsualEpisodeLength`
gives: the median of their lengths, and of an even count the longer of the two in the middle, because
a series with as many episodes of 12 minutes as of 24 has none of 18. `MatchEvidenceRepository`
judges the files on disk by the same class. One episode never stands for the others, so the runtime
of `last_episode_to_air`, which is often a finale of double length, is read nowhere.

Where the title's episodes are stored, `MetadataProviderEpisodeRepository` writes their usual length
to the title's `duration` with them, and `MetadataProviderTitleRepository::saveMany()` keeps it when
the record is fetched again. The provider's own figure stands only for a title with no episode of a
known length: TheTVDB's average runtime, or TMDB's `episode_run_time`, which many series answer as an
empty list, and such a series has none. A TMDB candidate of a search has no stored episodes, so
its record is asked for with `season/1` appended, in the one request it took before, and
`TmdbTitleMapper` takes the usual length of that season. A search by ID asks the same. A
runtime no source gives is unknown, and the matcher counts it neither for nor against a candidate.
Schema step 376 works the runtime out again for every series an earlier version stored.
