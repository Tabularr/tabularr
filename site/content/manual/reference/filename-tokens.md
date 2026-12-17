---
title: Filename tokens
description: Every token a filename template takes, what each one prints, and the modifiers that pad, shorten, wrap, and space a value.
order: 1
where:
  - Bulk Rename, Template
covers:
  - src/Library/Rename/FilenameTemplateTokenTable.php
  - src/Library/Rename/FilenameTemplateEngine.php
  - src/Library/Rename/TemplateContextLoader.php
  - src/Library/Rename/ArrNameFormatter.php
  - src/Library/Rename/ArrMediaInfoFormatter.php
  - src/Web/Services/CatalogTemplateFieldValueSource.php
  - web/assets/js/app/filename-template.js
  - web/assets/js/app/filename-token-builder.js
---

A filename template builds a file's name from what the library knows about it, using the same tokens as Sonarr, Radarr, and Lidarr. The *Template* mode of the *Bulk Rename* dialog previews it on the files you chose, and {task:edf12298} runs it on a schedule or over a whole library. This page lists every token Tabularr fills in and every way to format one.

## How a template reads

A template is text with tokens in braces, such as `{Series Title} - S{season:00}E{episode:00} - {Episode Title}`. The text outside the braces is written as it is, and each token is replaced by its value for the file. The template writes the name without the extension, and the file keeps its own.

- A token's name is matched ignoring spaces and capitals, so `{SeriesTitle}` is the same as `{Series Title}`. The spaces and capitals you write still change what it prints, as [Capitals and spaces](#capitals-and-spaces) explains.
- A token Tabularr doesn't know, such as a misspelled `{Series Titel}`, stays in the name as you wrote it, braces and all.
- `{{` writes `{` and `}}` writes `}`.
- A token with no value for the file prints nothing, and neither does the text around its name inside the braces, such as the brackets in `{[Quality Full]}`.

Each value is cleaned up the way Sonarr cleans a name. A colon becomes a dash, so `Missing: Dead or Alive?` prints `Missing - Dead or Alive!`. A question mark becomes an exclamation mark, an asterisk a dash, and a slash or a backslash a plus sign, and `<`, `>`, `|`, and `"` are removed. An episode's title loses the question marks, dots, and spaces at its end before that, so `Who?` prints `Who`. Then:

1. Empty brackets are removed.
2. A separator doubled up by an empty token becomes one.
3. Spaces, dashes, dots, and underscores at either end of the name are trimmed.

A file is skipped rather than renamed when every token prints nothing, when the template uses the season or the episode and the file has none, or when it uses a field that can't be part of a name. [What it skips](../rename-tasks/rename-from-template.md#what-it-skips) on the task's page lists every reason.

## The token picker

*Insert* beside the template opens the picker. *Scope* switches its lists between *Series*, *Movie*, and *Music*, the token sets of Sonarr, Radarr, and Lidarr. It opens on the scope of the first file in the dialog's list, and each row shows what the token prints for that file. *Skips if blank* marks a token that skips the file when empty, *Always blank* one Tabularr never fills in, and *In template* one the template already uses.

![The Bulk Rename dialog with the token picker open on the Series scope](shot:token-picker "The token picker on the Series scope. Each row shows what its token prints for the first episode.")

The scope only changes the lists. Every token works on every file, so `{Movie Title}` on an episode prints the series' title, and `{Track}` prints an episode's number.

## Titles

| Token | Scope | Prints |
|---|---|---|
| `{Series Title}`, `{Movie Title}` | Series, Movie | The title as the library has it |
| `{Series CleanTitle}`, `{Movie CleanTitle}` | Series, Movie | The title with its punctuation dropped and `&` written as `and` |
| `{Series TitleYear}` | Series | The title and its year, as `The Castle of Cagliostro (1979)` |
| `{Series CleanTitleYear}` | Series | The clean title and its year, as `The Castle of Cagliostro 1979` |
| `{Series TitleWithoutYear}`, `{Series CleanTitleWithoutYear}` | Series | The title, or the clean title, without a year in parentheses at its end |
| `{Series TitleThe}`, `{Movie TitleThe}` | Series, Movie | The title with a leading The, A, or An moved to its end, as `Castle of Cagliostro, The` |
| `{Series CleanTitleThe}`, `{Movie CleanTitleThe}` | Series, Movie | The clean title with its article moved to its end |
| `{Series TitleTheYear}` | Series | The title with its article moved and its year in parentheses |
| `{Series CleanTitleTheYear}` | Series | The clean title with its article moved and its year, without parentheses |
| `{Series TitleTheWithoutYear}`, `{Series CleanTitleTheWithoutYear}` | Series | The title, or the clean title, with its article moved and no year |
| `{Series TitleFirstCharacter}`, `{Movie TitleFirstCharacter}` | Series, Movie | The first letter or digit of the title once its article is moved, as `C` |
| `{Movie OriginalTitle}`, `{Movie CleanOriginalTitle}` | Movie | The title in its original language, from Sonarr or Radarr |
| `{Movie Certification}` | Movie | The age rating, such as `PG-13` |
| `{Movie Collection}` | Movie | The collection the movie is in, as the *Collection* column shows it, or nothing for a movie in none |
| `{Movie CollectionThe}`, `{Movie CleanCollectionThe}` | Movie | The collection with a leading *The* moved to the end, as it is or cleaned |

A clean title is written with plain letters, so "Café Straße" becomes `Cafe Strasse`, because Sonarr 5 and Radarr name files that way. Sonarr 4 keeps such letters, so the clean titles of the series it manages keep them too. Letters of other alphabets, such as Greek or Japanese ones, always stay, and so do all the letters of a title token without "Clean" in its name.
| `{Artist Name}` | Music | The album's artist |
| `{Album Title}` | Music | The album's title, which is the title |

## Numbers and dates

| Token | Scope | Prints |
|---|---|---|
| `{season:0}`, `{season:00}` | Series | The season number. A series file with none is skipped |
| `{episode:0}`, `{episode:00}` | Series | The episode number. A file that holds episodes in a row prints a range, as `17-E18` after an `E` |
| `{absolute:000}` | Series | The absolute episode number, or a range of them, as `017-018` |
| `{Air-Date}`, `{Air Date}` | Series | The episode's air date, as `2025-11-24` or `2025 11 24` |
| `{Series Year}`, `{Release Year}` | Series, Movie, Music | The title's year |
| `{medium:0}`, `{medium:00}` | Music | The disc number, which is the season number |
| `{track:0}`, `{track:00}` | Music | The track number, which is the episode number |

When a template uses a season or an episode number, every file needs one, so a film, or a file in a work folder with no numbers, is skipped with "Season is missing" rather than named `SE`. A template with `{Air-Date}` and no episode number, such as Sonarr's Daily format, needs the air date the same way, and skips a file without one with "Air date is missing". [A double episode needs a letter before its number](../rename-tasks/rename-from-template.md#a-double-episode-needs-a-letter-before-its-number) explains the range.

## Episode and track titles

| Token | Scope | Prints |
|---|---|---|
| `{Episode Title}` | Series | The episode's title without the dots, question marks, and spaces at its end, as Sonarr writes it, so `Let it R.I.P.` prints `Let it R.I.P`. A file that holds two or more episodes gets their titles joined with " + ", as in `Pilot + The Heist`. The titles of a story in parts, such as `The Storm (1)` and `The Storm (2)`, lose their part endings, and a title that then comes up again is written once: `The Storm` |
| `{Episode CleanTitle}` | Series | The episode's title with its punctuation dropped. The titles of a file that holds two or more episodes are joined with "and" |
| `{Track Title}` | Music | The track's title, which is the episode's title |

## IDs

| Token | Scope | Prints |
|---|---|---|
| `{ImdbId}` | Series, Movie | The IMDb ID, as `tt0079833` |
| `{TvdbId}` | Series | The TVDB ID |
| `{TmdbId}` | Series, Movie | The TMDB ID |
| `{TvMazeId}` | Series | The TVmaze ID |

Each ID comes from the library, or from Sonarr or Radarr when the library has none.

## Quality and release

| Token | Scope | Prints |
|---|---|---|
| `{Quality Full}` | Series, Movie | The quality and its revision, as `WEBDL-1080p Proper` or `WEBDL-1080p v2` |
| `{Quality Title}` | Series, Movie | The quality, as `WEBDL-1080p` |
| `{Quality Proper}` | Not listed | The revision alone: the version, such as `v2`, or else `Proper` |
| `{Release Group}` | Series, Movie | The release group, as `GROUP` |
| `{Edition Tags}` | Movie | The edition, with each word capitalized, as `Remastered Edition` |
| `{Custom Formats}` | Series, Movie | The file's custom formats, sorted by name and separated by spaces |
| `{Custom Format:FormatName}` | Series, Movie | The custom format named after the colon, when the file has it |

The quality, the release group, and the edition come from Sonarr or Radarr when they track the file, and otherwise from the release details read from the file's name when it was first scanned. A Sonarr or Radarr connection that is turned off gives no value, so the name takes what the library and the file's name hold. A value changed in the *Release Info* dialog overrides both. The custom formats are the ones Sonarr or Radarr include when renaming.

## Media information

| Token | Scope | Prints |
|---|---|---|
| `{MediaInfo Simple}` | Series, Movie | The video codec and the audio codec, as `x265 EAC3 Atmos` |
| `{MediaInfo Full}` | Series, Movie | The codecs, then the audio languages as `{MediaInfo AudioLanguages}` prints them and the subtitle languages, as `x265 AAC [EN+JA] [EN]` |
| `{MediaInfo VideoCodec}`, `{MediaInfo Video}` | Series, Movie | The video codec, as `x265` |
| `{MediaInfo VideoBitDepth}` | Series, Movie | The video's bit depth, as `10` |
| `{MediaInfo VideoDynamicRange}` | Series, Movie | `HDR` for a video with a dynamic range format, and nothing otherwise |
| `{MediaInfo VideoDynamicRangeType}` | Series, Movie | The dynamic range formats, as `DV`, `DV HDR10`, or `HDR10Plus`, the same short name the dynamic range chip in *Edit Tracks* shows |
| `{MediaInfo AudioCodec}`, `{MediaInfo Audio}` | Series, Movie | The first audio track's codec, as `EAC3 Atmos` |
| `{MediaInfo AudioChannels}` | Series, Movie | The first audio track's channels, as `5.1` |
| `{MediaInfo AudioLanguages}` | Series, Movie | The audio languages, as `[EN+JA]`, and nothing when English is the only one |
| `{MediaInfo AudioLanguagesAll}` | Series, Movie | The audio languages, English alone included, as `[EN]` |
| `{MediaInfo SubtitleLanguages}`, `{MediaInfo SubtitleLanguagesAll}` | Series, Movie | The subtitle languages of the file's own tracks, as `[EN]` |

`{MediaInfo Video}`, `{MediaInfo Audio}`, `{MediaInfo SubtitleLanguagesAll}`, and `{Quality Proper}` are Sonarr names that the picker doesn't list, and they print what their row says. The media information comes from the last scan that read the file.

A library scan that finds more than 100 new files reads them with a fast MediaInfo read, which can leave the audio codec, the audio channels, or the dynamic range of some video files empty or wrong, such as DTS for a DTS-HD Master Audio track. A rename by a token that shows one of those, such as `{MediaInfo AudioCodec}`, `{MediaInfo AudioChannels}`, `{MediaInfo Audio}`, `{MediaInfo Simple}`, `{MediaInfo Full}`, `{MediaInfo VideoDynamicRange}`, or `{MediaInfo VideoDynamicRangeType}`, leaves such a file out until its *Detailed MediaInfo* is read, and says why. So does a library field a fast read can get wrong, such as `{audio.bit_rate}`, `{audio.delay}`, `{video.frame_rate}`, `{video.frame_count}`, `{video.hdr_format}`, or `{general.duration}`, which a fast read can give with the start of a late clock in it when it gives the video no *Delay*. {task:344efb6d} has the whole rule.

## Always blank

These tokens are accepted, but Tabularr has no value for them, so each prints nothing.

| Token | Why |
|---|---|
| `{Original Title}`, `{Original Filename}` | The release's original name is not kept |
| `{Release Hash}` | The release hash is not kept |
| `{Quality Real}` | The REAL flag is not kept |
| `{MediaInfo 3D}` | Whether a video is 3D is not kept |
| `{Preferred Words}` | Sonarr dropped preferred words |

## Change how a token prints

### Capitals and spaces

A token name written all in capitals prints its value in capitals, and one written all in lowercase prints it in lowercase, so `{EPISODE TITLE}` prints `Café` as `CAFÉ`. Any other mix prints the value as it is. Numbers aren't affected.

| Template | Prints |
|---|---|
| `{Series Title}` | `The Castle of Cagliostro` |
| `{SERIES TITLE}` | `THE CASTLE OF CAGLIOSTRO` |
| `{series title}` | `the castle of cagliostro` |
| `{Series.Title}` | `The.Castle.of.Cagliostro` |
| `{Series-Title}` | `The-Castle-of-Cagliostro` |
| `{Series_Title}` | `The_Castle_of_Cagliostro` |

A dot, a dash, or an underscore between the two words of a token's name replaces every space in the value. A name of three words or more, such as `{Series Clean Title}`, isn't a token and stays as written.

### Padding

`:0`, `:00`, or `:000` after a number pads it with zeros to that many digits, so `{season:00}` prints `02` and `{absolute:000}` prints `005`. It works on `{season}`, `{episode}`, `{absolute}`, `{medium}`, and `{track}`, and a number with more digits keeps them all.

### Shorten a value

A number after the colon of any other token shortens its value to that many characters, including the `...` at the end. A negative number keeps the end instead. The titles of a file that holds two or more episodes are shortened as Sonarr shortens them: the first and the last title stay with `...` between them, or the first alone when both are too long, and a negative number leaves them whole.

| Template | Prints |
|---|---|
| `{Series Title:10}` | `The Cas...` |
| `{Series Title:-10}` | `...liostro` |

The picker's *Truncate* offers 30, 50, and -30 for tokens that print a title, a release group, or an edition.

### Wrap a value

Text inside the braces before or after the name only prints when the token has a value. Before the name it can be a space, `-`, `.`, `_`, `[`, or `(`, and after it a space, `-`, `.`, `_`, `)`, or `]`.

| Template | A file with a release group | A file with none |
|---|---|---|
| `{Series Title}{ - Release Group}` | `Missing - Dead or Alive! - GROUP` | `The Castle of Cagliostro` |
| `{Series Title}{-Release Group}` | `Missing - Dead or Alive!-GROUP` | `The Castle of Cagliostro` |
| `{Series Title}{(Release Group)}` | `Missing - Dead or Alive!(GROUP)` | `The Castle of Cagliostro` |

The picker's *Wrap* offers these choices, plus `[ ]` and `.`.

### Plex's edition and ID tags

`{edition-{Edition Tags}}` prints `{edition-Remastered Edition}`, and `{imdb-{ImdbId}}` prints `{imdb-tt0079833}`, the tags Plex reads from a name. The TMDB and TVDB IDs take the same form: `{tmdb-{TmdbId}}` prints `{tmdb-15371}` and `{tvdb-{TvdbId}}` prints `{tvdb-81189}`. `imdbid-`, `tmdbid-`, and `tvdbid-` work too, as `{tmdbid-{TmdbId}}` prints `{tmdbid-15371}`. Each prints nothing when the file has no value, braces included.

The picker's *Wrap* offers `edition-{ }` on *Edition Tags*, and the ID's own tag on *ImdbId*, *TmdbId*, and *TvdbId*.

### Choose custom formats

| Template | Prints |
|---|---|
| `{Custom Formats}` | Every custom format of the file, as `NF v2` |
| `{Custom Formats:NF,AMZN}` | Only the formats named after the colon, separated by commas |
| `{Custom Formats:-v2}` | Every format except those named after the minus sign |
| `{Custom Format:NF}` | `NF` when the file has that format, and nothing otherwise |

Format names must match exactly, capitals included.

## Library fields

`{source.field}` prints any *Media Table* field, using the same name as a [filter condition](filter-conditions.md#keys), such as `{video.height}`, `{audio.language_normalized}`, `{release.source}`, or `{title.studio}`. The picker lists them under *Library Fields*, with the sources down its left in the same order and families as the column builder. A source that has nothing behind it, such as Plex while no Plex connection exists, is left out, unless the template names it, and then it is grayed out with a sentence that says what brings it. A field must be written in lowercase, so `{Video.Height}` stays as written. It prints its value as the table shows it, so a field that holds a code, such as *Match Method*, prints its name, such as Source ID, and a field that holds several names, such as *Genres*, prints them with a comma between each, such as `Animation, Comedy`. The *Releases* and *Awards* fields of a metadata provider, such as `thetvdb_details.awards`, hold commas inside each item, so they print a semicolon between the items. Capitals, separators, and a length after a colon have no effect, but text inside the braces works, so `{Series Title}{-video.height}` ends with `-1080`.

A track field prints every track's value, separated by spaces, so `{audio.language_normalized}` prints `EN JA`. These print only the first track's value: `video.format`, `video.codec_id`, `video.bit_depth`, `video.hdr_format`, `video.width`, `video.height`, `video.language`, `audio.format`, `audio.channels`, and `audio.language`.

A few fields can't be part of a name, and the picker marks them *Not available*. A template that uses one skips every file, with this reason:

| Field | Reason |
|---|---|
| `file.file_path`, `file.folder_path`, `file.root_dir`, `title.title_path` | This template includes a file path |
| Any field of a *Calculated* source, whose key starts with `calc_` | This template includes a calculated field |
| A field named `extra` or `misc` | This template includes a JSON document |
| A provider's *Homepage*, such as `themoviedb_title.homepage`, and the *Official Site*, *Facebook*, *Instagram*, *X (Twitter)*, *YouTube*, *Reddit*, *TikTok*, *Trailers*, and *Based On* fields of a metadata provider, such as `thetvdb_details.official_site` | This template includes a web address, which a file name cannot hold |

## Pitfalls and quirks

### A spaced-out title with a colon keeps a dash

The separator replaces the spaces before the colon is cleaned up, as in Sonarr and Radarr, so `{Series.Title}` on `Missing: Dead or Alive?` prints `Missing-.Dead.or.Alive!`, the same name Sonarr writes. `{Series.CleanTitle}` removes the punctuation first and prints `Missing.Dead.or.Alive`.

### Check a template before a run

An unknown token stays in the name, and a token with no value for a file quietly disappears. The rename dialog's preview shows each file's new name, and a *Dry Run* of {task:edf12298} shows the names a run would write.
