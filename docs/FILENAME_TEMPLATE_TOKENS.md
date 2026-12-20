---
covers:
  - task:edf12298
  - task:05b7ea32
  - src/Library/Rename/FilenameTemplateTokenTable.php
  - src/Library/Rename/FilenameTemplateEngine.php
  - src/Library/Rename/TemplateContextLoader.php
  - src/Library/Release
  - src/Tasks/User/Rename/RenameFromTemplate.php
  - web/assets/js/app/filename-template.js
  - tests/Fixtures/filename-template-parity.json
---

# Filename template tokens

A filename template rebuilds a file's name from what the app knows about it, in the token
dialect of Sonarr and Radarr. The catalog `App\Library\Rename\FilenameTemplateTokenTable` is
the authority for the tokens, and the table at the end of this document is its human form. A
test walks every row through a canned context, so a token dropped from the engine renders as
a literal `{Token}` and fails, and a second test fails when a context key in the catalog has
no row here.

## Where a template renders

| Surface | Use |
|---|---|
| Bulk Rename dialog, Template mode | `BulkRenameMode::Template` beside Current name, Name list, and Edit. The dialog remembers the last applied mode in `ui.bulk_rename_last_mode`. Rename presets record their mode, and the four TRaSH layouts, Standard, Daily, Anime, and Movie, are seeded as Template presets. |
| [Rename from Template](../site/content/manual/rename-tasks/rename-from-template.md) | A user task that takes a Template preset, a raw template, or with neither the Naming Formats of the File Naming page, the one the file's kind and its series' type in Sonarr give it, for a run, a schedule, the CLI, or the API. Its Rename Title Folders option and [Rename Title Folders from Template](../site/content/manual/rename-tasks/rename-title-folders-from-template.md) render the folder formats with the same engine. |

Both go through `RenameFiles` in the template plan mode, so a render and its accounting have
one path. `TemplateContextLoader` builds the contexts for a batch of `media_file_id`s in a
fixed number of statements per chunk, and never one query per file. It reads only the
`{group.field}` values `FilenameTemplate::fieldKeys()` names, because reading all of them
takes seconds for a season. The dialog embeds the contexts so its preview renders in the
browser: the naming tokens of every file, and every field of the first file, which the field
picker shows as examples. A template that names a field the dialog has not read posts the
files and the fields to `/partials/ctx-dialog/bulk-rename/field-values`, which answers with
those values alone. The server renders again when the rename runs, so a stale preview can only
be wrong, never rename wrongly.

PHP's `FilenameTemplateEngine` and the browser's `filename-template.js` are one renderer in
two languages. `tests/Fixtures/filename-template-parity.json` drives both test suites, so
the two cannot drift.

No scan renames a file. A rename on scan would fight Sonarr, Radarr, and every import folder,
so the task is run by the user or by a schedule the user creates.

## The rules of a render

The engine takes a flat map of already resolved values. Codec mapping (`x264` not
`AVC / High@L4`) and `{Custom Formats}` include-when-renaming live in
`TemplateContextLoader`. Unknown `{…}` stays literal. `{file.file_path}`,
`{file.folder_path}`, `{file.root_dir}`, `{title.title_path}`, `{*.extra}`, `{*.misc}`,
`{*.homepage}`, the links, the trailers, and the sources a title is based on that a provider's
Details group keeps, such as `{thetvdb_details.official_site}`, and `{calc_*…}` skip the file
rather than writing a path, a JSON document, or a web address into a name. The parity fixture
carries the three blocked lists, so the JS preview skips what the run skips.

Wrapping `{[Quality Full]}`, `{-Release Group}`, `{edition-{Edition Tags}}`, and the ID tags
`{imdb-{ImdbId}}`, `{tmdb-{TmdbId}}`, and `{tvdb-{TvdbId}}` drops the prefix and suffix when
the value is empty. `{season:00}` pads, and so do
`{episode}`, `{absolute}`, `{medium}`, and `{track}`. A file carries the scope its title's
kind names. A file whose template names `{season}` or `{episode}` skips when that number
is missing, whatever its scope, because `FilenameTemplateTokenTable::NEEDED_NUMBER_KEYS`
lists them. A film or a file in a work folder therefore skips rather than renders `SE`. No
other missing number skips a movie or a music file. Year is never required. A template that names
the air date and prints neither an episode nor an absolute number, such as Sonarr's Daily Episode
Format, tells the episodes apart by the date alone. A file with no air date then skips with "Air date
is missing.", and a file of two or more episodes skips too, because its name would hold the first
date alone and Sonarr would count the other episodes as missing. A season is no episode number.

A render in which every token came back empty is a skip, not a name. The literals
between the tokens would otherwise be the whole filename: the TRaSH Standard layout
against a file with no metadata renders `SE`, and the Movie layout renders nothing at
all, which is a rename to the bare extension. A template of literals alone still
renders, because those literals are the name that was asked for.

A file whose media item covers two or more entries in a row is named as a range, as
Sonarr's Prefixed Range style writes it. `TemplateContextLoader` sets `lastepisode` and
`lastabsolute` for such a file, and joins its episode titles with "and". The engine then
renders `S{season:00}E{episode:00}` as `S01E01-E03` and `{absolute:000}` as `001-003`. The
`E` or `x` right before `{episode}` starts the second number and keeps its case, so a
template with no such letter skips the file. A file whose numbers have a gap, or whose episodes
are of two seasons, gets no `lastepisode` and skips any template naming `{episode}`, because no
range names 1 and 3 alone, nor the last episode of one season and the first of the next.

The range's first number is the lowest of the entries and its last the highest, whatever
order the entries were linked in. Absolute numbers follow the same rule. A file with an
absolute number but no `lastabsolute`, because its absolute numbers have a gap or one entry
has none, skips any template naming `{absolute}` with "The file's absolute numbers are not
in a row." The JS mirror in `filename-template.js` skips it the same way.

A file that is one part of a split film or of a split episode keeps its name, because no token
holds the part number, so the parts of one episode, such as `pt1` and `pt2`, would render to one
name and the second would lose its number. `TemplateContextLoader` sets `file.film_parts` for a
film whose title holds a live file on more than one item, and `file.episode_parts` for an episode
whose items with a live file carry more than one part number. Two items of one part number on one
episode are a file that also holds the next episode and a file of that episode alone, which are
no parts. The loader also counts the stack the file is in among its folder's other videos, by
the rule `MediaPartParser::stacks()` reads, because a run over files no scan has read registers
each file only when it reaches it, so its `pt1` comes before the library knows of the `pt2`. The
engine and its JS mirror skip both kinds of part.

Only the `{group.field}` IDs in `TemplateContextLoader::SUPPORTED_FIELDS` resolve. The
field picker offers that list and nothing wider, because a catalog column the loader
has no mapping for renders empty in the preview and in the worker alike.

A token ID is matched with its punctuation stripped and its case folded, so `Mediainfo
AudioCodec` and `MediaInfo AudioCodec` are the same token. The Token column below is the
canonical spelling and the builder inserts that one. The seeded TRaSH presets keep the
guide's own spelling instead, because they are a verbatim copy of it.

## Release facts

Tags such as `WEBDL-1080p`, `[DSNP]`, `-LAZY`, and `v2` live only in a file's name, and a
clean rename would destroy them. The scan therefore parses them into `media_file_releases`
when it registers a file, and a template reads them from there. They appear as the Release
group in the column, filter, and style builders.

| Part | Does |
|---|---|
| `ReleaseFactsParser` | Reads source, resolution, quality name, streaming service, release group, edition, proper, repack, and version from a name. The resolution comes from a `p` form, else `4K` or `UHD` as 2160, else a DVD or SDTV source as 480, as Sonarr rates them. A caller may pass a picture resolution for a name with a source and none, which only [Find Mixed Video Quality](../site/content/manual/find-tasks/find-mixed-video-quality.md) does, so a stored release never takes one. An audio file's name is a track's, so nothing is read from it. A group after a video codec or a bit depth, as in `-x265-GROUP`, is the group alone. A streaming service whose code is also a word, such as `IT`, `MAX`, or `NOW`, which `SettingsRegistry::RELEASE_STREAMING_SERVICE_WORDS` lists, is read only where it stands as a tag, before `WEB` or alone inside brackets, so an episode title or a language list never names one. Codec, channels, HDR, and languages are MediaInfo's. |
| `MediaFileReleaseRepository::parseAndStoreNew()` | Stores the parse of a new file, called by `LiveFileRegistrar`. |
| `MediaFileReleaseRepository::carryBackOrStoreMissing()` | Gives a row that is live again and has no edits of its own, or older ones, the facts of the file a restore displaced, and one with no facts at all those of every name it had, called by `MediaFileLifecycleRepository`. |
| `MediaFileReleaseRepository::carryOverAndMerge()` | Carries a row onto the new `media_files` row of a rename, move, or replacement, called by `ScannedFilePipeline` for a rename it classifies and by `OutputFileReconciler` for the app's own. The row keeps the `parser_version` of the facts it carries. Where it fails, the old row keeps its facts. |
| `ReleaseFactsMerger::merge()` | Parses the old and the new name, and changes a stored field only where the two parses differ. |
| Release Info | `ReleaseInfoController` writes the facts the user changes, adds each changed field to the row's overrides, and stamps `edited_at`. It never renames. |
| [Re-read Release Facts](../site/content/manual/system-tasks/re-read-release-facts.md) | A system task that reads every file with no row, or with an older `parser_version` and no `edited_at`. It is never scheduled by default, and a migration never parses. |
| `ReleaseFactsCorrector` | Decides what the task stores for a row an older parser read. |
| `ReleaseNameHistoryReader` | Reads the earlier names of a file from the soft-deleted rows it left, through `media_file_events`, or the bytes or the path of a row deleted at the second the next one was made. |

The merge rule protects both a rename and an edit. Changing `WEBDL` to `DVD` in the name
updates the source. Stripping `[WEBDL-1080p]` from the name parses a source before and none
after, so the source stays. A group the user set to `FOO` survives a later rename that leaves
`-LAZY` in the name, because the group did not change between the two parses. A field in the
overrides keeps its edited value whatever the names say. Clearing a field is done in Edit
Release Info.

A row an older parser read can hold a fact its present name lacks, because a rename carried it, so
the task does not store the parse of the name over it:

| The stored value | The task |
|---|---|
| Empty | Fills it from the name |
| Not what the name gives, and an older parser read that very value from the name | Takes the name's value |
| Gone from the name, and an older parser read that very value from a name the file had, every name is known, and the present parser reads it from none of them | Empties it, or takes the right value of the earlier name |
| Anything else | Keeps it, because a rename may have carried it |

`ReleaseFactsParser::retiredReadings()` is what older parsers read wrongly. A version that stops
reading something adds it there, or the task keeps the stored value. Every name is known when the
oldest recorded row is as old as its `media_items` row, which the file's first row made. A purge
deletes earlier rows, and the task then keeps what it would have emptied. The row takes the present
`parser_version` either way.

A token reads the media manager's file first and the release facts second, so a file Sonarr
or Radarr knows takes their answer. `media_file_releases` is a side table because
`media_files` takes no new columns, and because a guess from a name must not be written into
the rows that record what Sonarr or Radarr said.

## Tokens that wait for Detailed MediaInfo

A token that renders from a MediaInfo field a fast read can get wrong makes its rename wait for
the file's detailed read. `TemplateDetailedMediaInfoNeed` maps each such token to its field.
The naming tokens are the audio codec tokens with `{MediaInfo Simple}` and `{MediaInfo Full}`,
which hold the audio codec, `{MediaInfo AudioChannels}`, and the two dynamic range tokens. The
`{group.field}` tokens are those of the audio format, channel layout, bit rate, delay, and service
kind columns, of the video frame rate, frame count, delay, and HDR format columns, and of the
file's length, `{general.duration}`, which waits only while the fast read left the video delay
empty, such as `{audio.bit_rate}` or `{video.frame_rate}`. A template with none of them never waits.
[MEDIAINFO_PARSE_SPEED.md](MEDIAINFO_PARSE_SPEED.md#tasks-that-need-detailed-mediainfo) has the
rule and what a waiting file's run does.

## Reasons that hold

- The dialect is Sonarr's and Radarr's because the layouts users paste, such as the TRaSH
  guides, are written in it. A second dialect, such as FileBot's, would be a second parser
  and a dialect selector.
- The app's own fields use `{group.field}`, the IDs of the column and filter builders.
  Sonarr tokens use spaces and capitals, and `{group.field}` uses a dot, so the two cannot
  collide.
- Season and episode come from `media_volumes.number` and `media_entries.number` and are
  never parsed from the name again. The scan's parser already failed when they are missing,
  and a weaker pattern would invent numbers it refused.
- Copy in the template builder puts the template with its braces on the clipboard, so what is
  copied is what Sonarr accepts.

## The builder's catalog

`FilenameTemplateTokenTable::builderScopes()` is this same list ordered for the Bulk
Rename token builder, keyed by `MediaKind`: Sonarr's categories in Sonarr's order under
the Series scope, Radarr's under the Movie scope, Lidarr's under the Music scope, and one
row per insert the builder offers. The dialog opens on the scope of the first file. A
scope's `required` list is the keys of its required rows, which both engines read. A row
names the text between the braces, the sample it shows when no file context is loaded,
whether a blank value skips the file, and which modifiers apply. Padded numbers are their own
rows, so `{season:0}` and `{season:00}` are two rows of one token.

The modifiers a row may carry are the ones both engines implement:

| Modifier | What the builder writes |
|---|---|
| `wrap` | `{[Token]}`, `{(Token)}`, `{ - Token}`, `{-Token}`, or `{.Token}`, so a blank value drops the wrap with it. |
| `truncate` | `{Token:30}` from the end, `{Token:-30}` from the start. As in Sonarr and Radarr, a text of more characters than the length is cut, counted as UTF-16 does, and it then keeps the whole characters that fit in that many bytes of UTF-8 with the three dots, so a title in Greek or Japanese keeps fewer of them. `{Episode Title}` and `{Episode CleanTitle}` of a file of several episodes keep the first and the last title around an ellipsis when all of them pass the length, the first title before one when those two pass it as well, and otherwise as much of the first title as fits. The length of these two tokens counts bytes of UTF-8 for a file of one episode as well, as in Sonarr, and a negative one cuts nothing. |
| `name` | `{Custom Format:Name}`, one named format. |
| `edition` | `{edition-{Edition Tags}}`, which prints the braces Radarr writes. |
| `imdb`, `tmdb`, `tvdb` | `{imdb-{ImdbId}}`, `{tmdb-{TmdbId}}`, or `{tvdb-{TvdbId}}`, the same form, offered on its own ID. |

Sonarr's and Radarr's `:EN+DE`, `-DE`, and `EN+` language filters on `MediaInfo Full`,
`AudioLanguages`, and `SubtitleLanguages` are not implemented by either engine, so the
builder does not offer them. Radarr's `{Movie Title:DE}` title language is not
implemented either. `FilenameTemplateTokenTableTest` fails the build on a row whose key
is not in the table below, whose insert does not simplify to its own key, or that offers
a modifier outside the list above.

| Token | Context key | Column | Formatting |
|---|---|---|---|
| `{Series Title}` | `seriestitle` | `title.title` | Raw title. |
| `{Series CleanTitle}` | `seriescleantitle` | `title.title` | Sonarr CleanTitle. |
| `{Series TitleYear}` | `seriestitleyear` | `title.title`, `title.release_year` | Title (Year). |
| `{Series CleanTitleYear}` | `seriescleantitleyear` | `title.title`, `title.release_year` | CleanTitle and the year, without parentheses. |
| `{Series TitleWithoutYear}` | `seriestitlewithoutyear` | `title.title` | Trailing (Year) stripped. |
| `{Series CleanTitleWithoutYear}` | `seriescleantitlewithoutyear` | `title.title` | CleanTitle without year. |
| `{Series TitleThe}` | `seriestitlethe` | `title.title` | The X becomes X, The. |
| `{Series CleanTitleThe}` | `seriescleantitlethe` | `title.title` | CleanTitle plus The. |
| `{Series TitleTheYear}` | `seriestitletheyear` | `title.title`, `title.release_year` | TitleThe (Year). |
| `{Series CleanTitleTheYear}` | `seriescleantitletheyear` | `title.title`, `title.release_year` | CleanTitleThe and the year, without parentheses. |
| `{Series TitleTheWithoutYear}` | `seriestitlethewithoutyear` | `title.title` | TitleThe without year. |
| `{Series CleanTitleTheWithoutYear}` | `seriescleantitlethewithoutyear` | `title.title` | CleanTitleThe without year. |
| `{Series TitleFirstCharacter}` | `seriestitlefirstcharacter` | `title.title` | First alphanumeric. |
| `{Series Year}` | `seriesyear` | `title.release_year` | Four-digit year. |
| `{Season}` / `{season:00}` | `season` | `volume.number` | Padding via `:00`. |
| `{Episode}` / `{episode:00}` | `episode` | `entry.number` | Padding via `:00`. |
| `{Absolute}` / `{absolute:000}` | `absolute` | `entry.absolute_number` | Padding via `:000`. |
| `{Air Date}` / `{Air-Date}` | `airdate` | `entry.release_date` | Spaces, separator rewrites. |
| `{Episode Title}` | `episodetitle` | `entry.name` | The episode title without the dots, question marks, and spaces at its end, as Sonarr writes it. A file of several episodes joins their titles with " + ". `ArrNameFormatter::episodeTitles()` ends each title that way first, takes off a part ending such as `(1)`, `Part 2`, or `Pt. 2`, and writes a title that comes up again once, as Sonarr does. |
| `{Episode CleanTitle}` | `episodecleantitle` | `entry.name` | Sonarr's CleanTitle of each title, joined with ` and ` for a file of several episodes. |
| `{Original Title}` | `originaltitle` | | Empty. Scene name is not stored. |
| `{Original Filename}` | `originalfilename` | | Empty. Scene filename is not stored. |
| `{Release Group}` | `releasegroup` | `mediamanager_file.release_group`, `release.release_group` | Servarr then release. |
| `{Release Hash}` | `releasehash` | | Empty. |
| `{Quality Full}` | `qualityfull` | `mediamanager_file.quality_name`, `release.quality_name` | Title plus Proper. |
| `{Quality Title}` | `qualitytitle` | `mediamanager_file.quality_name`, `release.quality_name` | WEBDL-1080p. |
| `{Quality Proper}` | `qualityproper` | `release.proper`, `release.version` | `Proper` or `v2`. |
| `{Quality Real}` | `qualityreal` | | Empty. REAL is not stored. |
| `{MediaInfo Video}` / `{MediaInfo VideoCodec}` | `mediainfovideo`, `mediainfovideocodec` | `video.format` | `x264` not `AVC`. The encoder name decides, then the scene name, then `x264`. `codec_id` is never read: every Matroska AVC file carries `V_MPEG4/ISO/AVC`. |
| `{MediaInfo VideoBitDepth}` | `mediainfovideobitdepth` | `video.bit_depth` | `8` when the column is empty, and nothing at all when the file has no mediainfo. The TRaSH Anime layout then renders `[bit]`, which is what Sonarr renders too. |
| `{MediaInfo Audio}` / `{MediaInfo AudioCodec}` | `mediainfoaudio`, `mediainfoaudiocodec` | `audio.format` | EAC3 not E-AC-3. |
| `{MediaInfo AudioChannels}` | `mediainfoaudiochannels` | `audio.channels` | 5.1 from channel count. |
| `{MediaInfo AudioLanguages}` | `mediainfoaudiolanguages` | `audio.language_normalized` | ISO codes, skip English-only. |
| `{MediaInfo AudioLanguagesAll}` | `mediainfoaudiolanguagesall` | `audio.language_normalized` | ISO codes, keep English. |
| `{MediaInfo SubtitleLanguages}` | `mediainfosubtitlelanguages` | `text.language_normalized` | ISO codes over every text stream. |
| `{MediaInfo SubtitleLanguagesAll}` | `mediainfosubtitlelanguagesall` | `text.language_normalized` | Same as SubtitleLanguages. |
| `{MediaInfo Simple}` | `mediainfosimple` | video and audio codecs | Video codec then audio codec. |
| `{MediaInfo Full}` | `mediainfofull` | codecs and languages | Codecs plus language tags. |
| `{MediaInfo VideoDynamicRange}` | `mediainfovideodynamicrange` | `video.hdr_format` | HDR or empty. |
| `{MediaInfo VideoDynamicRangeType}` | `mediainfovideodynamicrangetype` | `video.hdr_format` | DV, HDR10, HDR10Plus. Both dynamic range tokens read the HDR format with its compatibility, as Edit Tracks does, because MediaInfo names HDR10 by its standard, SMPTE ST 2086, and puts HDR10 in the compatibility. |
| `{MediaInfo 3D}` | `mediainfo3d` | | Empty. Multi-view is not stored. |
| `{Custom Formats}` | `customformats` | `mediamanager_file.custom_formats` | Included names, sorted by name. |
| `{Custom Format:Name}` | `customformat` | `mediamanager_file.custom_formats` | One included name. |
| `{Preferred Words}` | `preferredwords` | | Empty. Sonarr v3 leftover. |
| `{ImdbId}` | `imdbid` | `title.imdb_id`, `mediamanager_title.imdb_id` | tt ID. |
| `{TvdbId}` | `tvdbid` | `title.tvdb_id`, `mediamanager_title.tvdb_id` | Integer ID. |
| `{TmdbId}` | `tmdbid` | `title.tmdb_id`, `mediamanager_title.tmdb_id` | Integer ID. |
| `{TvMazeId}` | `tvmazeid` | `title.tvmaze_id`, `mediamanager_title.tvmaze_id` | Integer ID. |
| `{Movie Title}` | `movietitle` | `title.title` | Raw title. |
| `{Movie CleanTitle}` | `moviecleantitle` | `title.title` | Sonarr CleanTitle. |
| `{Movie TitleThe}` | `movietitlethe` | `title.title` | The X becomes X, The. |
| `{Movie CleanTitleThe}` | `moviecleantitlethe` | `title.title` | CleanTitle plus The. |
| `{Movie TitleFirstCharacter}` | `movietitlefirstcharacter` | `title.title` | First alphanumeric. |
| `{Movie OriginalTitle}` | `movieoriginaltitle` | `mediamanager_title.original_title` | Original title when stored. |
| `{Movie CleanOriginalTitle}` | `moviecleanoriginaltitle` | `mediamanager_title.original_title` | CleanTitle of original title. |
| `{Movie Certification}` | `moviecertification` | `title.certification`, `mediamanager_title.certification` | Rating string. |
| `{Movie Collection}` | `moviecollection` | `title.collection` | Collection name. |
| `{Movie CollectionThe}` | `moviecollectionthe` | `title.collection` | The X becomes X, The. |
| `{Movie CleanCollectionThe}` | `moviecleancollectionthe` | `title.collection` | CleanTitle plus The. |
| `{Release Year}` | `releaseyear` | `title.release_year` | Four-digit year. |
| `{Edition Tags}` | `editiontags` | `mediamanager_file.edition`, `release.edition` | Title case edition. |
| `{Artist Name}` | `artistname` | `title.artist` | Raw artist name. |
| `{Album Title}` | `albumtitle` | `title.title` | Raw album title. |
| `{Medium}` / `{medium:00}` | `medium` | `volume.number` | Padding via `:00`. |
| `{Track}` / `{track:00}` | `track` | `entry.number` | Padding via `:00`. |
| `{Track Title}` | `tracktitle` | `entry.name` | Raw track name. |

A clean title is the title with `&` written as "and" and without the punctuation Sonarr and Radarr
drop, as `ArrNameFormatter::cleanTitle()` makes it. Its letters are the ones the title's media manager
writes, which `CleanTitleLetters` knows, because the media manager would otherwise want to rename the
file back. Sonarr 5 and Radarr write plain Latin letters, so `Café Straße` is `Cafe Strasse`, and they
change the letters before a length such as `{Movie CleanTitle:50}` cuts the title. Sonarr 4 keeps the
letters. The version of the connection that holds the title decides, from `connection_versions`, or of
the one that manages its library while none holds it, and a title with neither, or with a version
nobody has seen yet, gets plain letters. A letter of another alphabet always stays, and so do the
letters of every other title token. Radarr keeps `Ð`, `ð`, and `þ`, which Sonarr 5 writes as `D`, `d`,
and `th`. `tests/Fixtures/clean-title-letters.json` holds what both wrote for 4,280 letters in the lab.

`{title.title}`, `{video.height}`, and `{release.source}` are `{group.field}` IDs from
`MediaColumnReferenceCatalog`. They are not in this table. The engine looks them up
after Sonarr tokens. `CatalogTemplateFieldValueSource` reads their values as the table cell
shows them: a field with `value_labels` prints the name of its stored code, such as Source ID
for a match method of `source_id`, and a JSON list of names prints the names joined by `, `. A
list that does not decode prints as stored. A list of a provider's Details group prints its names
joined by `, ` too, and the items of Releases and Awards, which hold commas of their own, joined
by `; `.
