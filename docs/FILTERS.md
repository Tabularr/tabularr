---
covers:
  - src/Web/Services/MediaFilterRuleResolver.php
  - src/Web/Services/TempFilterRuleParser.php
  - src/Web/Services/MediaResultLayoutComposer.php
  - src/Web/Query/FilterConditionBuilder.php
  - src/Web/Query/MediaTableSearchCandidates.php
  - src/Web/Repositories/SearchFileEstimate.php
  - src/Web/Query/FilterRuleReader.php
  - src/Web/Services/FilterRuleText.php
  - src/Web/Query/FilterValueConditions.php
  - src/MediaTable/Fields/FilterValueParser.php
  - src/MediaTable/Fields/FilterDate.php
  - src/Web/Query/LinkedRowFilterConditions.php
  - src/Web/Query/ChildScopedPredicate.php
  - src/Web/Query/FilterReach.php
  - src/Web/Query/TrackFilterConditions.php
  - src/Web/Query/FilterSetMaterializer.php
  - src/Web/Query/AdditionalFilesMaterializer.php
  - src/Web/Query/FilterMembership.php
  - src/Core/Database/Changes/ConnectionChangeProbe.php
  - src/MediaTable/Presets/AdditionalFiles.php
  - src/MediaTable/Presets/FilterValueCheck.php
  - src/MediaTable/Presets/FilterValueChoices.php
  - src/MediaTable/Presets/FilterValueChoicesReader.php
  - src/MediaTable/Fields/TrackPosition.php
  - src/MediaTable/Fields/FieldValueNames.php
  - src/MediaTable/Fields/EpisodeOrdinal.php
  - src/MediaTable/Fields/FieldComparisonCatalog.php
  - src/MediaTable/Fields/FieldComparisonRuleValidator.php
  - web/assets/js/app/filter-builder.js
  - web/assets/js/app/temp-filter.js
  - web/assets/js/app/filters.js
  - web/assets/js/app/table-options.js
  - web/assets/js/app/table-footer-count.js
  - web/assets/js/app/episode-ordinal.js
  - web/assets/js/app/library-scope.js
  - src/Library/Files/LibraryOfPathSql.php
  - src/MediaTable/Presets/LibraryRuleReferences.php
---

# Filters

A filter narrows the media table to the files its rules match. The rules come from the
selected filter preset and the temporary filter, the server compiles them into one bound SQL
condition, and the Also Show menu can add the files around each match. This document covers
the rule shape, how rules combine and compile, field comparisons, Also Show and the temporary
filter.

## Rules

A filter preset stores `{rules, additional_files}`: its rule list and its default Also Show
mode. A rule is one object.

| Key | Holds |
|---|---|
| `source` | A group of `MediaTableMetadata::masterFilterCatalog()`, such as `video` or `file` |
| `field` | A field of that group |
| `operator` | One of the field's operators, such as `eq`, `contains`, `gt`, or `is_null` |
| `values` | A list of strings, empty for `is_null`, `is_not_null`, and a field comparison |
| `connector` | `and` or `or`, how the rule joins the next one, `and` when absent |
| `track` | A 1-based track position, `last`, `same`, or `none`, on a video, audio, or text source |
| `compare_to` and `percent` | A field comparison's right operand and threshold |
| `enabled` | False to keep a rule without applying it |

`fbNormalizeRule()` in `filter-builder.js` writes this shape in the browser, and
`MediaFilterRuleResolver` reads each rule through `FilterRuleReader` on the server. Every consumer of
`MediaQueryState::$filterRules` reads the resolver's output: the page, the count, the folder
structure, the tree, and select all.

## Combining rules

The rule list is flat. A rule whose `connector` is `or` closes its AND group, so the list reads
as AND groups joined by OR, one level deep. A list with no `or` compiles to the same top-level
conditions as before the connector existed, and only a list that uses one gets a wrapped
`((...) OR (...))`.

A rule on a video, audio, or text source names its track through `TrackPosition`.

| `track` | Matches |
|---|---|
| Absent | Any track of the file |
| A position, or `last` | That track |
| `same` | The track every other `same` rule on the source in the AND group also holds |
| `none` | A file none of whose tracks on the source holds every `none` rule of the AND group, a file without such tracks included |

`TrackFilterConditions` compiles the `same` rules on one source, and the positive rules on one
position, into a single EXISTS, so one track satisfies all of them. It compiles the `none` rules
on one source into a single NOT EXISTS of the same predicate, a lone one included, so a filter
can ask for no English subtitle track that is not forced with `language_normalized = EN` and
`forced ≠ 1`, both on `none`. A negated rule inside a `same` or `none` group tests that track
row, where a NULL value counts as a mismatch, so `forced ≠ 1` holds on a track whose Forced is
empty. A rule on any track, a negated rule on a position, and a rule on a single-row source stay
independent. The grouping runs per AND group, so the same source in another OR group is judged
on its own. OR groups whose condition is one EXISTS over the same track table are then joined into
one EXISTS whose track meets any of them, by `TrackFilterConditions::joinAlternatives()`, which
finds the same files, because a file has a track that meets A or a track that meets B exactly when
it has a track that meets A or B, and looks the file's tracks up once instead of once per group.
Premium Audio Marks tests six conditions on a file's audio tracks this way, and its Preview counts
four times as fast. A style tests one cell, so it reads `same` and `none` as any track, and a style's
Only When asks a `none` group about every track of the file, never only the cell's.

A `none` group, and a negated rule on any track, hold only on a file MediaInfo read, one with a
`mediainfo_general_tracks` row, which `TrackFilterConditions::onReadFile()` adds to the condition.
A file MediaInfo read with no track of a kind has none of them, so it matches, as its track counts
of 0 say. A file MediaInfo has not read says nothing about its tracks, so it matches neither the
rule nor its positive form, and an Auto Tagging rule leaves its title undecided.
`ShippedPresetTemplatesTest` requires shipped filter templates whose rules share a track to say
`same`.

A file whose value of a rule's field waits, because Tabularr is working it out again by newer rules
or waits for a read it makes in the background, is left out the same way: it matches neither the
rule nor its negation, an Auto Tagging rule leaves its title undecided and names the reason, and a
Folder view count leaves it out. `FilterConditionBuilder` adds `WaitingMediaInfo::leaveOutSql()` to
each such rule, which asks once per statement whether any file waits, so a filter costs a look at
an index once none does. The view says how many files wait with a line under the path bar.
A task's prefilter, `FilterSqlCompiler`, keeps such a file instead, because the task works the
value out on the spot. MEDIAINFO_READS.md "Values Tabularr works out" lists the fields.

### Negative operators

A negative operator, `neq`, `not_contains`, or a tag set's `has_none`, is the complement of its
positive form over the files of the query. It matches a file with no value in the field, a file
whose title a service holds no row for, and a missing list as it matches a stored empty one. On a
field with several values a file, such as a list, its people, its entries, or the rows of a media
server, it leaves out a file any of whose values satisfies the positive form. A comparison of two
fields matches `neq` when either is missing. `is_not_null` leaves the files with no value out.

| Where | How |
|---|---|
| One column or expression | `IS NOT`, or `FilterValueConditions::complement()`, which reads NULL as no match |
| Rows a file has several of | `NOT EXISTS` of the positive form, on a file MediaInfo read when the rows are its tracks |
| A title key set | `NOT IN` its items, with the files that have no item |
| A style's own cell | `StyleConditionEvaluator` on the value, and on every value of a list cell |

A rule on a numbered track, the last one, or `same` names a track, which must exist to hold
another value. An Auto Tagging rule reads such a match as decided, though the title's data is
missing. `NegativeOperatorTest` runs every field and negative operator through a filter, its key set,
and an Only When, and holds each to its positive form.

### Is empty

`is_null` matches the files with no value, a file the source holds no row for included, so it finds
every file `is_not_null` leaves out. In a field of text, empty text is no value, so
`FilterValueConditions::emptyCondition()` compiles a column as `IS NULL OR … = ''`, whose two
halves an index on the column seeks together, and an expression as `COALESCE(length(…), 0) = 0`,
which reads it once. An overview in `shared_strings` is never empty, so its reference
column alone answers. A number, a date, and a path are never empty text and keep `IS NULL`, which
`FilterValueConditions::holdsEmptyText()` decides. A raw JSON document column also reads `[]`, `{}`, and `null` as empty. On rows a file has several of, such as its episodes or a media
server's entries for it, one row without a value is enough, and such a file can match `is_not_null`
too. A rule on a track asks for a track without a value, so a file with no track does not match it.

`ChildScopedPredicate::anyOrNoRowFragment()` compiles it for episode and media server file rows. A
page probes each candidate. A statement that reads the whole library for this rule alone, such as a
count, reads the keys the rule leaves out in one pass, which is the faster of the two there. Beside a
search, or a rule that reads no table of its own, the probe stands in a `CASE` behind that condition,
as `FilterReach` says. SQLite would otherwise probe every file before it reads the search.

`is_not_null` on those rows is one pass too, for a page as for a count, because a probe per file
walks the library when the matches lie far apart in its order. The pass reads the episode links in
the order of their items, by the `(media_item_id, position)` index that
`ChildScopedPredicate::$keyOrder` names, and joins each episode to its link. An index on the value
would otherwise lead, and its order jumps across the links: on a large library an episode's name
took four times as long that way. The items come in order because SQLite builds the set in the
order the keys arrive and appends cheaply only while each is above the last, and every later file
of an old episode has an item ID above the episodes after it, so links read in the order of their
episodes made each Folder view page 25% slower on a large library. The statement reads
the files in its own order and looks each up in the set, so a page stops at its last row rather
than sorting every match.

### A style reads a value as the filter does

A style compares its own cell through `FilterValueMatch`, the in-memory twin of
`FilterValueConditions::buildColumnCondition()`, so it marks the cells a filter with the same rule
finds.

| Operator | How the filter and the style compare |
|---|---|
| `eq`, `neq` | Exact text, with the value trimmed. A number column compares numbers as SQLite does with a number's affinity, so `1e3` is 1000, an integer never rounds to a real, and text that is no number equals no number |
| `contains`, `starts_with`, `ends_with` | SQLite's `LIKE`, which ignores case in A to Z alone and keeps the value's spaces |
| `gt`, `gte`, `lt`, `lte` | The first value against `CAST(value AS REAL)`, which reads text by its leading number, or as 0 |
| `is_null`, `is_not_null` | A missing value or empty text |
| A name of a list | `eq` leaves out the spaces around both and ignores case in A to Z, as `buildJsonTextArrayCondition()` does |

A style on a date is decided by the database, because SQLite reads the date text. `StyleEvaluator`
gives such a style a group of its own condition, which `StyleWhenMatcher` answers for the page with
the Only When groups. A cell of one value is styled by its stored value, so a missing value and a
number reach the style as they are. `FilterStyleAgreementTest` holds a filter and a style to one
answer over 12,000 rules on odd values in every text, number, and date column of the file, MediaInfo,
and title sources.

A track's `format` has two forms where `MediaInfoDisplayLabels` gives it a label, such as the stored
"MPEG Audio" of Layer 3 and the label MP3. A rule on it is met by a track whose stored value or label
meets it, and a negative rule by a track neither meets, whichever form the setting shows.
`TrackFilterConditions` reads each of the few labels against the rule in PHP, through
`FilterValueMatch`, and compares a track only with the stored names and profiles that show a label
meeting it, so `contains "AAC"` costs one LIKE per track. The profile is read without its padding, and
`MediaRowColumnResolver` keeps each track's unshown form under
`MediaColumnReferenceCatalog::unshownFormKey()` for `StyleEvaluator`. The value list offers each label
the tracks show, with one profile read per layered format when the typed text is held by a label its
tracks can show. `TranslatedTrackValuesTest` holds the filter and
the style to one answer on every operator over hostile stored values.

### A service with no connection

A rule on a source whose service has no connection matches nothing, whatever its operator.
`MediaFilterRuleResolver` gives it the operator `FilterConditionBuilder::MATCHES_NOTHING`, and the
compiler turns the AND group that holds one into `1 = 0`. The group has no other form, so it offers
no key set and nothing can negate it. The other OR groups apply. A rule left out instead would
widen its group, and a preset of that one rule would list the library, which Run Task and Trash
act on.

| Where | What happens |
|---|---|
| The Media Table | The rows of the other groups, under a notice that names the missing services |
| Select all, Trash, a copy, and Export Table View as CSV | The same files, because all of them read the resolver's rules |
| A style's Only When | The style marks nothing through that group |
| A style on a column of the service | `StyleEvaluator` leaves the style out of the index, and the Media Table names the service under its own notice when the table shows that column, through `MediaFilterRuleResolver::missingFrom()`, because the column still shows its stored values |
| An Auto Tagging rule | No title matches through that group. A title that does not match is unknown, so a tag the rule added stays. A rule for titles no file of which matches tags none |
| A v1 search that runs a preset | The same files, and the reply warns of each service. A search body that names such a key is refused, as [API.md](API.md#searching) says |

A field comparison with a source that has no connection refuses the whole filter, and matches
nothing where nobody reads the refusal, as in a tag rule. So does an invalid comparison.

A media manager group stays visible while any one manager can be used, so a manager that is turned
on but cannot be used, such as a Sonarr with a blank key beside a usable Radarr, is gated per file.
`MediaServerGroupVisibility::unusableConnections()` names such managers for a group, and
`MediaFilterRuleResolver` appends one `MediaManagerGate` rule to each AND group that reads a
media manager column, the `manager_gate` source with the `manager_usable` operator. The gate keeps
only the files whose winning media manager row, the lowest in-use connection as
`MediaManagerWinningRow` picks it, belongs to none of those connections, so their files match none
of the group's conditions and a file with no manager row keeps what its other rules give it.
`StyleEvaluator` puts the same rule in an Only When group of its own for every style on such a
column, so a style and a filter read the same values. The resolver returns the managers under
`unusable_managers`, and the Media Table names them in the filter notice and in the style notice,
as "Not connected: Sonarr. The styles on the media manager columns mark none of its files."

### A rule that cannot be read

A rule that cannot be read matches nothing, in every place and in the way a rule on a service with no
connection does. `FilterRuleReader::read()` decides it, once for each request, and the rule carries
why in its `REASON`. The notice names each such rule and its reason, and a tag rule gives the reason
for its unknown titles. A rule on a service with no connection is named by its service alone.

| What cannot be read | Examples |
|---|---|
| The rule | It is no object, or names no source, field, or operator |
| The field | A field this version does not have, or a recorded value outside the results of its run |
| The operator | One the field does not take |
| No value | A rule whose operator takes a value and which has none. *is empty* and its like, *is tagged* and *is untagged*, and a comparison of two fields take none |
| A value | `garbage` as a size, a date, or a number, a resolution or a state that is none, an extension group or a library that is gone |
| The track | A position that is none, on a source with tracks |

- A list keeps the values that can be read under a positive operator. Under a negative operator,
  where a value left out finds more files, the rule matches nothing. A range reads its first value
  alone.
- A rule read in part leaves no title a definite non-match of a tag rule, and tags no title in the
  rule's no-file mode.
- A style whose condition cannot be read on a column marks nothing there, and `StyleEvaluator` asks
  the same reader. A style on a recorded value is read by the run in view.
- The name of a tag, a custom format, or any other text can be read, whether or not something holds
  it. A space is text too. A value of spaces alone is no value for anything else.
- A disabled rule is left out, and so is a blank row, which names neither a source nor a field.
- The tree lists no run's results, so a rule on a recorded value matches nothing there.

The compiler never drops a rule either: one that compiles to nothing makes its group `1 = 0`. `FilterRuleReaderTest` holds every field, operator, and kind of value to compiling when the
reader takes it, and `MediaTableBehaviorTest` holds each kind of unreadable rule to no file in the
table, Run Task, Trash, a copy, and an export.

#### At a save

A save refuses what cannot be read and names the rule, in a filter, a style, an Only When, a tag rule,
and an import of any of them. A disabled rule is checked too. `FilterValueCheck` judges the value for a
save and for the reader, so a rule that was saved can be read.

| Where | What happens |
|---|---|
| A filter or an Only When | `FilterRuleCheck` refuses the list, with every value of a rule checked |
| A style's own condition | `StylePresetCheck` refuses the style with no value, and the column that cannot read a value. An import leaves either out |
| A tag rule | `TitleTagRuleConditionValidator::validateForSave()` and `validateStored()` |
| A name of an extension group or a library | A save checks it against `FilterValueChoices`. An import takes it, because a file can come before what it names |
| A recorded value | Its type belongs to the run, so a save reads it as text. The Result column has its own values |

A row somebody is still building is left out instead, with the OR that ended its group kept. The
builder's *Apply* leaves it out of the temporary filter, and *Preview Matches* out of a tag rule that
was not saved. In a link, a rule with no value matches nothing. The On switch of a stored tag rule saves
no condition, so it works on a rule that cannot be read.

### Dates

A value with no time, such as `2025-08-31`, `today`, or `last monday`, is the whole day in the
app's time zone. `2025-01` is the whole month and `2025` the whole year. A value with a time is that
second, and a time before now, such as `7 days ago`, is an instant. `FilterValueParser::span()` tells
them apart, and `FilterDate` holds the first second of the days and the first after them. A day is 23
or 25 hours where the clocks change.

A bare number of four digits from 1000 to 9999 is a year, and any other number is a Unix time.

A field that holds a year, which the catalog marks `year` (`title.release_year`, `original_year`, and
each media manager, metadata provider, media server, and NFO `year`), also reads a year counted back
from this one: `this year`, `last year`, or a whole number of years before it, as `5 years ago`.
`FilterValueParser::relativeYear()` reads it, and `normalizeValuesForField()` gives the year it names
to every reader of a value, so the SQL a filter compiles to binds that year as a number and
`FilterValueMatch`, which a style and a tag rule compare with in PHP, compares with the same year.
`RelativeYearExecutionTest` holds the two to the same rows for each operator. The resolver writes the
app's zone onto the value, as `5 years ago[Europe/Paris]`, so this year is that zone's year, and the
rule keeps its words, so it moves with the date. `timeFromNow()` reads such a value as a time from now,
so a count kept for it is counted again. `FilterValueCheck` takes it on a year field alone, and the
builders offer `this year`, `last year`, `5 years ago`, `10 years ago`, and `20 years ago` at the top
of a year field's values, each with the year it names today. The API search takes a year as a number.

A value that names a time from now, such as `today` or `90 minutes ago`, names another time as the
clock moves, so a count kept for it is kept under that time too. `FilterValueParser::timeFromNow()`
answers the time such a value names at a given moment, and null for a value that names a fixed time,
and `MediaQueryState::keptKey()` adds those times to the view's key, so a kept count of such a filter
is counted again once its time has moved, on every worker.

A date names a day, or a time by how far it is from now. PHP reads more than that as a date, and none
of it can be read: a month or a day that is none, such as `2025-13` and `2025-02-30`, a zone alone, such
as `x`, a year with a letter that is a zone, such as `1080p`, a time of day alone, such as `10:30`, and
a month alone.

| Operator | Matches, for days from `from` up to `before` |
|---|---|
| `eq` | From `from` up to `before` |
| `neq` | Everything else, a file with no date included |
| `lt` | Before `from` |
| `lte` | Before `before` |
| `gt` | From `before` on |
| `gte` | From `from` on |

- The resolver writes the zone onto each value, as `2025-08-31[Europe/Paris]`, so the compiler, the
  key sets, an Only When, and a style's own group read the same day. A value that names a zone,
  such as `2025-08-31 UTC` or `2025 UTC`, keeps it.
- A release date is a calendar day, which `calendar_day` in the field's metadata says. It compares
  by its text, in no zone, and any time a service stored with it counts for nothing.
- Any other date column that stores text holds instants, and a bare date in one compares by its text.
- MediaInfo can hold several dates in one value, as `2016-09-23 02:57:26 UTC / 2016-09-22T20:44:43Z UTC`.
  `FilterDate::instantSql()` reads the first, which the cell shows first, and so do a comparison and a style.
- A list for `eq` or `neq` may mix days, months, years, and times. A range reads its first value alone.
- A provider's release date is text, which the builder's hint says. `starts_with` finds its month.

`FilterDateExecutionTest` holds the filter, the key set, the Only When, and the style's own
condition to one answer for each kind of column.

In the filter and style builders a date rule keeps the height of every other rule, because its date
and time field, its Now, Today, and Add buttons, and the hint's examples open in a popover over the
dialog, which `app/date-value-popover` draws and places. A rule whose value has a help line of its
own, such as the examples of a File Size, a Duration, or a Bit Rate, opens the same popover with
that line alone, and the line stays in the row out of sight, so a screen reader reads it with the
value. The value's own menu of templates opens as the person types, which closes the popover, so
the token field takes `menuOnFocus: false` on both.

### Only When

A style's Only When rules compile through the same builder with a `BoundedPage`, whose cell source
makes the `same` rules on that source test the track of the cell. See
[PRESET_TEMPLATES.md "Style configuration"](PRESET_TEMPLATES.md#style-configuration).

## Compiling

`FilterConditionBuilder` partitions the rules by connector and hands each rule to the class
that compiles its source. Every source and field is checked against
`MediaTableMetadata::allowedFilterFields()`, and every value is bound through
`SqlPlaceholderAllocator`, which `MediaQueryMustBindValuesRule` guards.

### Named codes

A field whose column stores one of a fixed set of codes, such as `title.status` or
`themoviedb_title.match_method`, shows a name for each. `FieldValueNames::of()` is the one place
that names them. `MediaTableMetadata` puts the names on the field as `value_labels`.

| Reader | Uses the names for |
|---|---|
| `MediaRowPresenter` | Cells, and so exports and Copy Rows as Text, which read the cells |
| `MediaDetailTitlePanel::status()` and `MediaTableService` | The detail panel |
| `condition-values.js` | The value list and the tokens of the filter and style builders, and a typed name |
| `temp-filter.js` | The filter chips |
| `CatalogTemplateFieldValueSource` | A Bulk Rename `{group.field}` token |

A rule, a style, the sort, and the API hold the code. A style reads the code and draws the name. A
value with no name is shown as it is. A value of several codes, such as MediaInfo's `CM HI`, is
named code by code. The table's search reads file names and IDs, which hold no codes.

A language, a country, or a script is a standard's code rather than a set the app names, and
MediaInfo's own words go through `MediaInfoDisplayLabels`.

### The search

`MediaTableSearchCondition` compiles the search box into one condition, and every word must match
the title's normalized name anywhere in it, a file name in any of its spellings, a whole ID, or
another name a source gives the title. The other names are `media_title_names`, which Sonarr,
Radarr, NFO files, TMDB, and TheTVDB fill, and the search reads them through
`fts5_search_title_names`, the index the app-wide search reads. A LIKE on every name would read the
whole table for each search, while the index answers the set of titles once for the query. So a
word of two characters or more matches the start of a word in another name, with its accents
folded, where the main title matches anywhere. A one-letter word reads no other name, because the
index keeps no prefixes that short, and reading every name that starts with `a` made that search
five times slower on a large library, measured 2026-11-29.

The condition itself still tests every file it is given, so `MediaTableSearchCandidates` narrows
the files first. For each word it names the files the search may find: the files whose name holds
the word in `fts5_search_file_names`, a trigram index of every file's name that triggers on
`media_files` keep, and the files of each title whose name, other name, or ID holds it. The page
and the count read `mf.id IN` that set beside the condition, so the rows are the ones the condition
alone finds. On a library of more than 500,000 files a page of `batman` took 0.10 s that way against 0.73 s.
A word of fewer than three letters holds no trigram, so a search whose every word is that short
reads every file as before. A word most names hold makes the set larger than the page, and a page
read from it then sorted a million files, so `SearchFileEstimate` counts the names that hold each
word, up to 100,000, and the page starts from the set only when one word is held by fewer. The
count of a search always reads the set. A Folder view slice and a list of known files read no set,
because each reads few files already. The index takes about 240 bytes for each file, and a new file
written alone adds about 14 pages to the journal, which a rescan of known files never does, because
no statement but an INSERT writes a file's name.

A scan that adds more than `SCAN_FILE_NAME_INDEX_ASIDE_FILES` (20,000) files sets the index's three
triggers aside before its next write of new files, and builds the index once when its walk ends,
because one build costs far less than a write of the index for each file. Meanwhile the set holds
every file with a higher ID than the last one the index holds, so a search during the scan still
finds the files the walk added. A scan that stops, fails, or whose process dies leaves the triggers
aside, and the next scan's walk, or the background runner's start while no scan runs, finds them
missing and builds the index. An update that stops such a scan leaves the triggers missing too,
because `CurrentSchema` makes them only for an index that has them, and triggers made without the
build would leave the scan's files out of the index for good. `FileNameIndexPause` does all of it, and
[LIBRARY_SCAN_CONTRACT.md](LIBRARY_SCAN_CONTRACT.md#a-large-scan-builds-the-index-of-the-file-names-once)
has the times.

### The season and episode number

`entry.volume_plus_entry` is one number per file, `volume * 1000 + entry`, so 1005 is S01E05.
`EpisodeOrdinal` packs it in SQL and unpacks it for the cell, and `episode-ordinal.js` does both
for the builders, where a person types S01E05. An episode past 999 is a fraction after its season's
999th, so S01E1001 is 1999.001001, which sorts after S01E1000 and before S02E01. No saved rule
changes meaning. The API types the key as an integer, so a caller names such an episode by
`volume.number` and `entry.number`.

### List-valued fields

Media manager tags and custom formats are matched by name. A rule stores the name a person
picks, because a remote ID is unique only within one service, and the same name in Radarr and
Sonarr matches both.

- `MediaFilterRuleResolver` turns each name into ID sets per service through
  `MediaManagerLookupRepository` and embeds them on the rule as `resolved_lookup`. The query
  builder reads no database.
- The compiled condition pairs each service's ID set with that service's connection IDs, so a
  Radarr ID never matches a Sonarr title.
- A positive rule on a name that resolves to nothing compiles to `1 = 0` and logs a warning. A
  `neq` on it compiles to `1 = 1`. The rule is not dropped, because a dropped rule widens the
  result.
- `MediaManagerLookupRepository` reads its small tables fresh on each call. A FrankenPHP worker
  persists, so a memo would serve names from before the last sync.
- A list cell displays its names joined by ` | `, the separator of multi-track columns, so a
  style's `eq` matches one element of the list as a filter's does.

A field whose column holds a JSON array of names, such as a title's genres or a Plex title's
labels, is a name list. `MediaFieldColumns` declares every one, and the filter compiler, the
value suggestions, and the table cell read that declaration through
`MediaColumnReferenceCatalog::holdsJsonNameList()`, so a new name list needs no edit in any of
them. A rule's `eq` matches one element without the spaces around it, no-break spaces
included, because the cell and the suggestions leave them out. `contains` matches text inside
any element. A field whose column holds a JSON object keyed by names, such as a title's Metadata
Sources, which counts the details each source gave, is declared in the same place and read through
`MediaColumnReferenceCatalog::holdsJsonNameKeys()`, so its `eq` matches one key through
`json_each` and its suggestions are every key any title holds. A media manager's details are its
upstream's, so the suggestions add TheTVDB, TMDB, or MusicBrainz after Sonarr, Radarr, or Lidarr, and
`FilterValueConditions::metadataSourceKeys()` lets a rule on the upstream match the manager's key
too, as METADATA_SOURCES.md "The sources a title's details came from" says.
`MediaFieldColumnsTest` fails when a field reads a `*_json` column that no declaration names.

### The Library field

A rule on `file.library_id` stores the ID of the library a person picked. The builder reads typed text
as a name, so a name of digits alone finds the library it names. `LibraryRuleReferences::id()` is the
one rule for a stored value: digits alone are an ID, and any other text, such as `1.5`, is a name. A
rule with `by` as `name` holds names alone.

### The Library Folder field

A rule on `file.library_folder` stores the `library_paths` ID of each folder a person picked, so a
folder that moves keeps its rules, because the move rewrites the folder's path in its row. The
builder lists the folders of every library in one list, each path with its library's name beside
it, from `library_folders` in the lookup data, so a search for a library's name finds its folders,
and it reads typed text as a folder's path. A file's Library Folder is the deepest live
folder whose path holds the file, compared without regard to case, which
`LibraryOfPathSql::libraryFolderIdOf()` works out from the file path. The comparison takes the
folder's characters as they are, as `LibraryPathAffinitySql::pathLiesIn()` decides it for a file's
library and for a purge, so an `_` or a `%` in a folder's name is never a wildcard. The folder is
therefore one of the library `libraryIdOf()` gives the file, and `media_files` holds no column for it. The ID is text, so
it compares with the stored values, and a removed folder's ID matches no file and shows as Removed
Folder, as a removed library does. The column shows the folder's path through
`libraryFolderPathOf()`, follows `ui.path_display` as the other path columns do, and sorts by the
file path, which keeps each folder's files together. A style on the column compares the folder's
path, because `StyleEvaluator` reads each ID it names as the folder's path.

A Media Table condition on the field does not name each file's folder, which reads every library
folder for every file of the library. `LibraryOfPathSql::rowLiesInFolders()` finds the live files
of each chosen folder through ranges of their folders, which `idx_media_files_group_dir_sorted`
seeks without regard to case, less the files of a deeper library folder, and
`rowLiesInNoFolder()` finds the files no folder holds between the folders' ranges of
`idx_media_files_path_range`. Both answer what `libraryFolderIdOf()` answers, for paths with an
`_` or a `%` too, and a file a scan found gone is still asked about by its path.

A file, a settings file, and a share to the presets website carry each folder by its path, with
`by` as `name`, as they carry a library by its name. `LibraryRuleReferences` reads the kind of each
field through `referenceOf()`, `RowReference::LibraryFolder`, and `ReferenceDirectory` matches a
path to a folder of a library here without regard to case. A path no library here has refuses the
preset, as a library name does.

The API names a folder by its path in the caller's view, as its kind `library_folder` says, and
stores the folder's ID, as `library_key` names a library by its key and stores the library's ID.
`ConditionCatalog` gives the field that kind by its `lookup_type`, because every other `id_map`
field names a library, and `LibraryKeys` holds each library's folders beside its key, from
`listLibrariesWithPaths()`, so a preset read through the API shows each folder's path.

### Path fields

`file.file_path`, `file.folder_path`, and `file.root_dir` show a client path when `ui.path_display`
asks for one, and a style on them reads the server path, which a filter compares, so the two pick
the same files whichever form the cell shows. `FilterConditionExecutionTest` holds a style and a
filter on each path and name field to one answer for every operator.

Folder Name, Folder Path, and Root Folder are worked out from the file path and the file name by
`FilePathParts`, which `MediaColumnReferenceCatalog::fieldValueSql()` applies to the cell, a filter,
and a sort alike. Root Folder is the first folder with what comes before it, `/Movies`,
`C:/Movies`, or `//nas/share/Movies`, which the SQL function `PATH_ROOT` answers, and it is empty
for a file in the top folder of the path, the drive, or the share. A filter on one reads every
file, as one on File Path does. On a large library a
filter on Folder Path took about as long as one on File Path, and one on Folder Name about three
times as long.

### File Type

`file.file_type` names the type of the file's extension, as `FileTypeName` words it. Its value list
is the `ValueCatalog::FileType` catalog, which holds the type of every extension Tabularr knows and
of every other extension the library holds. Its distinct values are the types of the extensions the
extension index lists, rather than a type worked out for every file, which took about two seconds on
a library of 138,000 files.

An "is" filter on File Type compares the file's extension, without case, with the extension each
name holds, `FileTypeName::extensionOf()`, so it seeks the extension's index. It works out no name
for the files it finds, because `extensionOf()` gives an extension only when that extension's name
is the one asked for, so every file with that extension shows that name, and a name whose kind does
not match, such as MKV Audio, gives no extension and finds no file. Comparing the worked-out name as
well cost about 5 µs for each file found. A name that no extension can give finds nothing, and
compiles to `0 = 1`, which is not the `1 = 0` of a rule that cannot be compiled, because SQLite finds no plan for a statement that forces an index beside a
bare `0` and fails with "no query solution".

### Extension fields

A field whose metadata suggests `ValueCatalog::Extension` is an extension field, which
`MediaTableMetadata::isExtensionFilterField()` answers. Today that is `file.file_extension` and
`general.file_extension`.

- Its value list offers every extension group, such as `@video`, before the extensions.
- `MediaFilterRuleResolver` expands an `@group` value to the group's extensions when the query
  runs, so a group edit shows on the next fetch. An unknown group cannot be read.
- `StyleEvaluator` expands the same value when it indexes a style, so a style matches the files
  a filter with that value finds.

### Presence fields

A presence field, a service's Linked or the file's MediaInfo, has no backing column.
`LinkedRowFilterConditions` compiles it to the EXISTS the library statistics count with, so a
clicked coverage row lists the files it counted. The two MediaInfo rules differ.

- `analyzed eq missing` is a file the enrichment rules cover with no `mediainfo_general_tracks` row, read through `EnrichmentScopePredicate`.
- `analyzed neq analyzed` is every file with no such row, a sidecar the enrichment rules skip included.

A media server title's Linked also offers Another Work, a title with a row of that service whose
item matched another work, see [MEDIA_SERVERS.md](MEDIA_SERVERS.md#an-item-that-matched-another-work).
Linked skips such a row, so the title counts as Missing as the statistics count it.

A media server's Library field matches through every library that holds the title or file, as
the Library column lists them, and not through the winning row's alone.
`FilterSetSourceBuilder::mediaServerTitleLibrarySource()` and the file grain's EXISTS read every
row. A negated rule matches a title or file that none of the named libraries holds, one the server
does not list included, see [MEDIA_SERVERS.md](MEDIA_SERVERS.md#a-title-in-several-libraries).

### Counts

A track count of *General* is 0 for a file MediaInfo read that has no track of the kind, and empty
for a file it did not read. `MediaInfoGeneral::trackCount()` stores the 0, because MediaInfo leaves
such a count out. A row no reader could read keeps its counts empty.

A calculated count is empty where the averages of its group are: a count of a season for a film, and
a count of tracks for a file that was not analyzed. `CalculatedCountPresenceTest` holds every count
of those groups to that.

Four fields of `calc_file` say what a file holds, and each reads the file's own line, the
`media_items` row it stands on:

| Field | Value | Empty for |
|---|---|---|
| *Episodes in File*, `calc_file.entry_count` | The episodes or tracks the line links, so S01E01-E03 is 3 and each copy of it is 3. *Episodes in File > 1* finds every file that holds more than one episode. A side file counts the episodes of its video | A film, an extra, a picture of a title, and a file nothing identified, because they hold no episode |
| *File Versions*, `calc_file.version_count` | The different contents the line has had, by size and edge hash, the current one included, so a file never replaced is 1. A rename, a move, and a restore of earlier bytes add none, and File History numbers its versions the same way | Never |
| *Part Number*, `calc_file.part_number` | The part of an episode or a film the file is. A first part has no number on its line, because its name alone does not tell it from a whole file, so it is found by a later part beside it: in the same folder, under a name that differs only in the part's one digit or letter, as Plex stacks parts. A side file shows the part of its video | A whole file, a whole copy beside the parts, and a first part whose later parts are gone |
| *Belongs to Video*, `calc_file.video_filename` | The file name of the video the line names in `video_item_id` | A video, a side file that follows none, and one whose video is gone from the disk |

They differ from *Media Files on This Episode / Track*, which counts the video and audio files of one
episode, so a file of three episodes with no copy is 1 there and 3 in *Episodes in File*.
`FileIdentityFieldsTest` holds every case.

The counts of `calc_entry` read the files of every episode the line holds, so a file of S01E02-E03
counts the files of both. `entry_files` and `entry_items` hold one row for each line, which a file finds
by its own `media_item_id`. Each list counts an entry once, and each set of several entries once, and a
line takes the count of what it holds, so many copies of one episode cost no more than as many files of
other episodes. The sums and averages of `calc_volume` read a file at its first link to the season, so a file counts once in
each season it holds episodes of. *Title Total Duration* and *Items in Title* group by what a line
holds at each link, `SameIdentitySql::heldKey()`, so an episode counts once whether a copy, a double,
or both hold it. A file of several episodes gives each an equal share of its running time, and the
longest share of an episode counts. Folder view's duration of a folder and the total runtime of a
title's panel add up the same shares.

A rule that compares a calculated value reads it for the whole library at once where working it out
once a file costs seconds:

| Field | How a rule reads it |
|---|---|
| Any other count of a file's tracks, such as *Audio Language Count* | `CalculatedFieldCatalog::perFileRows()` names the rows it counts. The rows are grouped by file once, and where 0 passes, the analyzed files with none join them |
| *Container Overhead*, *Languages (Audio + Text)*, *Commentary Tracks*, *Forced Audio Tracks*, *Forced Subtitle Tracks*, *SDH Subtitle Tracks* | `CalculatedFieldCatalog::valueRows()` reads every file's value from `mediainfo_track_figures`, where the write of a file's MediaInfo stores it, see [DATABASE.md](DATABASE.md#stored-figures-of-a-files-tracks) |
| *People Count*, *Distinct Role Count* | Each is the sum of two rollups: what the cast that the title's page shows holds, and what the credits of the file's episodes or tracks add to it, so a person credited on both counts once. The title's cast is one source's, as [CAST_PHOTOS.md](CAST_PHOTOS.md) says, so a title whose cast Plex, TMDB, and TheTVDB each gave counts the people of one of them, and a media server that is turned off counts nothing |
| *Credited People* | The first of those two rollups alone |
| A rollup's count or total that reads a number for a file with no row, such as *Duplicate Group Size* | `CalculatedFieldCatalog::neverEmpty()`. `is_null` matches nothing and `is_not_null` every file, and neither builds the rollup |

Each such rule is also a filter set, so a page and its count share the pass, and a later page reads
the kept set. `CalculatedFieldRowsTest` holds each grouped form to the field's own expression over
random tracks and credits.

A statement that reads only the files of known folders tests each of those files on its own row
instead, because SQLite builds the grouped list in full for each statement that reads it. The
folder view runs a slice for each folder on its page and a statement for each column of folder
values, and with the list each took about 125 ms on a large library, against well under a
millisecond a file. `MediaTableWhereBuilder::buildWhere()` passes a `BoundedPage` for those
statements, and with it a count of a file's tracks compares the file's own expression, and a rule
on the title tests the file's joined title row rather than listing every item of the matching
titles. `FolderSliceRuleFormTest` holds both forms to the same files.

A rule on rows a file has several of, an episode's or a media server's, is a probe per candidate file
on a page. A statement that reads the whole library for that rule alone, a count, asks the rows once,
as `ChildScopedPredicate::inSetFragment()` writes it.

### Filter sets

`FilterSetMaterializer` reads one rule's matching file, item, or title keys into a TEMP table
and turns the rule into a membership test, when that is cheaper than a correlated EXISTS per
candidate file. The INSERT carries a `LIMIT` one past the cap for its key grain, and a set that
comes back over the cap is dropped and its rule stays correlated. A broad rule therefore pays a
bounded prefix of one child scan. A negated rule's set holds the keys of its positive form, the
files the rule leaves out, under its own cap, `SettingsRegistry::NEGATED_FILTER_SET_MAX_KEYS`. It
is filled only by a request that counts, because most files match the rule and a page stops
early. A rule whose own condition is a list of every file it matches, as a count of a
file's tracks is, has a cap of its own, `SettingsRegistry::LIST_FILTER_SET_MAX_KEYS`, 250,000,
because the list is built again by each statement that reads it, so the set costs no more than one
of them, and a folder view page whose count and structure both read it builds it once. Track and calculated fields have none. Up to `SettingsRegistry::FILTER_SET_KEPT_SETS`, 8, sets are
stored in `runtime.db` between requests, where both web workers read them, under the freshness
check of [Kept match sets](#kept-match-sets), and CACHING.md "Shared Media table sets" says how
they are stored.

### The index a filtered page reads

A flat page of the whole library walks the sort's index and tests the filter on each file it
passes, which stops as soon as the page is full and is quick while matches are common. When the
filter matches few files, the walk reads most of the library, and all of it when the matches sort
to the far end, as images and subtitles do in a sort by size. `MediaTableIndexHints::filterSeekIndex()`
then has the page read the filter's own index and sort the files it finds.

The page's count, which `MediaTableRepository::fetchRows()` sets on the state as `countedRows`,
says how many files that is, and the page seeks when it is at most
`SettingsRegistry::FILTER_INDEX_SEEK_MAX_ROWS`, 100,000. Only a rule whose condition an index of
`media_files` seeks counts: File Type "is", and Modified or Date Added compared with a value.
Every rule must be joined by "and" for that, because SQLite reads a forced index whole when
rules are joined by "or". A page scoped to a library, a folder, or a work folder, a search, and the
folder view keep the index they read, because each already reads no more than its scope.

The count of a filter of one rule is the count of its rule, so it bounds the seek. The count of a
filter of several rules bounds none of them, because a filter can match a few files while one of
its rules matches most of the library, and a seek of that rule reads all of those files to keep
the few. `fetchRows()` therefore runs the statements of
`MediaTableQueryBuilder::buildRuleSeekCounts()` for such a filter, one for each index that seeks
rules of it, which count the live files the rules match.
`MediaTableIndexHints::narrowestIndexByCounting()` runs the counts in rounds that stop at 1,000
files, at 10,000, and at the limit, as `SEEK_COUNT_CEILINGS` lists them, and within a round each
count stops one file past the fewest found so far, so a filter with one narrow rule is decided in
the first round. It picks the index with the fewest files, the state carries it as
`narrowestRuleIndex`, and the page seeks that index, or walks when every count passed the limit.
Two rules on one column, as Modified after one day and before another, are counted as the one
range they seek together. On a library of 138,000 files, Modified on or after a day in 2007 and
Date Added after a day of the last week matched about 120 files, and its page took about 1 to 3 ms
walked and about 50 ms sought in Modified's index, which is what the page read while it took the first rule
an index seeks.

A filter whose rules are all joined by "or", each one a rule an index seeks, is read one rule at a
time instead. `MediaTableIndexHints::orRuleSeeks()` decides it under the same conditions and the
same count, which bounds each rule too, because every file a rule matches is a file the whole
filter matches. `MediaTableWhereBuilder::ruleSeeksCondition()` then adds
`mf.id IN (SELECT mf.id FROM media_files mf INDEXED BY <rule's index> WHERE ... UNION ALL ...)`
to the page statement, and the statement reads `media_files` `NOT INDEXED`, so SQLite looks each
file up by its ID and sorts what the seeks found rather than walking a sort index and testing
every file against the list. The whole filter is still tested on each file, so the page lists the
same files in the same order. A filter that joins some of its rules by "and" and others by "or"
keeps the walk, because the count of the whole filter does not bound what a seek of one rule of
an "and" group reads.

On a library of about 138,000 files in FrankenPHP worker mode, a page of its few MP4 files took
about 40 to 120 ms walked, depending on the sort, and about 30 ms sought, and a page of its
4,000 JPG files took about 5 to 130 ms walked and 41 to 67 ms sought. On the same library, MP4
Video or SRT Subtitle sorted by size took about 110 to 190 ms walked and 24 to 38 ms sought, and
every "or" filter measured, of File Types, Modified, and Date Added, read its page in 21 to 52 ms
sought, whatever the sort.

## The libraries chosen

The Libraries menu narrows every filter to the libraries it names, so a filter that matches files
elsewhere leaves the table empty. Two things say so.

- An empty table counts its filters over all libraries. `MediaTableService` asks
  `MediaTableRepository::countInAllLibraries()` only when the page shows no file, the Libraries menu
  names fewer than all libraries, and a filter preset or a temporary filter is on, outside a work
  folder and a run's results. The count widens the library scope alone, keeps the path, the search,
  and the work folders, and counts as a Flat view of all libraries does, through `countRows()` and
  the kept filter sets, so the next such count and that Flat view read the kept one. A page with
  rows asks nothing. The table carries the count as `data-all-library-matches`, and the overlay
  says "No files found in this library.", because the Libraries menu chooses one library at a time,
  with "212 files in other libraries match these filters." under it in its smaller text, and the
  Show All Libraries and Clear All Filters buttons side by side on one row. Neither line names a
  library, because the filter chips under them name it and a name of any length would wrap. With
  a count of 0 the overlay keeps its own sentence. A Posters view whose
  matching files have no title shows no card for them, and asks nothing, because those files are
  matches in the libraries chosen.
- The icon between the filter preset menu and the Libraries menu shows when the preset can match no
  file in the libraries chosen, which `app/library-scope` decides from the rules alone. Each OR group
  needs a condition that matches nothing there: a Library condition with "is" that names none of the
  libraries, a Library Folder condition with "is" whose folders belong to other libraries, or a File
  Path or Folder Path condition with "is" or "starts with" whose every value lies outside the
  folders of those libraries. Paths compare without regard to case and with either slash. "Contains"
  and every other operator never decide it, because a folder of a chosen library may hold the text,
  and the empty table's count answers those. The tooltip names the condition and the libraries.

On a library of about 138,000 live files in FrankenPHP worker mode, measured 2026-12-06, the first
count of a filter on Folder Path and Overall Bit Rate took about 120 ms of an empty table's answer,
and a later empty table read the kept count in 1 to 2 ms.

## Field comparisons

A field rule compares two catalog fields of the same file, such as file size against the
season's average size. It carries `compare_to` and an empty `values` list. A literal rule
carries `values` and no `compare_to`. Both are current forms of one contract.

```json
{
  "source": "general",
  "field": "overall_bit_rate",
  "operator": "percent_below_gte",
  "values": [],
  "compare_to": {"source": "calc_volume", "field": "avg_bit_rate"},
  "percent": "50",
  "connector": "and"
}
```

`FieldComparisonRuleValidator` checks the operand contract for preset saves, imports,
temporary rules, and API searches alike. A null or malformed `compare_to`, a rule that carries
both values and a field, and a key that claims trusted data such as `sql`, `expression`,
`alias`, or `resolved_lookup` are refused. An invalid active comparison is a visible filter
error and never an unrestricted table. The compiler stays the final allowlist for SQL.

`FieldComparisonCatalog` lists the fields that may be operands. A field qualifies when it
holds one scalar value per file and declares a domain, which is a meaning and a canonical
unit. Bytes compare with bytes, seconds with seconds, and an ID only with an ID of the same
entity. Track tables and media server file rows hold several rows per file and are not
operands. `SHARED_DOMAINS` lets columns that hold one value under different names compare,
such as certification and content rating. The builder offers field mode only for a field
that shares its domain with another visible field.

A metadata provider's title fields are operands too, read from the title's winning provider
row, so the TMDB year compares with the canonical release year, the media manager's year, and
each media server's year. Its season and episode fields are not, because a file joins them only
where the episode map matches it. [METADATA_PROVIDERS.md "Provider fields in the
builders and the detail panel"](METADATA_PROVIDERS.md#provider-fields-in-the-builders-and-the-detail-panel)
has the joins. An NFO file's title fields are operands the same way, read from the file that
speaks for the title.

| Kind | Operators |
|---|---|
| Number | `eq`, `neq`, `gt`, `gte`, `lt`, `lte`, and the percentage operators |
| Text and boolean | `eq`, `neq` |

Text equality is case sensitive. A missing operand on either side matches `neq` and nothing
else. `is_not_null` on an operand's field in the same group leaves such a file out, and
`FilterConditionBuilder::foldComparedPresence()` asks it inside the comparison for a service's
title field, whose own rule would read every title the service holds.

| Operator | Picker label | Predicate, with subject A, reference B, and percent P |
|---|---|---|
| `percent_above_gte` | At least % above | `A >= B * (1 + P / 100)` |
| `percent_below_gte` | At least % below | `A <= B * (1 - P / 100)` |
| `percent_difference_gt` | Differs by % | `ABS(A - B) > B * P / 100` |

`percent` is one positive decimal string, at most 100 for `percent_below_gte`. B must be above
zero and A at least zero, or the file does not match. With B = 100 and P = 50, at least below
includes A = 50, and Differs by % excludes 50 and 150, because the threshold is strict.
The test that A is at least zero is written `+(A) >= 0`, because SQLite reads `file_size >= 0` as a
range on the File Size sort index, which covers every file, and a count of Below Title Average Size
walked that index and looked each file up, 7 s on a large library where reading the files in their
own order takes under 1 s. The compiler multiplies both sides out, as in `A * S >= B * (S + N)`, and binds the percent as
whole points N over the scale S that makes 100%, so 33.3 binds as 333 over 1000. SQLite then
compares integers, because `1 + P / 100` has no exact double for most P, and 110 would miss
"at least 10% above 100" by a rounding. `FieldComparisonEdgesTest` checks every operator at
and beside its boundary against exact arithmetic.

Both operands are evaluated for the same file. The query builder collects the rollups both
operands need, with the projections and the sort, and builds each once per request. A
comparison never uses the filter set shortcut, which would filter each operand on its own.

## Comparison and task result columns

`MediaResultLayoutComposer` arranges a view's columns without changing the saved column
preset.

- Show Comparison Columns, the ephemeral `show_comparison_columns` control, adds the unique
  fields of the active comparison rules after the filename, or after the task block when the
  view has one. It is off by default and shows only while a comparison rule is active.
- A task results view places the task's `resultLayout()` block right after the filename. An
  entry names a catalog column, which shows the file's current value, or a stored result key,
  which shows the run's value. A preset column the block names moves into it with its width
  and format.
- Stored task values carry `data-task-result` and an accent wash, and the whole block carries
  `data-task-block` with a boundary, so a current value and a run value of one field read as
  two columns.
- A finder's results open with a Result column read from the run's recorded match. A result
  key the layout names but an old run lacks is left out rather than invented.
- Pinned columns stay a contiguous prefix, so a pinned column after the block is unpinned for
  this view only. Show Current Values, stored inverted as the `hide_task_context` control,
  hides the current-value columns of the block when turned off.

## Also Show

Also Show adds the files around a filter's matches. `AdditionalFiles` names the modes.

| Mode | Request value | Menu label | Shows |
|---|---|---|---|
| `MatchingFiles` | empty, or `matches` in the menu | Only Matching Files | The matches |
| `WholeFolder` | `folder` | Files in the Same Folder | Every file in the folder of a match |
| `WholeTitle` | `title` | Files for the Same Title | Every file of a match's title, or its folder when it has no title |

The toolbar menu takes the solid teal of the selected view toggle in every mode but Only
Matching Files. The combobox's `neutralValue` sets the `is-active` class that draws it.

- The menu sits at the filter preset combobox's right edge and shows only while a filter or a
  search narrows the table. It works in the flat, folder, and tree views. In the Posters view a title
  still shows only for a match, and its files inside it are the mode's.
- `additional_files` is an ephemeral, shareable control. An absent value on a full page load
  opens the preset's default, and the menu writes `matches` when the default adds files, so a
  reload keeps Only Matching Files. Choosing a preset sets its default. A temporary filter or
  the search leaves the mode alone. Clear all returns to Only Matching Files.
- The match set reads the filter preset, the temporary filter, and the search. The rows shown
  keep the library, work folder, path, media type, and task results scope, because Also Show
  changes which files appear around a match, not where the table looks.
- Each page marks its rows with `filter_match`, true or false, from one bounded query: the
  full filter restricted to the page's IDs. A non-match is dimmed and its lane explains why it
  is shown. A single row refresh marks its row the same way, except under a filter on a field
  grouped by season or title, whose check costs a library-wide rollup. That row keeps its
  previous mark, as [LIVE_ROW_UPDATES.md](LIVE_ROW_UPDATES.md) describes.
- The flat view keeps the reader's sort, so the added rows may scatter among the matches.
- The footer adds the match count, as in "Showing 47 files, 12 matching", and folder rows count
  their matches.
- Select All selects every row shown. The table options menu adds Select Matching Files.

### Match set

`AdditionalFilesMaterializer` builds the match set once per request into TEMP tables, in one
statement that records each match's folder, title, and the count per group, and stores it in
`runtime.db`, which a request reads through TEMP views. The count, the
page, the folder structure, and the folder totals all read it. `FilterMembership` compiles the
rows shown as membership in those tables, or as an inline subquery of the same filter for a
statement that runs without them. `MediaTableIndexHints` decides from the membership's size
whether a page walks the sort index.

A dialog that asks which selected files the table shows, such as Delete, Move, or Copy, runs the
inline form, and `MediaTableQueryBuilder::buildSelectionQuery()` gives it the selection's files as
a scope, so the subquery asks only about the folders and titles that hold them rather than reading
every file the filter matches, which took about 2 seconds a question on a library of more than 500,000 files.
Each of those dialogs asks once for everything it lists. `SelectionAlsoShowPlanTest` holds the
statement to seeks.

### Kept match sets

Up to `SettingsRegistry::ADDITIONAL_FILES_KEPT_MATCH_SETS`, 4, match sets are stored in
`runtime.db` for both web workers, and a request reads one through TEMP views named from
`AdditionalFilesMaterializer::TABLE_PREFIX` and the set's ID. A request reuses a set with the same
mode, the same match state `cacheKey()` and the same compiled statement and bindings, and the set
read longest ago makes room once nobody read it for two minutes, as CACHING.md "Shared Media
table sets" describes.

`ConnectionChangeProbe` keeps every kept set honest. `MediaTableRepository::fetchRows()` reads
it before the request's own TEMP writes and records it after them.

| Mark | Moves when |
|---|---|
| `PRAGMA data_version` of the main database and of runtime.db, summed | Another connection commits to either database |
| `total_changes()` | This connection writes anything, TEMP inserts included |
| The count of slot tables | The connection was reopened |

A set whose fill read something no change count covers is not stored, and its TEMP tables last
only for its request. A stale set would show the wrong rows and marks, which is why freshness is
checked rather than invalidated by writers. The development server opens a connection for each
request, and it reads the stored sets as a worker does.

A kept set outlives a change when every table and column its fill read has a count in
`app_table_changes`. This holds for a filter key set of `FilterSetMaterializer` and a rule it
remembers as over its cap, a match set of `AdditionalFilesMaterializer`, a title set of
`TitleSetMaterializer`, the folder order of `FolderSetMaterializer`, and the page total that
`TransientCountMemo` keeps. Before the fill, the materializer reads the change counts through
`ConnectionChangeProbe`, and after a change it keeps the set while none of the counts its fill
read moved, so a scan's or a task's commit to any other table keeps it. The MediaInfo track
tables, `media_volumes`, and the other tables the filters and sorts read are counted since V280,
so a broad filter keeps its sets while a scan writes elsewhere.

A set filled from another TEMP set is kept on the counts that set was filled at, because a
materializer tells the probe through `keepTempSet()` what each of its TEMP tables was filled
from, and forgets it when it drops or refills the table. `CalculatedRollupMaterializer` keeps up
to four rollups of titles, volumes, and files on the counts they were read at in the same way, so
a filter on Duplicate Group Size reads its rollup and its set once rather than in every statement
of a request. The total size of a group reads `media_files.file_size`, which V286 counts, and a
sort the folder order or the title set fills through a prepared statement is kept on the counts
the prepared values carry. A TEMP table no materializer named and a set filled at different
counts of one table are not counted, so a set that reads one is not stored and lasts only for its
request.

A rule found over its cap is remembered as over it while its counts hold, and a rule whose
tables are all of file grain, `media_files` and the MediaInfo tables, stays remembered while
fewer rows changed than the keys its fill read past the cap, because one changed row can take one
key away at most. Its fill reads to twice the cap for that margin, which costs a broad rule the
same as reading to the cap, so a rule such as General Video Count at least 1 is not read again
while Read Detailed MediaInfo writes.

`SharedCounts` below keeps a value that is slow to count, for every process, until a table it read
changes. It records the statements the value ran, and `ConnectionChangeProbe::readsOf()` learns from SQLite's authorizer which
tables and columns they read. The main database and `runtime.db` each have a `app_table_changes`
table, whose triggers count the updates and deletes of each table a kept count reads, and the
inserts of a table without an AUTOINCREMENT sequence, while the sequence counts the inserts of
the others, as `TableChangeCounts` describes. A value whose reads all have a count is kept
until one of those counts moves, so a scan's or a task's commit to any other table keeps it,
and so does a write of this connection elsewhere, such as a TEMP table a media table view fills,
because a write of its own to a counted table moves that table's count too. A value read inside
a transaction of this connection is never kept, because its own writes may be rolled back, and
a table counts only while its counting triggers are all there. A read of a full-text index that
`GeneralSearchIndexSchema::indexedColumns()` lists, or of one of its shadow tables, counts as a
read of the columns it indexes, because the triggers that keep the index write it in the same
statement as the table it indexes, so the total of a search that finds a title by its other
names is kept until a name changes. A value that read anything without a count, such as a TEMP table no
materializer named, is never stored, and is read each time.

`SharedCounts` keeps the few counts that every page reads once for every process, in the
`cache_shared_counts` table of `runtime.db`, because each FrankenPHP worker has a memo of its own,
and each would otherwise count them again after every commit of a scan. They are the counts of
Metadata Matches that its overview, its menu, and the top bar read, the count of moved titles, the
counts of the two health checks that the top bar reads, Series Files at Title Depth and Unplaced
Albums, and the count of library files that Setup and the Automatic schedule intervals read. A row holds the value with the change counts of the tables it read, which are read
before the count, so a write that lands during the count leaves the row stale. A stale row is shown
while a task run is running, because the task worker that runs it counts every stale row again
through `SharedCountRefresher` as its task ends, as a task run from the command line does as it
ends, and a page counts a stale row and stores it when no run is running, so a run that stopped
partway or a restart never leaves a count wrong. The web
kernel counts the stale rows again after a request whose own writes moved a change count, through
`OwnWrites`, so a decision a person makes, such as a match confirmed on Metadata Matches, shows on
the next page and in the top bar. It counts again only the rows that read a table the request's own
statements wrote, which `ConnectionChangeProbe::writtenBy()` learns from SQLite's authorizer as
`readsOf()` learns the reads, and asks no source at all when no stored row read one, so a
decision made while a scan runs counts only what it changed, and the rows the scan left stale wait
for the task worker. A statement whose writes SQLite cannot say, such as a change of the schema
or a text of several statements, has every stale row counted again, as before. The tally of the
rows a request counted again is the `recounts` of the "Slow request detail" line. Neither runs in the background runner's tick, which only enqueues, as
CODING_STANDARDS "Scheduling" says. The counts of Title Matching are stored under a key that names
the settings and the connections they follow, so a change to either reads and stores a row of its
own. A value whose read touched no counted table is never stored, because no change count could
say when it changed.

`ConnectionChangeProbe::changeCounts()` reads the change counts of both databases in about a
millisecond on a large library, and a page asks for them once for every value it keeps or checks.
It gives the counts it read last again while the marks read before them have not moved: the data
version and the schema version of the main database and of `runtime.db`, read with a `PRAGMA` of
each because `pragma_data_version()` reads only the main database, this connection's
`total_changes()`, and a TEMP marker table that a reopened connection has lost. Counts read inside
a transaction are never given again, because it may roll back, and the web kernel forgets the
counts at the start of every request, before it reopens a database that was replaced.
A GET or a HEAD request reads the marks themselves once, through
`ConnectionChangeProbe::holdingMarks()`, and gives them to every value it keeps or checks until
this connection runs a statement that may write, which `SqliteConnection::writesRun()` counts
without running a statement, so the top bar's alerts, which check seven kept counts, read the
marks once rather than seven times. A commit of another process during such a request is read by
the next request, and a value counted meanwhile is stored at the counts read before it, so it is
stale and never wrong.

On a large library measured 2026-10-20, a second flat page in Files for the Same
Title under the broadest filter took 134 ms with a fresh match set and 14 ms with a kept one.

## Temporary filter

The temporary filter is a set of rules carried in the URL as `temp_filters`, a JSON array in
the rule shape above without `id`. Any link in the page applies one through a
`[data-temp-filter]` attribute, such as a value in the library stats panel or a tag chip, and
`temp-filter.js` owns the hidden input and the click handler. It shows as a filter chip beside
the search, preset, and library chips, which `filter-chips.js` draws. A value of a field that holds
IDs, a library or a tag, reads by its name there and in the builder, an archived tag's included. One
whose row is gone reads by the field's `gone_label`, Removed Library or Removed Tag.

- It is ephemeral and shareable. A shared link reproduces the view, and saving one turns it
  into a filter preset rather than remembering it.
- `TempFilterRuleParser` treats it as untrusted input. Invalid JSON, a rule without a source, a field,
  or an operator, more than 24 rules, more
  than 50 values in a rule, or a value over 2,000 characters rejects the whole filter with one
  notice. A half-applied filter would look applied and return the wrong rows. A rule it takes that
  [cannot be read](#a-rule-that-cannot-be-read) matches nothing.
- `MediaFilterRuleResolver` merges it into the preset's rules by distributing the AND, so
  preset `(A or B)` with temporary `T` becomes `(A and T) or (B and T)`. A filter over
  `MAX_MERGED_GROUPS`, 64 groups, is refused, and the page says how many groups it has.
- The merge makes one rule list, so every consumer of the filter sees the temporary rules.
  Within a merged group, `same` rules from both sides share one track, as rules authored in
  one preset do.
- A temporary filter is a scope rather than an extra condition. `applyTempFilterScope()` clears
  the path and the search when it applies one, because the count each caller quotes was
  computed without them. [MEDIA_CONTROL_REGISTRY.md](MEDIA_CONTROL_REGISTRY.md) "Places,
  lenses, and view settings" covers how a jump treats it.
