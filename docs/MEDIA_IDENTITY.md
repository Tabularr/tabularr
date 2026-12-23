---
covers:
  - src/Library/Identity
  - src/Library/Files/DeleteReason.php
  - src/Library/Files/MediaFileLifecycleRepository.php
  - src/Library/Services/LiveFileRegistrar.php
  - src/Library/Cleanup/RegenerableFileDataCleaner.php
  - src/Library/Cleanup/LibraryDataPurger.php
  - src/Library/History
---

# Media Identity Model

This document is the reference for the identity chain, for anyone changing how files
resolve to a title, a volume, or an entry. The chain maps files to their logical media
entity:

```
media_files.media_item_id → media_items.id
  ├── media_items.media_title_id → media_titles.id
  └── media_entry_items.media_entry_id → media_entries.id
       └── media_entries.media_volume_id → media_volumes.id → media_titles.id
```

`media_volumes` is the grouping level,
`media_entries` is the leaf level, and `media_entry_items` is the ordered
many-to-many relationship between entries and file identities. A film's line has
no junction rows, an ordinary episode or track line has one position-1 row, and a
combined file may have several ordered rows. `media_items.part_number` separates
multipart identities without imposing a false unique constraint across a title.

Display and sort use position 1. Filters and source metadata matching use
`EXISTS` over all junction rows so a non-primary entry still matches without
duplicating the file row.

## The item kind

A `media_items` row is a line of versions of one physical file, and `media_items.kind` says what
that file is. `App\Library\Identity\MediaItemKind` holds the vocabulary, and the column's CHECK
lists it. The word also names a column on `media_titles`, holding movie, series, or album, and the
two vocabularies are unrelated.

| Value | Created by | Holds |
|---|---|---|
| `media` | `lineOf()`, for a `FilePlace` of a film, of episodes or tracks, or of a file nothing identified | The versions of one video or audio file: a film's file of a part number, an episode's or a track's on its exact ordered entry set, or a file that nothing identified, which links nothing until tags, a media server, or Sonarr place it. Two copies of an episode or a film are two such lines. |
| `companion` | `lineOf()`, for a `FilePlace` beside a video or of a side file | The versions of one side file, a subtitle, an NFO file, a poster, or a cue sheet. See [A side file has a line of its own](#a-side-file-has-a-line-of-its-own). |
| `extra` | `lineOf()`, for a `FilePlace` of an extra | The versions of one video of an extra of a film, a trailer or a featurette, which names the extra's row in `media_title_extras` and carries its key in `extra_key`. Two copies of an extra are two such lines. |

What a line holds is read from its links and its extra, never from its kind: a `media` line that
links entries is an episode's or a track's, one that links none is a film's in a movie title and a
video nothing identified elsewhere. `replaceItemEntryLinks()` changes a line's links and never its
kind, because the kind says what the file is, which a relink does not change.

### A side file has a line of its own

Each side file has a line of its own, of the kind `companion`, because a line holds the versions of
one file, so a video's History lists that video's versions alone and its subtitle and NFO file among
the other files of what the video holds. A side file's line names the line of its video in
`video_item_id` where its name belongs to one video: the video of its folder, or of the folder
above a `Subs` folder, whose name without its extension starts the side file's name, the longest
such name. The triggers of `CurrentSchema::sideFileLineTriggers()` then keep the side file's line
holding what its video's line holds, the same links at the same positions, the same part, and the
same extra and key, whichever writer changes the video's line, and a video's live file that moves
to another line and leaves no live file behind takes its side files' lines along.

A side file whose name belongs to no one video, as `Show - S01E02.en.srt` beside a 720p and a 1080p
copy of the episode, names no video and links the episodes, the track, or the film extra its name
gives where they exist, with the part its folder's stack gives, and otherwise links nothing below
the title. Nothing puts it on one copy's line by a guess, and nothing it finds is created. A reader
that asks whether an episode has a file on disk counts a line that holds its entries for itself,
`MediaItemKind::holdsItsEntriesSql()`, so a lone subtitle never makes an episode read as on disk.
The Episode Matching card's counts of the episodes on disk are the one exception: they count a line
of any kind that holds the episode, as before side files had lines of their own, because the card
keeps its law, which METADATA_PROVIDERS.md "The rules of an Episode Matching card" holds.

A side file of a video that no episode holds yet, as the subtitle of a video named by its air date,
names that video too, so it follows the video onto its episode when Sonarr's read, a media server, or
a person places the video there later. A side file a task adds, as the subtitle Extract Subtitles
writes or the one Join Video Parts writes, names the video the task read, through
`lineForAddedSideFile()`, and a side file that replaced one at its path continues that file's line.

A check of a subtitle and its row of the New Subtitles page stay on the line of the video the
subtitle goes with, which is `COALESCE(video_item_id, id)` of the subtitle's line, as they did when
the subtitle rode the video's line, so a person's check follows the subtitle as before. A subtitle
that names no video keeps them on its own line. `CompanionItemReclaimer` gives a side file an earlier
scan found before its video the video's line once the video is there, through
`MediaItemIdentityResolver::placeSideFile()`.

The schema step V358 gives each side file a line of its own: it rebuilds `media_items` with the
column `video_item_id`, every ID and the table's high-water mark kept, makes every `title`, `entry`,
and `dedicated` item a `media` line, runs `FileLineageSplit` again over every item with the side
files apart, and makes a line that holds side files alone a `companion` line. The version before
kept a side file of a video that no episode held, as the subtitle of a video named by its air date,
on its title's item, apart from its video's, so the step then gives each side file's line that names
no video and links nothing the video of its series or movie title, in its folder or the folder above
a `Subs` folder, whose name starts its own, the longest such name, as a scan names a side file's
video, and no video where two copies' names are as long. A track's cover beside its music file stays
with the album, as a scan leaves it.

The schema step V359 gives each video or audio file a task added beside its source a line of its
own: it runs `FileLineageSplit` over every item with the side files apart, and the first file of an
item, the task's source, keeps the item's ID, so a person's check, a New Subtitles row, and the side
files of the source stay where they were, and the copy takes a new line linked to the same
identities. It then gives each side file that names no video, whatever it links, the video of its
folder whose name starts its own, as a scan names it, comparing the names without case on a folder
that ignores the case of letters, which `FolderCase::ignoresCase()` reads from the disk as a scan
does, the longest such name, and no video where two names are as long. V358 compared the letters
exactly, so a subtitle named `show - s01e03.en.srt` beside `Show - S01E03.mkv`, which rode the
episode's item before, kept a line of its own on the episode and named no video, and it now names
that video. Last it links each whole-album file to every track its cue sheet lists, as [A whole album
in one file](#a-whole-album-in-one-file) says, adding the missing tracks after the links the file
already has and deleting no link. The split reads about 5,000 file rows at a time and lists the
rest of its work in temporary tables, which SQLite keeps out of PHP's memory, so the step's memory
stays the size of a batch on a library of any size.

### Film extras

A video whose path `FilmFileRoleParser` reads as an extra takes an item of kind `extra`, so a
trailer never counts as a version of the film and its history never runs into the film's. The parser reads
Plex's suffixes, `-trailer` and its seven siblings, and Plex's eight extras folders plus
`Extras`. Two versions of the film, its parts, and a `BDMV` or `VIDEO_TS` tree keep the title
item.

An extra is a row of `media_title_extras`, found by its title and its key, the extra's path below
the title path, lowercased and without its extension, which a unique index holds. That row is the
extra's identity, and each physical file of the extra has a line of versions of its own, an item of
kind `extra` that names the row in `media_title_extra_id` and carries the extra's key in
`extra_key`, so two copies of one trailer, `Teaser.mkv` and `Teaser.mp4`, are two lines of the one
extra. `MediaIdentityRepository::lineOf()` gives a new video of the extra the first line that
holds no live media file, so a trailer deleted and downloaded again, in any container, continues the
line it had, which is the rule that a returning file reconnects, and gives a second live copy a new
line. The index `idx_media_items_extra_key` on a line's title and key is not unique, and it finds the
lines a side file's key equals or extends. Every line of an extra carries the extra's key, which every
writer of the key keeps, so a reader that compares keys compares extras.

A side file goes with an extra when its key equals the extra's key or extends it at a dot, so
`Trailers/Teaser.srt` and `Trailers/Teaser.en.srt` go with `Trailers/Teaser.mkv`. Where its name
starts with one video's name its line names that video, and otherwise it names the extra alone. The
lookup is find-only, as an episode's side file's is. A scan walks a slice's videos before its side
files, so a side file finds its extra in the same walk, and `CompanionItemReclaimer` places one an
earlier scan indexed once the extra's own scan has run. An
extra renamed or moved inside its title keeps its line, whether a task renamed it or the scan found
it renamed on disk, while its new path still reads as an extra. `lineOf()` then points the line at
the extra of the video's new path, through `followExtraKey()`, so the renamed video's side files
find it and a new file at the old path is another extra:

- Where the title holds an extra of the new key, the line joins it, because its video is a copy of
  that extra now, and the extra it left keeps its key.
- Where another line of its extra still holds a live video, that copy keeps the extra, and the line
  takes a new extra of the new key.
- Otherwise the extra goes with its one video and takes the new key, with every line of it, so a
  renamed trailer keeps its identity.

A sidecar never moves the key.

Re-read Names moves extras that sit on a film's line onto lines of their own, through
`FilmExtraItemMover`, and an upgrade from a schema before V154 leaves that owed to every movie
library. It joins the rows of one key into physical files by their path and by the rename and
conversion chain in `media_file_events`, gives each video file a line of the extra, the line a scan
already gave a row of the same file where there is one, gives each side file of the extra a line
that names its video or the extra, and moves nothing off any line but a film's.

The schema step V356 makes each extra item an extra of its own key and splits every extra item that
held two physical files, as V355 split every other item, the line of the newest live video keeping
the item's ID. A merge gives the kept title the extra of the same key and a new line of it, and Split
Apart takes back an extra the merge made that no line names any more. Purge Scanned Data deletes an
extra with the last line it deletes.

### Split files

A file's part number follows Plex's stacking rule, which the lab measured for films and for
episodes. A file is a part only when another video in its folder has the same name except for
the part index, so a name alone never states one. A lone `Harry Potter and the Deathly Hallows
Part 2 (2011).mkv` is part 1, and so is `Townhall (1988) - S07E22 - The Garage Deposit Part
2.mkv`, because its sibling `S07E21 - The Garage Deposit Part 1.mkv` differs by the episode
too.

- The index follows `part`, `pt`, `cd`, `dvd`, `disc`, or `disk` in any case, with nothing or
  spaces between. A dot, a hyphen, or an underscore there stops it, so `Pt.2` beside `Pt.1` is
  two versions of one episode, as Plex shows them.
- The index is one digit from 1 to 9, with one leading `0` allowed, or a letter from `a` to
  `h`. The marker may sit anywhere in the name. Plex documents it at the end and stacks it
  mid-name too.
- The sibling's name must match in case and extension.
- A song is never a part. Plex stacks no song, so `11 - A Dozen Roses, Part 2.mp3` is the
  track it names.

`FilmPartStacks` reads a film's part from the folder's live films, and `EntryPartStacks` reads
an episode's from the folder's live episode videos. A side file names the line of the video whose
stem it extends, and so takes its part.

A part therefore belongs to a folder, and one file's arrival can change another's. A `cd2`
scanned alone is part 1. When its `cd1` arrives, the `cd2` item is renumbered to part 2 in
place, keeping its ID and every row, and `cd1` takes a new part-1 item. Where the title already
has an item for the part, every row of the wrong item moves onto it together, and the emptied
item stays. An item that a version shares with a part is left as it is, because renumbering it
would carry the version along. Re-read Names renumbers a movie library's parts through
`FilmPartRenumberer`, and an upgrade from a schema before V154 leaves that owed too. An
episode's part is read only when one of its folder's videos arrives, and a rename that names files
a person chose for one episode as its parts makes each file's item that part at once, through
`RenumberedItems::asPart()`.

Join Video Parts joins a stack into one file, and no identity row is created, renumbered, or
deleted. The joined file is the replacement of part 1, so it keeps part 1's item, and its name
holds no part index, so a scan resolves it to part 1 too. The later parts are declared
`OutputKind::TrashJoined`, which ends their file rows as `joined`, and their items stay with no
live file. A part that comes back reconnects to its item. `JoinableStackReader` joins only parts
that the folder and the library agree on, of the same entries, so two titles whose names differ by
the part index are never joined. It leaves a set whole when another video could be one more part.

A file an earlier item of a run consumed is gone when the run reaches it. It keeps the row it
had, through `LiveFileRegistrar::lastKnown()`, and no live row is registered for it.

The canonical shape (the many side is `media_entry_items`):

```
media_titles -> media_volumes -> media_entries
                                      ^
                                      |
                              media_entry_items
                                      |
                                      v
                                media_items -> media_files
```

## Entries and the primary entry

`media_entries.media_title_id` is denormalized, under the invariant
`entry.media_title_id == volume.media_title_id`, so file-centric queries keep a flat join
to titles.

`getPrimaryMediaEntryId()` returns the position-1 entry of an item and is a presentation
convenience, the label and sort key for the common single-entry case. It is not the
complete identity of an item. A combined file's item owns several entries, so a membership
test uses the full `media_entry_items` set through an `EXISTS` over all rows rather than
the primary alone.

### A file of several episodes

A file's name gives its episodes in each of the six multi-episode styles Sonarr writes, which the
default range pattern of `LibraryOptionsFactory` reads: Extend `S01E04-05-06`, Duplicate
`S01E04 - S01E05` or `S01E04.S01E05`, Repeat `S01E04E05`, Scene `S01E04-E05-E06`, Range
`S01E04-06`, and Prefixed Range `S01E04-E06`. The file's item holds every episode from the first
to the last the name gives, because a file's episodes follow one another. A bare number after a
hyphen is an episode only when no letter or digit follows it, so `S01E04-1080p`, `S01E04-10bit`,
and `S01E04-x265` name one episode, and a Duplicate link names the same season, so
`S01E04-S02E05` names one episode too.

A library scan reads the name of a file when the file is new, renamed, or moved, and never the name of an
unchanged file, because Sonarr or a person may have the file on other episodes than its name gives. A
file named `S01E05E06` that Sonarr has on episode 5 alone therefore stays on episode 5 through every scan.
A file whose title folder alone was renamed, or that a corrected title depth gives another title, keeps
its own name, so it keeps the season and episode it was on there too, while a file moved alone into
another series goes by its name.

So a change to how names are read, such as a new range pattern, reaches only the files found after it. A
change that must reach the files already in the library brings a step with it that reads their names once,
when Tabularr is updated, and moves the file of each name that reads otherwise now onto the episodes the
name gives. The step leaves alone every file that is on other episodes than the old reading of its name
gave, and every file Sonarr lists, because Sonarr or a person put those where they are. It is a step and
never a check that every scan makes again, because a check cannot tell a name that was read wrong once
from a file that Sonarr moved.

## The layers, and why each must be kept

All identity layers are durable and are kept indefinitely, even when no file references
them. Each carries something that has to survive a file disappearing:

| Layer                | Holds                                                       | Why it must persist                                                                                                                               |
|----------------------|-------------------------------------------------------------|---------------------------------------------------------------------------------------------------------------------------------------------------|
| `media_titles`       | The logical title and its `title_path`, the natural key     | Lets a new or returning file re-resolve to the same title by path, which anchors the self-healing of a mis-edited title depth.                   |
| `media_volumes`      | The season/disc grouping (`number`) for a title             | The grouping level. A returning file re-resolves its season/disc here before its episode/track leaf.                                              |
| `media_entries`      | The episode/track leaf (`number`) under a volume            | This is where S01E01 lives. A series entry may also carry an anime `absolute_number`, which never substitutes for the season-relative number.    |
| `media_entry_items`  | The ordered many-to-many link of entries and items          | A combined S01E01-E02 file's item owns both entries here, and the order of positions drives display and combined-file matching.                  |
| `media_items`        | The file-identity surrogate (`part_number` for multipart, `kind` for what it is for) | File history groups `media_files` by `media_item_id`. The ID must never be reused for a different thing, so it is never deleted casually.         |

A `media_files` record may come and go, and its identity does not. A new file matching an
existing `title_path`, with its season and episode, reconnects to the same `media_item_id`,
so its history is one continuous timeline.

## Identity and resolved metadata

`media_titles` holds what identifies a title, and `media_title_details` holds what the
metadata merge resolves about it. The rule is who writes a column. A value the scanner mints
from the path, or an external ID that keys a cross-source lookup, is identity. A descriptive
value only `MetadataMergeService` writes is resolved metadata.

| Table | Columns | Written by |
|---|---|---|
| `media_titles` | `title_path`, `kind`, `title`, `title_normalized`, `release_year`, `artist` | The scanner from the path, then the merge |
| `media_titles` | `tvdb_id`, `tmdb_id`, `imdb_id`, `musicbrainz_artist_id`, `musicbrainz_release_group_id`, `musicbrainz_release_id` | The scanner or the merge, each indexed for lookups |
| `media_titles` | `tvmaze_id` | The merge, from Sonarr first, then a media server, and then an NFO file, with no index because nothing looks a title up by it |
| `media_title_details` | `release_date`, `original_language`, `status`, `duration`, `certification`, `genres_json`, `studio`, the five `rating_*` columns, `release_kind`, `summary_id`, `tagline`, `original_title`, `countries_json`, `collection`, `first_source`, `metadata_choices_json`, `metadata_sources_json` | The merge alone |
| `media_volumes`, `media_entries` | `summary_id` | The merge alone |

`media_title_details` has one row per title keyed by `media_title_id`, and a title the merge
has not reached has none. It cascades from `media_titles`, so a purge never names it. Its
fields keep their `title.*` keys, and `App\MediaTable\Fields\TitleDetailFields` tells every
field-driven SQL generator to read them through a LEFT JOIN on that key. SQLite drops the
join from a statement that reads none of its columns.

An NFO file's TheTVDB, TMDB, and IMDb IDs fill a title's only where no media manager and no media server
gives one, so a file never moves an ID. One that differs from a metadata provider's record or from the
folder's name fills none. Neither does one that only an address names, one that two titles' files name, one its own provider
answered it holds nothing under, or the record of a metadata provider that only a file's ID led to. An ID of a file can offer two titles as a
pair, which a person confirms, and it neither folds nor splits a title by itself. An album's MusicBrainz IDs
follow the same rule, held against Lidarr and the tags of its tracks. See
[NFO_FILES.md "Albums"](NFO_FILES.md#albums).

External IDs stay on `media_titles` rather than in one shared ID table. Each satellite's ID
is that source's claim and can differ from the merged winner, the IDs have different types,
and every ID lookup and filter would become a join through a table keyed by entity and
source.

### A title's kind after its path's type changes

A title's `kind` is written when the scan makes the title, from the type of the path that holds
it, so a title made on a path of the Other type has none. The matching with TMDB and TheTVDB reads
only titles whose kind is movie or series, so such a title would never be matched after a person
set its path to Movie or Series. The next Library Scan of the path therefore gives each title under
it that has no kind and holds a live file the kind of the path, through `TitleKindFill`, and enters
it in the changed-title ledger, so every source and the matching read it in that same scan. A
title that has a kind keeps it, so a path changed from Movie to Series keeps its movies, and a
title that holds no live file keeps none until a file comes back to it, because a provider would
otherwise be asked about a title nothing is in. A Music path gives no kind this way, because an
album sits at another depth than the files of an Other path do. Every title, item, and file stays
through a change of type in either direction.

A walk names the folders that hold files, so a series whose episodes lie in season folders reaches
the fill as its season folders, and the fill reads each such folder from the title that holds it.

When a title takes its kind, `TitleFileRelinker` places each of its live files again in the same
transaction, by the rules a scan gives a new file of the path's new type, so a film made under Other
takes a film's line, and an episode the line of its season and episode, where a media server's
episode rows and Sonarr's episodes attach. A side file is placed after the videos, so it finds the
line its video was just given, and a file that still reads as no episode keeps its line. A file that
leaves its line takes that line's earlier versions along, so its history stays one timeline. The line
it left stays as a line with no file, because a scan never deletes a title, a volume, an entry, or a
line. Only rows of the database change: no file on disk moves, no file row is written, and each file
keeps its MediaInfo. A scan stopped before the commit leaves the title without its kind and its
files where they were, so the next scan does both. A title that already had its kind before this
rule, from an earlier version of Tabularr, keeps its files where they are, and "Purge Scanned Data"
for the path and the scan that follows it make every item again from the path's new type.

### A name that repeats the title folder

A title's name is resolved metadata, which the merge writes. A media server's name that repeats the
title folder with its year counts only when the server's row carries a provider ID the folder does
not name, as [METADATA_SOURCES.md](METADATA_SOURCES.md) says, so a series named `Doctor Who (2005)`
keeps that name. Only the stored name changes, and the title keeps its ID and every row.

## File and processing identifiers

`media_item_id` identifies the line of versions of one physical file, and `media_file_id` one
version on that line. An episode, a track, a film, or an extra is the identity the line holds, so
two copies of one episode are two lines that link the same entries, as [History by
identity](#history-by-identity) says. A rename, a move, a task's replacement, and a file that
changes at its own path each insert another `media_files` row with a new ID and normally retain the
item's ID. A row's path, size, modification time, and edge hash are never rewritten, which
`MediaFilesVersionColumnsAreWriteOnceRule` enforces. A scan or a restore may fill an empty edge
hash.
A query for one item's file versions uses its shared key:

```sql
SELECT id, file_path, file_size, created_at, deleted_at, deleted_reason
FROM media_files
WHERE media_item_id = :media_item_id
ORDER BY id ASC;
```

A task's move into another title's folder takes the file's line along to that title.
`ProcessedFileLineageService::recordFileMoved()` asks `LiveFileRegistrar::lineOfMovedFile()`
for the new row's line. When the library holds a title at the destination's title path and it
is not the line's title, the line goes to that title by the scan's rules, so the file and every
earlier version of it belong to the new title without waiting for a scan. A
move or rename inside one title keeps the line where it is, unless the new
name numbers another episode, as [A file renamed to another
episode](#a-file-renamed-to-another-episode) says.

A move into a folder no title owns keeps the line where it is, and no title is created. A title folder
rename moves its files one by one and points the title at the new folder once the run ends, so
a title created for its first file would split the title in two. A library scan leaves the folders of a
running move alone for the same reason, as LIBRARY_SCAN_CONTRACT.md
[A scan leaves a running move alone](LIBRARY_SCAN_CONTRACT.md#a-scan-leaves-a-running-move-alone)
says. A scan relinks a file a move
left on the wrong title through `ScannedFilePipeline::applyRelink()`.

### History by identity

An episode, a track, a film, or an extra is one identity however many files hold it, and each
physical file has its own line of versions on an item of its own. A file of two episodes is one line
that links two identities, and two copies of an episode are two lines that link one. The schema step
that gives each file its own line runs `FileLineageSplit`, which splits every item that holds two
physical files. It joins the rows of an item into physical files by, in this order, a
`media_file_events` row from the old version to the new one, the same path, and a successor written
in the second the old version closed with a reason that names a successor. A row whose successor
cannot be told for certain ends its line and its successor starts one, so no row moves on a guess.
The line that holds the newest live video or audio file keeps the item's ID, so every reference to
the item stays, and every other line gets a new item with the same title, part, kind, and links. A
side file stays on the line of the video whose name, now or in an earlier version, starts its own,
because the readers of a video's side files find them on the video's item, so a subtitle that went
missing before its video was renamed to another episode still goes with the video. A film's extra
stays whole in that step, and V356 splits it, as [Film extras](#film-extras) says. A subtitle check goes with
every line whose video had the bytes it was made on, and where that line holds the same check
already, made by Tabularr, it takes the kind of a person's check, because only the kind says a
person made it. A new subtitle follows its file.

`media_entry_item_spans` keeps the episodes and tracks a line held before, at the positions it
held them, with when it held them, so the History of a file renamed to another episode still lists
the other files of the episode it left. `replaceItemEntryLinks()` writes a row for each link it
drops or puts at another position. The step writes one for each link a file left when a scan found
it renamed to another episode, which the scan closed as renamed or moved and wrote again in the same
second with the same size and edge hash, and the file's line continues on the item of its new
episode. The video and the side files renamed with it leave one row for each link.

Two files of the same bytes renamed in the same second, as the same subtitle beside two episodes
renamed with both, give each closed row two rows of the same size and edge hash. Of those, the row
whose line holds the same episodes as the closed row's line continues it, a side file's line counting
its video's, and where none or more than one does, neither continues it, so a file's History never
lists another episode's files by their checksum alone.

History also joins two files that followed one another at one path, as a file replaced in place. A
rename takes a file away from its path, so a file that arrives at the old path later is another file,
and a file a rename brought to a path is not the next version of the one that left it. History joins
neither pair, unless the two hold the same bytes.

The History dialog of a file lists the file's own versions first and numbers only those. A version
is the content of the file, its size and its edge hash, so a row that a rename, a move, or a scan
wrote for the same bytes has the number of the row before it, and the timeline says what became of
it through its badge. A restore brings back an earlier version with the number it had. *File
Versions* of the Media Table, `calc_file.version_count`, counts the same contents on the file's own
line, and `FileIdentityFieldsTest` holds the two to the same number. The dialog then lists under "Other Files of Episode S01E02", "Other Files of This Movie", or "Other Files of This Extra"
the files of each other line of the identities the file holds or held, with the note "An earlier
version of this file was on this episode." over an episode it held before. `FileHistoryIdentities`
reads them, and Compare stays within one line. The API's file History marks each version with
`ownVersion`.

Every reader that asks about an identity rather than a line goes through
`App\Library\Identity\SameIdentitySql`, which finds the items of the same title, kind, part, and
key that link the same entries at the same positions, and a side file's line with its video. A line
of a video that links nothing and is no film's is only itself, with its side files. A media
server's count of the files on an episode and the media table's count of the files on an item count
an identity once however many lines hold it.

Some readers ask about an episode and not about the set of them a file holds, because a file of two
episodes and a file of one of them both hold that one. `SameIdentitySql::itemIdsOfItsEntries()`
finds the lines that hold any entry of a line, and a film, an extra, or a video nothing identified
goes by its identity there. These readers ask that way:

- What was removed. `LibraryHistoryRepository`, which List Library File History, the exported library
  list, and Add Titles Back to Media Manager read, lists a file that left only while one of its
  episodes, tracks, or parts, or its film or extra, has no video or audio file now. A file of two
  episodes that two files of one episode replaced is no removal, and one of which a single episode is
  back stays listed and says which episode is still missing. Each loss is listed once, on the file
  that held it last. A list of a past date marks every file of that date whose episode is gone now,
  a copy that left earlier included, so it agrees with the list of removed files. A side file holds
  nothing for itself there, so a subtitle or a poster that stays never hides that its video went.
- What a scan finds missing. `RecentlyMissingFileRepository` lets a new file stand in once for each
  episode it holds, and counts a missing file as replaced only when every episode of it has a
  stand-in, so a scan after which one episode of a double is gone still counts for the guard.
- What else holds a file's episodes. `MediaFileRepository::findLiveFilesOfIdentity()` gives the other
  files with the episodes each shares. Find Untracked Episode Files names the tracked files of an
  untracked one only where the media manager tracks a file for each of its episodes, because a
  person who deletes the file would lose the others.

A statement about one file or one page asks `SameIdentitySql::itemIds()`, which seeks the lines of
the identity. A statement about the whole library never asks that for each row, because a title with
many episodes has every one of its lines read again for every one of its files. It joins
`keyedItems()` instead, which reads every line once and gives it `key()`, a text two lines share
exactly when they hold one identity, and it counts or groups by that key.
`WholeLibraryStatementsReadItOnceTest` fails when a statement over the whole library searches again
for each row, and `FileIdentityFieldsTest` holds `key()` and `itemIds()` to the same answer.

### A line per file

A line belongs to one physical file and goes with it. `MediaIdentityRepository::lineOf()` is the one
rule, and every writer asks it: a library scan that finds a new, renamed, or moved file, a task that
renames, moves, splits, joins, or adds one, Sonarr's placement, a file that comes back, and an undo.
The writer says where the file is now through a `FilePlace`, which names its title and the episodes or
tracks, the part, the film extra, or the video beside it, and which row the file had before, when it
had one.

| What is known of the file | Its line |
|---|---|
| It had a row before, also where it replaced the file of that row at the same path | That row's line, which goes along to the place the file is at now |
| It starts a line, as a part that a split cuts does | A new line |
| It is new, and a file of the same place is gone | The line of the file that is gone, because an upgrade is the next version of the file it replaced |
| It is new otherwise, such as a second copy of an episode | A new line |

A line that goes along takes its title, its links, its part, and its extra from the new place, and
`media_entry_item_spans` keeps the links it left. So a file renamed from episode 1 to episode 2 keeps
its versions, and what belongs to the line, such as the checks of its subtitles, needs no carrying.
Two files that swapped their names each keep their own line, because the rule asks what row the file
had and never which line its new episode has.

- A file that goes to another title takes its line along with every earlier version. The title it left
  keeps its seasons, episodes, and choices, and `LeftTitleRepository` writes the title and the line
  down in the owed work ledger in the same transaction, because nothing on the title says any more
  where its files went. `TitleMerges` reads the note to find a title that moved to another folder with
  all of its files. A run that is stopped partway has recorded its files at the new folder and has not
  given their title that folder, so the next library scan takes their lines to the title of the new
  folder, writes the same note, and merges a title that moved whole. When every file of a title was moved by hand into the folder of another title and
  the two merged, the merge moves no row, so Split Apart gives the old title back without those files.
  Title History then says that every file it still had moved to the other title.
- A file that is gone can have its line continued by the next file of its episode, as after an upgrade.
  When the first file comes back while the second is still there, as from a backup, the line belongs to
  the first one again and the second gets a line of its own with the rows written since,
  `giveBackLine()`. A file put back over its own upgrade is the next version of the same line.
- A scan marks a file missing only at its end, after it wrote the new files, so a file that replaces
  another under a new name, as a Sonarr upgrade does, finds the old file's row still live. A live row
  whose path is gone from the disk counts as gone there, so the upgrade still continues the old
  file's line, and the run of a task that listed the old file finds its new version.
- While a library scan runs, `lineOf()` asks the disk only about the files the scan's walk did not
  list. A line whose file is gone is one that holds no live video or audio file as
  `media_item_live_files` counts them, or whose every live file is at a path the walk did not list and
  that the disk does not hold either, because a scan reads each piece of its folders before it writes
  their new files and records in `PathsGoneFromTheDisk` the live rows its walk did not find. The disk
  is asked about those, because a file outside every library, in a work folder, or excluded from the
  walk is not listed and is still there, and the scan keeps its row live. The rows beneath a folder the
  walk could not open, a linked folder whose target is gone, and a share that is away or silent are
  not recorded at all, because the scan keeps them without asking the disk. Every other line holds a
  live file the scan read, so a new file of a place whose every line holds a live file the walk
  listed, such as one more copy of an episode with thousands of copies, gets a line of its own after
  one read of the place's lines.
- A scan writes a new file of a title whose folder it has not read whole only after its last piece,
  because a live file of the same place in a folder that a later piece reads, or that a scan narrowed
  to some folders never reads, can be the file the new one replaced. A full scan has read every folder
  of the title by then, so it asks the disk only about the files it did not list, and a narrowed scan,
  such as one the folder watcher starts, asks the disk also about the live files of the place outside
  the folders it read. Nothing shows the new file before then, so nothing shows it on a line it would
  leave. A file that replaced another in the folder the scan reads, as a Sonarr upgrade does, is
  written with the other new files of that piece.
- Outside a scan, as when a task adds a file, `lineOf()` reads the lines of the place oldest first and
  stops at the first line that fits, so a new version asks the disk only about the live files of the
  lines before it and of that line.
- A song keeps its line and its track through a rename until its tags say otherwise, because its place
  names only its title.
- A video or audio file a task adds beside its source, as the audio track Extract Audio writes
  beside its video, gets a line of its own linked to the identities its source's line links, through
  `lineForAddedMediaFile()`, because the source stays on the disk as another copy. A file the task
  writes in place of its source continues the source's line, and a file at a path where a live file
  already was continues that file's line.
- A file whose neighbors' names make it a part, or another part than before, takes its line to that
  part, `lineTakesPart()`. Where the line holds rows of a file of another part that is gone, those
  stay and the file's own rows go to the line of its part.
- A merge of two titles gives each line of the merged title a new line on the kept title, linked to
  the kept title's episodes, through `lineForMergedVersions()`, and Split Apart takes those lines back
  with the other rows the merge made. A merged line that holds no live file joins the kept title's line
  whose live file has the bytes of its newest file, the edge hash and the size, because that is the
  same file moved there, as when a title folder renamed outside Tabularr is scanned as a new title
  before the old title merges into it.

A file that one library scan finds gone and a later one finds under another name is a new file to the
second scan. It continues the line of its episodes where that line holds no file, and otherwise starts
a line.

Schema step 368 puts the earlier versions of a file that was renamed or moved by an earlier version of
Tabularr on the line the file is on now. It joins two rows where an event of a task names both, or where
a scan closed the one and wrote the other in the same title and second, with the same size and edge hash,
and no other file fits. A file that a person had moved to another title by hand keeps its earlier versions
with the title it left, where File History showed them before the step. The step leaves the files of merged titles as they are, because Split Apart reads the rows
its merge recorded.

A side file has a line of its own that names the line of the video its name belongs to, the longest
video name that starts its own, through `itemOfItsPlacedVideo()`, also where the numbers in its name
say only the episode, so a subtitle named for the 720p copy goes with that copy. A side file whose
name fits no one video of its folder names no video and holds its episodes, as [A side file has a
line of its own](#a-side-file-has-a-line-of-its-own) says. A film's extra has a line per file too,
as [Film extras](#film-extras) says.

### A file renamed to another episode

A file whose new name numbers another episode moves to that episode, whoever renamed it: Rename in
Sonarr, another task of Tabularr, Sonarr itself, or a person on disk. One rule decides it,
`MediaItemIdentityResolver::takesOtherEpisodes()`, and a task that records a move
(`LiveFileRegistrar::lineOfMovedFile()`), a scan that finds the new name, and `RenumberedItems`,
which the order renames and their undo use, all ask it. The file's line goes along, as
[A line per file](#a-line-per-file) says. A new name with the same numbers, with no
number, or with the numbers the file already stands on keeps the episode. A name with an absolute number
alone moves the file only to an episode Sonarr gave that number, because such a name says nothing
else. A series that lacks the episode of the new name gets it, as it does for a new file.

- The file leaves another file of its old episode where it is, so renaming one of two copies moves
  that one alone.
- A file of two episodes moves to both episodes of its new name.
- Two files that swap their numbers each move to the other's episode in the one scan that finds them.
  Where they swapped their whole names, each path holds the other's bytes, so the scan tells the two
  apart by their content hashes: a file came from another path where the newest row with its bytes is at
  another path, so two names swapped back are told apart too.
- File History goes with the file, because its line does. A subtitle renamed
  with the video goes along, and one that kept its name stays on the episode that name gives, because
  its name no longer belongs to the video.
- The episode a person chose for the file in Choose Episodes goes with it
  (`RenumberedFileAnswers`). It stays where another video remains on the episode the file left,
  because the choice is of the episode, and it replaces nothing where the new episode already holds
  another video. Title History records the move of the choice as Tabularr's.

A task moves its files' choices once its batch ends, in `RenumberedFilesFollowUp`, which a rename that
stopped midway runs too, and a scan once every file of the walk is in its place, in
`ScannedFilePipeline::carryRenumberedAnswers()`. A plain scan, Scan & Update, and the scans the folder
watcher starts do the same. No scan looks again at a file whose name did not change, so a file that an
earlier version left on its old episode moves at its next rename, or at the next full read of Sonarr,
as [A file on the episode Sonarr has it on](#a-file-on-the-episode-sonarr-has-it-on) says.

### A file on the episode Sonarr has it on

A file Sonarr manages is on the episode Sonarr has it on, whatever its name says, also when its name
holds no number, as a daily file named by its air date. A scan has only the name to go by, so it puts a
new file on the episode the name numbers, or on none, and the Sonarr read of the same scan then puts it
on Sonarr's episode. `SonarrFilePlacer` is the one place that moves a file for this, and
`SonarrFilePlacement` the one that says which episode it is, for the placer and for every reader. The
placer runs at the end of each series in every sync that stores Sonarr's files and episodes, asks
Sonarr nothing, and writes nothing for a file that is on its episode already, so a second sync and a
second scan move nothing. No file on disk changes, so the folder watcher sees nothing either.

- Only a file this read found at the path Sonarr lists is moved. A record of an earlier read never moves
  one, so a file renamed or moved outside Sonarr goes by its new name until Sonarr has read it again.
  Two files that swapped their names outside Sonarr are each found at a path Sonarr still lists for the
  other, so `SonarrFilePlacer::withAnotherFilesRecord()` leaves such a record out: its size is that of
  a file that was at the path before, and a file that had been at another path of the series came there
  since. That still holds after a task rewrote the file at its new path, and for two names swapped back.
  A file that was only rewritten at its own path keeps its record, whatever its size is now. Two files
  of the very same size cannot be told apart this way, so they stay where Sonarr has their paths. When
  the database does not answer which files these are, the sync places none of the series.
- A file Sonarr does not list, a series no Sonarr manages, and a Sonarr that is off, gone, or does not
  answer move nothing. The file stays where it is.
- The file's own line moves to the episodes, `RenumberedItems::putOn()`, which Reorder Files and Rename
  Files in Media Manager use too. Another file of those episodes stays a copy on its own line, another
  video of the episode it leaves stays there, and the episode keeps its rows.
- What belongs to the file goes along: its earlier versions, the subtitle checks a person made on it, the
  episode a person chose for it (`RenumberedFileAnswers::carryPlaced()`), what the NFO file beside it
  says, which is joined again to the episode of its number, and the media servers' rows of
  it (`MediaServerEntryRepository::followFile()`), so a server's cell still counts what the server shows.
  A row a server also plays another video of the old episode for stays there.
- Its subtitles and other side files go along too. A side file belongs to the video whose name starts its
  own, or, when it names only the episode, to the one video of its folder that numbers that episode,
  `MediaItemIdentityResolver::itemOfItsPlacedVideo()`. So a subtitle that arrives later, named with the
  old number, joins the video and not the episode of that number. In a folder that ignores letter case,
  as `FolderCase` reads it, the names are compared in any letters, so `GOEDAM - S01E02.en.srt` joins
  `Goedam - S01E02.mkv` as the tasks that take a side file along find it, while a folder that tells case
  apart keeps `Haneul - S01E02.mkv` and `haneul - S01E02.mkv` two videos with a side file each.

A sync can move a file while a task works. Nothing a task writes speaks of the episode the file left:

- Rename from Template reads the values of all its files at the first one, so it reads a file's own again
  right before its rename, once it holds the file, and makes the name anew where they changed.
- Write NFO Files asks again which episodes the video is on once it holds the file, and plans anew.
- The write that records a rename, a move, or a converted file reads the file's item under the write lock,
  so the new row is on the episode the file is on then.

A file whose name holds no number and that no Sonarr lists stays on no episode, except a file named by its
air date in a series no media manager manages, which stands on the episode of that date in the order Tabularr
numbers the series by, as METADATA_PROVIDERS "A file named by its air date" says.

### A file replaced under its own name keeps its line

A file replaced under the same name, so that its size or its time changes, is a changed file: the
scan closes the old row as `changed` and inserts a new row, which takes the item of the row it
replaces. A track, a film, and an extra find that item again by their numbers, their
part, or their key, and so does an episode that is on the episode its name numbers. An episode file that
Sonarr, Reorder Files, or a person put on another episode stays there too
(`LiveFileRegistrar::staysByName()`), because an upgrade under the same name is a new version of the
same episode, and Sonarr's next read moves it where Sonarr says otherwise. Two files that swapped their
whole names are no replacement: the bytes at each path came from the other, so each goes by its new name.
A copy with the same bytes that is still at its own path is no sign of that, so a file whose time alone
changed stays on its episode beside its copy.
A file whose line links nothing, and a side file, find nothing by those, so
`LiveFileRegistrar::insertNewFileRow()` passes the line of the replaced row on as the former line,
and `MediaItemIdentityResolver` continues it where it is a line of the same kind that links nothing,
or a side file's line, so a replacement continues its line by its path. That covers every file on a
path of the Other type, a file on a Series path that reads as no episode, such as a featurette in a
series folder, a song before its tags link it, and every subtitle, NFO file, and poster. Without it
each replacement started a new line, and the file's history, its tags' links, and its media server
matches started again. The line is kept only when it belongs to the title the new row resolves to,
so a file a title folder exception moved to another title takes a line there. A read of the replaced
row's line that fails gives the file no line, so the scan refuses the file and asks again next time,
because a new line would start its history again.

### A title folder moved outside the app keeps its title

A title folder that Sonarr, Radarr, or a person moves to another library keeps its title. The scan
that first finds the folder at its new place points the title there, and makes no second title.
The title keeps its ID, so its items, entries, tags, matches, media manager and media server rows,
and file history go with it, and each episode or film finds its item again at the new place.

Two rules find the title, and the media manager's rule runs first.

The media manager's rule covers a folder renamed as it moved, and an album.
`MovedTitleClaims` runs once per scan slice, after the walk and before the slice's files resolve
their titles. It reads the title folders of the files the database does not hold, and a title
moves to such a folder when no title holds it and every condition holds:

| Condition | Why |
|---|---|
| It is of the same kind and holds a media manager row | The row stores the item's ID, which is what the media manager is asked about |
| It carries the new folder's TheTVDB or TMDB ID, or, when the new folder carries none, its folder has the same name, an album's with its artist folder where its library sets the title folders one folder down or deeper | A candidate costs a request, and an album name such as "Greatest Hits" repeats across artists |
| Its own folder is gone, and the nearest folder above it that is still there, up to its library folder, opens and lists an entry | A share that dropped reads as empty, and an album whose artist folder moved with it leaves only the library folder. How far up it looks follows the depth its library sets |
| The media manager serving the new folder lists the title's item there, read by the ID its row stores | Sonarr and Radarr answer with the item's path, and Lidarr with the album's track files, by its album ID |
| It is the only title listed at the new folder, and the media manager lists it at no other new folder | Two candidates could each be the one that moved |

`MediaManagerTitleListing` is the port, and `ServarrTitleListing` answers it for Sonarr, Radarr,
and Lidarr. Lidarr keeps no album path, so an album is listed at the folder that holds one of its
track files, or holds the disc folder that does. Only a candidate whose folder is gone costs a
request, so a scan that moved nothing asks the media managers nothing. The check asks the
network, so it runs outside every write transaction. A service that does not answer moves
nothing, and the folder rule below decides. The same write moves the title's rows in
`media_file_shortened_names` to the new folder, because its files keep the names Shorten Long
Paths for Windows gave them, so Rename Files in Media Manager still leaves them alone.

`MediaItemIdentityResolver::resolveTitleId()` holds the folder rule, which needs no media
manager, and decides it before it would create a title. A title moves when every condition
holds:

| Condition | Why |
|---|---|
| Its folder has the same name as the new one, and the name carries a TheTVDB or TMDB ID | A name alone can repeat across libraries, and the ID says it is the same work |
| It is of the same kind, series or movie | A film and a show can carry one ID number |
| It is the only such title | Two candidates could each be the one that moved |
| Its own folder is gone, and the folder that held it opens and lists an entry | A share that dropped reads as empty, and its titles stay where they are |

A task can meet the new folder before a scan does, because a rename that is canceled or killed right
after Sonarr or Radarr moved a folder leaves the title at the old one. `LiveFileRegistrar::register()`
therefore asks `MovedTitleClaims::follow()` before it adds a file the database does not hold. The same
rules find the title, and `MediaLocationMoveRepository::rewrite()` moves it with every stored path in its
old folder, so each file keeps its row and its history and no second title is made. The same write gives
each file the library whose folder holds it now, through `settleLibrariesUnder()`, because a folder Sonarr
moved into another library's folder takes its files there and a scan finds them at their paths already.
That write also reads what stands at the new folder, and so does the write of `MovedTitleFolder::follow()`,
which the rename itself makes, so whichever of the two comes second finds the title moved and leaves it.
A second move would find nothing at the old folder and take the NFO and `.plexmatch` rows the first had
moved there.

An album Lidarr does not list at its new folder, and a folder renamed as it moved that no media
manager lists, still become a new title, which the old title merges into once its files are gone, as [A title whose folder moved merges by itself](#a-title-whose-folder-moved-merges-by-itself) says. A title whose folder is gone and that moved nowhere
stays as it was, files gone and rows kept, until a user-confirmed purge.

The folder rule is one indexed read per title the scan would create, 0.013 ms each, so a first
scan of production's copy of 2026-11-20 spends 0.6 s on its 47,000 series and movies. The media
manager's rule reads by ID the same way, and reads the folders of new albums and of new folders
with no ID in one query per slice, about 70 ms. Only a candidate's folder is checked on disk.

### A file that a task moved out of every library comes back as itself

Move Files closes the row of a file it moves out of every library, with the reason `moved`, and keeps the
row, its line, and its MediaInfo. The Undo Move run reads the moves at its start, in pages, through
`MoveBackPlan`, which finds that row by the file's old path and marks the file's entry in the plan as
`returning`, so an undo takes the files that left every library and the files that are still listed in one
run. The mark lets the run take a file outside every library only for an undo whose new place for the file
is in a library.

The plan's word is not enough to take a file in. At the file's turn, `ReturningFiles::heldMtime()` compares
its size and its edge hash with the closed row, and a file that differs is left where it is with the reason
"This is not the file that was moved, or it was changed since". After the move,
`ReturningFiles::takeBack()` opens the row again with
`MediaFileLifecycleRepository::tryRestoreDeletedFile()`, the method a library scan uses for a file that
is back, so one rule decides what a returning file keeps. A subtitle the library lists leaves and comes back
with its video the same way.

The restore compares the modified time too, and a disk that keeps times to two seconds, such as one
formatted as exFAT, hands a file back with another time. The bytes are known to be the same, so
`takeBack()` sets the time the row holds first.

A newer file can have continued the line while the file was away, and the restore then gives the line back
to the file, as it does for a scan. `LiveFileRegistrar::lineOfReturnedFile()` takes a line that the newer
file had taken to another title to the title of the file's folder, and it gives a file whose title was
deleted meanwhile the title and the line that a new file there would get. Subtitles that were checked on
the video are checked again through `SubtitleChecks::videoCameBack()`.

A run that is canceled can end between the move of a file and the write of its row, so the file is back on
the disk and the library does not list it. A library scan of its folder opens the row again, and so does the
next Undo Move of the same run, because `MoveBackPlan` asks `StoppedMoveLibraryRows::follow()` about
each file it finds back at its old path.

A move can be canceled the same way after it took a file out of every library, or into another library,
and before it wrote that down, so the library still lists the file at its old place. `MoveBackPlan`
finds no row at the file's new place and asks `StoppedMoveLibraryRows::follow()` to have the row follow the
file there first, which closes it as moved or moves it to the other library, so the Undo brings the file
back under that row with the others.

### A title that left every library comes back with its files

Move Files points the title of a folder moved out of every library at the folder outside, because a
library may be made of that folder later, and its scan then finds the title there. When the files come
back to a library instead, by a person's hand or an undo, the scan finds the row of each file again,
and `ReturnedTitle::follow()` points the title at the title folder they are in now. Without it the
title would name a folder that holds no file. It asks once per title folder in a scan, only for files
whose rows came back, and it leaves a title whose own folder is in a library, because that folder may
hold files, and a folder another title holds, because a title's path is unique.

### A film kept loose keeps its title when a task renames it

A film kept loose in a movie path has its file as its title path, because a file at title depth
is a title of its own. When a task renames or moves such a file to a new
name that is still a title of its own and that no title holds, `LiveFileRegistrar::lineOfMovedFile()`
calls `MediaItemIdentityResolver::followLooseFile()`, which points the title at the new name
inside the move's transaction. Without it the old title would be left empty and the next scan
would make a new title without the old one's links, tags, and choices. Only a title whose path
is the file's old path follows, which a film in a title folder never has, and a film moved into a
new folder keeps the title where it was until a scan registers the folder.

The move closes the file's row at the old name, and the watcher then names that name. The scan
scope counts a closed row as a file through `MediaFileScopeRepository::isStoredFile()`, so the
scan reconciles it as a file and does not report a scanned folder that is no longer on disk.

### A side file of a film kept loose joins the film's title

On a Movie path a file kept loose that is neither video nor audio, such as a subtitle, an NFO file,
or a poster, joins the title of the film kept loose whose name it starts with, and makes no title
of its own. The film's name ends where the side file's name goes on with a dot, a hyphen, or an
underscore, which is how Plex and Kodi name a side file, so `Alien (1979).en.srt`,
`Alien (1979).nfo`, and `Alien (1979)-poster.jpg` join `Alien (1979).mkv`, and `Aliens (1986).en.srt`
joins `Aliens (1986).mkv` and never `Alien (1979).mkv`. The longest such name a film of the folder
holds wins, and the comparison is exact, as the name a player pairs a subtitle by is. The side file
takes the film's title path through `LooseSideFileTitles`, which the scan's title path cache, the
on-the-fly registration, and `UntitledFileAdopter` all ask, so a scan, a task, and a film that
arrives after its subtitle give the same answer. When the database does not answer which films
the folder holds, the scan leaves the side file's row as it is and the on-the-fly registration
registers nothing, because the title path of its folder alone would take the side file off its film.
It takes the item of the film's title, as every
file of a movie title does, and a film made under Other is on that item too once its title takes its
kind, as [A title's kind after its path's type changes](#a-titles-kind-after-its-paths-type-changes)
says.

A work folder and a path of the Other type keep each video kept loose in them as a title of its
own, and a side file kept loose there joins the title of the video whose name it starts with in the
same way, because the name says which files belong together there as it does beside a film. So
`Clip.en.srt` beside `Clip.mkv` in a work folder, and `birthday.en.srt` beside `birthday.mp4` on an
Other path, are on their video's title and their line names the video's line, as a library's
subtitle is. One that pairs with no video there keeps a title of its own, as every other file kept
loose there does. A side file in a title folder of a work folder or
of an Other path goes on the line of the video of its folder whose name it starts with, as it does in
a series or a film's folder, because `MediaItemIdentityResolver` pairs a side file of a path with no
kind by its name alone.

A side file that pairs with no film, such as `notes.txt` or a subtitle whose film is gone, is a file
without a title, as [A file without a title](#a-file-without-a-title) describes, and it joins the
film's title once the film's title is made. A file in a film's folder still makes the film's
title, and a path of the Other type keeps a title for each video and for each other file that
pairs with no video.

A library whose earlier scans made a title of a side file, such as "Alien en" beside "Alien", or
"birthday en" beside "birthday" on an Other path, keeps that title. The next scan finds that the side file's title path is now its film's and relinks the
file there through `ScannedFilePipeline::applyRelink()`, which moves its row and writes no new
one, so the file keeps its MediaInfo and its history. The title the file left keeps its ID, its
tags, and its choices with no file in it, as every title whose files left does, and a scan never
deletes it. The Media Table lists files, so the title shows nowhere and no count of titles holds
it, but the scan's closing sentence counts the titles its relinks left with no file row and names
Remove Empty Titles in Settings → Database. "Remove Empty Titles" lists it and removes it once the person confirms, because it holds no
file row at all, unless it holds a person's tags or choices. A side file that an earlier scan gave a title of its own and that pairs with no
film, such as `notes.txt`, keeps that title and its file, because the rule decides only which files
make a title.

### A film kept loose in parts

A film kept loose in parts, `Dune (1984) - cd1.mkv` and `Dune (1984) - cd2.mkv` beside each other
on a Movie path, is one title, as Plex, Jellyfin, and Emby stack it. Each part takes the title path
of the lowest part of its stack that a title holds, its own included, which `LooseSideFileTitles`
reads through the title paths that start with what the name holds before its index,
`MediaPartParser::stackPrefixes()`. The lowest part wins so every part reads the same title,
whichever arrived first: a film whose first part is missing, `cd2` and `cd3`, is one title at the
path of `cd2`, and a `cd1` that arrives later joins that title, because no title holds its own
name, so the film keeps its identity. The parts then take the items of their part numbers by the
rule of [Split files](#split-files). A part whose name stacks with no title's name stays a film of
its own, so a lone `Harry Potter Part 2 (2011).mkv` is one whole film.

The title is named from its path, the file of a part, so `Dune (1984) - cd1.mkv` alone gives the
name "Dune - cd1", because a name alone cannot tell a part from a whole film such as
`Harry Potter Part 1 (2010).mkv`. Once a second part stacks onto the title, `FilmPartStacks` names
it after the name the parts share without their index, `PartStack::joinedStem()`, which
`StackedFilmName` parses, so the title is "Dune". It does so only while the title holds the name
its path gave it, so a name that Radarr, a media server, a provider, or a person gave it stays, and
a merge that falls back to the name the path gives reads the shared name too.

A side file joins the film by the name of any of its parts or by the name the parts share
without their index, which `MediaPartParser::stemsWithoutPart()` reads, so `Dune (1984).en.srt`
and `Dune (1984) - cd2.en.srt` join it, and a part's side file joins the title of its stack's
lowest part before any title of its own part. A library whose earlier scans made a title of a
later part, as "Dune - cd2" beside "Dune", sees the part and its side files move to the film's
title at the next scan, through `ScannedFilePipeline::applyRelink()`, with their rows kept, and
the title they left stays with no file.

A loose film is named by its file, so a rename of every part, as `pt1` and `pt2` to `part1` and
`part2`, makes a new title and leaves the old one with no file, as the rename of a single loose
film does.

### A title whose folder moved merges by itself

A move done as a copy then a delete leaves two titles. Sonarr and Radarr move this way between
two filesystems, and so do a file manager and rsync. A scan that runs during the copy sees the
old folder still there, so neither rule above moves the title, and the new folder becomes a title
of its own. When the old folder's files then go, `TitleMerges` merges the old title into the new
one, by itself and asking nothing, and a person who finds the merge wrong undoes it with Split
Apart.

The link is the files. A file that leaves has a successor when a live file of the same edge hash
and size is on another title and either was first found at most 7 days before the file left, or
was matched to it by the scan while the file's storage listed nothing, which `ScanState` keeps as
an away match. The window tells a move from a copy kept on purpose: a copy made by a move arrived
minutes before the delete, or a day before it on a share with no folder watcher and a daily scan,
while a second copy a person keeps, such as a backup library, has been there for weeks when one of
the two is deleted. A file the missing reconcile marked gone that has a successor is given the
reason `moved`, so File History says it moved.

A title merges into another when every condition holds:

| Condition | Why |
|---|---|
| It holds no live file, and the video or audio files that left with the move did so as missing, moved, or with their library or library path. These are the last file of each episode, track, or part that left at most 7 days before the last of them | A title trashed in Tabularr was deleted by a person, and nothing merges it. An episode trashed or lost more than 7 days before the last file left says nothing, because no copy could hold it, and one that left within the 7 days counts, because it may have left with the move. Side files decide nothing, because Sonarr and Tabularr rewrite them |
| Each of those files has a successor, and every successor is in one other title | The files are the link. A title whose files went to two titles merges with neither |
| When at least as many of its files left before those 7 days, with no successor in the other title, as show the move, the two titles also share an ID or a folder name | A few files are weak evidence, because two series can hold one same file, such as a special. A series moved by hand over ten days still merges on its files alone, because the ones that left early have their successors in the new folder |
| Or Sonarr, Radarr, or Lidarr lists the title's item at the other title's folder, and that title was first found at most 7 days before the old one emptied | The second proof, for files changed on the way. The window holds here too, so a kept copy that Sonarr was pointed at later merges nothing |
| Both titles are of one kind, and no TheTVDB, TMDB, IMDb, or MusicBrainz ID they both hold differs | A film and a series can carry one number, and a differing ID says it is another work |
| The old folder still opens, or it is gone and the nearest folder above it, up to its library folder, opens and lists an entry | A drive or a share that went away reads as empty, and one unplugged drive would otherwise merge hundreds of titles into their copies. The missing reconcile already keeps the files of storage that lists nothing. Files that took their lines to the other title were moved there, so the old folder is not asked about them, and a library folder that a move emptied whole merges its titles |
| No person kept the two apart, by Keep Both before V331 or by Split Apart | A person's decision stands |
| The other title is merged into no title and holds a live file | A merge always lands on a title that holds files |

The title that holds the files is kept, and the other is marked `merged_into_id = <kept title>`.
The kept title's folder and live files do not move, so `media_titles.title_path` stays unique and
no lookup by folder needs to know about merges, and the scan that merges is the scan that places
files on the kept title, so nothing it holds goes stale. The merged title keeps its own folder,
the gone one, and its own rows, until the kept title takes that folder back, as
[A folder that takes back a name its title left](#a-folder-that-takes-back-a-name-its-title-left)
says. In one transaction, `TitleMerge`:

1. Moves every file row of the merged title onto the kept title's item for the same episode,
   track, part, or extra, found or created by the scan's rules, so each item's history runs from
   the original to the copy. `media_files.media_item_id` is the only column written.
2. Copies the subtitle checks a person marked onto the kept title's items, because a check is keyed
   by the item and the content of both files, and the copies have the same content, and copies the
   task states of the moved files, such as a rejected staged output, onto the live file of the same
   content.
3. Copies what a person set on the merged title where the kept title holds none of it, through
   `TitleFoldRepository`: the tags a person or Tabularr turned on with the sends they owe, the
   hidden app tag links, the rule tags removed by hand, the kept folder name, each part of the
   metadata choices, each part of the provider choices, which are the match decision, the episode
   order, and the hidings, with the order only for the record it was chosen for, and a person's
   episode matches with the answers set aside for Sonarr. A tag a connection's sync put on is read
   again by that sync.
4. Moves the media manager and media server rows to the kept title for each connection it holds no
   row of, and deletes the others, so no two titles answer for one Sonarr series or one Plex item.
   What a media manager held a title with when it let the title go, which Add Titles Back reads,
   moves the same way, and is deleted once the kept title is one a media manager holds.
   The kept title's added date follows the rows it took, through the triggers that date titles.
5. Writes the merge's row of the [Title History](#title-history) with what Split Apart needs: the
   rows moved and the items they left, the items, episodes, and seasons made on the kept title, the
   copies made, and the kept title's choices before and after the copy.

A merged title holds no file row, so every list and count that reads files leaves it out, and
Remove Empty Titles and the titles emptied by moves leave it out by its mark, because Split Apart
needs it. A confirmed purge of the kept title first makes the merged title a plain title again.

`TitleMerges::settle()` runs in `LibraryScanner` after the identity pass and the emptied-title
hand-over, before the connections read, so this scan's connections read the kept title with the
choices it took, and the kept title joins the scan's changed-title ledger. It looks at every title
that emptied in the last 7 days and is neither merged nor kept apart, so a title one scan could
not decide, because its media manager did not answer or a copy was in two titles, is decided by a
later scan, and after the window nothing merges any more. The partial index of removed files finds
the titles, and each file's successors cost one seek of `idx_media_files_edge_live`, 0.012 ms a
file on a copy of the live library. The media manager proof asks the network outside every write
transaction, and only for a title the files did not settle.

The scan decides every merge first, outside the write lock, and then `TitleMerge::mergeAll()`
merges them many to a transaction: a transaction takes the next titles until it has held the
lock for a quarter of a second, and between two transactions `WriteLockTurns` leaves the lock
free for 120 ms, longer than a writer that waits sleeps between two tries, so a page, a task, or
the background runner writes between two batches rather than after the last merge. Each title is
a savepoint of its batch, so a title that cannot merge rolls back alone. A process that ends
during a batch leaves each title of that batch as it was and the titles of the batches before it
merged, and the next scan finds the titles still emptied and merges them, each as a merge of
that title alone would. A title that merges is never the title another one merges into, because
only a title that holds a live file is kept, so deciding them all first decides each as it would
be decided one at a time.

A merge costs the same whatever the size of the kept title, which a scan that finds thousands of
folders copied into one folder grows with each merge. The lines of an episode are found from that
episode's links rather than from every line of its series, a moved file's copy is found by its
bytes before its line is asked about, the rows a merge made are read from the marks it took, and a
file that arrives at a title earlier than the title's date gives the title its own time rather
than the title's files being read again, as DATABASE.md says of `V371TitleDatesFromArrivingFiles`. Before
these, each merge read the whole kept title several times, so 2,000 folders of 12 episodes merged
into one took 1,896 s on a private data root and held the lock nearly all the time, and they now
take 12 s.

Each case comes out one scan at a time:

| Case | What happens |
|---|---|
| One folder moved or renamed with no scan during the move | The two rules above move the title with its ID when the name carries an ID or the media manager lists it. A folder renamed by hand with neither becomes a new title by moved files, and the old title merges into it in the same scan |
| One folder deleted | No file has a copy, so nothing merges |
| A drive or share away | The reconcile keeps the files, so nothing goes and nothing merges |
| Two copies of one show, and one deleted | The other copy arrived weeks before, or its bytes differ, so nothing merges |
| A copy then a delete with a scan during the copy | The scan during the copy makes the new title, and the scan after the delete merges the old title into it |
| Two gone, both into one new folder | Both merge into it, the first found first |
| Two gone, identical copies into two new folders | Each file has successors in two titles, so neither merges |
| Two kept apart, one moved to a third folder | The copy in the kept-apart folder is too old to count, so the moved title merges into the third |
| A new folder beside one or two | No title empties, so nothing happens. A slow move whose original is deleted within 7 days merges |

Split Apart, on the merge's row of the Title History, gives both titles back in one transaction:
the file rows go back to the items they left, each copy the merge made is removed, and each choice
the merge gave the kept title that still holds what it gave is written back to what it was. A
change made after the merge stays with the kept title, because the person made it on the title
whose folder holds the files, and every live file stays there too. The media manager and media
server rows stay with the kept title, because the next sync reads them there. When a title moved
twice, so that its kept title was merged on into a third one, the file rows come back from the third
title, and splitting the second merge leaves them where they are.

A person's split also removes the items, episodes, and seasons that the merge made on the kept title
for what only the merged title held, while nothing came to them since. An item that holds a file row,
a removed one included, or a subtitle check stays, and so does an episode or a season that an item, a
media manager, a media server, an NFO file, a credit, or a match names, because a scan or a person
put that there. All of them stay while the kept title is merged into a third one, because that
merge's row names the items its own Split Apart gives the files back to.

A person's split writes the pair to `media_title_split_choices`, so Tabularr never merges the two
again, and Merge Again undoes it while the other title holds no live file. Merge Again refuses a pair
whose newest merge or split is not a person's Split Apart, and a Merge Again that cannot merge leaves
the two kept apart. Tabularr splits a merge by itself when a live file appears in the merged title's
own folder, because the evidence that merged it is gone, and keeps nothing apart then. That split runs
inside a scan, which deletes no identity, so it leaves the empty items.

### A folder that takes back a name its title left

A folder renamed by hand gives a new title, and the old title merges into it, so the old folder name
is then held only by the merged title, whose folder is gone from the disk. When the folder takes that
name again, the two titles trade their folders: the kept title gets the name back, and the merged
title gets the folder that the kept title leaves, `MediaLocationMoveRepository::withMergedTitlesAside()`.

- The merged title cannot keep its folder, because `media_titles.title_path` is unique and is never
  empty, and it needs a folder, because a file that comes back there is what shows that the merge was
  wrong. The folder the kept title leaves is the one to give it: it is free, because everything in it
  moves, it is gone from the disk, and it held the same files.
- A library scan after the rename finds the live files at the kept title's folder, so it splits
  nothing. A file that comes back at the folder left splits the merge, as it does for any merged title.
- Split Apart and Merge Again give both titles back as before, because each reads the file rows and
  the titles by their IDs. After Split Apart the kept title has the folder on the disk, and the merged
  one the gone folder it was given, with its own file rows, whose stored paths keep the folder the
  files had.
- The Title History has one folder row for each of the two. The kept title's says that its folder was
  renamed. The merged title's says "The title this one was merged into took back the folder", with both
  folders, because nothing was renamed for it. The sentence of a merge or a split names the folder the
  other title had then, which `TitleFolderTimeline` reads from the folder rows.
- Only a title merged into one that moves counts, whether directly or through later merges.
  `MediaLocationMoveRepository::conflictsUnder()` counts every other title, live file, and library
  path that stands at the new folder, so the name stays taken, and a folder on the disk refuses the
  rename before the stored paths are read.
- Every caller that asks what stands at a folder names the folder that moves: Rename Title Folders
  from Template for the title folder and for each season folder, the rename tasks' follow of a moved
  folder (`MovedTitleFolder`), a folder that Sonarr, Radarr, or Lidarr renamed back
  (`MovedTitleClaims`), and Change Media Location, where a library moves back to a location that
  merged titles of its own still name. A movie, a series, and an album each meet it as a title folder.
  A season folder meets it where a folder was a title of its own before, as after a changed title
  depth.
- A folder that a person renames back by hand ends the same way after a library scan, with the two
  roles traded: the files come back to the merged title's folder, which splits the merge, and the
  title at the folder that emptied merges into the one that holds the files.

A path that an earlier rename left, such as the target of a saved schedule, leads to the title that
holds the files now: `TitleHistoryRepository::foldersNow()` follows a merged title to the kept one,
and answers nothing for a folder that the kept title has again.

V331 drops `media_title_move_pairs`, which held the pairs Metadata Matches offered before. The pairs
a person kept apart with Keep Both are copied to `media_title_split_choices`. A pair still waiting is
left to the first scan after the update, which merges it by the rule above when its title emptied
within the window.

A library whose media location moves back to a folder where one of its titles was left, with no file
of its own, takes that title the same way. Change Media Location merges the title without a file into
the title of the library that moves to its folder, with the evidence `location`, before it rewrites a
path, so the location changes and the history of both titles stays on one title, which Split Apart can
take apart again. docs/PATHS.md "Change Media Location" has the rule.

### Title History

`media_title_events` records each change to a title that would otherwise be lost: its folder
moving or being renamed, its merges and splits, and each choice a person makes on it, a match, an
episode order, a hiding, a metadata choice, a kept folder name, a tag turned on or off, a hidden app
tag link, and an episode matched by hand. Values a source recomputes on every read, such as a
title, a year, an ID, a kind, or a media manager or media server link, are not recorded, and
neither is a file change, which File History holds. The title's first folder is the first folder
row's old value, and when Tabularr found it is `media_titles.created_at`, so a title that never
changed has no row. A database that held titles before step 331 created the history has one row in
`media_title_history_starts`, which says when the history began, in Unix seconds. Step 353 dates it by
the history's first row, or by its own update when the history has none, so the date may be later
than the true start but is never earlier, and a new database has no row, because it keeps every
title's history from the start. A title found before that moment shows no first folder,
which the history never saw, and says "Tabularr keeps a title's history since" the day, written by
`DateFormatter::sinceDay()`, ", and nothing has changed since then." while it has no row, and lists
its rows as any title does once it has some.

| Column | Holds |
|---|---|
| `media_title_id` | The title |
| `at` | When, in Unix seconds |
| `action` | A `TitleEventAction` value |
| `actor` | 0 for Tabularr, 1 for a person, 2 for a folder a scan found renamed or moved or a merge a scan made, and 3 for such a folder that the title's media manager lists it at |
| `job_id` | The task run that made the change, or NULL |
| `part_of` | The merge or split row a change made by a merge or a split belongs to |
| `other_title_id` | The other title of a merge or a split |
| `value` | The old folder, a tag ID, or a short JSON of the old and new parts of a choice. A merge row holds what Split Apart needs |

Triggers write every row, inside the writer's own transaction, so the row commits or rolls back
with the change, every writer is covered, a schema step and a bulk rewrite of folders included,
and none can forget it. A trigger cannot know who acted, so a folder, merge, or split row says
Tabularr and a choice row says a person, and a tag row says what its source says. A folder that a
library scan, the folder watcher's scans included, finds already renamed or moved was changed by
another app or a person, so `MovedTitleClaims` and `MediaItemIdentityResolver` move its title with
`TitleChangeCause::found()`, which names the scan's run and, in `actor`, whether the title's media
manager lists it at the new folder. The dialog says "Found by Library Scan" with View Log for the
run, and "Sonarr lists the title at this folder." where the media manager does, naming Sonarr,
Radarr, or Lidarr by the kind its libraries hold, as the title's kind gives it. The fact is kept
in `actor` because a folder row's `value` holds the old folder, which `foldersNow()` reads, and a
row whose run was deleted says "Found by Tabularr". A merge that a library scan makes is found the
same way, because another app or a person moved the files, so `TitleMerges` merges with
`TitleChangeCause::found()` and the merge row says "Found by Library Scan" with View Log for that
scan. `TitleChangeCause::tabularr()` names the run the process belongs to, from `TASK_JOB_ID`, so
every other change Tabularr makes during a run names that run, and the dialog names the run's task,
such as "By Rename Title Folders to Match Media Manager" or "By Library Scan" for a split a scan
makes when a file is back, with View Log for the run, and says "By Tabularr" for a change made
outside a run or once its run is deleted. The folder writes of `MediaManagerSatelliteRepository`,
which follow a title folder a task moved or asked Sonarr, Radarr, or Lidarr to move, the stored path
moves of `MediaLocationMoveRepository`, which follow a folder a Rename Title Folders run renamed and
move a media location, and a loose film's title following its renamed file record that cause,
because their trigger's own row names no run.
`TitleHistory::record()` runs a write and names the cause on the rows it added, as the merge and
the emptied-title hand-over do, and `TitleHistory::recordOn()` does the same on a repository's
own runner inside its transaction, which names Tabularr on the choices that Shorten Long Paths
for Windows keeps, on the episode matches a rename carries to a file's new episodes, on
the answers a provider fetch takes back when a series' record changes, on the match of an
episode a purge removes, on the split of a title merged into one a purge deletes, and on the
folders a task moves. A provider choice row that holds no choice, as hiding a title and
showing it again leaves one, writes no row when it is added or deleted. SQLite refuses to drop or
rename a column that a trigger names, so a schema step that drops or renames a column of a table
the Title History reads drops the `title_history_` triggers first and creates them again from
`CurrentSchema::titleHistoryStatements()`, and a test that builds an older shape takes them off
with `Tests\Support\BeforeTitleHistory`. `TitleChangeWritersRule` lists the classes that may write each
recorded table or column, so a new writer decides its cause where it is added. A row is about 146
bytes with its index, and a trigger costs about 1 µs for each folder it records, measured by
changing all 69,613 folders of a copy of the live library at once. A sync's tag writes pay
0.09 µs each and write nothing, because the tag triggers record only a person's and Tabularr's
tags. A usual year of that library adds about 1 MB, and a year in which Sonarr or Radarr renames
every folder adds about 12 MB.

A merge is undone with Split Apart, and a person's split with Merge Again. Every other row is only
recorded: a folder follows the disk, and a person changes a choice again where it was made.

The Title History dialog opens from the View submenu of a title folder, of a folder inside a title,
and of a file, beside History, and from the View submenu of a title's commands. It lists the rows
newest first, each with one sentence, who made the change, and when, and the changes a merge or a
split made under it. Show File Changes for This Title loads the Events list of the title's folder in
place, which reads every file the title holds, the merged ones included, so the dialog repeats no
file change.

### A file inside one task run

`App\MediaProcessing\Pipeline\Models\TaskRunFile` represents a file inside one task run. Its
database identity is loaded once through `setDbIdentityResolver()` when an identity getter
is first called. The getters expose `media_file_id`, the ordered `media_entry_ids`,
`library_id`, and `title_path`. `getPrimaryMediaEntryId()`
returns the first entry for display; membership checks use the complete entry set.

> Identity is not the same thing as the regenerable mkvmerge cache in `runtime.db`.
> `MkvMergeMetadataCache` stores path-keyed metadata that the "Optimize Databases" action
> prunes when a file leaves disk. The cache holds no identity, so pruning never touches `media_files`, `media_items`,
> `media_entry_items`, `media_entries`, `media_volumes`, or `media_titles`.

### A title emptied by a new title depth hands its matches on

A library added inside a removed library's folder at another title depth keeps every file row,
and its scan relinks each file to the title the new depth gives it. An artist folder that the
removed library made one title becomes a title per album folder, and the artist's title is left
with no file. `EmptiedTitleHandover` then hands that title's matches to each title the scan made
for its files, so the artist's matches do not stay on a title nothing shows.

| What a new title takes | Where it holds none of its own |
|---|---|
| The media manager rows, a Sonarr, Radarr, or Lidarr match, copied | For each connection |
| The hidings from Metadata Matches and the episode orders of the provider choices, the metadata choices, the tags a person or Tabularr turned on with the sends they owe, the hidden tag links, and the tag rules taken off | For each part, as a fold carries them |
| The TMDB and TheTVDB records, copied, and the match decision of the provider choices, which is a person's chosen match with its confirmation or the decision that the provider does not hold the title | For each provider, as a fold carries them, and only when the emptied title went whole to this one title, because a record and a chosen match name one work |
| The media server rows, moved | For each connection, and only when the emptied title went whole to this one title, because a server keys its row by the one item it holds |

| Rule | Why |
|---|---|
| Only a title made by the scan that relinked files to it takes anything | A title that already had its own matches keeps them, as when a title depth goes back |
| A new title that took files from several emptied titles takes from the one that gave it the most files first | A connection's row is one per title, and the first one copied stays |
| A collection's folder split into a title per film leaves each film without the collection's TMDB or TheTVDB record, and without the match a person confirmed or the "not on the provider" decided for the collection | The provider searches each film, rather than counting every film as answered with one work's record until Scan & Update, and its pass would fetch a chosen ID for every film. No film holds part of a match decision, such as a confirmation without its ID |
| An emptied title went whole to a new title when its relinks name that title alone, every file row it still holds, a deleted one included, lies in the new title's folder, and no other title holds a live file in its folder, `TitleHandoverRepository::wentWholeTo()` | The relinks name only the files one scan moved. A title split by two scans that ran apart, or one whose other files a removed library took away, would otherwise give its match to the title the last scan saw |
| Nothing is deleted, and the emptied title keeps every row | It stays for the usual offer to purge it |
| It runs after the identity pass, and again after a walk of the folders that changed during the scan, both before the connections read | A source that answers about a new title replaces the copy with its own answer |

A tag a connection's sync put on the emptied title is read again by that sync, as a fold leaves
it.

Each relink writes the title the file left and the line it is on down as a `title-handover` row of the
owed work ledger `scan_owed_work_items` in the transaction that moves the file, with the start of the scan and the
files it moved, and the hand-over works every such row, so the relinks of all the scans that left rows count together. A row
whose first title is left with no file is settled and deleted at the hand-over, and so is a row
whose title or line is gone. A row whose first title still holds a file waits, because a scan killed
partway may have relinked only some of its files, and a scan that walks the row's new title's
folder to the end deletes it once it has handed over what it owes. So a scan killed between its
relinks and its hand-over, or a hand-over that fails, leaves its rows, and the next scan hands
the matches over before its connections read. Tabularr can lose every row, because a lost row
costs only the hand-over of a scan that was stopped at that moment.

## Identity rows are durable

The identity chain is durable. It is derivable from file paths and metadata, because a scan
creates it automatically, and once created it is kept indefinitely, even when no live files
reference it. These rows are tiny, and keeping them is what makes file history and S01E01
identity survive a temporary absence.

The reason to keep them is file history. The right-click "History" modal groups
`media_files` versions by `media_item_id`. If the identity row is deleted its surrogate ID
can never be reused, so a restored or replacement file gets a fresh ID and the history
timeline breaks. Keeping the identity row means a file that disappears and later reappears,
or a whole path that is removed and re-added, reconnects to the same item ID, preserving
history and self-healing.

The same durability answers what the library held on a past date. `LibraryHistoryRepository`
lists the versions present at an instant, `created_at` at or before it and `deleted_at` after
it or null. It judges removal per item, so an item with no live version is removed, and its
last version's `deleted_at` and `deleted_reason` say when and why. A removed title keeps its
external IDs, which is what a rebuild adds it again by. History starts at the first scan and
restarts after a purge, and a file that comes back clears its absence. `FileRemovalWording` says
the reason in words for a list or report, and Export Library List writes these reads
to files a person keeps outside the app.

Identity rows are removed by user-confirmed purges in `LibraryDataPurger`. The
"Purge Scanned Data" action, `purgeByPath`, and `purgeByLibrary`, is gated behind a confirm
modal warning that history links will be deleted, and runs as the Purge Scanned Data system
task once the person confirms it. "Remove Empty Titles", "Remove Albums
Without Audio or Video", and "Purge Orphaned Files" run as that task too, with the titles the
person checked, and they remove the narrower sets
described under
[The one destructive path](#the-one-destructive-path-ref-counted-purge-scanned-data).

A person's Split Apart is the one other way. It removes only the empty items, episodes, and seasons
that the merge it undoes made, as [A title whose folder moved merges by
itself](#a-title-whose-folder-moved-merges-by-itself) says, so nothing a scan or a person made goes.

`IdentityDeleteMustUsePurgerRule` fences every way in. The
`MediaIdentityPurgeRepository::deleteOrphaned*()` methods may be called only from
`LibraryDataPurger`, and no class outside the identity repositories may write a raw
`DELETE FROM` against an identity table. `MediaIdentityRepository` writes one, when
`replaceItemEntryLinks()` rewrites an item's `media_entry_items` rows, and
`TitleMergeRepository::deleteMadeIdentity()` writes Split Apart's.

`MediaFileRepositoryCleanupTest` pins that `deleteOrphanedMediaTitlesInScope()` stays
deleted. That method ran the orphan sweep from the per-scan cleanup path, so every scan purged
identity for titles whose files merely happened to be absent that run. It is the reason the
rule exists, and the reason it fences call sites rather than the `DELETE` statements
themselves, because those statements are correct and ref-counted and what must stay scarce is
who may invoke them.

Four resolver rules keep a file from minting identity it does not own.
`MediaItemIdentityResolver` asks whether a file carries media before it takes the series and
music entry branch, so a companion such as `Show - S01E11 - Name.mkv.part` or a stray subtitle
never creates an episode or a track. `ScanTitlePathCache` does not memoize the title path of a
file at title depth, because such a file is its own title. A file no library owns has an empty
title path, and it is refused wherever identity is resolved, so no new file joins the pathless
`media_titles` row, whose `title_path = ''` names no folder and no file. A fourth, in a music
library, keeps a file that is neither audio nor video from making a title, as [A file without a
title](#a-file-without-a-title) describes.

| Where | What it does with an empty title path |
|---|---|
| The scan pipeline | Refuses the file, and the next scan indexes it once a library covers it |
| `MediaItemIdentityResolver::resolveTitleId()` | Returns ID 0 without reading or writing a title |
| `LiveFileRegistrar::register()` and `insertNewFileRow()` | Write nothing and return no row |
| The batch loop | Skips the file before a `TaskRunFile` exists and counts it as outside every library. A task declaring `acceptsOutsideLibraryPaths` takes it as an item with no identity, which registers nothing |

On the reference library that row holds 1,041 live files under trees no configured library
covers, all written before the task paths refused them. "Purge Orphaned Files" removes it
with its identity and every file on it. Settings, Status counts those live files and links to
the purge.

### Sonarr creates file-less entries

A `media_entries` row with no file is a first-class state rather than a leftover. The
Sonarr sync creates the volume and entry ordinals for every episode the series reports,
whether or not the app holds a file. `MediaManagerSatelliteRepository::upsertEpisode()` is called
with `$createIdentity = true`, and the seasons sync does the same through
`findOrCreateVolumeId()`, so an announced but empty season can still carry `monitored`.

The reason is the "Entries Missing" and "Completion %" columns, computed by
`CalculatedFieldCatalog` as `title_entries − title_filled`. While `media_entries` could
only contain entries that had files, those two were identical by construction and every
title in the library reported 0 missing and 100 % complete. The unaired and
not-yet-downloaded episodes are the rows those columns need.

The scope is Sonarr only. `$createIdentity` defaults to false and every other caller leaves
it there. Music is the case that matters, because the same method backs the Lidarr track
sync, and creating there would mint an entry for every track of every album an artist ever
released, which is a far larger dataset than the episodes of a show the user already
follows. Radarr is unaffected, because movies are title-level and have no entries.

This reverses an earlier removal, where the find-or-create left 54,000 unreachable series
entries. What makes it safe is that the reason it hurt was fixed in between:
`purgeFileIds()` widens its candidate set to the file-less entries and volumes of the
titles in scope, described in "The candidate set is the scope" below, so these rows are
reaped with everything else rather than surviving forever.

Two consequences follow:

- Backfill needs a forced pass. A plain scan's sync is scoped to changed titles, so
  historical unaired episodes appear only after a Servarr force sync.
- Global search surfaces them. `MetadataMergeService` materializes `mediamanager_entries.title`
  into `media_entries.name`, which feeds the `fts5_search_entries` index, so an episode the
  app holds no file for can appear in search results. That is a behavior change rather than
  a bug.

### A video named in absolute numbers joins Sonarr's episodes

A video named in absolute numbers alone, as `Show - 076 - Title.mkv`, names no season, so the scan
creates no episode for it. `AbsoluteEpisodeName` reads its numbers under both episode notations, with a
season folder or without, and `MediaIdentityRepository::findEntriesByAbsoluteNumbers()` finds the one
episode of the title that holds each number, which only Sonarr gives a file-less episode. The video
joins those episodes, and a number that no episode holds, or that two hold, leaves the video on a
line that links nothing, because a guess would mint an episode nobody numbered. A name that numbers its
episode another way before the three digits, by a date, as `1x05`, or with an episode word, holds no
absolute number, because the digits then begin the episode's title, as in
`Show - 2019-05-01 - 100 Days In.mkv`. A number of four digits is read only where Sonarr holds
it, through `AbsoluteEpisodeName::longOf()`, because a year or a resolution such as 1080 is four
digits too. So `Show - 1001 - Title.mkv` joins the episode Sonarr gave the absolute number 1001,
while `Show - 2019 - Title.mkv` and `Show - 1080 - Title.mkv` join nothing in a series whose
episodes stop below those numbers.

- A scan that finds the video after Sonarr's sync wrote the numbers joins it at once, through
  `MediaItemIdentityResolver`. A side file names the line of its video and creates nothing.
- A scan that finds it first leaves its line without links, and Sonarr's episode sync calls
  `AbsoluteEpisodeLinks::linkTitle()` once it has written the series' episodes, which joins each
  video of the title on a line without links whose name gives numbers the episodes hold. The line
  is kept, so its history stays one timeline, and its side files follow it.
- Without Sonarr nothing holds the numbers, so such a video links nothing and gets no NFO file.
- A video joined so is shown at the numbers its name gives a player: the season of its season folder,
  or season 1 without one, and the absolute number as the episode. `AbsoluteEpisodeName::shownAs()`
  says so for `NfoTargets` and `NfoJoin`, as [NFO_FILES.md](NFO_FILES.md#what-is-written) describes.

### A media server's numbers

A media server's episode row attaches to the episode that holds the file it describes, and never
creates or links identity. Its numbers name the episode when the file's item sits on it, and an
episode or a track whose item sits alone on one entry, which holds no other item, takes the row
whatever number the server gives it, because that entry is the episode the server describes. The
row keeps the server's own season and episode numbers, which an NFO file or an absolute order makes
differ from the file's name, and changes no number of the episode itself. A file of several episodes,
or an episode whose entry holds a second item, takes no row the server numbers differently, so no
episode carries another episode's name. A server gives a file named by its air date no episode number at
all where it finds no episode by that date, and such a row names no other episode, so a file of several
episodes keeps it on the first. A server such as Plex lists a file of two episodes, such
as `S01E01E02`, as two leaves that share the file, and when the app reads that name as one episode,
the leaf of the second episode finds the file's single entry. It takes that entry only while no row
of the same connection on it names the entry's own number, and the leaf that names the entry by its
number removes such a row when it arrives later, so the first episode never shows the second
episode's name or watch state whichever leaf comes first. A read of those rows that fails takes
nothing. `MediaServerSatelliteWriter::selectCanonicalEntry()` holds the rule, and [MEDIA_SERVERS.md](MEDIA_SERVERS.md#an-episode-or-a-track-the-server-numbers-differently)
says what the walk counts.

### The one destructive path: ref-counted "Purge Scanned Data"

`purgeByPath` and `purgeByLibrary` delete the identity of the files they purge. Two libraries may
name folders one inside the other, so `purgeByLibrary` gives each title to one library by the
longest matching path, and `purgeByPath` leaves out every configured path inside the one it
purges, with its files, its titles, and its first scan, as removing a path without a purge keeps
them. The narrower user-confirmed purges run through the same routine:

| Action | Identity it deletes |
|---|---|
| "Remove Empty Titles", `purgeTitlesEmptiedByMoves()` | Titles whose every file was soft-deleted as moved or renamed, leaving out each one that holds a person's tags or choices unless the person checked it, and titles with a folder that hold no file row at all and no tag or choice of a person, as a scan leaves a title whose every file it placed in another title |
| "Remove Albums Without Audio or Video", `purgeTitles()` through `AlbumsWithoutMediaCleaner` | The albums a person checks among those that hold a live file and never held audio or video, with every file record on them. The cleaner checks the checked albums again inside the purge's transaction, and one that gained a track rolls the purge back |
| "Purge Orphaned Files", `purgeOrphanedFiles()` | Titles whose `title_path` is empty, with every file on them, library files included. An ordinary orphan keeps its identity |

A title with an empty `title_path` is safe to delete because nothing can resolve to it. The
resolver and the registrar refuse an empty title path, so its identity has no file to
reconnect, and a library file that was on it is registered under its own title by the next
scan. An ordinary orphan keeps its identity so that a re-added library reconnects to it.

Every one of them deletes with `NOT EXISTS` subqueries, so a shared row is removed only when
it has no remaining references:

- `DELETE FROM media_entry_items WHERE media_item_id IN (...)` (the junction links first)
- `DELETE FROM media_items WHERE ... AND NOT EXISTS (SELECT 1 FROM media_files ...)`
- `DELETE FROM media_entries WHERE ... AND NOT EXISTS (SELECT 1 FROM media_entry_items ...)`
- `DELETE FROM media_volumes WHERE ... AND NOT EXISTS (SELECT 1 FROM media_entries ...)`
- `DELETE FROM media_titles WHERE ... AND NOT EXISTS (media_items / media_volumes / media_entries)`

The purge order runs from child to parent: junction links, then items, then entries, then
volumes, then titles. At each layer the rows hanging off a genuinely orphaned candidate,
meaning credits, tag assignments, the `nfo_*` rows, and the `mediamanager_*` and `mediaserver_*` satellites, are
deleted immediately before their parent. Foreign keys are enforced with no cascades, so a
dependent left behind would abort the purge's transaction rather than leak. The result
counts are reported as `entries_deleted` and `volumes_deleted`.

The per-file rows go before the files, in step 3 of `purgeFileIds()`: the events, the
MediaInfo snapshots in `media_file_snapshots`, the processed-file memory, and the track edit
records in `task_track_reverts`, which have nothing left to write back to. The checksums in
`media_file_checksums` go in `MediaFileRemovalRepository::deleteFilesByIds()`, right before their
rows, because a checksum describes one version of a file. The trash records in `task_trash_copies` and `media_file_trash_entries`
stay. They carry their own paths and no foreign key, and the copies sit in the trash until Empty
or retention removes them. The step first copies what Settings, Trash reads from the file row
onto its `media_file_trash_entries` row.

#### A scope purge runs as a job, a batch at a time

`purgeByPath`, `purgeByLibrary`, and `purgeOrphanedFiles` never run inside a web request. Every
page that starts one queues `PurgeScannedDataSystemTask` through `PurgeScannedDataLauncher` and
follows the job, because the purge of a library of 300,000 files takes minutes. The task
conflicts with every scan and every task that writes a connection's rows, so no scan of the
library adds a file while its purge runs. Delete Library, Delete Path, and a work folder's
Remove ask the same task to remove the library, the path, or the work folder once the purge
succeeds, because the purge finds a library's files through the library's own paths.

The purge's memory stays the size of a batch, whatever the size of the scope.
`PurgeWorkTables` keeps the scope in three TEMP tables of the purge's connection, the files,
their items, and their titles, which the stage methods of `MediaFileRemovalRepository` and
`MediaIdentityPurgeRepository` fill with `INSERT ... SELECT`, so no list of IDs passes through
PHP. The purge then takes `SettingsRegistry::PURGE_FILE_BATCH` files at a time, each batch in
its own transaction, and `SettingsRegistry::PURGE_TITLE_BATCH` titles at a time, each title
with its items, entries, and volumes in one transaction. `LibraryDataPurgerMemoryTest` holds
the bound: a purge of 30,000 files grows the peak memory by less than a megabyte more than a
purge of 1,000.

A purge stopped partway leaves every identity row whole. The file batches go first, and a file
row's deletion takes nothing from the identity chain, because an item without a live file is
the state a missing file leaves. The titles go only after every file is gone, and a title
batch deletes each title with all of its items, entries, and volumes, so a title is either
whole or gone. A run stopped between batches, by a person or by a stop of Tabularr, reports
what it removed, and a second purge of the same scope finds the rest.

The narrower purges in the table above name their titles up front and keep one transaction,
because each is a few titles and the cleaner that starts it checks them again inside it.

#### The candidate set is the scope, not just what the files pointed at

Ref-counting alone does not empty a purged scope. Walking outwards from the purged files
reaches only identity rows some file referenced, and the metadata sources create many that
no file ever matched: an unaired Sonarr episode, a season holding only those, an item left
file-less by an earlier hard delete. Each survives that walk, and each then keeps its title
alive on the title's own `NOT EXISTS` guard. A real library purged to zero files kept 3,500
titles, 4,900 volumes, and 55,000 entries, with every satellite row on them.

Those leftovers are not inert. A later plain scan re-links the surviving entries, but
`MediaManagerSatelliteRepository::findTitlesNeedingSync()` skips any title whose leftover
`mediamanager_titles` row still carries a `remote_updated_at`, so the re-discovered files never
get their `mediamanager_files` back and Servarr columns stay blank until a forced pass. Plex,
Jellyfin, and Emby self-heal here, and Servarr does not.

`purgeFileIds()`, and a scope purge's title batches, therefore widen the candidate set twice
before deleting, and reap once after:

1. Every `media_items` row of a candidate title, which catches strays already file-less,
   and which the `NOT EXISTS media_files` guard still protects if shared.
2. Every `media_entries` and `media_volumes` row of the candidate titles that kept no item
   at all, which catches everything no file ever matched.
3. Every `people` row with no `media_title_people` or `media_entry_people` credit left.
   Otherwise Prune History and Logs reaps the shared vocabulary, for a person no credit has named
   for `SettingsRegistry::UNLINKED_PERSON_GRACE_HOURS` and for a person a metadata provider
   alone named, once the provider's credits expire or a person marks the title as not on that
   provider. A purge that emptied a library left about 152,000 dead rows behind, reported as
   `people_deleted` in the result.

A title that kept an item is the safety property. An item survives only while a live
`media_files` row points at it, so a title still holding one belongs to a library that was
not purged, and its skeleton, file-less entries included, is left alone.
`LibraryDataPurgerTest` asserts both directions.

## `media_files.media_item_id` is nullable

`media_files.media_item_id` is nullable in the schema, `CurrentSchema`. A live row has no item
when its file has no title, which the next section describes. "Purge Scanned Data" deletes the
file rows it purges in the same transaction as the ref-counted identity delete, so no row is left
pointing at an item that delete removes.
Everywhere else the link is preserved, including when files go missing and when a library or
path is removed from the configuration.

Foreign-key enforcement, `PRAGMA foreign_keys = ON`, is active everywhere.

## A file without a title

In a music library only audio and video make a title. A picture, an nfo, a cue sheet, or a file
type nobody knows joins the album whose folder holds it, and otherwise is a file without a
title: a live row with no item. An artist folder holds no album, so its `artist.nfo` and
`folder.jpg` have none. On a Movie path a file kept loose that is neither video nor audio joins
the film kept loose whose name it starts with, as
[A side file of a film kept loose joins the film's title](#a-side-file-of-a-film-kept-loose-joins-the-films-title)
says, and otherwise is a file without a title too. Every other file makes a title, as before, so a
poster in a movie folder with no film is still the movie, and a path of the Other type makes a
title of each file kept loose in it, except a side file that joins the video whose name it starts
with.

`TitleMakingFileRule` decides it. Audio and video are `FileTypeService`'s list plus the
extensions a person added to the `audio` and `video` extension groups, through
`AudioVideoExtensions`. A person's groups add to the list and never remove from it.

| Moment | What happens |
|---|---|
| A scan, the watcher, or a task registers the file | `MediaItemIdentityResolver::resolveTitleId()` finds the title at its title path and creates none, and `LiveFileRegistrar` inserts the row with no item. No media manager read is owed for its folder, and the changed-title ledger does not take it. |
| A title is created or moved to the file's folder | `UntitledFileAdopter` joins every file without a title below it, inside the same write, with the item a scan gives it. A film kept loose takes the side files beside it whose names start with its own. |
| A plain scan meets the file unchanged | `LiveFileSnapshot::isUnchangedWithoutTitle()` answers from memory, so it costs no query. A title held by a live row of the snapshot sends it to the slow path, which joins it. |
| A title path the file resolves to no longer holds a title | A relink leaves the row with no item. |
| A task replaces the file, as Fix Subtitle Files does a subtitle whose film is not there | `MediaFileLifecycleRepository::replaceProcessedFile()` closes the row and inserts the new one with no item either, and the replacement is recorded as for any file. Only a source row that is gone records nothing. |

The order of arrivals does not change the outcome. `MusicFilesWithoutTitleTest` plays random
orders of file arrivals, watcher scans, plain scans, and rewrites, and each ends with the titles
one fresh scan gives.

A title keeps a picture it holds when its tracks go missing, because identity is durable. A file
without a title is in the table, search, the detail panel, the API, and Export Library List with
empty title columns.

A removed file without a title has no item to judge its removal by, so `LibraryHistoryRepository`
judges it by its path: it is removed when its path's last version has no title and no version at
the path is live. List Library File History lists it among the removed files.

An album an earlier scan made of pictures alone stays, as every identity does. "Remove Albums
Without Audio or Video" on the Database settings lists such albums, those that hold a live file
and no file of audio or video, live or removed, and removes the ones a person checks.

## A location change keeps every row

[Change Media Location](../site/content/manual/system-tasks/change-media-location.md) rewrites `media_files.file_path`, `media_titles.title_path`, and the
other stored paths under one location in place, through `MediaLocationMover`. No row is
created or soft-deleted, so every `media_file_id` keeps its MediaInfo, its media server and
media manager matches, its events, its trash record, and the backup copies its task runs kept. A rename is a change to the file and
inserts a new row, while a location change is a change to how this machine reaches the file.

Changing a library path in its dialog without this task still retires the old path. Its
files are soft-deleted with `library_path_deleted`, and the next scan indexes the new path as
new rows. [PATHS.md](PATHS.md) describes the move.

## A file behind a linked folder has one stored path

A file below a symbolic link or a Windows junction inside a library is stored under the link's
path when no library holds the link's target, and under the target's own path when one does.
A full scan, a sliced scan, a targeted scan of either spelling, and a watcher event all store
that one path, so one file never gains a second row by being reached two ways.
LIBRARY_SCAN_CONTRACT "A linked folder is walked under one path" states the walk's rules.

Renaming or moving a file behind a link keeps its item, as any rename does. When Sonarr or
Radarr renames a linked title folder, they rename the link and leave the target's name alone,
measured on Sonarr 4.0.20 and 5.0.0. The app's folder rename dialog does the same. [Move Files](../site/content/manual/manage-tasks/move-files.md)
renames the link once, and each file's row moves to the new path with its item, as a move does.
Only a folder the dialog renames in place gets this, and a library root that is a link is moved
file by file. The rename moves every file below the link at once, so with the file use check on,
one file in use defers the file that would rename the link, and no file moves while its row
stays at the old path.

A real folder the dialog renames can hold a linked folder, such as a season on another drive.
That link moves as a link to its place under the new name, as a rename of the whole folder
carries it, and its files stay on the target's device. A link whose relative target names a
place inside the renamed folder would reach nothing from there, so its files move one by one.

## Deleted-reason values

Two `deleted_reason` values cover library and path deletion:

| Constant                             | Value                  | Meaning                                          |
|--------------------------------------|------------------------|--------------------------------------------------|
| `DeleteReason::LIBRARY_DELETED`      | `library_deleted`      | Entire library removed; all its paths gone.      |
| `DeleteReason::LIBRARY_PATH_DELETED` | `library_path_deleted` | Single path removed from a still-active library. |

All the constants live in `App\Library\Files\DeleteReason`, and a new call site
references one rather than a string literal.

Existing reasons: `missing`, `moved`, `renamed`, `changed`, `rolled_back`, `duplicate_live_path`,
`restored_from_missing`, `trashed`, `folder_trashed`, `processed`, `consumed`, `joined`,
`media_manager_upgraded`, `upload_replaced`, `excluded`.

A row soft-deleted as `processed`, `changed`, `renamed`, `moved`, `consumed`, `joined`,
`media_manager_upgraded`, or `upload_replaced` is a file a newer version replaced, so the file
stayed in the library. A title that no source dates takes the oldest modified time of its live
files and of these rows, which `CurrentSchema::ADDED_DATE_SUCCEEDED_REASONS` lists, so a task
that rewrites the title's only file leaves the title's date as it was. When a scan marks a task's
original `missing` before the task records its replacement, `replaceProcessedFile()` gives the
row the replacement's reason, because the file did not leave the library.

## What each cleanup path touches

| Path                                                                 | `media_files`            | Tier-1 satellites (see below)   | Identity rows             | `media_item_id` link       |
|----------------------------------------------------------------------|--------------------------|---------------------------------|---------------------------|----------------------------|
| A scan finds a file missing, `finalizeMissingFiles` | Soft-deleted | Purged, tier 1 | Kept | Kept |
| A scan finds a file changed at its own path, `applyChange` | Old soft-deleted, new row | Old snapshotted and purged, new read again | Kept | Inherited by the new row |
| A library or path is removed, `LibraryPathDeletionCleaner` | Soft-deleted | Purged, tier 1 | Kept | Kept |
| A path moves to another library, Move to Library or one save of the libraries | Kept live, `library_id` set to the other library | Kept | Kept | Kept |
| A task replaces the file, `processed`, `replaceProcessedFile` | Old soft-deleted, new row | Old snapshotted and purged, new repopulated | Kept | Inherited by the new row |
| A task moves or renames the file, `recordFileMoved` | Old soft-deleted, new row | MediaInfo moved onto the new row while the file's size, modified time, and extension are the ones it was read at, except the mark of a read that timed out, which does not go along into another folder; otherwise as a replaced file. A read the new row holds already, as from a scan that met the file first, stays where it is the better one | Kept | Inherited by the new row |
| Purge Orphaned Files, `LibraryDataPurger::purgeOrphanedFiles` | Hard-deleted | Purged | Kept, except titles with an empty `title_path` | Not applicable, the row is gone |
| Purge Scanned Data, `LibraryDataPurger::purgeByPath` and `purgeByLibrary` | Hard-deleted | Purged | Deleted, ref-counted | Nulled first |
| A merge of a title whose folder moved, `TitleMerge` | Kept, moved onto the kept title's items | Kept | Kept, the merged title marked | Moved to the kept title's item |

A path moved to another library in one save is not removed, because the library it joins still
configures it. The save gives that library the path's own `library_paths` row, so the path keeps its
first scan, its media servers, and its row ID, and the affinity recompute sets `library_id` on
every file under it, reading only the files under the paths the save changed. Settings, Libraries
offers Move to Library on each path's menu, which answers before that recompute and runs it once
the answer is sent, because it writes every file under the path. That save leaves config.json
unstamped until the recompute ends, so a process that stops in between has the next start's sync
point every file at its library, as it does after a hand edit. A config.json edited by hand that
moves a path in one edit does the same at the next start, where the bulk deletion guard counts none
of the path's files when a library that already exists takes the path.

Only user-confirmed purges remove identity rows: "Purge Scanned Data" for its scope,
"Purge Orphaned Files" for the titles with an empty `title_path`, and "Remove Empty Titles" and
"Remove Albums Without Audio or Video" for the titles a person checked. A merge removes none.
`RegenerableFileDataCleaner` coordinates the Tier-1 purge that all of them share, covering
`mediainfo_*`, `mediamanager_files`, `mediaserver_files`, and `media_file_releases`, and it is the
single place that table list lives. A release row a person edited stays with a soft-deleted file,
and only a purge above that deletes the file's own row takes it.
[FILE_RESTORATION.md](FILE_RESTORATION.md#satellite-data-of-a-revived-row) says what a file that
returns gets back.

A media server's title row is not a Tier-1 satellite, because it describes the title and not a file.
A scan that finds files missing leaves it, and a read of the server removes it only once the server
no longer lists the title, so a title whose every file is missing keeps the row of each server that
still lists it, and the library scan Tabularr sends that server afterwards names the title's folder
wherever the server reads that folder alone.
[MEDIA_SERVERS.md](MEDIA_SERVERS.md#how-the-app-reads-a-server) says how a read keeps it.

A version with a successor keeps its curated MediaInfo in `media_file_snapshots` for
`history.mediainfo_retention_days`, written by `MediaInfoHistory::keepReplaced()` before the
Tier-1 purge runs. A task's replacement, a scan's changed file, a restore's retired
successor, a task output a media manager upgrade replaced and a file an upload overwrote take
one. The last two keep their MediaInfo until the next scan of their folder purges it, so they
take theirs when they are retired. A video a scan finds missing takes one when another video of the same
media item came in its place, as an upgrade under another name does, which
`LiveFileSnapshotRepository::missingButReplaced()` tells. Any other missing file, a duplicate row, and a
removed path have no successor and take none. A snapshot is not part of the identity chain, and the Maintenance sweep that
expires it never touches a version.

Deleting identity rows also fires the FTS triggers on `media_titles`, `media_entries`, and
`people`, and those need the opposite of a delete. The search indexes are external-content,
so FTS5 records each removal as an appended delete marker rather than erasing the posting.
A purge therefore empties the index while making it physically larger, and `VACUUM` cannot
recover the pages because they never reach the freelist. Purging every library once left
65.3 MB of a 68.6 MB database file behind three indexes reporting zero rows.
`SearchIndexCompactor::compactAfterRemoving()` runs after the purge transaction to reclaim it.
It counts each index's table before the purge and after it. An index the purge removed rows
from is merged with FTS5's `optimize`, and one it removed 95% or more of its rows from is
rebuilt with `rebuild`, whose cost follows the rows left.

| Share of the rows removed | `rebuild` of the four indexes, against `optimize` |
|---|---|
| 0.1% | 12 times as long |
| 50% | 7 times as long |
| 95% | about the same |
| 100% | a sixteenth as long |

Measured on a large library, where `optimize` took about the same time at every share.
`optimize` also leaves the smaller index at every share below 100%, and both pass FTS5's
`integrity-check` against the table and find the same rows. `DatabaseOptimizeSystemTask`
rebuilds every index before its vacuums, which also repairs any drift between an index and
its table.

The task-replacement row is the processing transition rather than a cleanup. A
`mutatesFiles` task that rewrites or renames a file in place installs through
`FileInstaller`, and `OutputFileReconciler` records the hop from the old row to the new one,
which the next section covers. The new `media_files` row inherits the old row's
`media_item_id`, so history stays one timeline.

## The per-file change log (`media_file_events`) and stale-target resolution

Every identity transition a task produces is also written to `media_file_events` by
`MediaFileEventRepository`, a durable per-file change log that outlives per-run history
pruning. Those transitions are a content replacement or rename from an old row to a new
one, a Move, a Trash, and an in-place edit. The log powers two things identity durability
alone cannot:

- The file-history modal reconstructs what happened to a file by grouping its events.
- `StaleTargetResolver` re-resolves a task target whose path no longer exists on disk to the
  current live file for the same durable identity, using database identity rather than a
  name guess. It walks `media_file_events` forward from `media_file_id` to
  `new_media_file_id`, one hop at a time. That is what lets chained Sonarr and Radarr
  webhook tasks for the same import path keep working after the first task renamed the
  file. Without a recorded event the second task targets a dead path and finds 0 files.
  Recording the transition, through the `FileInstaller` and `OutputFileReconciler` contract,
  is therefore what keeps the chain resolvable. See
  [FILE_TRANSFER.md](FILE_TRANSFER.md).

There is deliberately no automatic identity cleanup during a scan. An identity row with no
live files is normal and expected, because new files for that title or episode may appear
later and must reconnect to the same ID.

### Title tags follow the durable title identity

Title tags are assigned to `media_titles.id`, not to a path or an individual file. All
files, volumes, and entries beneath the title therefore share the same effective tags,
and a rename or move keeps those assignments intact.

Ordinary scans and missing-file cleanup never remove title-tag assignments. A temporarily
empty title remains a valid durable identity and may reconnect to files later. The explicit
library-data purge is the lifecycle boundary: when it confirms that a `media_titles` row is
truly orphaned and deletes that row, it deletes the corresponding `media_title_tags` rows
first so the foreign-key relationship remains explicit and auditable.

## Self-healing after a missing file or removed path returns

When a previously soft-deleted file reappears, or its path is re-added and scanned, the
scanner revives the existing `media_files` row by matching on path, size, mtime, and edge
hash. The row kept its `media_item_id`, so it reconnects to its original identity
automatically and history is preserved.

`relinkRestoredFileIfNeeded()` and the scanner's `resolveItemIdentity()` helper, which
delegates to the current entry and part resolver, handle fallback registration for rows
whose link is `NULL`, such as legacy data or a file re-added after a full purge. The
resolver then matches the surviving identity by `title_path`, with its season and episode,
so even a mis-edited title depth that is later corrected re-resolves to the same durable
identity row.

A title folder exception moves files between titles the way a corrected title depth does.
The next scan resolves each file's new `title_path`, and a file whose path, size, and mtime
are unchanged is relinked to the new title through `ScannedFilePipeline::applyRelink()`. No
`media_files` row is created or soft-deleted. The title the files leave, such as `TV/Kids`,
stays as a durable title with no files, and only a user-confirmed purge removes it, as
[The one destructive path](#the-one-destructive-path-ref-counted-purge-scanned-data)
describes. LIBRARY_SCAN_CONTRACT "Title folder exceptions" describes the setting.

### A brand-new file reuses existing identity too

This is not only for revived rows. When a scan finds a genuinely new file, through
`insertNewFile()` and `LiveFileRegistrar::insertNewFileRow()`, identity resolution is
find-or-create at every layer through `MediaItemIdentityResolver`. The insert itself starts with
the live row of the file's path, read inside the caller's write, and returns that row rather than
add a second one, because a library scan decides that a file is new when it walks the folder and
writes the file later, while a task such as Write .plexmatch Files may register the same file in
between:

- `findTitleByPath($titlePath)` reuses the existing `media_titles` row when the path
  matches, and creates one only if it is absent. A read the database does not answer is a
  failure, never an absent title, so the resolver refuses the file with ID 0 and creates
  nothing, because the folder may hold a title the read could not find.
- `findOrCreateMediaVolume($titleId, $season)` reuses the existing volume, meaning the
  season or disc, for that `(title, number)`.
- `findOrCreateMediaEntry($titleId, $volumeId, $episode)` reuses the existing entry, meaning
  the episode or track, for that `(volume, number)`.
- `lineOf($place, $now)` continues a line of the place's complete ordered entry set and part number, of
  its film and part number, or of its extra, that holds no live video or audio file, and otherwise makes
  a new line there, as [A line per file](#a-line-per-file) says.

A file that replaces another of its episode, such as an upgrade whose old file a scan closed
before, therefore continues that file's line and appears in its History, and a second copy of the
episode gets a line of its own and appears in the first one's History under the other files of the
episode. This works because the identity rows are never auto-deleted.

### On-the-fly registration is episode-aware too

The library scanner is not the only thing that creates identity. When a task touches a file
that is not yet tracked, such as an output it just produced or a file it was pointed at
directly, `LiveFileRegistrar::register()` registers it on the spot. A file in the output temp
folder is left alone, because it is a task's output that waits in Staged Files, which no scan
reads either.

Both entry points share one insert core. `LiveFileRegistrar::insertNewFileRow()`
resolves the title and the item through `MediaItemIdentityResolver` and writes the
`media_files` row, so a task-registered file and a scan-discovered file land on identical
identity. The resolver applies the same rules whatever the caller: a series file resolves
its `SxxExx` to the line of its episode, an unresolvable series file gets a line of its own that
links nothing, a film's file a film's line, and a side file a line of its own that names its video.

Music entries come from tags on both paths. `MediaKindEntryParsers` reads entries from a
series name only, so a music file gets a line that links nothing from the scan and from a task alike,
and `MusicTagIdentityRefiner` links it to its disc and track once mediainfo has read its tags.
The refiner weighs the file name and the media servers too, for the whole album at once, as
[METADATA_SOURCES.md](METADATA_SOURCES.md#a-songs-disc-and-track) describes. An item holding
two songs is never relinked, and an untagged music file stays on its line without links. A cover has
a line of its own, which names no song, so it stays with the album when a song takes its track, and a
lyrics file that names its song follows the song onto the track. Its Parse State is Companion, and a
changed cover is a new version on its own line.

A task can be handed a file that was renamed or moved after the last library scan. Before
`LiveFileRegistrar::register()` takes a file no scan has met as new, it asks
`FileChangeClassifier::goneSourceOf()`, the rule a library scan finds a renamed or moved file by,
whether a live row lists a file that is gone and has the same size and edge hash. When one does, the
old row is closed as renamed or moved, the new row continues its line through `insertNewFileRow()`
with the old row as its own, and the release facts and the MediaInfo follow it, as a scan keeps them,
so the file never has a second live row with a line of its own until the next scan. The question
costs two reads of an index for each file that is new to the library, and nothing for a file the
library already lists. A copy whose source is still at its path is a new file, as for a scan.

#### A whole album in one file

An album ripped to one audio file has a cue sheet beside it that lists each track with its number,
its title, and the file that holds it. `MusicTagIdentityRefiner` reads the cue sheet through
`CueSheet` before it weighs tags, and links the one file to every track the sheet lists, each at the
position of its track, on the disc the sheet's `REM DISCNUMBER` names or the first disc, so the file
is the version of each song it holds. A track it creates takes its title from the sheet, and a track
that already has a title keeps it. The people the file's tags name are credited on every track the
file holds. The cue sheet's own line names the audio file's line, so the sheet goes with the file. A sheet is read when a scan reads the MediaInfo of a file of its album,
and when `CompanionItemReclaimer` finds a cue sheet that a scan registered after the audio file. A
cue sheet beside several audio files, one per track, lists one track for each file, so it decides
nothing and the files' tags decide their tracks as before. A sheet that names a file the album does
not hold, that lists fewer than two tracks, or that lists one track number twice links nothing.

#### Two releases in one album folder

A track is the song, told apart by its edition as well as its disc and number. An album folder can
hold two releases of the album, such as the original and a deluxe edition, whose songs share track
numbers, so each disc has an edition, `media_volumes.edition`. It is empty for every season and film
and for the release that holds most of an album's songs, and the unique key of a disc,
`idx_media_volumes_title_number`, is its title, its edition, and its number. When two songs that
`AlbumTrackNumbers` gives one disc and number come from different releases, `AlbumEditions` keeps
the song of the release that holds most of the album's songs on the album's own edition, a tie going
to the release found first, and gives each other song a track at the same disc and number on its
release's edition, named by its MusicBrainz release ID, else by its album tag. Songs are told apart
by their release IDs when every song at the place has one, else by their album tags compared without
case, and are left together otherwise, so two copies of one release share a track. A song of another
release that holds a place of its own stays on the album's own edition. A track a song left for its
release's edition takes back the staying song's title and MusicBrainz IDs where it had taken the
leaving song's. Lidarr reads the album's own edition, and a song's media server rows follow it to its
track. The schema step V360 gives each song of another release that shared a track before a track of
its own on its release's edition, as a scan places it. Such a move keeps no link history for the song
or its side files, in V360 and in the scan, because the track it leaves was the merge of every release
onto the album's tracks rather than a track the song was on, so the song's History lists only its own
release's track. Every other move keeps the link it leaves, as [History by identity](#history-by-identity)
says, and V364 takes out the links an install built between V360 and V364 kept for such a move.

A third caller uses the same episode-aware path. `OutputFileReconciler` uses it when a task
declares an `OutputKind::AddIndependent` output. A produced file that is a distinct piece of
media, such as the per-episode files `SplitMultiEpisodeFile` cuts out of one multi-episode
source, resolves its own `media_item`, so the reconciler registers it through
`LiveFileRegistrar::register()`. `OutputKind::Add`, which covers a subtitle sidecar and the
like, registers the produced file with the source's identity: a side file gets a line that names the
source's video, and a video or audio file a line of its own linked to the same episodes, as [A line
per file](#a-line-per-file) says. Choosing `Add` for a split would give both episodes one item, which is why the split declares
`AddIndependent`. See [FILE_TRANSFER.md](FILE_TRANSFER.md).
