---
title: Columns
description: A column preset decides which columns the Media Table shows, in what order, and how each one formats its values. Pick one from Columns, or build your own from any field Tabularr knows about a file.
order: 2
where:
  - Media Table, Columns
  - Settings → Media Table
covers:
  - src/Web/Views/partials/column-preset-select.php
  - src/Web/Views/partials/media-table/column-builder-modal.php
  - src/Web/Views/partials/media-table/table-options-menu.php
  - src/MediaTable/Fields/MediaColumnReferenceCatalog.php
  - src/MediaTable/Presets/ColumnShowsFor.php
  - src/Web/Services/MediaResultLayoutComposer.php
  - web/assets/js/app/column-room.js
  - web/assets/js/app/column-builder.js
  - web/assets/js/app/column-picker.js
  - web/assets/js/app/preset-merge.js
  - web/assets/js/app/online-presets.js
  - web/assets/js/app/preset-source.js
  - src/Web/Services/TemplateCopyFollow.php
  - src/MediaTable/OnlinePresets
  - setting:ui.online_presets
  - web/assets/js/app/preset-merge-rules.js
  - web/assets/js/app/template-add.js
  - docs/PRESET_MERGE.md
  - web/assets/js/app/column-draft.js
  - web/assets/js/app/header-columns.js
  - web/assets/js/app/table-layout.js
  - docs/FILTERS.md
  - page:Settings.MediaTable
  - setting:ui.default_column_preset
  - setting:ui.default_sort_field
  - setting:ui.default_sort_direction
  - setting:ui.table_auto_expand_columns
  - setting:ui.table_pinned_columns
  - setting:ui.table_styled_dividers
help:
  - dialog:column-preset-builder#build-a-preset
  - dialog:preset-share#share-a-preset
  - dialog:preset-collection#collections
---

## Choose a preset

*Columns* in the toolbar lists your column presets, with a search box once there are more than ten. *Built-In Columns* is the set of columns Tabularr comes with, which the table shows until you save a preset of your own. [*Posters View*](views.md#what-the-titles-sort-by) remembers its own preset separately, and shows its columns after its five fixed ones. The table opens on the preset you used last, and {setting:ui.default_column_preset} on {page:Settings.MediaTable} can name a fixed one instead.

*Built-In Columns* shows the file name, *Year*, *Resolution*, *Video Codec*, *File Type*, *File Size*, and *File Modified*. In a view of music libraries alone it leaves out *Resolution* and *Video Codec*, which music files do not have, as [Columns for one kind of file](#columns-for-one-kind-of-file) explains. A preset you saved keeps its own columns. The first scan of a library fills the year from each folder's name and reads the resolution and the codec from each file, so these columns have values before any connection is set up. Where a folder's name holds no year, *Year* shows the year TMDB or TVDB gives the title once one of them matches it, and *Release Date* shows that provider's date, while *Bulk Rename*, NFO files, and your apps get the year and the date only after you confirm the match in [Metadata Matches](metadata-matches.md). *File Type* names each file the way Windows Explorer names its type, such as MKV Video, FLAC Audio, SRT Subtitle, JPG Image, or NFO File. A file whose extension Tabularr doesn't know shows the extension in capitals and the word File, such as XYZ File, and a folder's row in *Folder View* shows Folder. A sort by *File Type* puts the files without an extension, whose type is File, ahead of every other type.

### Columns for one kind of file

Some columns hold a value only for one kind of file. A music file has no resolution or video codec, and a movie or an episode has no album. *Built-In Columns* and the column presets Tabularr ships mark such a column as a video column or a music column, so a view whose libraries cannot hold that kind of file leaves the column out rather than show a column of dashes.

- A video column, such as *Resolution*, *Video Codec*, or *HDR Format*, shows in a view that holds a movie library, a series library, or a library of *Other* paths, and stays out of a view of music libraries alone.
- A music column, such as *Album* or *Track Title*, shows in a view that holds a music library or a library of *Other* paths, and stays out of a view of movie and series libraries alone.
- *All Libraries*, or any view of several libraries of different kinds, shows every column.

A column that stays out of a view is left out of the table's widths and its sort too. A sort by that column, from the preset, from a header you clicked, or from {setting:ui.default_sort_field}, gives way to the default sort in that view. When you move to a library that can hold the column's kind of file, the column comes back where the preset puts it, with its width and its sort.

A preset you build with *New Preset* shows every column it holds, in every library. A copy of *Built-In Columns* or of a preset Tabularr ships, saved under a new name, keeps the marks of the columns it copied. A preset file carries a column's mark as `shows_for`, with the value `video` or `music`.

A saved preset whose columns Tabularr cannot read, such as one a newer version of Tabularr wrote with columns this version does not know, opens with the columns of *Built-In Columns*. A warning above the table names the preset and says what to do: choose another preset in *Columns*, or choose the columns you want and save them under the preset's name again.

A column preset only changes how the table looks. The filter, the library, and the folder stay as they are.

![The Movies library with the Release column preset](shot:release-columns "The Release column preset: the quality, source, resolution, and edition read from each file's name, with its Proper and Repack marks.")

## Change columns from the table

The presets that come with Tabularr have a short header over a short value, so a column of single digits stays narrow: *S & E* is the season and the episode, such as 2 x 18, or 2 x 18-19 for a file that holds both episodes, and *A:Tracks* is the number of audio tracks. Point at a header to see the column's full name.

Almost every column of these presets is set to *Auto*, so a file with several audio or subtitle tracks shows the values of all of them, up to the column's maximum. Only a column that would become very wide has a fixed width, such as the track titles, the cast, and the summary.

Right-click a column header to change the columns right there in the table.

| Item | Does |
|---|---|
| *Add Column* | Opens a search across the fields of every source. Type part of a name, a source, or both, such as "tmdb language". The field you pick becomes a new column to the right of the one you clicked. Columns the preset has but hides are listed first, under *Hidden Columns*, and picking one shows it again. The rest are listed under the name of their source |
| *Remove Column* | Takes the column off the table. The preset keeps it, switched off |
| *Highlight Column* | Tints the column from its header down, so it is easy to follow. The same item removes the highlight. *Posters View* shows no values, so it doesn't offer this |
| *Fit Column to Content* | Fits the column's width to its header and the rows the table has loaded |
| *Column Builder* | Opens the builder on the preset |
| *Table Options* | Opens the table's options |

Drag a header to move its column. A pinned column moves among the pinned columns, and the rest move among themselves.

None of these saves anything. *Columns* shows *Modified*, and the change stays in this browser tab, even after a reload. Other tabs show the preset as it was saved. To keep the change, open the builder and choose *Save*, or *Save as New* to save it under a new name. *Revert Changes* there undoes it. Picking another preset asks before throwing the change away.

Dragging a header's edge to change a width, and clicking a header to sort, don't change the preset.

## Build a preset

*Edit Column Presets* at the foot of the *Columns* menu opens the *Column Preset Builder* on the selected preset. Each row of the builder is one column of the table, from left to right.

![The Column Preset Builder holding the table's column preset](shot:column-builder "The Column Preset Builder. Each row is one column of the table.")

| Field | Sets |
|---|---|
| *Column* | What the column shows, named by its source and field, such as Audio › Language |
| *Format* | How the value is written. The choices follow the field: a size in *MB* or *GB*, a date as *Relative* or *YYYY-MM-DD*, a flag as *Yes/No* |
| *Width* | *Auto*, a fixed width from *30 px* to *600 px*, *Fit Content*, or *Custom* |
| *Name* | The column's header. It starts as the field's name |

The buttons at the end of a row:

- pin the column
- highlight the column
- make the column the preset's sort
- remove the row
- duplicate the row
- add a row below it

The checkbox at the start of a row turns the column off without removing it, and the handle beside it drags the row somewhere else.

The *Name* field at the top of the builder names the preset, and the *Description* field beside it holds a sentence that says what the preset is for. With {setting:ui.preset_menu_descriptions} at *Automatic*, which it is unless you change it, the *Columns* menu and the builder's *Preset* menu show the description when you point at the preset, and the cards of *Templates* show it under the name. It takes up to 400 characters, and it stays with the preset in *Duplicate Preset*, *Save as New*, *Export*, *Import*, and a settings file. A preset that *Import Template* or *Customize* makes from a template starts with the template's description.

*Save* keeps the changes and leaves the builder open, and *Save & Close* keeps them and closes it. Ctrl+S and Ctrl+Enter do the same from the keyboard, with Cmd in place of Ctrl on a Mac. *Delete Preset* removes the preset, and can't be undone. A tab or tag workspace that uses it goes back to your default columns. Your libraries aren't affected.

## Sources and fields

*Column* opens a list with every source on the left and the chosen source's fields on the right. Sources that belong together sit under one heading, such as *Plex* or *Calculated*. Pick a field and the list closes. Typing searches every source's fields at once, by source and by name, lists the matches under the name of their source, and Enter takes the first match.

| Source | Holds |
|---|---|
| *File* | The file's name, path, type, size, and dates, and the folder that holds it: *Folder Name*, *Folder Path*, and *Root Folder*, the first folder of the path with its drive or network share, such as `C:/Movies`, and empty for a file in the top folder. *Library* names the file's library, and *Library Folder* the one of the library's folders, as {page:Settings.Libraries} lists them, that holds the file |
| *Title*, *Season / Disc*, and *Episode / Track* | What the library knows about the title the file belongs to, one value per field, taken from the first source that has one in the order of [Metadata Priority](../settings/metadata.md#metadata-priority). [The title's own fields](#the-titles-own-fields) describes the ones that need more than a name |
| *Container*, *Video*, *Audio*, and *Subtitle* | What is in the file's tracks, read when the file was scanned. *Container* holds the facts of the file as a whole, which MediaInfo calls its general track |
| *Extra* | Facts from other places, such as the release details in the file's name |
| *Calculated* | Values worked out from other files, such as a season's average size. *Calc: File* also has the columns that say [what a file holds](#what-a-file-holds), such as *Episodes in File*. *Calc: Subtitle* also has *Subtitle Provider* and *Subtitle Score*, which Bazarr's history recorded for a subtitle file that [New subtitles](new-subtitles.md) lists |
| *Media Manager*, *Plex*, *Jellyfin*, and *Emby* | What each connection reports about the title and the file. The media manager's *Season / Disc* and *Episode / Track* sources need a Sonarr or Lidarr connection, because Radarr keeps no seasons or episodes. Each source's *Season / Disc* group has a *Season Number*, and its *Episode / Track* group a *Season Number* and an *Episode Number*, the numbers that source shows, which can differ from the numbers in the file's name. The media manager's season group also has Sonarr's *Episodes with Files*, *Total Episodes*, and *Size on Disk* of the season, as Sonarr counts them. Plex's groups also have *Not Sent by Tabularr*, which [Columns Tabularr works out](#columns-tabularr-works-out) describes |
| *NFO File*, *NFO Title*, *NFO Season*, and *NFO Episode* | How Tabularr read a video's or an album's [NFO file](../settings/libraries.md#nfo-files), in *NFO* and *NFO File*, and what the NFO file for the title, the season, or the episode says. They show up once a library path reads NFO files |
| *TVDB* and *TMDB* | What the provider has about the title, its seasons, and its episodes, plots included, and how the title and each episode were matched. *Requested Language*, *Requested Country*, and *Fetched With Your API Key* show how Tabularr asked about the title, *Last Fetched* shows when it last asked, and *Match Score* shows how sure the match is, from 0 to 1. *Files at Their Number*, *Files at Another Number*, and *Files Without an Episode* count a series' files in the provider's order. The other facts a provider answers are listed in [TMDB and TVDB facts](#tmdb-and-tvdb-facts) |
| *TMDB Details* and *TVDB Details* | What the provider keeps about the title while its connection's *Details to Keep* is *Detailed*, which [Keep more details](../../guides/connections/thetvdb-and-tmdb.md#keep-more-details) describes. *Keywords*, *Companies*, and *Ratings* list the title's keywords, its companies, and its rating in each country, and TVDB alone gives the *Official Lists* a title is on. *Releases* lists each release of a movie with its date, its country, or Worldwide for a release in every country, its kind, such as *Theatrical* or *Digital*, and its certification. *Creators*, *Showrunners*, *Executive Producers*, and *Hosts* list the people with those roles, for a title that takes its cast from the provider. TVDB alone gives *Trailers*, the awards a movie won or was nominated for under *Awards*, and what a movie is based on, such as a book, under *Based On*. *Official Site*, *Facebook*, *Instagram*, *X (Twitter)*, *YouTube*, *Reddit*, and *TikTok* hold the address of each page, where TMDB gives only the Facebook, Instagram, and X accounts |

The names of the season and episode groups follow the libraries. With only series libraries the groups say *Season* and *Episode*, so Plex's season group reads Plex Season, with only music libraries they say *Disc* and *Track*, and with both they say *Season / Disc* and *Episode / Track*. The column list, the filter builder, and the *Calculated* groups use the same names.

### What a file holds

These columns of *Calc: File* and *Calc: Episode / Track* say how a file and its episodes or tracks belong together. A movie has no episodes, so the three columns of *Calc: Episode / Track* show 0 for it, and *Files on This Item* counts the movie's copies and subtitles.

| Column | Shows |
|---|---|
| *Episodes in File* | How many episodes or tracks this one file holds. A file named S01E01-E03 holds 3, and each copy of it holds 3 too. A subtitle or an NFO file beside a video shows the number of the video. It is empty for a movie, for an extra, and for a file that Tabularr matched to no episode or track |
| *File Versions* | How many versions this file has had, the current one included, so 1 means the file was never replaced, and 3 could mean it was converted once and upgraded once. Moving or renaming the file adds no version. [File History](../tasks/file-history.md) lists the same versions |
| *Part Number* | Which part this file is when an episode or a movie is split into several files. It is empty for a file that holds all of it, and for the first part while no other part is beside it. A subtitle of a part shows the number of the part |
| *Belongs to Video* | The file name of the video that a subtitle, an NFO file, or an image is named after. It is empty for a video, for a file that is named after no video, and for a file whose video is no longer on the disk |
| *Files on This Item* | How many files hold the same episodes, track, or movie as this file, with every copy and every subtitle. Each part of an episode or a movie that is split into several files is counted on its own |
| *Files on This Episode / Track* | How many files there are of one episode or track, with every copy and every subtitle. For a file that holds several episodes, it counts the files of all of them |
| *Media Files on This Episode / Track* | How many video or audio files there are of one episode or track, so 2 means two copies or two parts. For a file that holds several episodes, it counts the files of all of them |
| *Items on This Episode / Track* | How many different sets of episodes hold the episode. An episode that has a file of its own and is also in a double episode shows 2. For a file that holds several episodes, it counts the sets that hold any of them |

The totals of *Calc: Title* and *Calc: Season / Disc* count each file and each episode once:

| Column | Shows |
|---|---|
| *Items in Title* | How many episodes or tracks, parts, and extras of the title have a file now. Two copies of an episode count as one, and a file of two episodes counts as two |
| *Title Total Duration* | The running time of each episode or track, added once. Where an episode has two copies of different lengths, it counts the longer one, and a file of several episodes counts as an equal share for each of them. Extras are left out |
| The season's or disc's total size and averages | Each file of the season once, also when it holds several of its episodes. A file that holds episodes of two seasons counts in both |

[What a file holds](filters.md#what-a-file-holds) on the filters page shows how to find such files.

[MediaInfo fields](../reference/mediainfo-fields.md) lists every field of *Container*, *Video*, *Audio*, and *Subtitle*, the MediaInfo fields that have no column yet, and how to ask for one.

A *Video*, *Audio*, or *Subtitle* column shows the value of every track of that kind, one after another in the cell. {setting:ui.table_styled_dividers} draws a divider between the values.

A field with a fixed set of values, such as *Status*, *Match Method*, *Episode Order*, or *Streaming Service*, shows the value's name, such as "In Cinemas", in the table and in exports, and a sort orders the names. A value Tabularr has no name for shows as it is stored.

A field that holds several names shows them the same way, one after another with dividers. *Genres* and *Collections* on *Plex*, *Jellyfin*, and *Emby*, *Labels* on *Plex*, *Tags* on *Jellyfin* and *Emby*, and *Genres*, *Origin Countries*, *Spoken Languages*, *Networks*, *Production Countries*, *Air Days*, an episode's *Directors* and *Writers*, an episode match's *Proofs* on *TMDB* and *TVDB*, and the *Keywords*, *Companies*, *Ratings*, and *Official Lists* of a provider's *Details* group are such fields, as are the title's *Genres* and *Countries*. A style decorates each name separately, and a filter that asks for one name matches every title that has it. A cell shows the first 50 names and then says how many more there are, such as "and 362 more", while a filter still reads every name.

One title can be in two libraries on the same server, such as a documentary series that Plex has in both TV Shows and Documentary Shows. That server's *Library* column lists both, separated by a comma. Every other field for that server comes from just one of them: the library whose type matches the title, or else the one the server added first. So a row never mixes the two.

A connection's source shows in the list once you have a connection of that kind. A preset that uses a source with no connection keeps those columns, and the builder warns that they stay empty until you add one. The list marks fields that no file has a value for yet.

### The title's own fields

These fields of the *Title* source need more than their name says:

| Field | What it holds |
|---|---|
| *TVDB ID* and *TMDB ID* | The ID the provider's data is based on, once Sonarr's or Radarr's other IDs confirm it. A title with no ID of its own shows the ID of the TVDB or TMDB match that a search by its name found. A filter or a sort uses the ID the media manager has |
| *First Source* | The source that comes first for the title |
| *Metadata Choices* | What was chosen for this title alone, such as its episode order |
| *Metadata Sources* | The sources the title's details came from, the source that gave the most first, as the bottom right of the media panel names them. Its filter finds the titles a source gave anything to. Sonarr's details come from TVDB, Radarr's from TMDB, and Lidarr's from MusicBrainz, so the column names that source right after Sonarr, Radarr, or Lidarr, as the media panel does, and a filter on one of those sources also finds the titles whose details came from its media manager |
| *Next Episode* | The number and day of a series' next episode, written in the form {setting:general.date_format} sets |
| *Next Episode at Same Number* | Whether the episode order Tabularr numbers the series by, TMDB's or TVDB's, has the next episode at that number |
| *Episode Order* | The order of a series' episodes that Tabularr uses with each metadata provider, such as DVD. It shows once when every provider uses the same order, and for each provider when they differ. Pointing at a cell says where the order comes from: the series' own choice, Sonarr, the media server, or the provider's default |

### Columns Tabularr works out

A few columns are worked out after Tabularr reads each page of the table, so they can't be sorted or filtered, and a style can't mark them:

- *Episode Order*, described above.
- *Not Sent by Tabularr*, in Plex's groups of the title, the season, and the episode. It names the fields that Tabularr shows and does not send to Plex through the [Tabularr Metadata Provider](../reference/tabularr-metadata-provider.md), and pointing at a cell says why each is left out. The column template *Tabularr Metadata Provider* shows these columns beside the fields Tabularr sends.

### TMDB and TVDB facts

These fields are in each provider's own groups of the column list, whose headings name the provider and what a row is, such as TMDB Title, TMDB Season, and TMDB Episode. Each provider's sources list only the fields it answers, so *Vote Count* is on *TMDB* alone and *Air Days* on *TVDB* alone, and a title Tabularr fetched before it kept these fields shows them empty until its next fetch.

| Field | What it holds | From |
|---|---|---|
| *Networks* | The TV channels or streaming services that air the series | Both |
| *Other Names* | The names the title has in other countries and languages, and, while the connection's *Details to Keep* is *Detailed*, the country, the language, or the type of each | Both |
| *Vote Count* | How many people rated the title or the episode on TMDB | TMDB |
| *Wikidata ID* | The title's ID on Wikidata, a free database of facts, such as Q886 | Both |
| *EIDR ID* | The title's ID in the Entertainment Identifier Registry, which studios use | TVDB |
| *Season Count* | How many seasons the series has | TMDB |
| *Series Type* | What kind of series it is, such as Scripted, Documentary, Reality, or Talk Show | TMDB |
| *In Production* | Whether new episodes are still being made | TMDB |
| *Last Air Date* | The day the latest episode aired. TVDB names the last episode it has scheduled, so a day still to come is left out until that episode airs | Both |
| *Next Air Date*, *Next Episode Season*, *Next Episode Number* | When the next episode airs, and its season and number | Both, and the season and number TMDB alone |
| *Production Countries* | The countries the title was made in | Both |
| *Homepage* | The title's official website | TMDB |
| *Adult*, *Softcore* | Whether TMDB marks the title as adult content, or a series as softcore | TMDB |
| *Collection ID* | The TMDB ID of the collection a movie belongs to, such as a film series | TMDB |
| *Budget*, *Box Office*, *Box Office US* | What a movie cost to make and what it earned, worldwide and in the United States, in US dollars | Both, and *Box Office US* TVDB alone |
| *Video Release* | Whether TMDB lists the movie as a video release rather than a film for cinemas | TMDB |
| *Default Episode Order*, *Episode Order Randomized* | The episode order TVDB shows first for the series, such as Aired Order or DVD Order, and whether that order is shuffled, which makes a match on TVDB's aired order that only the file's episode number supports a *Review* | TVDB |
| *Slug* | The short name in the address of the title's page on TVDB | TVDB |
| *Air Days*, *Air Time* | The days of the week and the time of day the series airs. The time is the network's own, in the time zone of its country, not yours | TVDB |
| *Rating TMDB* on a season or an episode | The average rating on TMDB, from 0 to 10 | TMDB |
| *Finale* | Whether the episode ends a season, the series, or the first half of a season, or Not a Finale. TMDB says that only for the aired order, so an episode in another TMDB order, such as a DVD order, shows none | Both |
| *Production Code* | The studio's own code for the episode | TMDB |
| *Airs Before Season*, *Airs Before Episode*, *Airs After Season* | Where a special airs among the season's episodes | TVDB |
| *Movie* | Whether TVDB lists the episode as a movie | TVDB |

## Pinned columns and widths

A pinned column stays in place while the table scrolls sideways. Pinning a column also pins every column above it in the builder, so pinned columns are always together on the left. *Pinned Columns*, under *Display* in the table options, turns pinning off for every preset at once.

The table opens with every column at the width its preset sets. An *Auto* column starts at a width that suits its usual values, such as a narrow one for a year or a count, and it is always wide enough to show its whole header. When TMDB and TVDB both show a column of the same name, the headers say "TMDB:" and "TVDB:" before the name, and each column starts wide enough to show that too. *Fit Column to Content* in a column header's right-click menu fits that column to its header and the rows the table has loaded, and *Fit All Columns to Content* in the table options fits every column the same way. A double click on the edge of a column header fits that column too.

With *Auto-Expand Columns* on, *Auto* and *Fit Content* columns fit the first rows each time the table opens, an *Auto* column up to its maximum. In *Flat View* and *Folder View* they also widen to fit the rows that load as you scroll, in the tree view they widen to fit a folder's files as you open it, in *Folder View* they widen to fit what a folder's row shows, such as the folder's total size, once Tabularr has worked it out, and in every view they widen to fit a row that changes while the table is open, such as a file that gains a subtitle track. They never get narrower, so each such column is as wide as *Fit Column to Content* makes it, or an *Auto* column's maximum. It is on by default, and it makes the table open a little more slowly, so turn it off if a large library opens too slowly for you.

An *Auto* column narrows with the window. In a window 1,600 pixels wide or wider it keeps its full width. Below that it gives up part of its width above 150 pixels, more as the window narrows, up to three quarters of it at 720 pixels. A wide column such as the filename gives up the most: at 600 pixels it is about 260 pixels wide at 720. A column of 150 pixels or less, such as a size, keeps its width, so its value stays whole, no *Auto* column gets narrower than its whole header, and with *Auto-Expand Columns* on, none gets narrower than the rows it was fitted to. Widening the window gives the width back. When the columns are a little wider than the window, the first *Auto* column, usually the filename, gives up the difference, down to the width its header needs, so the table does not scroll sideways. When that is not enough, the table scrolls sideways and that column keeps its width, because making it narrower would hide the names and still not stop the scrolling. A fixed width, a *Fit Content* column, and a width you drag or fit in the table stay as they are. When the window is wider than the columns, the first *Auto* column takes the room left over.

A width you drag or fit in the table lasts until the page reloads, you choose another column preset, or the preset's own width for that column changes. To keep a width, set it in the builder.

## The preset's sort

The sort button on a row makes the table open sorted by that column. You can still click any header in the table to sort by it for now. [How rows sort](views.md#how-rows-sort) says where a cell with no value goes. A preset with no sort of its own opens in the order {setting:ui.default_sort_field} and {setting:ui.default_sort_direction} set.

In *Folder View* the preset's sort orders the files within each folder, as the help icon over the sort buttons says, and the folders stay in name order. Clicking a header in the table [sorts the folders too](views.md#what-the-folders-sort-by). In *Posters View* it orders the titles, when the column can have one value per title.

## Share and reuse presets

The menu beside *Preset* in the builder has the rest. This section and the ones after it, up to [Hide a preset](#hide-a-preset), work the same in the filter and style builders, which link here.

| Item | Does |
|---|---|
| *New Preset* | Starts a new preset with the columns of *Built-In Columns* |
| *Duplicate Preset* | Copies the open preset under a new name |
| *Merge Presets* | [Saves several presets as one](#merge-presets) |
| *Save as New* | Saves the columns in the builder under a name you type and shows that preset. The open preset keeps its saved columns |
| *Revert Changes* | Puts back the columns the preset was last saved with |
| *Hide Preset*, *Show Preset* | [Takes the preset off the *Columns* menu](#hide-a-preset) without deleting it, or puts it back |
| *Export* | Shows the preset as text you can copy, keep, or share. *Copy to Clipboard* and *Download* become available once the text has loaded. The text includes the preset's [author and license](#the-author-of-a-preset), and the description, category, and search words it came with, if it has them |
| *Import* | Reads a preset's text, a file, or its link on presets.tabularr.com, and opens its review. See [Import a preset](#import-a-preset) |
| *Share* | Takes the preset to presets.tabularr.com's form. See [Share a preset](#share-a-preset) |
| *Templates* | Opens [the preset browser](#browse-presets), with the presets that come with Tabularr under *Included* and [presets from the website](#presets-from-the-website) under *Online*. Open one to see all of it. *Import Template* saves it as your own preset, and *Customize* opens it as a draft to change before you save it. *Add to Preset* adds the template's columns to the end of the preset in the builder, leaving out the ones it already has. Nothing is saved until you save the preset |

## Merge presets

*Merge Presets* in the menu beside *Preset* combines the columns of several presets into one new preset. The preset in the builder starts checked. Check the others, put them in order by dragging their handles or pressing Alt and an arrow key on a handle, name the new preset, and check the result on the right before you press *Merge Presets*.

- A column that is in several presets appears once, with the position, width, format, and name it has in the first of them.
- A column that any of them shows is shown.
- The pinned columns are the first preset's.
- The sort comes from the first preset that has one.

The originals stay as they are. *Hide the Originals*, on at first, [takes them off the *Columns* menu](#hide-a-preset), the message after the merge names each preset it hid, and *Show Preset* brings each one back. A table showing one of the originals switches to the merged preset, unless that tab has unsaved changes.

## Import a preset

*Import* takes a preset's text, a file through *Load from File…*, or the preset's link on presets.tabularr.com, such as `https://presets.tabularr.com/p/7f3a91c2/old-codecs-in-4k`. *Review…* checks it and opens a review in the builder, so a file from someone else is safe to open. Nothing is saved until you press *Save*. A preset file is at most 2 MB, and a larger file or pasted text is refused with its size before Tabularr reads it.

- The review shows the name it is saved by, what the preset does line by line, where it comes from, and what saving sends. A name one of your presets already has gets a number after it, and the review says so. Change it there if you like.
- *Save* makes it a preset of your own and shows it in the builder. *Back* returns to *Import*.
- A link asks the website for that one preset, even with {setting:ui.online_presets} off, because you asked for it. When the website can't be reached, *Import* says so and offers *Try Again*. A file still imports without it.
- A link to a [collection](#collections) opens the review of the whole collection.
- The file says which version of Tabularr made it. The review says so beside where it comes from, or in the note above what it does when something was left out. A file that doesn't say is accepted too.
- Anything this version of Tabularr doesn't know is left out: a column, a column's format or width, a color or an icon, or any other part only a later version has. A note above the rows names each one.
- A [filter](filters.md) is refused, by name, if one of its rules has a field, an operator, or a part this version doesn't know, or has no value, or has a value its field [can't read](filters.md#a-rule-that-cannot-be-read). Dropping the rule would make the filter match more files than its author meant.
- A style with no value is left out, and so is a style on a column that can't read its value.
- A filter or a style on *Library* stores the library's name, and applies to your library with that name. A filter that names a library you don't have is refused, and a style that names one is left out. So is one from before files stored names.
- A file in a format only a later version reads is refused, and the message says a later version made it. Update Tabularr and import it again.
- A preset with nothing usable left is refused, and so is one over a size limit, such as 500 styles, 60 filter rules, or 512 KB. The message names the limit.
- A file can name its preset's [author and license](#the-author-of-a-preset), and *Save* keeps both. A file without them, or with ones that can't be read, is still accepted.

A preset you saved earlier with a part that is no longer supported opens the same way: the note says what changed, and *Save* keeps the change.

## Browse presets

*Templates* in the column, filter, and style builders fills the builder with presets to browse. Each card is mostly the preset itself: a style preset's first styles as the table draws them, with the columns they mark, a filter's rules, or a column preset's columns by their header names.

| Control | What it does |
|---|---|
| *Included* and *Online* | Tabularr's own presets, or [people's presets from the website](#presets-from-the-website). Tabularr's own have no stars and no saves |
| Search | Keeps the presets whose name, description, author, or columns hold every word you type |
| *Category* | The list on the left keeps one category, with how many presets each holds |
| *Rating* | On *Online*, keeps the presets with at least 4 or 3 stars. A preset with fewer than five ratings has no average yet, so *Rating* leaves it out |
| *Sort* | *Name* or *Category*. *Online* adds *Best Rated*, *Most Saved*, *Newest*, and *Recently Updated* |
| *Expanded*, *Compact*, *List* | Large cards three to a row, small cards with a smaller sample, or one row a preset that a header sorts. Every builder keeps the view you chose |

### An open preset

A click opens a preset in the whole builder, with the facts about it on the right and arrows to the one before and after it. Its tabs show:

- *Columns*, *Rules*, or *Styles*: all of the preset as its builder shows it, which you can read but not change. A big preset has a search of its own, which keeps the rows that hold every word you type.
- *Preview*: the preset drawn on your own library as soon as you open the tab. A filter shows how many of your files it finds and the first hundred of them as the table draws them. A style preset shows how many of your files meet its conditions, counted up to 1,000, and the first hundred of them, and when more than 1,000 files meet them, it says so and draws the first hundred files of your library with its styles on them. A column preset shows its own columns at their own widths over the first hundred files. A column or filter preset is drawn with the style presets your {page:MediaTable} has on, so each value looks as it does in your table. Your server does this, one preset at a time, and nothing about your library is sent anywhere. When you move to another preset or close the builder before it is done, your server stops drawing it. On a large library a column preset and most style presets draw in under a second, and most filters in about a second.
- *JSON*: the file *Export* would write of it.

*Back* returns to the cards, and *Back* there returns to the builder.

With *Select Multiple* on, a click checks a preset of *Included* instead, and *Import Selected* or *Add to Preset* takes every one you checked.

## Presets from the website

*Templates* in the column, filter, and style builders has two sides. *Included* shows what comes with Tabularr. *Online* shows the presets of [presets.tabularr.com](https://presets.tabularr.com), which other people made and the website's operator approved.

*Online* is off at first. It explains in one sentence what it would ask the website, and *Turn On* turns it on for all three builders. {setting:ui.online_presets} on {page:Settings.MediaTable} turns it on or off too.

- Tabularr asks presets.tabularr.com for its list of presets at most once a day, asks once for each preset you preview, and tells the site once more when you save one. It asks from the server Tabularr runs on, so the website sees this server's internet address and the version of Tabularr, and nothing about your library. [Privacy](../reference/privacy.md#online-presets) has the rest.
- The list shows each preset's stars, how many people saved it, and who made it, and *Updated* on one that changed this week. Searching, sorting, and narrowing work on this machine. It leaves out the presets that came with your version, so it can be empty, and *Works With This Version* hides the ones your version cannot read.
- A preset opens with no request when the list carries it, which the website's newer list does. With an older list, opening a preset asks for it once. *More by* lists what its author shared, and the link opens its page on the website.
- *Import…* asks whether the preset is still there, then opens the same review as *Import* and saves nothing. *Back* returns to the preset.
- A filter that would lose a rule cannot be imported, because without the rule it would match more files. The message names the rule.
- A preset that was taken down after the list was fetched says so at *Import…*.

A saved preset never updates itself. [The author of a preset](#the-author-of-a-preset) says what is kept with it.

| *Online* says | What to do |
|---|---|
| The website could not be reached | The server can't reach the internet, or the website is down. A list read in the last 30 days still shows, with a note above it, and *Import…* waits until the website answers. Everything under *Included* works without it. After a request for the list fails, Tabularr waits a minute before it asks again, so the note says at what time it asks, and *Try Again* works from then on |
| No one has shared a preset yet | Nobody's preset of that kind is on the website yet. Share one of your own, or browse *Included* |
| The website took too long to answer | Try again later |
| Tabularr is still waiting for the website | Another tab or another person already asked. Only one request is sent at a time, so try again in a moment |
| The website counts too many requests | Wait a minute. Everyone on your internet connection counts together |
| The website answered in a format from a later version | [Update Tabularr](../reference/updates-and-versions.md) |
| The list could not be kept on this server | Tabularr could not write to its data folder, so each visit asks for the list again |
| presets.tabularr.com lists more presets than Tabularr reads | The website's list is longer than Tabularr reads at once, so Tabularr keeps only its newest presets and says how many it keeps. The older presets aren't shown under *Online*, but their links still work in *Import* |

Presets aren't library files, so *Read Only* under *Library Access* doesn't affect them.

## The author of a preset

A license such as CC BY asks that a preset's author is credited, and that a changed copy says so. So a preset from someone else keeps its author, its license, and whether it was changed, shown in a line under its name in the builder.

| Where it came from | What the line says |
|---|---|
| *Online* | "From presets.tabularr.com", with the author, the version, the license, and a link to its page |
| A file or pasted text | "The file says it is by", with the author and the license in quotation marks. Anyone can write a name into a file, and *Import* can't check it |
| *Included* | Nothing. Its export names Tabularr and AGPL-3.0-or-later |
| You made it | Nothing, and its export names nobody |

- The line says the preset was changed as soon as you save something that differs from the original, which for *Online* is what the website sent. A preset that lost a part on import counts as changed. Renaming it doesn't.
- *Duplicate Preset*, *Save as New*, *Export*, and a settings file keep it. A preset made by *Merge Presets* has none.
- A settings file counts as a file, so a preset from *Online* that comes back through one says "The file says it is by" from then on.
- *Rate It* on the line opens the preset's page with its rating box, where “I Use This in Tabularr” lets you rate it. Tabularr itself sends nothing. The line offers *Rate It* only for a preset a person made, and not for one of Tabularr's own, such as those the website lists by Tabularr.

## A newer version

When the author of a preset you saved publishes a newer version, the line under its name says so, such as “Version 3 is out, 4 days ago”. The website's daily list tells Tabularr, so finding out asks nothing more, and it is only known while {setting:ui.online_presets} is on.

*See What Changed* opens a review of the newer version: the author's note, what it adds, changes, and removes, and the whole of it. A style is matched by its columns and its condition, so a style whose look changed reads as changed, and a reordered or rewritten one as removed and added.

- *Update* replaces your preset with the newer version. If you changed the preset since you saved it, the review says so first, because *Update* replaces your changes. If the builder holds changes you have not saved yet, *Update* asks before it discards them.
- *Save as a New Preset* keeps yours and saves the newer version beside it.
- Nothing updates by itself.

## Send to My Tabularr

“Send to My Tabularr” on a preset's page on presets.tabularr.com opens it in your own Tabularr. The page asks once for your Tabularr's address, such as `http://192.168.1.20:7676`, and keeps it in that browser alone. The website never sees it.

Tabularr then opens the builder of the preset's kind with its review, the same as *Import*'s. Nothing is saved until you press *Save*. While {setting:ui.online_presets} is off, Tabularr first asks whether to ask presets.tabularr.com for the preset, because any link can open that address. Choose *Cancel* if you did not send the preset yourself, and nothing is asked. A tag set opens on {page:Settings.Tags} instead, in its own review.

## Share a preset

*Share* in the menu beside *Preset* takes the preset to presets.tabularr.com, where you sign in with GitHub and send it. A person there looks it over before anyone else sees it.

1. *Share* checks the preset as the website will, and says whether it passes. A preset this version would change on import does not.
2. Say what the preset does, choose its category and its license, and press *Continue on the Website*.
3. The website's form opens in a new tab, filled in. Check it, and press *Send* there.

The preset travels in the address after a `#`, which a browser never sends to any server. Nothing leaves until you press *Send* on the website. A column preset is saved first. A preset too large for an address is refused, and you can paste the text from *Export* into the website's form instead.

*Share a Preset on presets.tabularr.com*, beside *Back* at the bottom of *Templates*, opens that form empty in a new tab, so you can paste a preset's text from *Export* there yourself. It is there whether or not {setting:ui.online_presets} is on, because sharing a preset needs nothing from the *Online* side of *Templates*.

## Collections

A collection on presets.tabularr.com is a named set of presets of every kind, such as the styles, filters, and column presets one person uses together. Its link pasted into *Import*, “Send All to My Tabularr” on its page, and the text “Copy All for import” gives all open one review of the whole collection.

The review lists each preset by kind, and then the collection's tag sets, and says what *Save All* does with each:

| The review says | *Save All* |
|---|---|
| New | Saves it as a preset of your own |
| Already saved | Leaves it |
| Updates your preset | Replaces your older version, which you haven't changed |
| Newer than yours, which you changed | Saves it beside yours |
| Not saved | Leaves out a preset this version can't import |
| Left out | Leaves out a tag set, which you add on the *Title Tags* page, in its *Tag Sets* view |

*Save All* stops at the first preset that can't be saved, and says how many it saved.

## Hide a preset

*Hide Preset* in the menu beside *Preset* takes the open preset off the *Columns* menu without deleting it. The builder's *Preset* list still has it, at the end under a *Hidden* heading, where you can open, change, export, and delete it. *Show Preset* in the same menu puts it back. A line sets the *Hidden* heading apart from the presets above it.

Hiding changes nothing else. A tab showing the preset keeps showing it, and its *Columns* menu lists the preset with a *Hidden* badge until you pick another. A preset the table remembers, a default set on {page:Settings.MediaTable}, a tag's workspace, and a link that names the preset all keep working. Saving a hidden preset keeps it hidden, and a copy made with *Duplicate Preset* is visible.

A settings bundle includes hidden presets and hides them on the install that imports it. A preset's own *Export* text doesn't say it was hidden, so importing it makes a visible preset.

## The presets a new install starts with

A new install starts with three column templates saved as presets: Movie Browser, TV Episode Browser, and Media Tracks, which puts a column beside the file for each fact a check of its tracks looks at. *Templates* holds the rest, such as Music Browser, Track Inventory, and Quality Review, and Video Tracks, Audio Tracks, and Subtitle Tracks, which keep the columns of Media Tracks for one kind of track on a narrower screen. They are yours like any other preset. Delete one and it stays deleted, and *Templates* can add it again.

Each of them keeps the description of its template and follows the template, as does a preset that you save from *Templates* with *Import Template*, or with *Customize* when you change nothing before you save it. When a newer version of Tabularr changes the template, the preset changes with it on the first start of that version, and takes the template's new name as well while it still has the template's name, until you change the preset. Once you change its name, its columns, or its description, it stays as you made it. A copy made with *Duplicate Preset* never follows the template. A preset that an earlier version of Tabularr saved from a template follows it too when it is still as a version of the template had it.

---

## Columns the table adds for a moment

Two kinds of columns appear without changing the preset.

- A filter rule that compares two fields can show both fields beside the file's name. *Show Comparison Columns* in the table options shows them while such a rule is active. [Filters](filters.md#compare-two-fields) covers those rules.
- A task's results open with that run's columns right after the file name, tinted in the accent color so you can tell the run's values from the file's current ones. Turning off *Show Current Values* in the table options hides the current values beside them.

The media panel's *Episodes*, *Tracklist*, *Files*, and selection panes have their own columns, separate from the table's preset. [The media panel](the-detail-panel.md#columns-in-the-panel) covers them.
