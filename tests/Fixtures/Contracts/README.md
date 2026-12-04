# Contract fixtures — recorded responses from the external integrations

Committed recordings of what Sonarr, Radarr, Lidarr, Plex, Jellyfin, Emby, TMDB and TheTVDB
answer.
`tests/Integration/Contracts/` replays them through the real client, parsing and mapping
code. Nothing here reaches a network at test time.

## Why these exist

Every integration incident this project has had was a shape problem, and a hand-written
payload showed none of them, because such a payload says whatever its author believed. One
was a query parameter the server binds under a different name and otherwise ignores. One was
a `Fields=` list a request asks for and the response does not carry. One was a listing route
that pages differently than assumed. The shapes are therefore recorded off live servers,
redacted, trimmed and committed.

Two things then become failures instead of silence: a parser change that drops a field the
recording carries, and shape drift when the recorder is re-run against an upgraded product.

## Recording

The recorder is invoked by hand, by someone who has those servers reachable. It is never
part of a test run.

```bash
php tools/record-integration-fixtures.php
```

`--product=plex` narrows the run and repeats, and `--dry-run` records and reports without
writing. `--case=title-movie-details` narrows it further to the named cases and repeats, so a new
case costs the requests it makes and the other recordings keep their files, which such a run
never prunes. Credentials and base URLs come from `ConnectionRegistry`, and the tool reads no
config file or environment variable of its own. It exits non-zero when any case was refused
or made no request, because a missing recording is a hole in the suite.

Re-run it after upgrading a product. Shape drift then appears as a fixture diff in
`git status`, which is why these are committed. The recorder deletes any file in a product's
directory that the run did not write, so a case dropped from the manifest does not linger.

### How it records

Recording runs through `Tests\Support\Contracts\RecordingHttpClient`, which wraps the
container's own transport and is handed to the real client classes. A fixture holds the
request `ServarrItemClient`, `PlexApiClient` or `JellyfinFamilyApiClient` made and the body
the server answered. The recorder never composes a URL of its own, so it cannot record one
that has drifted from what production builds, and it needs no knowledge of pagination,
batching or retries. Ask `getItemsByIds()` for an album on Emby and both requests it makes
are captured.

Listing pages are asked for at the production page size, so the recorded URL is the one a
replayed sync service builds. The sampler cuts the item list afterwards, and `trimmed` keeps
the real count.

Nothing is written until every product has been recorded. The name-substitution map is built
as payloads arrive, and a title first seen in the last product has to be replaced in the
first product's files too.

## What is in a file

| field                | meaning                                                              |
|----------------------|----------------------------------------------------------------------|
| `product_version`    | what the server reported during the run — makes a diff legible       |
| `recorded_at`        | when                                                                  |
| `why`                | one line on what this case pins                                       |
| `trimmed`            | JSON pointer → the list's length before sampling                      |
| `request`            | the URL **the real client built**, host canonicalized                 |
| `request.query`      | the parsed query; a repeated parameter is kept as a list              |
| `response.status`    | the HTTP status; a non-200 must be declared in the case name          |
| `response.truncated` | whether the body is a salvaged prefix — see below                     |
| `response.headers`   | an allowlist (`date`, `content-type`); `date` is a real contract      |
| `response.body`      | the redacted, anonymized, sampled payload                             |

The request is the replay lookup key, so a client that changes how it assembles a URL gets
no answer and the test says which URL it asked for. That is what makes the \*arr exclusion
parameter, Jellyfin's `Fields=` list and Plex's pagination window assertable against a
recording rather than against a second copy of the production string.

`trimmed` and `truncated` are a pair. A trimmed list reports how long it really was, which
keeps a pagination assertion about the server's arithmetic. A truncated body is a different
thing. The recorder abandons the `GET /movie` transfer partway, 165.9 MB on a production
Radarr, and salvages the complete leading records, so the true length is unknown. No root
count is written, because a number nobody can know is worse than none.

A case name ending `-404` declares the status it recorded. `radarr/import-list-exclusions-404`
exists because Radarr answers 404 on the route Sonarr and Lidarr both serve, and that is
evidence rather than a comment.

## The manifest

`ContractFixtureLibrary::EXPECTED_CASES` lists every case each product is expected to hold.
The recorder names its cases from it and refuses one that is not declared. The inventory
test checks both directions: every expected case is on disk, and every file on disk is
expected. A case that has to go is removed there, which is a diff somebody reads.

Two cases that resolve to one URL produce one file, and the second one's rationale is folded
into that file's `why` rather than dropped. Lidarr's track files are the same endpoint
whether `ServarrFilesClient` or `LidarrTrackFileClient` asks for them.

## Redaction and anonymization

The rules below apply to the recordings of the user's own servers. `themoviedb/` and
`thetvdb/` hold answers of two public services about well-known titles, never the user's library. Their plots are
scrambled and their links are invented. The titles, translated names, cast names and picture
paths are the services' public facts and stay as recorded.

Every recording of a user's server is scrubbed before it is written, and refused if a credential, a real host,
a real media root or a real name survives. Shape is preserved throughout: same keys, same
nesting, same list lengths, same types, same string lengths. A fixture that lost a field
would still parse and would prove nothing.

- API keys and tokens become `[redacted]`.
- Real hosts become `http://<product>.fixture`.
- Media roots become `/fixtures/media/…`, and the structure below the root is kept verbatim.
- Jellyfin and Emby user ids become distinct canonical fakes, with the administrator's a
  known constant, because those ids appear in the request URLs that are the replay key.
- Titles, sort names, artist and album names, overviews, folder and file names below the
  media root, release groups, and the people on a Plex item become same-length pseudonyms of
  the same character classes.
- External ids, meaning `tvdbId`, `tmdbId`, `imdbId`, the MusicBrainz GUIDs, `ProviderIds`
  and Plex's `Guid[]`, become digits for digits and hex for hex, at the same length and with
  the provider marker intact.
- A picture's hash and its blur preview, which is a tiny copy of the picture, and a Plex
  person's `tagKey` are ids too.
- Outbound links, meaning an artwork `remoteUrl`, a trailer and `links[].url`, keep their
  shape with the host replaced by `link.fixture` and the path redrawn.

The last three are `FixtureNameAnonymizer`, which exists because a committed recording would
otherwise carry a real library into the git history for good. Each is one substitution map
applied consistently to bodies, object keys and request URLs. A value that is a replay key,
such as `NameStartsWith=…` or `term=tvdb:…`, therefore changes identically in both.
Pseudonyms are deterministic, so an unchanged server still produces an unchanged file.

External ids are anonymized too. A `tvdbId` is a stable handle on one series that anyone can
paste into a URL to read the title off the page, so scrambled titles beside committed ids
are an index into the thing being hidden. They are anonymized in kind instead. `tt0983213`
stays an IMDb-shaped id, a MusicBrainz GUID stays a GUID, and one id gets the same
replacement in every spelling: the bare field, the `{tvdb-…}` folder token, the `tmdb://`
URI and the `?term=tvdb:…` lookup parameter.

An outbound link is replaced rather than substituted. Its path spells the title however the
destination site spells it, as `<site>/albums/<Artist-name>/<Album-title>`, and no map built
from the payload's own strings matches that. A relative url under the same key is the
product's own artwork route and is kept as recorded.

An id is anonymized wherever it is spelled, not only where it is named. Emby's
`PresentationUniqueKey` is `p-tmdb-Movie-<tmdbId>-<hash>`. It reads like an opaque server
handle, and its middle field is the item's real provider id, the same number the
`ProviderIds` entry two lines away has already had replaced. Both parts go through the id map
and the same pseudonym comes out, while `p`, the provider name and the item type stay Emby's
words. A Plex `guid` is the mirror case: `plex://movie/<hash>` is a route and then an id, so
every segment before the last one survives.

Three runs survive, because the parser assertions are about them: years such as `(2016)`,
release-format tokens in a filename such as `[Bluray-1080p][DTS 5.1][x265]`, and file
extensions. The trailing `-GROUP` is not format and does not survive. A `{tvdb-…}` token
keeps its frame and loses its number. Date fields are never touched.

The year rule holds in prose even when the mint is not the thing applying it. A title or a
folder name is not an id field, so the id map used on one has the year-shaped entries
removed. Without that, a value nothing minted meets the raw map and has its release year
rewritten as some unrelated title's tmdbId. Three album folders in the corpus are `_ (2019)`,
which carries no letter, so no segment eligibility ever reached them. An id field still takes
the full map, because `"tvdbId": 2019` is an id whatever it looks like.

### The triage

Every string-valued key in the corpus is classified in `ContractFixtureLibrary`, as a name,
a path, an id, a URL, a name by virtue of its parent, or the product's own vocabulary.
`ContractFixtureInventoryTest` fails on any key in none of those lists, naming the key and
one sample value. The corpus holds 253 such keys, and every leak found by hand was a key
nobody had thought about: `movieTitle`, a Plex `Role`'s `tag`, Jellyfin's `UserData.Key`,
`links[].name`, an image's `alt`, `parentSlug` and a `oneLiner` review. Reading them by hand
works once, which is why the list exists.

The minted pseudonyms are committed to `pseudonyms.json`, the replacements only and never an
original, so the inventory test can assert that every name and every id in every recording is
one of them. A file hand-edited back toward something real fails there.

## Editing one by hand

Re-record it instead. A hand-edited fixture says whatever its editor believed, which is the
failure mode the whole arrangement exists to avoid.
