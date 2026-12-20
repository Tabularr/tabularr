---
title: Filters
description: A filter narrows the Media Table to the files its rules match, on anything in the file, its tracks, or a connected service. Save the rules as a filter preset and they are one click away, or apply them for the moment as a temporary filter. The search box in the top bar finds files and titles by their names.
order: 3
where:
  - Media Table, Filters
  - Settings → Media Table
covers:
  - src/Web/Views/partials/filter-preset-select.php
  - src/Web/Views/partials/media-table/filter-builder-modal.php
  - src/Web/Views/partials/media-table/filter-options-menu.php
  - src/MediaTable/Presets/AdditionalFiles.php
  - src/MediaTable/Fields/TrackPosition.php
  - src/MediaTable/Fields/FieldComparisonCatalog.php
  - src/Web/Services/MediaFilterRuleResolver.php
  - src/Web/Services/TempFilterRuleParser.php
  - src/Web/Query/MediaTableWhereBuilder.php
  - src/Web/Query/LinkedRowFilterConditions.php
  - web/assets/js/app/filter-builder.js
  - web/assets/js/app/condition-catalog.js
  - web/assets/js/app/condition-rows.js
  - web/assets/js/app/column-picker.js
  - web/assets/js/app/temp-filter.js
  - web/assets/js/app/filter-chips.js
  - web/assets/js/app/filters.js
  - web/assets/js/app/filter-options.js
  - web/assets/js/app/library-scope.js
  - web/assets/js/app/table-layout.js
  - docs/FILTERS.md
  - docs/MEDIA_CONTROL_REGISTRY.md
  - web/assets/templates/filter/aac-sbr-audio.json
  - web/assets/templates/filter/cabac-at-level-4-1.json
  - web/assets/templates/filter/high-frame-rate.json
  - web/assets/templates/filter/high-bitrate.json
  - web/assets/templates/filter/low-video-bitrate.json
  - web/assets/templates/filter/large-audio-tracks.json
  - web/assets/templates/filter/multiple-audio-tracks.json
  - web/assets/templates/filter/no-english-audio-or-subtitles.json
  - web/assets/templates/filter/no-english-subtitles.json
  - page:Settings.MediaTable
  - setting:ui.default_filter_preset
  - setting:library.enrich.only_extensions
  - setting:ui.jump_keeps_filter_preset
  - setting:ui.jump_keeps_search
  - setting:ui.jump_keeps_temp_filter
  - setting:ui.title_keeps_filter_preset
  - setting:ui.title_keeps_temp_filter
  - setting:ui.top_search_all_libraries
  - setting:ui.tags_all_libraries
  - setting:path_nav.show_filter_chips
help:
  - dialog:filter-preset-builder#build-a-preset
---

## Choose a preset

*Filters* in the toolbar lists your filter presets. *No Preset* shows every file, and the menu's button says *Show All* while nothing narrows the table. Pick a preset and the table shows only the files it matches, within the libraries and folder you already chose.

The table opens on the preset you used last. {setting:ui.default_filter_preset} on {page:Settings.MediaTable} can name a fixed one instead.

### A preset and the libraries you chose

A preset finds files only in the libraries chosen in the *Libraries* menu, so a preset about a folder of another library leaves the table empty. When that happens, the empty table counts the same filters in all your libraries and says so: "No files found in this library.", and under it a count such as "212 files in other libraries match these filters." The *Show All Libraries* button below them chooses every library in the *Libraries* menu, and *Clear All Filters* beside it turns every filter off. When no library has a match, the table says "No files match your filters." as before.

A warning icon between the *Filters* menu and the *Libraries* menu shows when the preset can't match any file in the libraries you chose, and its tooltip names the rule. Tabularr can tell that from these rules alone:

- *Library* `=` libraries that are none of the ones you chose
- *Library Folder* `=` folders of other libraries
- *File Path* or *Folder Path* `=` or *starts with* places outside the folders of the libraries you chose

A rule with *contains* or any other operator never shows the icon, because Tabularr can't know from the rule whether a folder of your library holds that text. The empty table's count tells you instead.

## Build a preset

*Edit Filter Presets* at the foot of the *Filters* menu opens the *Filter Preset Builder*. Each row of the builder is one rule.

![The Filter Preset Builder with two audio language conditions and the column picker of the last one open](shot:filter-builder "Japanese first audio and English second, saved as one preset. The column picker groups the columns by their source.")

| Field | Sets |
|---|---|
| *Column* | What the rule checks, from the same list as the [column sources](columns.md#sources-and-fields). Each rule checks one column |
| *Track* | Which track the rule looks at. Only video, audio, and subtitle columns have it |
| *Operator* | How the value is compared, such as `=`, *contains*, or *is empty* |
| *Value* | What the value is compared with. Type it, or pick from the values in your library. A *Status* or a *Match Method* is listed by the name its column shows, and *Season / Disc + Episode / Track* takes a code such as S01E05. A *Library* is picked by its name, even one that is a number, and the preset can be saved once the text matches one of your libraries. A *Library Folder* is picked from the folders of your libraries, each with its library's name beside it, and typing a library's name finds its folders |
| *AND/OR* | How the rule combines with the next one |

### Files with no value

`≠` and *does not contain* also match a file with no value in the field. *Studio* `≠` "Netflix" keeps a movie with no studio, and a file that belongs to no title. Add a second rule, *Studio* *is not empty*, to leave those files out. Every other operator that takes a value leaves them out by itself, and *is empty* finds only them. A value that is empty text counts as no value, so *is empty* finds it and *is not empty* leaves it out.

On a field that holds a list, such as genres, tags, or people, `≠` and *does not contain* leave out every file whose list includes the value, whatever else is in it.

A file a source knows nothing about has no value in any of that source's fields. So *Edition Title* *is empty* on Plex's file finds the files Plex doesn't have as well as those with no edition, and *Name* *is empty* under *Episode / Track* finds the movies too. To leave them out, add a second rule on a field that is always filled in, such as *Library Title* *is not empty* on Plex's file. A file with several episodes, or in several libraries of a media server, matches *is empty* when one of them has no value.

A rule on a numbered track, on *Last*, or on *Same* is about that track, so a file without the track doesn't match. *is empty* on any track looks for a track with no value, so a file with no such track doesn't match either. A rule on *No Track* is the other way round, because it asks for a track the file doesn't have, so a file without tracks of that kind matches. So does `≠` or *does not contain* on *Any* track. Each of them needs a file that MediaInfo has read, because only then does Tabularr know which tracks the file has. A file MediaInfo hasn't read yet, such as a cover image or one added since the last scan, matches neither the rule nor its opposite.

A field whose values are *Yes* and *No*, such as *Forced* or *Default* on a track, takes `≠` as well as `=`. *Forced* `≠` *Yes* finds a track that says *No* and a track that doesn't say, where *Forced* `=` *No* finds only the first.

### A value Tabularr is working out again

After an update, Tabularr works out some values of every file again by newer rules, in the background, newest files first: a file's length, frame count, and overall bitrate, the video's bitrate, a track's start, length, and *Language Normalized*, whether an audio track has ReplayGain, the *Bit Rate Mode* of a video or audio track, and the video and audio fields that a version older than 0.1.0-beta kept in the *Misc (JSON)* document, such as *Bit Rate Maximum* and *Buffer Size*. Until it has worked out a file's value, a rule on that value matches neither the file nor its opposite, so the file shows under neither. A line under the path bar says how many files wait, such as "Tabularr is working out the Overall Bit Rate of 1,250 files again, so the filter leaves them out, because the value may change." The table shows such a value faded, and sorts it after every other value.

### Capital letters and spaces

`=` and `≠` compare the text exactly, so "Alpha" does not find "ALPHA". The spaces before and after the value you type are left out, and the spaces in the stored value count. *contains*, *starts with*, and *ends with* make no difference between a capital and a small letter from A to Z. An accented letter, or a letter of another alphabet, finds only itself in the case you typed, so "é" does not find "É". A [style](styles.md) reads a value the same way.

### Edit the rules

The checkbox at the start of a row turns a rule off without removing it. The buttons at the end remove the rule, duplicate it, or add a rule below it, and the handle drags it somewhere else.

The *Description* field beside the preset's *Name* holds a sentence that says what the filter is for, which the *Filters* menu shows when you point at the preset, as in the [Column Preset Builder](columns.md#build-a-preset).

*Save* keeps the changes and leaves the builder open, and *Save & Close* keeps them and closes it. The menu beside *Preset* has *New Preset*, *Duplicate Preset*, *Hide Preset*, *Export*, *Import*, *Share*, and *Templates*, as in the [Column Preset Builder](columns.md#share-and-reuse-presets). A filter can't be [imported](columns.md#import-a-preset) or saved when it has:

- a field this version doesn't know
- a rule with no value
- a value its field can't read

The message names the rule. *Apply*, on a filter that isn't a preset, skips any rule you haven't given a value yet.

*Hide Preset* takes the preset off the *Filters* menu without deleting it. A table that uses a hidden preset keeps its filter, and lists the preset until you pick another. An API search that names it still works. The builder's *Preset* list still has it, at the end under a *Hidden* heading, and *Show Preset* puts it back. [Hide a preset](columns.md#hide-a-preset) covers the rest, which works the same for columns, filters, and styles.

A new install starts with three filter templates saved as presets, Video Files, Audio Files, and Subtitle Files, and each finds the files whose extension is in one group of *Extension Groups* on {page:Settings.Scanning}, the `@video`, `@audio`, or `@subtitle` group, so a change to the group changes what the filter finds.

*Templates* has Image Files and Text Files too, and the rest, such as Movies, Series, 4K Video, and Duplicate Files. Delete one and it stays deleted, and *Templates* can add it again. Each keeps the description of its template and follows the template until you change it, as [the column presets a new install starts with](columns.md#the-presets-a-new-install-starts-with) do. *Templates* is [the preset browser](columns.md#browse-presets), where *Preview* counts what a filter finds in your own library, and *Online* there shows [presets from the website](columns.md#presets-from-the-website).

*Add to Preset* in *Templates* adds the template's conditions to the end of the filter in the builder, as a separate group joined with *OR*. It doesn't copy the template's *Also Show* choice. Nothing is saved until you save the preset.

### Templates for common checks

When one filter can answer a question about your library, Tabularr gives it as a template rather than as a task. These templates find what a check of a single file finds, and each one is a starting point: open it in the builder and change the number to the one your library needs.

| Template | Finds |
|---|---|
| AAC SBR Audio | Files with an HE-AAC audio track, which is AAC that carries SBR |
| CABAC at Level 4.1 | AVC video encoded with CABAC at level 4.1 |
| High Frame Rate | Video above 30 frames a second, such as 50 and 60 fps releases |
| High Bitrate | Video whose overall bitrate is above 5 Mbps |
| Low Video Bitrate | Video whose first video track runs between 500 kbps and 1 Mbps |
| Large Audio Tracks | Video with an audio track over 200 MB, where the video stream is at most 70% of the file |
| Multiple Audio Tracks | Files with more than one audio track, such as a dub beside the original audio or a commentary track |
| No English Audio or Subtitles | Video with no English audio track and no English subtitle track that is not forced |
| No English Subtitles | Video with no English subtitle track that is not forced |

Large Audio Tracks judges the share of the file the video leaves, because a filter cannot divide one track's size by the file's size. A file with two audio tracks that together take more than 30% of it matches, though neither track alone does. No English Audio or Subtitles and No English Subtitles do not count a forced English subtitle track as English subtitles, and neither sees a subtitle file beside the video. Multiple Audio Tracks counts a commentary track as an audio track, so a film with one audio track and a commentary track shows in it.

## How rules combine

Rules joined by *AND* must all match. An *OR* ends one group of *AND* rules and starts the next, and a file matches when it passes every rule in any one group. A *AND* B *OR* C *AND* D matches a file that passes both A and B, or both C and D.

The *Operator* list depends on the field. [Filter conditions](../reference/filter-conditions.md#operators) lists every operator, the values each field takes, and every field with its operators.

A value that takes a unit, such as a *File Size*, a *Duration*, or a *Bit Rate*, shows how to write it in a panel over the builder when you click or tab into the value: a size in bytes or with a unit such as `700MB` or `1.5 GiB`, a length in seconds or as `90m` or `1h 30m`, and a bit rate in bits per second or as `2.5Mbps`. Typing in the value closes the panel and lists values to choose from, as the arrow keys do.

A track count on the *Container* source, such as *Text Count*, is 0 when a file has no track of that kind, and empty when the file hasn't been analyzed. *Text Count* `=` 0 with *Video Count* `≥` 1 finds the videos without subtitles, which is what the No Subtitles template does. A count on a *Calculated* source is empty for a file that hasn't been analyzed, and a season's count is empty for a film.

### What a file holds

The columns of *Calc: File* that [say what a file holds](columns.md#what-a-file-holds) find files that a name or a folder cannot find for sure:

| Rule | Finds |
|---|---|
| *Episodes in File* `>` 1 | Files that hold several episodes, such as S01E01-E03, with the subtitles and NFO files beside them |
| *Media Files on This Episode / Track* `>` 1 | Episodes and tracks that have two or more video or audio files, which are copies or parts of the same one |
| *File Versions* `>` 1 | Files that were replaced at least once, such as by a conversion or an upgrade |
| *Part Number* *is not empty* | Files that are one part of an episode or a movie |
| *Belongs to Video* *contains* a word | The subtitles, NFO files, and images of the videos whose file names hold the word |

To leave out the files beside the videos, add a second rule, *Video Count* `≥` 1 on the *Container* source.

### Dates

A date with no time means the whole day, in the time zone set in {setting:general.timezone}. *File Modified* *on* `2025-08-31` finds every file changed that day, *newer than* starts with the next day, and *newer than or on* starts with that day. `today`, `yesterday`, and a weekday work as days too. A date with a time, such as `2025-08-31 14:30`, means that exact moment, and `7 days ago` counts back from now. A release date has no time zone, so it matches the day it says.

In the builder a date rule's value has a calendar button beside it. Clicking or tabbing into the value, or pressing the button, opens a panel over the builder with a date and time field and the *Now*, *Today*, and *Add* buttons. *Now* adds this moment, *Today* adds the start of today, and *Add* adds the date and time in the field, as Enter in the field does. A date you picked and didn't add is added when the panel closes, unless you close it with Escape. Typing in the value closes the panel and lists the kinds of value a date takes, such as `7 days ago`.

A year field, such as *Release Year* or a media server's *Year*, takes `this year`, `last year`, or a number of years before this one, such as `5 years ago`, as well as a year such as `2020`. It counts back from the year it is in the time zone set in {setting:general.timezone}, so *Release Year* *newer than or on* `5 years ago` finds this year and the five years before it, and moves on with the date. The value's list offers these first, each with the year it stands for today. The Released in the Last 5 Years template is such a filter.

`2025-08` means the whole month and `2025` the whole year, the same way. *File Modified* *on* `2025-08` finds every file changed in August 2025, and *older than* `2025` finds those changed before that year. Four digits are read as a year from 1000 to 9999. A time of day alone, such as `10:30`, a month name alone, and a day its month doesn't have aren't dates, and a rule with one [can't be read](#a-rule-that-cannot-be-read).

### A service with no connection

A rule on a service you have no connection to matches nothing, whatever its operator, so a group of *AND* rules that includes one finds no files. The other *OR* groups still apply, as in the template Media Server Matched Another Work, which asks Plex, Jellyfin, or Emby. A notice above the table names the missing services, and the builder warns about such a rule. A [style on such a service's column](styles.md#where-a-style-shows) marks nothing in the same way, and a notice of its own names the service. A rule that compares with a field of such a service [can't be applied](#a-filter-that-cannot-be-applied).

A rule on a media manager column reads each file's values from the file's own manager. So when one media manager, such as Radarr, can be used and another one that is turned on can't, because its API key or its address is blank, the files of the one that can't be used match none of the group's rules, while Radarr's files match as before. A notice above the table names the manager, such as "Not connected: Sonarr. The filter's conditions on the media manager columns match none of its files."

### A rule that cannot be read

A rule Tabularr can't read matches nothing, just like a rule on a service with no connection. The notice above the table names each such rule and says why. It might be a rule saved by an earlier version, or one from an edited link, with:

- a field or operator this version doesn't have
- no value where the operator needs one
- a value that doesn't fit the field, such as `garbage` as a size or `1080p` as a date

Give the rule a value it can read, or remove it.

A rule with several values keeps the ones that can be read. With `≠` or *does not contain* it matches nothing instead, because dropping a value would find more files. A rule you turned off is skipped. *is empty*, *is not empty*, *is tagged*, *is untagged*, and a comparison of two fields take no value, so this never happens to them.

### Rules on connections and MediaInfo

A rule on a media manager's tags or custom formats matches them by name, so the same tag in Sonarr and Radarr matches in both.

A rule on a Sonarr, Radarr, Lidarr, Plex, Jellyfin, or Emby field reads only the connections that are turned on, so what a [connection you turned off](../settings/connections.md#a-connection-that-is-turned-off) holds matches nothing until you turn it on again. A title that only such a connection has counts as *Missing* from that app.

A rule on the *Container* source's *MediaInfo* field asks whether a file has been analyzed. *Missing* and not analyzed are different things.

| Rule | Matches |
|---|---|
| *MediaInfo* `=` *Missing* | Files that {page:Settings.Scanning} says to analyze and that haven't been analyzed yet. These are the files the library's statistics count as not analyzed |
| *MediaInfo* `≠` *Analyzed* | Every file that hasn't been analyzed, including subtitles or images that {setting:library.enrich.only_extensions} leaves out |

A rule on a media server title's *Linked* field asks whether Plex, Jellyfin, or Emby has the title. *Another Work* finds a title the server matched to a different show or movie, whose IDs disagree with Sonarr, Radarr, and the metadata providers. Tabularr ignores that server item, so the title also counts as *Missing* from that server. Fix the match in the server, and the next read picks it up again, with its seasons and episodes, which the next sync reads from the whole server library once. The template Media Server Matched Another Work, under *Templates*, lists these titles for every server.

A rule on a server's *Library* field matches a title or file through any library that has it. A documentary series that Plex has in both TV Shows and Documentary Shows matches *Library* `=` "TV Shows" and *Library* `=` "Documentary Shows". *Library* `≠` "TV Shows" leaves it out, because one of its libraries is TV Shows, and keeps a title or file the server doesn't have. So counting files per library can add up to more than the files in the table.

[MediaInfo fields](../reference/mediainfo-fields.md) lists every field of the *Container*, *Video*, *Audio*, and *Subtitle* sources, and the MediaInfo fields that have no column, which a rule on *Misc (JSON)* can find by name.

## Rules on tracks

A file can have several audio and subtitle tracks, so a rule on one of those sources says which track to look at.

| Track | Matches |
|---|---|
| *Any* | Any track of the file. Each rule checks every track separately |
| A number from 1 to 10, or a higher one you type | That track, counting from the first of its kind |
| *Last* | The last track of its kind |
| *Same* | One track that must match every *Same* rule on the source |
| *No Track* | A file MediaInfo has read, none of whose tracks matches every *No Track* rule on the source, so a file with no track of that kind matches too |

*Any* and *Same* differ when two rules look at one source. Audio language English *AND* audio format AAC on *Any* matches a file with English in one track and AAC in another. On *Same*, it only matches a file with an English AAC track.

*No Track* finds what a file lacks. *Subtitle* *Language Normalized* `=` English *AND* *Forced* `≠` *Yes*, both on *No Track*, finds the files without an English subtitle track that is not forced, so a file whose only English subtitles are forced matches. *Language Normalized* `≠` English on *Any* is not the same filter, because each rule on *Any* is checked by itself, so it finds a file with no English track at all and leaves out one whose English track is forced. The No English Subtitles template is this filter, with *Video Count* `≥` 1, and the [No English Subtitles starter rule](../settings/title-tags.md#no-english-subtitles) has the same rules, so the rule tags the titles of the files the filter lists. A series is listed, and tagged, when one of its episodes has no English subtitles. *No Track* is offered in filters, in *Auto Tagging* rules, and in a style's *Only When* rules, but not on a style's own cell.

A track's *Format* matches by the name MediaInfo stored and by the common name Tabularr shows for it, so *MP3* and *MPEG Audio* both find an MP3 track, and *contains* SRT finds a subtitle stored as UTF-8. {setting:ui.mediainfo_friendly_labels} changes only which name the table shows.

## Compare two fields

A rule can compare a value with another field of the same file instead of a fixed value. The *Value* and *Field* switch in the rule's value cell turns it into a field rule, and the list beside it offers the fields that hold the same kind of value: a size with a size, a duration with a duration.

| Operator | Matches |
|---|---|
| `=`, `≠`, `>`, `≥`, `<`, `≤` | The two values compare that way. Text only works with `=` and `≠` |
| *At least % above* | The value is at least the *Percentage* above the other field |
| *At least % below* | The value is at least the *Percentage* below the other field |
| *Differs by %* | The two differ by more than the *Percentage*, either way |

A file size *At least % below* the season's average size by 50 finds the episodes that are half the size of the others or smaller. A file missing one or both values only matches `≠`.

*Show Comparison Columns* in the table options shows both fields of every active comparison beside the file name, so you can see why a file matched.

## Find titles by their match

*Match State* under TMDB's or TVDB's title source finds titles by how the provider matched them: *Matched*, *Review*, *Not Found*, or *Not on Provider*. *Review* finds the titles waiting in [Metadata Matches](metadata-matches.md), and *Not Found* the ones a search by name found nothing for, often because the folder name differs from the provider's. *Not on Provider* finds the titles you marked as not on that provider, until you rename a title's folder and the next scan matches it again.

## Find videos by their NFO file

*NFO* under *NFO File* finds videos by how Tabularr read the NFO file beside them, and tracks by how it read their album's: *Read*, *Locked*, *Unreadable*, *Not an NFO*, *Numbers Differ*, or *Written by Tabularr*. *Numbers Differ* finds the episodes whose NFO file has a different number from the video's name, so Tabularr takes no values from it. *ID Conflict* under *NFO Title* finds the titles whose NFO file has a TVDB, TMDB, or IMDb ID that disagrees with Sonarr, Radarr, a media server, the match you confirmed, TMDB's or TVDB's record, or the folder's name. It also finds the albums whose file has a MusicBrainz ID that disagrees with Lidarr or the tracks' tags. *Styles*, *Label*, and *Album Type* under *NFO Title* read what `album.nfo` says. [NFO files](../settings/libraries.md#nfo-files) says what each one means.

## Show the files around a match

*Also Show* appears at the right edge of *Filters* while a filter or a search narrows the table, and adds the files around each match. Its button turns teal while it shows more than the matches.

| Option | Shows |
|---|---|
| *Only Matching Files* | The matches alone |
| *Files in the Same Folder* | Every file in the folder of a match |
| *Files for the Same Title* | Every file of a match's title |

![The Media Table showing each match with the rest of its folder](shot:also-show "Files in the Same Folder. The files the filter does not match are dimmed."){.narrow}

A file shown around a match is dimmed, and its status lane says why it is there. A folder row counts its matches, as in "1 of 5 match", and the footer counts both, as in "Showing 149 files, 66 matching". *Select Matching Files* in the table options selects only the matches.

A preset can open with its own *Also Show* choice, set in the builder beside its name.

## Temporary filters

A temporary filter applies rules for now, without a preset. Clicking one of these applies one:

- a tag chip
- a value in the library's statistics
- a tag in the path bar's *Title tags* list
- a person in the search box

A temporary filter shows as a chip in the path bar, and its rules narrow the table along with the preset. A library, a library folder, or a tag shows by its name or its path, or as *Removed Library*, *Removed Folder*, or *Removed Tag* once it is gone. The chip's edit button opens the *Filter Preset Builder* with its rules, and *Save* turns them into a preset. The chip's close button removes it.

## A filter that cannot be applied

A temporary filter from an edited link may not be a valid list of rules, and a preset or a temporary filter can contain a comparison that isn't valid or that needs a service with no connection. A preset and a temporary filter that each have many *OR* groups can also add up to more than 64 groups. The page then opens with no rows and says why above the table. *Clear Filter* there removes the preset and the temporary filter, and keeps the folder, the library, and the search.

## Search

The search box in the top bar lists what it finds as you type, and narrows the table when you press Enter. Two results of one name, such as two copies of one series, name their library, or their folder when one library holds both, even when one of them shows more IDs than the other. A search looks in every library and leaves the current folder, unless *Search Only Current Library and Folder* is on, which keeps it in the library and the folder the {page:MediaTable} shows.

The list can find movies, series, albums, artists, people, episodes, tracks, and files, in that order. The button at the right end of the box chooses what the list includes. From the start it includes movies, series, albums, artists, and people, and you check *Episodes*, *Tracks*, or *Files* there to add them. A file is found by any part of its name, such as `2160p`, `S01E05`, a release group, or a number, and opens in the table with its media panel. One or two letters only find names that start with them.

Enter shows the files whose names contain the text, and the files of any title whose name contains it. A title is also found by any other name a source gives it, such as its original title or a name TMDB or TVDB lists in another country or language, so `le trone de fer` finds Game of Thrones by its French name. In another name, a word you type matches the start of a word, so `trone` finds the French name Le Trône de fer but `rone` doesn't, and a word of one letter is looked for only in the title's own name. Words can be in any order, and each one has to match. A word typed twice counts once, and a search holds its first sixteen different words, so a long paste costs what sixteen words cost.

Each kind lists the exact name first, then the names that start with the text, then those that contain it. Files that contain the text elsewhere in their names come after.

A misspelled word finds names one or two letters off under *Similar matches*, once you stop typing. A word shorter than four letters, or with a digit in it, gets no similar matches. A wrong first letter is only forgiven at the start of a name, so `Jodzilla` finds Godzilla but `Katrix` doesn't find The Matrix.

On a large library on a slow disk the list stops after about a second and says so, and running the same search again lists more. The file search stops sooner, and the last line of the list opens the table with all of them.

In a narrow window the box expands over the buttons beside it while you type. Escape closes it.

Capital letters make no difference, in any alphabet. A dot, an underscore, a dash, and a space between two words of a filename all count as the same, each one separately, so `blade runner 2049` and `blade.runner.2049` both find `Blade.Runner.2049.mkv`, and `dts-hd.ma` finds `DTS-HD MA`. An accent you type also finds the plain letter, so `amélie` finds `Amelie.mkv`. A plain letter finds accented titles but not accented filenames, so `amelie` finds the movie Amélie, but not a file named `Amélie.mkv` in another title's folder.

| Type | To find |
|---|---|
| `heat 1995` | Titles that came out that year or have it in their name, and files with it in theirs |
| `81189` or `tt0903747` | The title with that TVDB, TMDB, or IMDb ID, and names that contain it. Part of an ID finds no title |
| `tvdb:81189`, `tmdb:1396`, or `imdb:tt0903747` | That title alone. With a word after it, such as `tvdb:81189 s01e05`, its files too |
| A MusicBrainz ID | Whatever has it, such as an artist, an album, or a track |

## What a change of place keeps

When you go to another folder or library, the filter options button at the right end of the path bar decides what is kept. *Filter Settings* at the bottom of its menu opens the same choices on {page:Settings.MediaTable}, and *Reset* beside it puts every switch in the menu back to its default.

| Option | On | Off |
|---|---|---|
| *Keep Filter Preset* | The preset stays. On from the start | The table returns to *No Preset* |
| *Keep Search* | The search text stays | The search clears. Off from the start |
| *Keep Temporary Filter* | The temporary filter stays | It clears. Off from the start |
| *Search Only Current Library and Folder* | A search looks only in the library and the folder that the {page:MediaTable} page shows | It looks in every library and leaves the current folder. Off from the start |
| *Open Tags in All Libraries* | A tag from the path bar shows its titles in every library. On from the start | It shows them inside the current folder and libraries |
| *Show Active Filters* | Each active filter shows as a chip in the path bar. On from the start | The chips are hidden |

Moving within the current folder changes nothing. Clicking part of the path, *Up one level*, a subfolder, *Back*, or *Forward* keeps every filter as it is.

### Opening a title

Each of these opens a title:

- a poster in the library band
- *Open in the Table* on its card
- a show, movie, or album in the search box

An episode, a track, or a file opens its title with that file selected. The table then shows all the title's files, and the path bar shows the title's name on its folder.

Opening a title clears the search, since the search has done its job. The *Opening a Title* group of the filter options decides the rest. Both start off, so a title opens with no other filter in the way.

| Option | On | Off |
|---|---|---|
| *Keep Filter Preset* | The preset stays | The table returns to *No Preset*. Off from the start |
| *Keep Temporary Filter* | The temporary filter stays | It clears. Off from the start |

A title's address names the title rather than its folder, such as `/media/title/1234/the-wire`, so a bookmark or a shared link still works after Sonarr or Radarr moves it. Opening a folder inside the title, such as a season, goes to that folder, and *Back* returns to the title.

A link to a title that is no longer in the library opens the table without it and says the title is gone.

*Back* and *Forward* bring back the folder, and the library follows. When the folder is outside the chosen library, the picker switches to the library that has it. *All Libraries* stays as it is.

A filter never changes the view, the column preset, the styles, or the sort.

---

## Clear every filter

*Clear Filters* in the path bar returns the table to every file in every library.

| Clears | Keeps |
|---|---|
| The folder, the search, the temporary filter, a task's results, and a work folder | The view |
| The filter preset, back to *No Preset* | The column preset and the style presets |
| The library choice, back to *All Libraries* | The sort |
| *Also Show*, back to *Only Matching Files* | The media panel, shown or hidden |
