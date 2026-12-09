---
title: Filter conditions
description: Every condition a filter preset or an API search can test, by its key, with the kind of value it compares and the operators it takes.
order: 2
where:
  - Media Table, Filters
covers:
  - src/Web/Api/V1/Search/ConditionCatalog.php
  - src/Web/Api/V1/Search/SearchConditions.php
  - src/MediaTable/Fields/FilterValueParser.php
  - web/assets/js/app/condition-catalog.js
  - web/assets/js/app/source-options.js
  - route:/titles/search
  - route:/files/search
  - route:/filter-presets
---

A condition checks one value of a file. Its key names the value, its operator says how the value is compared, and its values say what it is compared with. A rule in the *Filter Preset Builder* is a condition, and the API's searches and filter presets use the same conditions. [Filters](../media-table/filters.md) shows how to build and combine them, and this page lists every one.

## Keys

A key names the source and the field of the builder's *Column*, joined by a dot, such as `audio.language` for the language of an audio track. The part before the dot is the source.

| Key starts with | Source in the builder |
|---|---|
| `file`, `title`, `volume`, `entry` | *File*, *Title*, *Season / Disc*, and *Episode / Track* |
| `general`, `video`, `audio`, `text` | *General*, *Video*, *Audio*, and *Subtitle*, read from the file's tracks |
| `music`, `release`, `people` | *Music Tags*, *Release Info*, and *People*, under *Extra* |
| `mediamanager_` | The sources under *Media Manager*, for the title, the season, the episode, and the file |
| `plex_`, `jellyfin_`, `emby_` | The sources under *Plex*, *Jellyfin*, and *Emby*, for the title, the season, the episode, and the file |
| `thetvdb_`, `themoviedb_` | The sources under *TVDB* and *TMDB*, for the title, the season, and the episode |
| `nfo_` | *NFO File*, *NFO Title*, *NFO Season*, and *NFO Episode* |
| `calc_` | The sources under *Calculated*, values worked out from other files, such as a season's average size |

A key on a connection's source works once you have a connection of that kind, and a key on an NFO source once a [library path reads NFO files](../settings/libraries.md#nfo-files). Until then, the *Source* list marks the source *Unavailable*, the builder warns that an existing rule on it [matches nothing](../media-table/filters.md#a-service-with-no-connection), and an API search refuses the key with `400` `validation_failed`. An API search that runs a saved preset with such a rule, or with one that [can't be read](../media-table/filters.md#a-rule-that-cannot-be-read), such as one with no value, returns the results of the preset's other groups, and says so in `warnings`.

## Operators

The *Operator* list shows each operator by its name in the builder, and the API uses its code.

| Code | In the builder | Matches when the value |
|---|---|---|
| `eq` | `=`, or *on* for a date | Equals one of the values |
| `neq` | `≠`, or *not on* for a date | Equals none of the values, or [is missing](../media-table/filters.md#files-with-no-value) |
| `contains` | *contains* | Contains one of the values |
| `not_contains` | *does not contain* | Contains none of the values, or is missing |
| `starts_with` | *starts with* | Starts with one of the values |
| `ends_with` | *ends with* | Ends with one of the values |
| `gt` | `>`, or *newer than* for a date | Is greater than the one value, or later |
| `gte` | `≥`, or *newer than or on* for a date | Is greater than or equal to the one value |
| `lt` | `<`, or *older than* for a date | Is less than the one value, or earlier |
| `lte` | `≤`, or *older than or on* for a date | Is less than or equal to the one value |
| `is_null` | *is empty* | Is missing, as [on a file the source doesn't have](../media-table/filters.md#files-with-no-value). It takes no value |
| `is_not_null` | *is not empty* | Is present. It takes no value |
| `has_any` | *has any of* | Is a tag set with at least one of the tags |
| `has_all` | *has all of* | Is a tag set with every one of the tags |
| `has_none` | *has none of* | Is a tag set with none of the tags, including an empty one |
| `has_exactly` | *has exactly* | Is a tag set with exactly these tags and no others |
| `is_tagged` | *is tagged* | Is a tag set with at least one tag. It takes no value |
| `is_untagged` | *is untagged* | Is a tag set with no tags. It takes no value |

A condition that compares two fields of the same file takes another key instead of values, as [Compare two fields](../media-table/filters.md#compare-two-fields) describes. It takes `eq`, `neq`, `gt`, `gte`, `lt`, or `lte`, or, for two quantities, one of these with a percentage.

| Code | In the builder | Matches when the value |
|---|---|---|
| `percent_above_gte` | *At least % above* | Is at least the percentage above the other field |
| `percent_below_gte` | *At least % below* | Is at least the percentage below the other field |
| `percent_difference_gt` | *Differs by %* | Differs from the other field by more than the percentage, either way |

## Kinds of value

Each key compares one kind of value. The builder reads what you type in the value cell, and an API search takes the form in the last column. A filter can't be saved with a value of the wrong kind, or with no value where the operator needs one. Any text counts as text.

| Kind | The builder takes | An API search takes |
|---|---|---|
| `text` | Text | A string |
| `integer` | A whole number | A whole number |
| `number` | A number, such as `23.976` | A number |
| `bytes` | A size, such as `4 GB` or `700 MiB`. GB counts in thousands and GiB in 1,024s | A whole number of bytes |
| `seconds` | A duration, such as `1h 30m` or `45 min` | A number of seconds |
| `bits_per_second` | A bit rate, such as `8 Mbps` | A whole number of bits per second |
| `timestamp` | A date, such as `2024-06-30`, which is [the whole day](../media-table/filters.md#dates), a month or a year, such as `2024-06` or `2024`, which is whole too, a date with a time, or a time before now, such as `30 days ago`, which counts from each time the preset runs | An RFC 3339 instant, such as `2024-06-30T00:00:00Z`, or a day, a month, or a year, such as `2024-06-30`, `2024-06`, or `2024` |
| `boolean` | `1` for yes or `0` for no | `true` or `false` |
| `library_key` | A library from the list | A library's key, from `GET /libraries` |
| `library_folder` | A folder of a library from the list, which keeps working when you move the folder | The folder's `path` as a library in `GET /libraries` lists it, in your view |
| `name` | A Sonarr or Radarr tag or custom format, by its name | The name |
| `tag_key` | Tags from the list | A tag's `key`, from `GET /tags` |
| `choice` | One of the key's values from the list | One of the values the key's row names |

A year key, such as `title.release_year` or `plex_title.year`, takes `this year`, `last year`, or a number of years before this one, such as `5 years ago`, in the builder too, which counts back from the year it is each time the preset runs. An API search takes the year as a whole number.

A `file.file_path` or `title.title_path` value is a path as Tabularr sees it. A `file.file_extension` or `general.file_extension` value that starts with `@` names an extension group, such as `@video`, and the value list offers every group.

## Tracks

A key on a track source, marked "A track" in the lists below, checks the file's video, audio, or subtitle tracks. The rule's *Track*, or `track` in the API, picks which one:

- a position from 1
- `last`
- `same`, which makes every `same` condition on the source in one group apply to the same track
- `none`, which matches a file none of whose tracks meets every `none` condition on the source in one group

With no track, any track can match. [Rules on tracks](../media-table/filters.md#rules-on-tracks) shows the difference.

A key marked "Another field" can be compared with another such key of the same kind.

## Every condition

The keys below come from Tabularr's own API description. A preset made before a key was retired still runs, though the key is no longer listed here.

<!-- conditions:keys -->
