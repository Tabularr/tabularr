---
covers:
  - src/Config/Model/MediaKind.php
  - src/Config/Model/MediaKindGrain.php
  - src/Library/Scanner/MediaKindEntryParser.php
  - src/Library/Scanner/MediaKindEntryParsers.php
  - src/Library/Scanner/SeriesEntryParser.php
  - src/Web/Presenters/MediaKindIcons.php
  - tests/PHPStan/Rules/MediaKindMustNotBeSpelledRule.php
---

# Media Kinds

The app knows three kinds of media: movies, series, and music. `App\Config\Model\MediaKind`
names them. It owns every spelling of a kind and every per-kind rule that is data, and code
outside it decides by comparing a case rather than a string. `MediaKindMustNotBeSpelledRule`
enforces that. A fourth kind is a new case plus the steps under "Adding a kind", because a
kind brings its own file name parsing, identity grain, and remote library mappings. The goal
is one vocabulary and one place per rule, not a kind that needs no code.

A series is `series` everywhere the app stores or shows a title's kind, because that is the
word a person meets in the library type, the detail badge, and Sonarr. `show` is Plex's word,
and only `mediaserver_libraries.library_type` keeps it, since that table mirrors each server's
own library list. `album` on a title and `music` on a library are two facts rather than two
spellings, because a music library holds albums.

## The enum

`MediaKind` is a Foundation enum beside `LibraryKind`, so every layer may name it. It imports
nothing from `App\` outside its own namespace. Its backing value is the library path's
`media_type`, the spelling config.json stores. A path with no kind has no case: it is `null` in
code and `UNKNOWN_PATH_TYPE`, `unknown`, in config.json. A person reads it as
`UNKNOWN_PATH_LABEL`, Other, the name Plex gives the same library type as Other Videos, and the
stored value stays `unknown` so no settings file changes with the name. A new path in the path
dialog starts with no type at all, and `LibraryController::upsertPath()` refuses its save until
one is chosen, so no folder becomes Other by mistake.

| Method | What it spells or decides | Movie | Series | Music |
|---|---|---|---|---|
| `value`, `fromPathType()` | `library_paths.media_type`, and `media_type` in the copy of the libraries and the connections | `movie` | `series` | `music` |
| `titleKind()`, `fromTitleKind()` | `media_titles.kind`, `mediaserver_titles.library_type`, and the global search's title type | `movie` | `series` | `album` |
| `entrySearchType()`, `fromEntrySearchType()` | The global search's type for one entry | none | `episode` | `track` |
| `grain()` | The levels a file's identity is measured at, a `MediaKindGrain` | `Title` | `VolumeAndEntry` | `VolumeAndEntry` |
| `partTokens()` | The words a split file's part index follows, which Plex stacks by | `part`, `pt`, `cd`, `dvd`, `disc`, `disk` | the same six | none, as Plex stacks no song |
| `label()`, `pluralNoun()` | The kind's name, as a library type and in a sentence | Movie, movies | Series, series | Music, music |
| `titleLabel()`, `titlePluralLabel()` | The name of one title and of many | Movie, Movies | Series, Series | Album, Albums |
| `groupTerm()`, `memberTerm()` | The words for a volume and for an entry | none | Season, Episode | Disc, Track |
| `companyTerm()` | The company that releases a title | Studio | Network | Label |
| `memberListLabel()` | The media panel's tab for a title's entries | none | Episodes | Tracklist |

Each `from*()` method answers null for null and for any value no case spells, so every
spelling a case produces must be its own. `MediaKindTest` pins every spelling and every inverse.

Some words look like kinds and are not:

| Word | Where | Why it stays |
|---|---|---|
| `show`, `tvshows`, `artist`, `movies` | `mediaserver_libraries.library_type`, Plex and Jellyfin payloads | Each media server's own library vocabulary. Its adapter maps it to a case. |
| `movie`, `episode`, `other` | The media table's row type in `MediaQueryState` | A row type, where an album track is an `episode` row. Music has no row type of its own. |
| `episode`, `movie`, `album` | `MonitorTarget` and its schema CHECK | What each media manager product monitors, decided by connection type. |
| `artist`, `person`, `file` | `GeneralSearchTypeCatalog::ARTIST`, `PERSON`, and `FILE` | Search types that are not kinds. |
| `episode`, `track`, `medium` | Filename template tokens | Token names, which `FilenameTemplateTokenTable` owns. |

## Where a per-kind rule lives

| Rule | Home |
|---|---|
| A rule that is data, such as a spelling, a word, or a pattern | A method on `MediaKind`. |
| A rule that is code: the volume and entry numbers a file name carries | `MediaKindEntryParser` in `App\Library\Scanner`, one implementation per kind that reads names, chosen by `MediaKindEntryParsers`. |
| The glyphs for a library, a title, and an entry | `MediaKindIcons` in `App\Web\Presenters`, beside the rest of the icons. |
| A remote's word for a kind | The adapter that speaks the remote. |
| A media manager's kind | Its descriptor's `libraryKind`, as [CONNECTIONS.md](CONNECTIONS.md) describes. |
| A consumer's own heuristic about one kind | The consumer, comparing a case. |

`SeriesEntryParser` is the only `MediaKindEntryParser`. It wraps `EpisodeParser` with the
library path's notations and the season folder. A movie has no entries, and a music file reads
none from its name, because a name carries no album and cannot tell two albums' track 1 apart in
one folder. `MusicTagIdentityRefiner` links a music file from its tags instead, weighing the
number its name starts with across the album, and an untagged music file stays on its own item.
[MEDIA_IDENTITY.md](MEDIA_IDENTITY.md) has the identity chain.

## How code decides by kind

| Decision | Form | What a new case does |
|---|---|---|
| Every kind must answer it | A `match` on `MediaKind` with no `default` arm | PHPStan reports `match.unhandled` until the arm is written. |
| Only one kind has it | A comparison with a case, such as `$kind === MediaKind::Music` | Takes the other side. |
| SQL compares a kind column | A bound parameter from the enum, such as `MediaKind::Music->titleKind()` | Nothing, until a query binds the new spelling. |
| SQL kept as a constant | A placeholder `collapse()` fills from the enum, as in `CalculatedFieldCatalog` | Nothing, until a placeholder names it. |
| A list in display order | The cases named in order, as in `GeneralSearchTypeCatalog::options()` | Missing, until it is placed. |
| A list in enum order | `MediaKind::cases()`, as in the library settings views | Appears. |

No `match` on `MediaKind` falls back to a `default` arm. That is what makes a missing answer a
PHPStan error rather than a silent branch, and a new `match` keeps it.

## The kind-spelling rule

`MediaKindMustNotBeSpelledRule`, identifier `mediaKind.spelled`, reports a spelling in a file
under `src/` where it decides something:

- one side of `===`, `!==`, `==`, or `!=`,
- a `match` arm condition,
- an element of the literal haystack of `in_array()`,
- a quoted value in an SQL string after `kind =`, `kind IN (`, `library_type =`,
  `library_type IN (` or `media_type =`.

A spelling is a case's value or what a public instance method of `MediaKind` with no
parameters returns as a `string` or `?string`. A method a new kind adds is therefore covered
with no edit to the rule. The words `label()` and its siblings return count too, and produce no
hit today.

| Exempt | Why |
|---|---|
| `MediaKind` and `MediaKindGrain` | The authority. |
| Each namespace under `App\Connections` other than `App\Connections\Registry` | An adapter maps its remote's words to a case. |
| `App\Core\Database\Migration\Steps` and `App\Core\Database\Schema` | They describe the stored values. |

No file is allowlisted. A method where a spelling is another word is a `NOT_A_KIND` entry on
the rule, keyed `Class::method` with the spellings it skips and one sentence of reason. A real
kind decision elsewhere in the same file still fails. The rule's test fails an entry whose
method no longer holds its spelling, and a new entry is added only with the user's agreement.

| `NOT_A_KIND` entry | Skips | Why |
|---|---|---|
| `FilenameTemplateEngine::skipReason` | `episode` | The filename template's episode token. |
| `MediaColumnReferenceCatalog::defaultDisplayWidth` | `album` | The media table's album column. |
| `MediaTableWhereBuilder::buildWhere` | `movie`, `episode` | The media table's row type. |

The rule does not see a spelling held as data: an array key or value, a constant, or an enum
backing value. It does not see a spelling inside a longer string, or JavaScript, which decides
no kind today. PHPStan's result cache checks a file again only when the file or a dependency
changes, so a plain run reports a spelling a method adds in an unchanged file only after
`vendor/bin/phpstan clear-result-cache`. The gate drops its cache when a file the rules import
differs.

## Adding a kind

Steps 1 to 3 are the kind. Steps 4 to 9 are the decisions outside the enum that a new kind still
needs, each with the reason it stays a step. A throwaway `Audiobook` case on 2026-10-16 failed
PHPStan at nine `match` expressions in five files, and PHPUnit with four failures and thirty
errors. The steps name every one but the rule's own fixture, which spells `audiobook` too.

1. Add the case to `MediaKind`, backed by the `media_type` config.json will store, and answer
   every `match` in the enum. Give each spelling a value no other case and no word in the table
   above uses, because each `from*()` method returns the first case that spells a value.
2. Extend `MediaKindTest`, which pins every spelling and inverse. Its test of each title's words
   fails until the new case is listed there.
3. Decide its identity: `grain()` and, for `VolumeAndEntry`, where its entries come from. A
   kind whose names carry them gets a `MediaKindEntryParser` and an arm in
   `MediaKindEntryParsers`. A kind whose tags carry them gets a refiner as music has. Identity
   is the kind's own design, and MEDIA_IDENTITY.md changes with it.
4. Answer each `match` PHPStan reports: the three glyphs in `MediaKindIcons`, the rename scope's
   token categories in `FilenameTemplateTokenTable::scopeCategories()`, the headline and the
   two meta lines in `GeneralSearchResultPresenter`, and the Plex section type of a label push
   in `PlexRemoteTagGateway`. Each is a decision only a person can make. Until the glyphs exist,
   every page that lists the library type options throws `UnhandledMatchError`.
5. Place it in the lists kept in display order. `GeneralSearchTypeCatalog::options()` orders the
   search types so Artists stays beside the music types, and
   `GeneralSearchTypeCatalogTest::testEveryKindIsOffered` fails until it is there.
   `FilenameTemplateTokenTable::builderScopes()` orders the rename scopes, and `requiredKeys()`
   fails for a kind with no scope.
6. Review each comparison with a single case, which the new kind passes on the other side of.
   `grep -rn "MediaKind::" src` lists them. Each is a consumer's heuristic about one kind, such
   as `TrashPathProvider`'s folder name for a music title,
   `ServarrFolderRenameProcessor`'s movie and series scope, the detail panel's artwork and
   counts, or the music-only artist search.
7. Map each remote's word for the kind in its adapter, where the remote has one: the Plex
   section and item types and the Jellyfin collection and item types. Decide whether the kind
   joins `MediaServerSyncPipeline::TARGETABLE_KINDS` and how `MusicSectionMode` treats it. A
   remote's vocabulary is per adapter by nature.
8. Give a media manager that serves the kind its `libraryKind`, by the steps in
   [CONNECTIONS.md](CONNECTIONS.md). A monitor target it needs is a `MonitorTarget` case and a
   schema change through `SchemaMigrator`.
9. Decide the media table's words for it. `CalculatedFieldCatalog`'s Parse State reads `Track`
   for a music entry and `Episode` for any other, and the media table's row type calls any
   entry an `episode` row.

A new kind needs no migration of the rows that exist, since none of them spells it. A stored
`ui.top_search_types` lists the types its user chose, so the new kind's search types start
unchecked for that user.
