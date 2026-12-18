---
covers:
  - web/assets/templates
  - src/Web/Repositories/PresetTemplateRepository.php
  - web/assets/js/app/templates.js
  - web/assets/js/app/template-import.js
  - web/assets/js/app/template-list.js
  - web/assets/js/app/track-preset-templates.js
  - src/Web/Services/TrackEditor/TrackPresetTemplates.php
  - src/Web/Services/TrackEditor/TrackTemplateLanguage.php
  - src/Web/Services/TrackEditor/TrackRecipeSummary.php
  - tests/Unit/Web/Config/ShippedTrackTemplatesTest.php
  - web/assets/js/app/template-add.js
  - web/assets/js/app/template-preview.js
  - web/assets/js/app/online-presets.js
  - web/assets/js/app/preset-browser.js
  - web/assets/js/app/preset-browser-list.js
  - web/assets/js/app/preset-browser-cards.js
  - web/assets/js/app/preset-browser-details.js
  - src/Web/PresetBrowser
  - src/Web/Controllers/PresetBrowserController.php
  - src/Web/PresetPreview/StyleSampler.php
  - web/assets/js/app/preset-source.js
  - src/MediaTable/OnlinePresets
  - src/MediaTable/Presets/PresetSource.php
  - src/MediaTable/Presets/PresetOrigin.php
  - src/Web/Services/PresetSources.php
  - src/Web/Services/IncludedPresets.php
  - src/Web/Security/PresetSourceSeal.php
  - src/Web/Services/OnlinePresetBrowser.php
  - src/Web/Services/PresetWords.php
  - src/Web/Controllers/OnlinePresetController.php
  - setting:ui.online_presets
  - src/Web/Views/partials/media-table/builder-add-template.php
  - tests/Unit/Web/Config/ShippedPresetTemplatesTest.php
  - tests/Unit/Web/Config/TemplateFamilyCoverageTest.php
  - src/Web/Services/StarterPresetSeeder.php
  - src/Web/Services/TemplateCopyFollow.php
  - src/Web/Services/TrackEditor/TrackTemplateCopyFollow.php
  - src/Web/Services/StarterRuleCopyFollow.php
  - src/Core/Database/Migration/Steps/V352TrackAndStarterCopiesFollowTheirTemplate.php
  - src/MediaTable/Presets/TemplateRecord.php
  - src/Core/Database/Migration/Steps/V349TemplateCopiesFollowTheirTemplate.php
  - tests/Unit/Core/Database/Migration/TemplateFixesShipAsFilesTest.php
  - src/MediaTable/Presets/StyleDisplay.php
  - src/MediaTable/Presets/PresetFile.php
  - src/MediaTable/Presets/PresetFileReader.php
  - src/MediaTable/Presets/PresetMaker.php
  - src/MediaTable/Presets/UnknownPresetParts.php
  - src/Core/Database/Migration/PresetShapes.php
  - src/Core/Database/Migration/PresetShapeMigration.php
  - src/MediaTable/Fields/NumberColumns.php
  - src/Web/Services/StyleScale.php
  - src/Web/Query/StyleRangeQueryBuilder.php
  - tests/Unit/Web/Config/PackTemplatesTest.php
---

# Preset templates

Preset templates are read-only presets the app ships for the column, filter, style, and tracks
builders. A user previews one in the builder, imports it as a saved preset, or loads it as an
unsaved draft to change before saving.

## Template files

Each template is one JSON file under `web/assets/templates/column`, `filter`, `style`, or `tracks`. The
filename is the template's ID.

| Field | Holds |
|---|---|
| `version` | The file format's version |
| `preset_type` | `column`, `filter`, `style`, or `tracks` |
| `name` | The name shown in the list and copied into an imported preset, in title case |
| `category` | The one group the template lists under |
| `description` | What the template shows or matches |
| `keywords` | Alternative names and related terms, searched but never shown |
| `config` | The preset's configuration in the builder's own shape |

A column template's `config` is the column list, which starts with the Filename column, pinned. The
file name already names the title, so a column template leaves out the Title column, `title.title`,
except Metadata Compare, which sets Tabularr's title beside the other sources' titles, and Tabularr
Metadata Provider, which shows what Tabularr sends to a media server. `ColumnTemplatesLeaveTitleTest`
holds both rules.

A template sets a column's width to `auto`, and to a number of pixels only where Auto would make the
column very wide, because a fixed width never grows. A file with several tracks lists a value for each
one in a cell, so a fixed width over channels or languages cuts them. The columns that keep a fixed
width are the titles of the video, audio, and subtitle tracks, the encoder's settings, the cast and the
other people of a title, the lists of genres, collections, labels, tags, and custom formats, the fields
Tabularr does not send, the summary, the tagline, the container's title, the folder and root folder,
the commercial name of the audio tracks in Audio Review, and TMDB's spoken languages in Languages Overview.
`ShippedTemplatesSayWhatTheyShowTest` names them in `FIXED_WIDTHS`, each with its reason, and refuses a
fixed width on any other column. An Auto column needs no width for its header, because the table draws
none narrower than its header.

`ShippedTemplatesSayWhatTheyShowTest` holds every column template to columns the Columns menu offers,
each once, to headers in title case that name what their column shows, and to widths that show the
whole header, and every filter and style template to fields the builders offer. A fix of a template
reaches the copies people saved of it through [Copies follow their template](#copies-follow-their-template).
`ShippedTemplatesSayWhatTheyShowTest` refuses a header wider than 100 pixels that is more than twice as
wide as its column's usual values, except the headers it lists. The same test also holds a template that shows a media server column to the same column of every other media
server, except one that server never fills, holds a filter of the last days to a name that says
how many, and holds a yes or no field with no good or bad answer to colors other than green and red. A filter template's `config` holds `rules`
and `additional_files`, the default Also Show mode. A style template's `config` holds
`styles`, described under [Style configuration](#style-configuration). A tracks template's `config`
is a track recipe, whose shape [TRACK_PRESETS.md](TRACK_PRESETS.md#stored-shape) holds.

## Listing

`GET /ui/media/presets/templates?type=<type>` returns every template of one type through
`PresetTemplateRepository::listTemplates()`, sorted by name.

- A file with unreadable JSON, a missing `preset_type` or `name`, an empty `category` or
  `description`, or a `keywords` value that is not a list of nonempty strings is left out,
  and the repository logs a debug line naming it.
- A missing folder is an empty list.
- An unknown type is an invalid-argument failure.

The browser fetches each type's list once per page, in `fetchPresetTemplates()`. The tracks builder
asks its own endpoint instead, under [Track templates](#track-templates).

## The templates view

The templates view of the column, filter, and style builders is a browser of presets that fills the
dialog. `app/preset-browser` draws it, `app/templates` enters, leaves, and saves from it, and
`app/online-presets` holds *Online*. Its parts are `builder-preset-browser.php` and its footer.

| Part | Holds |
|---|---|
| The bar | *Included* or *Online* with their counts, the search, *Rating* for *Online*, *Sort*, and the view |
| The rail | All, then each category with how many presets the search and the rating keep, and a preset that names none under Other |
| The results | One card a preset in *Expanded*, three to a row, or *Compact*, five to a row, or one row a preset in *List*, the first 60 and 60 more as the list nears its end |
| A preset's details | The preset in the main area, the facts about it beside, and steps to the one before and after it in the results |

- `GET /ui/media/presets/browse?type=<type>` lists the templates with each one's `card`, which `App\Web\PresetBrowser\PresetCards`
  draws once a page. A style's card is its marks, each its first style on a made-up value that meets it, as a cell of the table draws
  it, from `StyleSampler`, with the columns it marks. Styles that look alike share a mark. A filter's card is its rules in the builder's
  words, from `FilterRuleText::parts()`. A column preset's card is its columns by their header names.
- A list that cannot be read says what failed in place of the cards, with *Try Again*, which asks for it again.
- *Expanded* shows six marks, six rules, or every column, and *Compact* three marks, two rules, or six columns. The view is stored
  under `media_ui_preset_browser_view` in browser storage and applies to every builder.
- Search runs in the browser. Every word must appear in the name, the description, a keyword, the author, or a column the preset reads.
- *Included* sorts by *Name* or *Category*. *Online* adds *Best Rated*, by the website's weighted score, *Most Saved*, *Newest*, and
  *Recently Updated*, and *Rating* keeps the presets whose average is at least 4 or 3 stars. The average it compares is the one the
  stars write, rounded to one decimal by `shownAverage()`, so a preset whose stars say 4.0 is kept by *4 Stars and Up*. A preset with
  fewer than five ratings shows no average, so *Rating* leaves it out.
- A click on a card or a row opens the preset. `POST /ui/media/presets/browse/details` answers its details once a page: every mark,
  rule, or column, the file *Export* would write, and for a preset of *Online* what the website answered when an older list had to ask.
- The details have three tabs. *Columns*, *Rules*, or *Styles* draws the preset's rows read-only, as its builder draws them, under
  the builder's own header row. The builders import the browser, so the browser cannot import them, and `app/templates` hands it
  the drawer through `setDetailsRowsDrawer()` when the view opens. The drawer lends the preset's rows to the builder's buffer while
  they are drawn and gives the buffer back after. The tab's search hides each row whose text and field values do not hold every
  word. *Preview* is [Your library](#your-library), and *JSON* is the file.
- With *Select Multiple* on, a click checks a card of *Included* instead of opening it, and the footer imports or adds the checked ones.

## Your library

*Preview* in a preset's details draws it over the person's own library as soon as the tab shows. It asks a quarter of a second
later, so stepping through presets with *Preview* open asks only for the one the person stops on, and says it is drawing until the
answer comes. `POST /ui/media/presets/browse/yours` answers it through `LibraryPresetPreview`, which runs the table's own query and
cell classes over this server's database and sends nothing anywhere. It counts and draws the files the Media Table shows, so the
files of a work folder are left out. A drawing that failed says what failed, with *Try Again*. The page keeps each drawing
under the preset and the saved content of the style presets that are on, so a style preset changed and saved draws the preview again.

| Kind | What is counted | What is drawn |
|---|---|---|
| Filter | The files its rules find, which pass the import's checks first | The first hundred it finds, under the file name and the fields the rules read, with the style presets the Media Table has on |
| Style | The files at least one of its styles marks, from `StyleMatchRules`, counted up to 1,000 | Under 1,000, the first hundred it marks; past it, the first hundred files of the library with its styles on them; both under the file name and the six columns the most styles mark |
| Column | Every file | The first hundred files, under its own columns at their own widths, whatever its first column is, with the style presets the Media Table has on |

A style's count stops one file past `LibraryPresetPreview::MARKED_CAP`, and *Preview* then says that more than 1,000 files meet
its conditions. A style with hundreds of conditions costs milliseconds a file, and most files meet one of them, so the whole
count of a large library took 20 s and more, while the library's first hundred files with the style on them take what the
Media Table's first page takes. The library's total, which every drawing counts first, is a shared count that the writes of the
library bring up to date, as the top bar's counts are, so a drawing reads it rather than counting every file, which took 120 to
131 ms each time on a library of 1,072,115 files.

A style whose conditions each read one source, as Recently Added's read a date on the file, the title, a Servarr app's title or
file, and a media server's title, season, or episode, and Missing IDs' read the title, is counted by `StyleMarkedSets` rather
than by the table's statement, which would test every file against every condition because no index answers an OR of
conditions on different tables. It reads the rows of each source by that source's own table and index, such as the Plex
episodes added this week, and keeps the files those rows belong to that the Media Table shows. A set reads its rows as the
table does, a title's winning row and only rows of a connection in use, so the count is the table's, and
`StyleMarkedSetsTest` holds every shipped style it answers to the table's count. Date Added reads a media server's date or else
the file's modified time, so its two sets hold more files than it marks, and the table's condition tests their files. A
condition on a file's general track, its release, its media manager's file, season, or episode, a title's or a season's
completion, or any of its video, audio, or text tracks is read from that table's rows that meet it, so Problem Marks, Release
Flag Marks, and Collection Health are counted from sets too, and the table's condition tests their files. The sets of a
file's tracks are read after the others, and those of its general track last, because their tables hold a row or more
for each file and a rule no index reads reads all of them, while the count stops once more files than the cap are found,
which another set often holds on its own. A style with a
condition no set reads, such as one on a numbered track or on several sources at once, is counted by the table's statement. The count names the files,
so a style under the cap draws its first hundred from them and tests no condition again. The dates added have the indexes
V290 made, which lead with the service on a media server's tables.

The page sends the IDs of the style presets it has on as `style_preset_ids`, as its Styles menu does, and a column or filter
preset is drawn with them through `ActiveStylePresets`, the same choice the Media Table makes, so *Preview* shows each value as
that person's table would. A drawing is held for each set of style presets, so turning a style on or off draws it again.

The drawing reads the rollups of titles and volumes that the Media Table keeps on the worker's connection, and a filter's rules
read the filter sets it keeps, through `MediaTableRepository::inFolderRequest()`, so a filter that compares a file with the
other files of its title, such as Duplicate Files, reads them once for the Media Table and *Preview* together. A style's
conditions read the rollups alone, because a set for each of hundreds of conditions would cost more than it saves.

The table takes the widths of its `<col>` elements through the table's `media-table--col-widths` variant, so a long value ends in
an ellipsis, as in the Media Table, and the frame scrolls sideways when the columns are wider than it.

`LibraryDrawTurn` lets one drawing run at a time on the server, because a big preset holds one of the server's few workers for
seconds, and it drops a drawing nobody waits for, so no worker draws for a page that moved on.

- Each drawing carries the page's ID of it, `draw_id`: a token of 16 hex digits the page makes once, a hyphen, and the page's
  count of drawings.
- A page that steps to another preset, goes back to the list, leaves the view, or whose builder dialog closes aborts its request
  and posts the ID to `POST /ui/media/presets/browse/yours/drop`, through `navigator.sendBeacon()`. The browser watches the
  dialog's `hidden` and `data-view` attributes, so every way of closing it drops the drawing.
- A page waits only for its newest drawing, so a drawing is dropped once its page drops it or asks for a newer one. The
  server keeps, in `library-draw.dropped` beside the lock file, the highest count each of the 64 pages that dropped one most
  recently no longer waits for, under that file's own lock, so a drop is never undone by a drop that comes after it, of the
  same page or another. A page that steps through three presets drops its second drawing while its first still runs, and
  the third then drops the first, and the second stays dropped.
- A dropped drawing does not start once it has the turn, and one that waits for the turn stops waiting when it is dropped.
  `LibraryPresetPreview` asks before each of its steps, and `LibraryTagSetPreview` before each rule of the set.
- A drawing asked for while an older drawing of the same page holds the turn waits up to eight seconds for that one to stop.
  One asked for while another page's drawing holds it is refused with a sentence that says so. The ID that holds the turn is
  in `library-draw.holder`, a file of its own, because Windows lets no other process read a file one has locked.
- A step that has begun runs to its end, so a dropped drawing frees its worker only once its current query ends.

`StyleMatchRules` makes a group of each column of each style that is on, the column's condition and the style's Only When, and an
Only When with OR a group for each part, because AND binds before OR. Measured on 138,000 files on 2026-12-03: a column
preset in about 0.02 s, most filters in 0.1 to 1.5 s and the slowest, Volume Size Outliers, in about 2.6 s, a style preset
of one look in about 0.3 s, and Tabularr Default's 250 groups in about 4.6 s. Most of a style's time is the count of the
files it marks, and the hundred rows cost little more than eight did.

## Tag sets in the browser

The Tag Sets view of the Title Tags page is the same browser, of the kind `tag_set`, in `builder-preset-browser-page.php`. It is
part of the page rather than a dialog, so its own foot holds *Back* and *Import…*, and it keeps two cards to a row, or one under
960 px. `app/settings-title-tags-sets` draws it and hands *Import…* to the page's own review through `setTagSetImport()`.

- `GET /ui/media/presets/browse?type=tag_set` lists the sets that come with the app from `IncludedTagSets`, and *Online* lists the
  website's entries of kind `tag_set`. `App\Web\PresetBrowser\TagSetCards` draws a set's card: its tags as the page's chips, with
  the group's color and icon where a tag follows them, and a line such as "2 tags in Formats, 2 rules, which arrive turned off".
- A set's details have *Tags*, each tag with its group and the rules that give it, *Preview*, and *JSON*.
- *Preview* counts, as soon as it shows, the titles each rule of the set would tag on the person's library, through
  `LibraryTagSetPreview` and the matcher Auto Tagging runs, as if the rule were on. Nothing is sent anywhere. The total is the
  titles Auto Tagging judges, which leaves out a work folder's titles, as the Media Table does, but keeps a title with no live
  file, which the Media Table shows no row for. A rule's examples are the first of
  every title it tags, by name. Measured on about 14,000 titles on 2026-11-26: a set of three rules in about 1.7 s.
- *Import…* posts the set to `POST /ui/tags/sets/preview`, by its ID for one that comes with the app and as a file for one from
  the website, and opens the page's review, where a taken tag name offers *Use Yours* first.

## Import and customize

| Action | Effect |
|---|---|
| Import Template | Saves the previewed template as a new preset through the builder's save endpoint, with the template's description as the preset's |
| Import Selected | With Select Multiple on, saves every checked template in turn |
| Customize | Loads the previewed template into the builder as an unsaved draft, with its description in the Description field, and drops the stash |
| Add to Preset | Adds the chosen template, or every checked one, to the end of the open preset as an unsaved edit |

`importTemplates()` names each saved preset with `uniquePresetDraftName()`, so an import
never overwrites an existing preset. It stops at the first failure and unchecks each template
it saved, so a retry imports only the rest.

Each save refreshes the toolbar's preset list and the builder's own Preset list, and the
builder's list then runs `syncBuilderPresetList()` from `app/builder-modes`. A template
imported into a builder with no presets therefore leaves its Preset list usable.

Add to Preset is disabled until the person chooses a template, since the view previews one by
itself. `withTemplatesAdded()` in `template-add.js` puts the template's rows after the stashed
ones, so the open preset's own rows win.

- A style or a filter condition takes a new ID.
- A column the preset already holds is left out, and an added column is not pinned and sorts
  nothing. When nothing is left to add, the view stays open and says so.
- Each filter template joins as a group of its own with OR. Its Also Show mode is not added.

## Online presets

*Online* in the view shows the presets of presets.tabularr.com while `ui.online_presets` is on, which it is
not at first. `App\MediaTable\OnlinePresets` asks, `OnlinePresetBrowser` reads, and `app/preset-browser` draws.

| The app's endpoint | Asks the website |
|---|---|
| `POST /ui/media/presets/online/list` | `GET /api/2/index.json` and the later parts it names, seven at a time, unless a list of less than a day is kept or a read failed less than a minute ago |
| `POST /ui/media/presets/browse/details` | Nothing when the list carries the preset's file, and otherwise `GET /api/2/presets/<id>.json` |
| `POST /ui/media/presets/online/preview` | `GET /api/2/presets/<id>.json`, at *Import…*, unless the details asked already |
| `POST /ui/media/presets/online/newer` | Nothing beyond the list, and nothing while the setting is off |
| `POST /ui/media/presets/online/update` | Nothing when the list holds the preset's `file`, and `GET /api/2/presets/<id>.json` when not |
| `POST /ui/media/presets/online/link` | `GET /api/2/presets/<id>.json`, with the setting on or off |
| `POST /ui/media/presets/online/collection` | `GET /api/2/collections/<id>.json`, with the setting on or off |
| `POST /ui/media/presets/online/saved` | `POST /api/2/presets/<id>/saved`, after a save and with nothing in it |

- The server asks, over https, the one host `OnlinePresetClient::HOST`, with `secure_transport`, no redirect, and the limits
  `ONLINE_PRESETS_*` of `SettingsRegistry`. A request carries `User-Agent: Tabularr/<release>` and nothing of the install.
- A request for an answer carries `Accept-Encoding: gzip`, and `App\Core\Utils\GzipText` unpacks the answer rather than cURL,
  so the size limit of each answer is on what is read: a small packed answer that unpacks past it is refused, and so is an
  answer packed another way, cut short, or packed twice under one `Content-Encoding`.
- The list comes in parts. The first names the later ones, which are asked for in rounds of up to seven together, each under
  8 MiB, and at most `OnlinePresetClient::MOST_LIST_PARTS`, 20, in all. A round asks only for as many parts as could still fit
  in `ONLINE_PRESETS_LIST_ALL_MAX_BYTES`, 64 MiB, at 8 MiB each, because twenty parts of 8 MiB run a worker of 256 MB out of
  memory, while 64 MiB of list takes about 61 MB to read and 65 MB to keep. A list whose later parts are left out by either
  limit, or that holds more than `ONLINE_PRESETS_MOST` presets, keeps the parts it read, which hold the newest presets, and is
  `cut`, and the browser says so with `held`, the presets of every kind the list holds. The website cuts 2,500 presets of
  64 KB into 56 parts of 3.4 MB, so 18 of them, with 810 presets, fill the 64 MiB.
- A later part of a list that changed since answers 409, which ends the read after its round, and the list is read again from
  its first part, three times at most before the browser says that the list kept changing. A list that changes during every
  read so costs 24 requests. A part that fails leaves no half list.
- After a read of the list fails for a reason *Try Again* can help, `OnlinePresetListStore` keeps the problem and the time a
  minute after the read failed in `online-presets-pause.json`, and until then no request asks the website for the list, in any
  worker. The minute begins when the read failed and not when its request began, because a read of a website that answers
  slowly can take longer than a minute, and the wait would then be over before it began. Opening
  *Online* or *Try Again* during the wait answers the kept list or the problem with `retry_in`, the seconds left, and the
  browser says when Tabularr asks again and turns *Try Again* on only then, by a timer of the seconds left rather than by its
  clock, so a clock that is set back during the wait does not keep *Try Again* off. The website answers 120 requests a minute from one
  internet address, and without the wait five opens of a list that keeps changing used all of them. A wait that ends further
  ahead than a minute and two seconds was kept before the clock was set back and is over. The two seconds are for a request
  that began, and read the time, just before the read ahead of it failed. A preset, a link, and a save are asked for during the
  wait, because each is one request a person asked for.
- The list is one file of the cache folder, which every worker reads. It is asked for again after a day. Its answer says in
  `fresh_for` how many seconds of that day are left, and a page that holds the list asks for it again when it shows *Online* after them,
  or when the computer's clock reads earlier than when the list came, because a clock set back would keep it longer. While the website cannot be
  asked for a reason *Try Again* can help, a list up to 30 days old is shown with `stale`, and the browser says so above it.
- The cards *Online* shows are built once for each list and kind, by the first request that shows them, and kept beside the
  list in `online-presets-cards-<kind>.json` with the list's `read_at` and the build of Tabularr that made them, because
  building 1,500 style cards takes about 12 seconds. A request that comes while they are built waits for them, and cards of
  an earlier list or another build are built again.
- Turning the setting off deletes the list, its cards, and the wait, and Clean Up Tabularr Data deletes a list older than 30 days.
  `OnlinePresets` reads the setting's row at each use, before and after a request.
- An entry carries what the website's list gives: its `rating` of count, average, and order, `saves`, `published` and `updated`
  days, a `note`, and its `file`. A field that is not what the website sends reads as none, and the preset stays. The kinds are
  `OnlinePresetEntry::KINDS`, the three of the builders and `tag_set`.
- The list leaves out what comes with this version, by the ID the website's build makes of a template's kind and file.
- Each preset's file passes `PresetFileReader`, and so the [preset checks](#preset-checks), before its card is drawn. One it refuses
  has no card and is hidden while *Works With This Version* is on. Every text of an entry is cut and loses the characters that do not
  show, and the browser sets each as text.
- A preset the website no longer has is marked in the kept list until an answer brings it back.
- A preset's details and *Draw on Your Library* read the kept list up to 30 days old, through `OnlinePresets::kept()`, and ask the
  website only when no list is kept.
- Each failure is an `OnlinePresetProblem`, whose sentence a reader gets and whose name tells the browser whether *Try Again* helps.
- *Import…* asks whether the preset is still there and opens [the review](#the-review).
- With no preset of a kind on the list, *Online* invites the person to share one and offers *Included*.
- A pasted link and Send to My Tabularr are the person's own act, so `OnlinePresets::named()` asks for that one preset with the
  setting off, and keeps nothing of it. Their save is counted with `named`, which the setting does not stop either. An address
  that Send to My Tabularr opens asks the person first while the setting is off, as [Send to My Tabularr](#send-to-my-tabularr) says.

## The review

Every preset that comes in opens one review in its builder, the `review` view that `app/preset-review` draws. A pasted file, a
pasted link, Send to My Tabularr, and Online's Import… open it, and nothing is saved before its *Save*.

| What it shows | From |
|---|---|
| Name | The preset's name, made unique among the person's own by `uniquePresetDraftName()`, with a line that says so |
| A notice | Why a preset is refused, or what this version leaves out of it, with what made the file |
| What it does | `PresetWords` of the config that would be saved, with a style's look drawn before its words |
| Where it comes from | The website's word, or what a file says, with *View on presets.tabularr.com* for an ID |
| What saving sends | One `saved` request for a preset this server sealed, and nothing for a file |

- *Import…* of a builder takes a preset's file or its link. `app/preset-check` tells them apart by the text, and a link whose
  page is `/p/<id>` asks `POST /ui/media/presets/online/link` while a file asks `POST /ui/media/presets/check`.
- `OnlinePresetLink` takes the ID of `https://presets.tabularr.com/p/<id>` and `/c/<id>`, with or without the name after it, and
  nothing else of what was pasted. Another host, plain http, a user, or a port is no link.
- Beside a pasted link, Import names what it takes: a preset's link and Send to My Tabularr for `/p/<id>`, or a collection's
  link and Send All for `/c/<id>`.
- When the website cannot be reached, Import says so in place of the review, with *Try Again*, and a file still imports.
- *Save* goes through the builder's own save endpoint with `preset_id` empty, and the builder then shows the saved preset. An edit
  the builder held that is not saved stays, and the saved preset waits in the list.
- A refused preset opens the review all the same, which says why, and *Save* stays off.

## Send to My Tabularr

The website's page keeps the person's own Tabularr address in that browser's storage and opens `<address>/presets/import/<id>`.
The website never learns the address, and this server learns nothing before the person's review.

- `GET /presets/import/{id}` checks the ID and answers a redirect to `/media#preset-review=<id>`. It asks nothing and saves
  nothing, and the kernel's sign-in comes first, with the address kept to return to. It leads to `/media` rather than `/`,
  because a new install sends its home page to Setup's Welcome, which opens no review, and `/media` always opens the table.
- The media table reads the ID after the `#` once, drops it from the address, asks for the preset, and opens the builder of its
  kind on the review.
- Any page can open such an address, so the media table first posts `arrival` to the same endpoint, which answers `ask_first`
  and asks the website nothing. While Online Presets is off the page asks the person, *Ask the Website* or *Cancel*, and only
  *Ask the Website* sends the request. With Online Presets on the request goes at once. Send All's address does the same.
- A tag set goes to the Title Tags page instead, `#tag-set-review=<id>`, with the website's file of it in that tab's session
  storage, and `app/tag-set-arrival` opens the Tag Sets review there. Opened with no file left for it, that page asks the
  website itself, after the same `arrival` post and the same question.
- Send All opens `<address>/presets/import/collection/<id>`, which redirects to `/media#collection-review=<id>`.

## A newer version

The daily list carries each preset's `number`, `updated`, and the author's `note`, and a saved preset keeps the number it came
from, so the builder's source line says when a newer version is out without a request of its own.

- `app/preset-source` asks `POST /ui/media/presets/online/newer` once a page for a builder that shows a saved preset with an ID.
  The server reads the kept list, and asks for the list only while the setting is on.
- *See What Changed* opens the review of the newer version. `PresetChanges` says what it adds, changes, and removes, and the
  review says the author's note and whether the person changed the preset since.
- `PresetChanges` matches a style by its columns, track, condition, and Only When, and says a change of its look. A filter's rule
  is matched whole, so another value reads as one removed and one added. A column is matched by its key.
- *Update* asks first while the builder holds an edit that is not saved, because the update replaces it, and the builder
  then shows the preset as it was saved. The question compares this tab's builder alone, so an edit in another tab is not seen.
- *Update* saves the newer version into the same preset with `source_update`. `PresetSources` replaces the stored source only with
  one this server sealed for the same ID, and a source it did not seal leaves the stored one.
- *Save as a New Preset* saves the newer version beside the person's own. Nothing updates by itself.
- The source line links *Rate It* to the preset's page with `?from=tabularr`, where *I Use This in Tabularr* opens the stars.

## Share

*Share…* in a builder's preset menu, and in Export Tag Set, takes a preset to presets.tabularr.com's form.

- The builder's Export writes the file, and `POST /ui/media/presets/share` reads it with `PresetFileReader`, or `TagSetFileReader`
  for a tag set. A preset that would lose a part does not pass, because the website takes a preset whole.
- The dialog asks for the description, the category of the website's list, and the license. It starts with the preset's own
  description, or for a preset without one the description it came with, and with the category, words, and license it came
  with. A description longer than the website's 300 characters is refused in the dialog, which a preset's own description of
  up to 400 characters can be.
- *Continue* opens `https://presets.tabularr.com/submit#share=<data>`, where the data is the base64url of the JSON `{"v": 1,
  "file", "description", "category", "license", "words"}`, as the website's `presets.js` reads it. A browser never sends what
  follows the `#`, and nothing leaves until the person signs in there and presses Send.
- A part after the `#` longer than the 90,000 characters the website's form reads is refused with the advice to paste the file
  from Export.
- The footer of the Templates view links to the same form empty, `OnlinePresetClient::SHARE_PAGE`, beside Back, in a new tab as
  the app's other links to its websites open. It shows whatever `ui.online_presets` is set to, because a link the person follows
  asks the website nothing from this server.

## Collections

A collection is a named set of presets of every kind. Its link, Send All, and Copy All's file open one review of the whole set,
which `app/preset-collection` draws over the page.

| Source | The app's endpoint |
|---|---|
| A link to `/c/<id>`, and Send All | `POST /ui/media/presets/online/collection` |
| Copy All's file | `POST /ui/media/presets/collection-check` |

- Each preset is read as Import reads it, and says what is saved of it here: new, already saved, or an older version, which the
  person may have changed.
- *Save All* saves the new ones, updates an older one the person did not change and this server sealed, and saves a newer one
  beside one the person changed. It stops at the first save that fails and says how far it got.
- A tag set is listed with what it holds, from `OnlinePresetBrowser::tagSetMember()`, and *Save All* leaves it out, because a
  tag set is added on the Title Tags page. The dialog's count names the presets and the tag sets apart.
- A part of Copy All's file that is neither a preset nor a tag set is refused alone, and the count leaves it out. A collection
  holds at most `OnlinePresetCollection::MOST_PRESETS`.

## A preset's source

`PresetSource` is the note of where a preset came from: its `id` on the website, `author`, `license`, `number`, whether it was
`changed`, and the `description`, `category`, and `words` it came with. A saved preset has it in `ui_presets.source_json`, and a
preset file has it as `source` with the words beside it.

A column, filter, style, or rename preset also has a description of its own in `ui_presets.description`, which its builder's
Description field edits and every preset menu shows under its name. A preset made from a template, a review, or a collection
starts with the description it came with, and a later edit changes only its own. Its file writes the description after `name`,
and a file whose preset has a description of its own writes no second one for the source, because the reader takes the one
`description` for both. A description that comes from outside, from a preset file, a settings file, or the export of a style the
builder holds, goes through `PresetLimits::fitDescription()`, which removes the characters that do not show and cuts it to 400
characters, and then cleans the cut text again, because a cut after the joiner of an emoji or on a wide space would otherwise
keep an invisible character that the next read drops, so the same description reads back the same each time.

| `PresetOrigin` | Who says it | The builder's line |
|---|---|---|
| `online` | The website, asked by this server | From presets.tabularr.com |
| `file` | A file, a pasted text, or a settings file | The file says it is by |
| `included` | The app, of a preset that comes with it | None |

- Only `ui_presets` holds the origin. A file never does, and `PresetSource::claimed()` takes none from what it reads. A preview of
  Online hands out a `PresetSourceSeal` over the source and the config's fingerprint, and a save whose seal does not hold is a file's. One that saves
  another config under its seal is the website's, changed. SECURITY "Presets from the
  website" has the rest.
- `claimed()` cuts and cleans the texts, and a source with no author is none. A link is built of an ID of eight hex digits alone.
- `PresetSources` answers for a save and an export. A saved preset keeps its source whatever the request says, and `source_of` names
  the preset a copy is made of. A draft posts `template_id`, or `source_json` with `source_config`, which is what the file was read as. A preset from
  Online posts `source_fingerprint` and `source_seal` in place of the config.
- A save marks the source changed when `PresetSource::fingerprint()` of the config differs. The IDs of rules and styles and the
  preset's name do not count. The mark stays, and an import that left a part out has it from the start.
- `IncludedPresets` knows a preset that comes with the app by its fingerprint, so one saved before sources were kept needs no step.
- `PresetFile::withSource()` adds the words after the name and `source` before `config` in an export, with `link` to the preset's
  page. A merged preset has none, because it can come from several.
- The seal covers the words too, so a form cannot change what the website said of a preset.

## Track templates

The Tracks Preset Builder is server rendered, so its Templates view has a module of its own,
`track-preset-templates.js`, around the shared list. Entering it leaves the settings form as it is.

- `GET /partials/ctx-dialog/edit-tracks/preset-builder/templates?language=de` lists the templates
  through `TrackPresetTemplates`, with each recipe and whether it removes tracks.
- *Language* names the language the templates are written for, English unless the reader chose
  another, and the browser remembers it. `TrackTemplateLanguage` swaps it for English in the name,
  the description, the keywords, and every language of the recipe. `enm`, which a template lists
  beside `en`, takes the chosen language too, and a list keeps that language once. A template that names no English
  stays as it is, and so does one that already names the chosen language, because it has no place
  for it twice.
- The form posts the chosen template in `_template` and `_template_language`. The endpoint answers
  its settings in words, from `TrackRecipeSummary`, and the result panel compiles it on the file the
  panel shows.
- Import Template posts to `/partials/ctx-dialog/edit-tracks/preset-templates`, which saves the
  template with its description under the next free name. Customize opens it as a preset that is not
  saved. There is no Add to Preset, because a file takes several track presets at once.

`ShippedTrackTemplatesTest` holds the files to these rules.

- The recipe is valid, the builder warns about nothing in it, and the form gives it back unchanged.
- Running a template twice changes nothing the second time.
- A template that orders subtitles sets a default one, and puts every forced subtitle, such as
  Signs or Songs, before every other subtitle whatever its language, with its Forced rule above its
  Language rule. Its description says that forced subtitles such as Signs come first. Default Track
  passes a forced subtitle by, so the default stays the first full subtitle of the template's
  language order, and a seeded sample holds each changed template to the default its earlier form
  gave.
- A template that orders tracks sorts commentary last, and audio description after the main audio, so
  neither is the default of a file that has another track.
- A template that removes tracks never leaves commentary alone.
- A template that names every forced subtitle alike never removes extra tracks, because the second
  run would remove one of two it named alike.
- The name and the description say English where the recipe does, with no article before it, and no
  name holds a parenthesis.
- A template that keeps or orders English lists `enm` beside `en`, and the form written for another
  language keeps that language alone.

A person who imported a template holds a copy of it, and the copy follows the template while nobody
changes it, as [Copies of track templates and starter rules](#copies-of-track-templates-and-starter-rules)
describes, so a fix of a track template is a change of its file and nothing else.

| Category | Templates | Remove tracks |
|---|---|---|
| Anime | Anime Dual Audio, Anime English Dub, Anime: Japanese & English Only | The last |
| Audio | Best Audio First, Compatible Audio First, Remove Commentary, Stereo First | Remove Commentary |
| Language | English First, Fill Missing Languages, Original & English Only, Original Language First | Original & English Only |
| Names | Clean Track Names, Clear Video Titles | None |
| Subtitles | English Subtitles Only, Flags from Titles, SDH Subtitles First | English Subtitles Only |

## Shipped template rules

`ShippedPresetTemplatesTest` holds every shipped column, filter, and style file to these rules.

- `category`, `description`, and at least one keyword are present.
- The name is in title case and names a service or the media manager role, never an adapter.
- Column keys resolve against the column catalog and widths are stored widths.
- Every column of a video value, a `video.` or `calc_video.` key, carries `"shows_for": "video"`, and
  every column of a music value, a `music.` key, carries `"shows_for": "music"`, as
  `ColumnShowsFor::forShippedColumn()` names them, so a view whose libraries cannot hold that kind of
  file leaves the column out. `ColumnShowsForTest` holds every shipped column file and the built-in
  Default to it.
- Filter and style rules resolve against the filter catalog, and filter rules that share a
  track say `same`.
- Every Field Comparisons rule compiles. Such a rule compares two catalog fields through
  `compare_to` with an empty `values` list, and a percentage comparison adds `percent` as a
  positive decimal string.
- A filled pill takes a palette color as `fillColor`, an empty `textColor` and `iconColor`, which
  is Automatic, and an explicit `fillSoft`. `tools/css-tone-contrast.mjs` measures the Automatic
  text of every palette fill, so such a pill reads in both themes.
- A pill is Soft. Solid is for one that marks a problem, and for 4K Highlight.
- A color template colors the value and adds no icon. A palette `textColor` is drawn as the color's
  `-text` token, as [Style palette](STYLE_GUIDELINES.md#style-palette) describes.
- Rating Stars stars every `rating_*` field the catalog offers, over the field's known range and
  in the `accent2-icon` token the media panel's rating star uses, so a new rating column fails the
  test until the template covers it.
- Genre Mood Dots gives every `genres` field the same six moods, names each genre in one
  mood only, and leaves Drama and the format genres plain.
- A number with a fill behind it, the Behind Number form, takes the `contrast` color as its
  `textColor`, which is black in the light theme and white in the dark one, because the number
  sits partly on the filled bar and partly on the empty track, and the row's own dark gray reads
  more weakly on the bar. A number with a thin bar under it, the Under Number form, keeps the
  row's own text color, because it sits on the row as the numbers beside it do.

`tests/js/tabularr-default-colors.test.js` measures every color of Tabularr Default on a row at
rest in every theme, from the theme stylesheets: a colored text at 4.5 to 1, a mark's icon at 3 to
1, and each bar in every form a person can give it, with its number at 4.5 to 1 on whatever it
sits on and its bar standing out from what lies beside it at least as clearly as the Behind
Number form's fill stands out from its track.
`tests/js/style-template-colors.test.js` measures every template the same way for what it draws as
a mark: each icon, each lit segment of a meter, and the stars, at 3 to 1 on a row in every theme. A
palette color such as `style-amber`, `style-orange`, `style-teal`, or `style-cyan` is too pale for an
icon on the light theme's white row, so a template's amber or orange mark takes `warning-icon`, a
cyan one `info`, and a teal one `accent`, which keep their hue and read in both themes. A meter
that runs from red to green passes through `warning-icon`. Genre Mood Dots, whose dots differ only
in color, gives its light mood the gold of `accent2-icon` so that it stays apart from the amber of
action.

`TemplateFamilyCoverageTest` holds each style template that covers a kind of field to every
catalog field of that kind, so a new source's field fails the test until the template covers
it.

| Template | Covers every |
|---|---|
| Genre Mood Dots | `genres` field |
| Rating Stars and Rating Scale | `rating_*` field |
| Certification Colors | `certification` and `content_rating` field |
| Series Status Colors | `status` field |
| Frame Rate Colors | `frame_rate` and `frame_rate_mode` field of General and Video, and their `_original` forms |
| Recently Added | `*added_at` date and the file's `created_at` |
| Missing IDs | `*_id` field of the title |
| Monitor Status | `monitored` field |
| Completion Colors and Completion Meter | `completion_percent` field |
| Match Score Meter | `match_score` field |
| NFO Status Pills | The `state` field of NFO files |
| Size Deviation | `file_size_deviation_pct` field |
| File Type Icons | `file_extension` field |
| Country Flags | `countries` and `origin_countries` field |
| Tag Pills | Media manager tags, and media server labels and collections |
| Track Flag Dots and Track Flag Marks | Default and forced flag of audio and subtitle tracks |
| Yes and No Marks and Yes and No Dots | Other yes or no field, with a mark for each answer: green for the good answer and red for the problem, or blue for yes and gray for no where neither answer is good or bad |

Track Flag Marks, and Audio and Subtitles and Tabularr Default, which carry it, mark both answers
of the Default and Forced flags of audio and subtitle tracks: yes with a check and no with a gray X,
in `text-muted`, because most tracks are neither, and a loud mark on the usual answer draws the
eye away from the checks. `TrackFlagMarksTemplateTest` holds the three templates to it.

The filters of the Files category, Video Files, Audio Files, Subtitle Files, Image Files, and Text
Files, each hold one rule: the file's extension is one of an extension group, such as `@video`. The
filter reads the group's extensions from the person's own Extension Groups on the Scanning settings
page when it runs, as [FILTERS.md](FILTERS.md#extension-fields) describes, so the filter follows a
change to the groups.

Yes and No Marks and Yes and No Dots color the good answer green and the problem red, so a
problem flag such as Quality Cutoff Not Met shows yes in red. Language Flags keeps its own
test, `LanguageFlagsTemplateTest`, which fails when a source's language or country column is
missing from it.

`ShippedTemplateMatchTest` runs templates whose rules are easy to get wrong against the real
schema, and asserts the files and tracks they match.

Original Language Audio is one style. A title's original language is a name and a track's
normalized language is a code, and no comparison reads one against the other, so its Only When
pairs each language's name with its code on track Same, joined with OR. The test fails when a
language of `LanguageUtils` has no pair. A Cantonese title takes a Chinese track, because the
normalized code of both is `ZH`, and a Norwegian title takes a Bokmål or Nynorsk track too.

A style value on a size, bitrate, duration, or date field takes the units a filter value does.
`StyleEvaluator` parses `40GB`, `2Mbps`, `1h30m`, and `7 days ago` through `FilterValueParser`
when it indexes the style, and compares a date column's stored text as its timestamp.

A decoration color is a palette token such as `style-red`, one of the theme tokens
`StoredColor::THEME_TOKENS` lists, a HEX value, or a CSS color name.

`iconOnly` on a style shows the icon in place of the value, for status flags whose icon
carries the meaning. It applies only when the style has an icon.

## Style configuration

A style preset's config holds `version`, which is `UiPreset::STYLE_VERSION`, and `styles`.
`StylePresetCheck` is the one check every save and import passes, under [Preset checks](#preset-checks).

| Key of a style | Holds |
|---|---|
| `columns` | The columns it decorates, each a `source` and a `field`. Every one takes the operator |
| `track` | A position or `last`, for the columns on a track source |
| `operator`, `values` | The condition a cell meets |
| `when` | The Only When rules, in the filter preset's rule shape. An empty list is always |
| `decoration` | The icon, the colors, `iconOnly`, `fillSoft`, and `display`, under [Number display](#number-display) |

A fill is Soft with `fillSoft` and Solid without it, and a style with no fill keeps none. An empty
`textColor` or `iconColor` on a fill is Automatic: the theme's text on a Soft fill, and white or
black on a Solid one. See
[STYLE_GUIDELINES.md "Style palette"](STYLE_GUIDELINES.md#style-palette).

An icon spec that starts with `auto:` is an automatic icon, one case of
`App\Web\Services\AutomaticIcon`. `StyleEvaluator` draws the icon the case answers for the value,
and a value it answers null for does not match the style. `LanguageFlags` holds the flag of each
language of `LanguageUtils`, and the regional and extra languages that draw their own.

The table loads no column that only an Only When rule reads. `StyleWhenMatcher` asks the database
for the matching files of each page, one query per set of conditions that a style on a visible column carries.
When a Same rule names the cell's own source, the query answers the matching tracks instead.
`StyleWhenQueryBuilder` reads only the rows the page reaches, and groups a calculated field's
rollup once for the page. In a 717k-file library with 88,000 provider titles every catalog field
answers in 8 ms or less on a 200-row page of one 1,400-file show, and in 75 ms or less on a page
of 215 titles.

A style file exported before a style listed its columns names none, so Import refuses it. A settings
bundle of that age is converted, as schema step 198 converts the stored presets.

## Preset files

*Export* writes one JSON file for a preset, which `PresetFile` makes and `PresetFileReader` reads.

| Key | Holds |
|---|---|
| `version` | The version of the kind's shape, 1 in the first release |
| `made_with` | The release that wrote it, such as `0.1.0-beta`, without the build number |
| `preset_type` | `column`, `filter`, or `style` |
| `name`, `config` | The preset |
| `description`, `category`, `words` | What the preset came with, for a preset that has a source |
| `source` | Who made it and the link to its page, for a preset that has a [source](#a-presets-source) |

Copy All writes a collection as one file, `{"version": 1, "collection": {"id", "name", "author", "description", "number"},
"presets": [...]}`, whose `presets` are preset files.

- A development build has no version and writes `dev` as `made_with`. A copied checkout counts as one,
  whatever its build number, because its code can be ahead of the release it is named for.
- `made_with` is shown and decides nothing. A file without it is taken, and text that is no version is
  not shown. A refusal of a file that names a later version than the running build starts by saying so,
  and the comparison reads the build number as `AppVersion::compare()` does.
- `PresetFileReader::read()` is the one way in, for the builder's Import and for the preset website, so
  both say the same words. It answers an `ImportedPreset`: the kind, the name, the config a save
  accepts, a note for each part left out, the maker, and the source.
- A text past 2 MB, `ImportLimit::MOST_BYTES`, is refused by its size before it is decoded, by the reader,
  by the collection check, and by the tracks builder's Import, which measures the request body before it
  reads a field. Every builder's Import carries the limit on its file picker as `data-most-bytes`, and
  `app/import-limit` refuses a picked file past it before reading a byte and a pasted text past it before
  anything is sent. The tag sets' Import from File shares the limit and the module.
- An unknown key of the file itself is left alone, because only `config` is the preset.
- A rule on Library holds the library's name in `values` with `by` as `name`, and nothing else of the
  library. An import matches the name, and refuses a filter or leaves out a style that names a library
  that is not here, one whose name two here have, or a row ID. The preset website keeps the names,
  because it has no libraries. [SETTINGS.md "What a file names"](SETTINGS.md#what-a-file-names) has the
  rule.
- A style export is the file the server writes of the builder's styles, so it names the libraries of a
  draft too.

### A change of shape

A change of how a kind's config is written is one class that implements `PresetShapeChange`, once a
release has carried the shape. No kind has one yet.

1. The class goes into `src/Core/Database/Migration/PresetShapes/`. It reads nothing but the config it is
   given, which can be a stranger's, and gives a config already in the new shape back as it is.
2. `PresetShapes::registered()` lists it. Its version is one above the kind's last.
3. A migration step calls `PresetShapeMigration::apply()` with it, which rewrites the saved presets. A
   rule stored elsewhere, such as in a tag workspace, is the step's own to convert.
4. The shipped templates, the checks, and the browser's modules take the new shape in the same change.

Import, a settings bundle, and the preset website convert an older file through the list. A file of a
later version of its shape is refused. `ReleasedSchemasTest` holds a shipped class to its hash and never
lets it go, because a file can be of any age. `PresetShapesTest` holds each class to its folder, its
place in the list, and its step.

A new key that an older version can do without needs none of this. An older version names it and leaves
it out of a column or a style preset, and refuses a filter with it.

## Preset checks

A preset is checked when it is saved, when it is imported, and when it is drawn, so a file from a
stranger draws only colors, icons, and shapes the app knows.

| Where | What happens to a part the app does not know |
|---|---|
| A save, by the builder or a template | The save is refused, and the message names the part |
| *Import* in a builder | `POST /ui/media/presets/check` answers the preset without the part, and the builder says what it left out and what made the file. No part of the file is shown before the answer |
| A settings bundle | The preset is saved without the part, and the import report says so. A preset that cannot be used is left out and named. Each preset row carries the `version` of its shape |
| A stored preset in the builder | `UiPreset` gives the builder the preset without the part, with `notes` the builder shows |
| A stored preset in the table | The part is not drawn |

- A filter is whole or refused. `FilterRuleCheck` refuses a rule on a field or an operator the app
  does not have, a rule with no value, and a value its field cannot read, because the filter without it
  matches more files. A row of the builder that nobody filled in is left out, and an OR on it still ends
  its group. [FILTERS.md "At a save"](FILTERS.md#at-a-save) says what can be read.
- A style with no value is refused, and an import leaves it out. A column that cannot read a style's value
  is refused, and an import goes on without the column. The builder shows both as they are stored, so the
  value can be fixed.
- An import also names each part that has no meaning in this version, through `UnknownPresetParts`. A
  filter with one in it or in a rule is refused, a style with one in Only When is left out, and the rest
  go on without theirs. A part that holds nothing is not named. A save leaves such a part out.
- An import names a column's format or width that the column does not take, which becomes Auto, and an
  Also Show choice the app does not have, which becomes Only Matching Files.
- `FilterRuleCheck` checks a style's Only When too, with its comparisons. A style whose Only When
  cannot be applied is left out of an import whole, because without it the style marks more.
- `StoredColor` owns what a color is, and `StyleIcon` what an icon is. The browser's
  `colorCssValue()`, `textCssValue()`, and `isDrawableIcon()` read the same fixtures as their tests.
- A rule or style whose values, track, connector, or Only When cannot be read is refused, because
  without it the rule matches more files.
- A `utf:` icon is one visible character. `VisibleText` also takes the characters that do not show
  or that reverse the order out of a preset's name and a column's name.
- A preset that had columns, rules, or styles and has none left fails.

`PresetLimits` holds the limits. A stored preset above one keeps working, and cannot be saved again
above it. `ShippedTemplatesPassPresetChecksTest` saves and imports every template.

| Limit | Most | Largest shipped |
|---|---|---|
| A preset's config | 512 KB | 25 KB |
| Columns of a column preset | 1,000 | 16 |
| Rules of a filter | 60 | 4 |
| Styles of a preset | 500 | 72 |
| Columns of a style | 200 | 22 |
| Rules of an Only When | 300 | 202 |
| Values of a rule or a style | 200 | 13 |
| Values of a filter or an Only When | 12,000 | 404 |
| Characters of a value | 500 | 19 |
| Characters of From or To | 40 | 6 |
| Characters of a preset's name, and of a column's | 100, 80 | 33, 25 |

## Number display

A style can draw a number as a bar, stars, or a meter, and color it on a scale. `display` in its
decoration says how, and a style that shows the plain value stores none. A style saved before the
key existed is such a style.

| Key of `display` | Holds |
|---|---|
| `as` | `value`, `bar`, `stars`, or `meter` |
| `form` | For a bar, where it sits: `beside` (Before Number), `behind` (Behind Number), `tint` (Tint Behind Number), `under` (Under Number), `under-wide` (Wide Under Number), or `above` (Above Number). `App\MediaTable\Presets\BarForm` holds the list, and any other value reads as `beside` |
| `number` | Whether the number shows with the shape |
| `from`, `to` | The two ends as typed, with their units. Either may be the larger. A blank one is the column's known end |
| `color` | The one color of a shape |
| `scale` | Two or three colors from From to To, in place of `color` |
| `on` | `text` or `pill`, for a scale on the plain value |

- `NumberColumns` names the columns that hold a quantity, their unit, and the known range of the
  ratings, a provider's season and episode `rating_tmdb` among them, the completion percentages, and the
  match scores. The condition catalog carries them to
  the builder as a field's `number`.
- `StyleScale` reads the ends in each column's unit through `FilterValueParser` and answers a
  level of whole percents and a color. A value that is no number draws nothing, so the style does
  not match and the next one is tried. A column whose ends are missing, unreadable, or equal keeps
  the style's other looks, and does not match when it has none.
- `StyleShapeHtml` writes one element that holds the number as its text, so a copy, a CSV, sorting,
  and a screen reader read it whether or not it shows. style-shapes.css draws the element, and
  `app/grid-shapes` draws it on the grid's canvas from that stylesheet.
- `GET /ui/media/style-range` answers the builder's Suggest. `StyleRangeQueryBuilder` reads the
  range of the middle 90% of the values in the table's library scope in one query, about 0.02 to 1 s a
  column for most columns on a 138,000-file library. Nothing on the table's path reads it.

Five columns of shapes cost 3 ms more than five columns of text colors on a 200-row page, over a
page that takes about 500 ms on that library.

## Packs

A pack is a style template whose `category` is `Packs`. It holds the styles of several templates in
one preset, and `PackTemplatesTest` holds it to them, so a change to one of them is copied into
every pack that carries it, Tabularr Default included.

| Pack | Templates |
|---|---|
| Essentials | Rating Stars, File Size Bars, Language Flags, Completion Meter |
| Video Quality | Bitrate Bars, Height Colors, Video Codec Colors, HDR Colors, Release Source Colors, Custom Format Score Scale, Size Deviation |
| Audio and Subtitles | Language Flags, Audio Codec Colors, Channel Colors, Subtitle Format Colors, Track Flag Marks |
| Collection Health | Completion Meter, Series Status Colors, Monitor Colors, Problem Marks, Missing IDs, Duplicate Marks |
| Tabularr Default | Every template of the other packs once, then Certification Colors, Tag Pills, Match Score Meter, NFO Status Pills |

Tabularr Default holds one look for each column, and the test fails when two of its templates mark
the same one. Its description starts with "Tabularr's default styles: ".

A template whose range differs by kind, such as File Size Bars, has a style for each kind of title
that applies only when `title.kind` is `movie`, `series`, or `album`. Missing IDs marks each ID on
the kinds it names alone.

File Size Bars and Bitrate Bars, and the packs made of them, draw a thin bar under the number,
because a bar before it leaves too little room for the number at the width their columns usually
have, and the number then keeps the row's own text color on the row. Title Size Bars draws its bar
behind the number, which is written in the `contrast` color, so it reads as strongly on the bar as
text can in either theme.

## On the preset website

presets.tabularr.com shows every shipped column, filter, and style template, and every tag set, with a preview the app's own classes draw, from the
files here. A template's kind and file name give its address, so a renamed file is a new address.
`PreviewLibraryCoverageTest` holds the preview's invented library to each template, and a new template
that marks or matches nothing of it needs a file in `presets/library.php`. A tag set's preview names the
invented titles each of its rules tags, and the test holds every rule of a set that comes with the app to
tag a title and leave one.
[presets/README.md](../presets/README.md) describes the website.

The website's `/api/2/index.json` is the list the preset browser reads: every preset people made with its file, its dates, the
note of its version, its ratings, saves, and downloads, in parts an app fetches together. It never holds Tabularr's own,
which the app has. The website's README, "The API for the app", gives the shape.

## Starter presets

A new install starts with eleven templates saved as ordinary presets, which
`StarterPresetSeeder::STARTER_TEMPLATES` and `STARTER_TRACK_TEMPLATES` list.

| Type | Templates |
|---|---|
| Column | Movie Browser, TV Episode Browser, Media Tracks |
| Filter | Video Files, Audio Files, Subtitle Files |
| Style | Tabularr Default |
| Tracks | Anime Dual Audio, English First, Flags from Titles, Original Language First |

- The fresh-database build in `SchemaMigrator` writes `media_table.starter_presets_pending`
  as `1`. An upgrade walks the migration steps and never writes it, so an existing install
  gets no starter presets.
- The first web boot reads the marker and clears it with a compare-and-set. Only the worker
  that clears it saves the presets, so several workers booting together save them once.
- Each preset goes in through `UiPresetRepository::importUserPresets()`, the save a settings
  bundle import uses, so it is validated as an imported preset is. A track template becomes an Edit
  Tracks preset as Import Template makes one, and no starter removes a track.
- Tabularr Default is turned on, as the styles the table was last used with, so a new install's
  table shows shapes, flags, and colors before anyone opens *Styles*.
- A column, filter, or style starter keeps its template's description, and its source is the
  template's, of origin Included, as Import Template gives it, with the record every copy of a
  template keeps, so it follows its template as [Copies follow their template](#copies-follow-their-template)
  describes.
- A starter preset is the user's own. Deleting it leaves it deleted, because the marker is
  spent, and Templates adds it again.
- A tracks starter is an Edit Tracks preset, which Templates' import saves with its record, so it
  follows its template as [Copies of track templates and starter rules](#copies-of-track-templates-and-starter-rules)
  describes.

## Copies follow their template

A copy of a column, filter, or style template that nobody changed takes the template's present form
when a newer Tabularr ships a different one, so a fix of a template is a change of its file and
nothing else, as CODING_STANDARDS "Template fixes are file changes" holds.

- Every copy keeps a `TemplateRecord` under `template` in its `source_json`: the template's ID, the
  fingerprint of the template's config, description, and name when the copy was saved, the
  fingerprint of the copy's config, description, and name as it was saved, and the template's name
  then. A starter preset gets it from `StarterPresetSeeder`, a copy that Import Template, Import
  Selected, or a save of Customize makes gets it from `TemplateCopyFollow::noteCopy()` after the
  save, and a copy an earlier version saved gets it from schema step 349.
- A copy saved with a change, such as a Customize draft a person edited before the first save, keeps
  no record, because it is the person's own from the start, and a copy made with *Duplicate* holds
  none either.
- Only `PresetSource::stored()` reads the record, and only for origin Included, so a preset file and
  a settings file never carry it, and a file that names one gives none.
- `TemplateCopyFollow::follow()` runs on every web boot after the starter seeder. A copy whose
  template has a new fingerprint, whose source says nobody changed it, and whose stored config,
  description, and name still have the fingerprint it was saved with takes the template's present
  config and description through the save an import takes, and both fingerprints are recorded again.
  A copy a person changed in any way, its name included, stays as it is, and so does one whose
  template this version no longer ships. Whether a copy is hidden never changes.
- A copy takes the template's new name only while it has the name the template had when it was saved
  and no other preset of its kind has the new one. A copy saved under another name, such as Movie
  Browser 2 beside a Movie Browser, keeps its name and follows the rest. A copy that kept its name
  because the new one was taken keeps the template's earlier name in its record, so it takes the new
  name at the template's next change once that name is free.
- A template's file name is its ID. A template under a new file name is a new template, and the copies
  of the old one follow nothing.

### Copies saved before schema 349

Schema step 349 gives a record to each saved copy that holds a form its template had: a name the
template had, a description it shipped with, a config an install can hold of it after every earlier
step, and a source, when it has one, that says it came from that template and nobody changed it. The
step lists those forms by template. They come from the git history of `web/assets/templates`, each
shipped form put through every later step that rewrites saved presets. A starter's record from before
schema 349 is kept, in the new form, while the starter still holds what it was saved with and a name
its template had, and is dropped otherwise. A copy at no form listed stays a plain preset, because it
is one a person made or changed. The record's two fingerprints are those of the copy as it is, so a
copy at its template's present form stays as it is, and every other one takes the present form at the
next start.

### Copies of track templates and starter rules

A saved copy of a track template, an Edit Tracks preset, and of a starter Auto Tagging rule follows its
template the same way, with the same `TemplateRecord`, kept in the `template_json` column of
`task_presets` and of `tag_definitions`.

- `TrackPresetTemplates::import()`, which Templates and the starter presets of a new install save
  through, gives a copy its record through `TrackTemplateCopyFollow::noteCopy()`. The record names the
  language Templates wrote the copy for, empty for English, and the copy follows in that language, and
  it names the template's name as Templates wrote it for that language, so a second copy saved with a
  number keeps its name.
- Add in Starter Rules, and a save of a new rule from Start From in the rule dialog, give a rule its
  record through `StarterRuleCopyFollow::noteCopy()` when the rule is the starter's, with the starter's
  name or that name with the number a second copy takes, and the record names the starter's name. A rule
  saved with a change keeps none. The record names the starter by the `id` its file gives it, which stays
  when a later version renames the starter, so a copy follows its starter through a rename and takes the
  new name as it takes any change of the starter.
- `TrackTemplateCopyFollow::follow()` and `StarterRuleCopyFollow::follow()` run on every web boot after
  `TemplateCopyFollow`. A copy whose template has a new fingerprint and whose stored name, description,
  and options, or name and settings, still have the fingerprint it was saved with takes the template's
  present recipe and description, or the starter's present conditions, modes, file extensions, and
  description. It takes the template's new name, written for its language, or the starter's present
  name, only while it has the name in its record and no other Edit Tracks preset, or no other rule, has
  the new one, as a copy of a column template does. A rule keeps its On switch and its output tags, and one that is on
  reconciles again. One read lists the copies with their records, and only a copy whose template's
  fingerprint differs from its record's is read again and written in one write transaction, so a start
  at which no template changed writes nothing, a person's save in another worker comes wholly before or
  wholly after a follow, and a second worker that follows at the same start writes nothing. The column,
  filter, and style follow does the same.
- A save of a person's that changes a copy's name, description, or options, or a rule's name or
  settings, clears its record in the same statement, so a copy a person changed in any way, its name
  included, is theirs for good, even when they set it back by hand. Turning a rule on or off is no
  change of it. A copy whose template this version no longer ships stays as it is.
- A preset file, a rules file, and a settings file never carry the record, so an imported copy follows
  nothing.

Schema step 352 gives a record to each copy an earlier version saved that holds a form its template had,
which the step lists by template as that version's code wrote them, and drops the settings
`track_presets.template_copies_version` and `title_tags.starter_copies_version`, through which the
earlier versions upgraded their copies once for each change of a template. A track copy holds a form
when its recipe, with custom rule IDs left out, its description, and its name equal the form's, in
English or written for the language that the copy's recipe names, as Templates writes it, with the name
the template had or that name with the number a second copy takes. A rule holds a form when its modes,
file extensions, and conditions equal the form's, its description is the form's or none, and its name
is a name the starter had, with or without the number. An earlier form counts only when the install had
not yet upgraded its copies past it, by the setting the step drops, because a copy that holds a form
the install had upgraded is one a person set back by hand. A renamed copy is a person's own, as it is
after this version. A copy at the form this version ships records the fingerprint of the template, so it
stays as it is, and a copy at an earlier form records its own, so the next start gives it the present
form. The record names the name the copy has without its number, which for a rule can be a name the
starter had before, so such a rule takes the starter's present name when it next follows.

Steps 313 to 334 brought the fixes of their versions to the copies of the templates they changed. Each
finds a copy by a name its template had and by the SHA-256 of each form an install saved, as
`V313TemplateCopiesTakeTheirFixes::canonical()` writes the config, and leaves a starter preset with a
record to the follow.

| Step | What an unchanged copy takes |
|---|---|
| 313 | The Resolution column in Movie Browser and TV Episode Browser, headers in title case and wide enough to show, TVDB in the headers of the two compare templates, and the rules and descriptions of Large Audio Tracks, Mono or Stereo Only on 4K, Low Bitrate 1080p, DTS-HD Audio, Lossless Audio, Sidecar Subtitles, and Plex Title Mismatch |
| 314 | The Jellyfin and Emby columns of Library Links, Metadata Compare, and Release Dates Compare, the Rotten Tomatoes and Container headers, the rules of Older Video Codecs and Released in the Last 5 Years, the neutral colors of Yes and No Marks and Yes and No Dots, and three new names |
| 315 | New headers over seasons and episodes and over track counts, the percent columns of Series Completion, the name Video with Only AAC Audio, 4K filters that ask for the resolution, and gray for no on Proper and Repack |
| 318 | The audio and subtitle Format of Media Tracks, Video Tracks, Audio Tracks, and Subtitle Tracks, in place of the codec ID, and descriptions that name formats |
| 321 | Rating columns that say they are ratings in People and Ratings, Plex Details, Jellyfin Details, and Emby Details |
| 332 | Short headers in narrower columns in 23 templates, such as `S & E` and `A:Tracks`, under a name the template had before too |
| 333 | Auto widths in 31 templates, except the columns that keep a fixed width, and three shorter headers |
| 334 | Commercial Name at 260 pixels in Audio Review and TMDB Spoken Languages at 200 in Languages Overview |

These steps stay, because each rewrites a copy whose config is a form it knows even when a person
changed its description or its source says it was changed, which the follow leaves as it is, and a
database of every released version updates to the same presets as before. Their tests compare a copy
with the template as schema 347 shipped it, which `tests/Fixtures/TemplateCopies/templates-at-v347.json`
keeps, so a later fix of a template changes none of them. Steps 251, 256, 260, 263, 265, 275, and 277,
which rewrite copies of Tabularr Default and of the column templates, stay too, because 0.1.0-beta
shipped them and still updates a database from `SchemaMigrator::MIN_SUPPORTED_VERSION`, and
`ReleasedSchemasTest` keeps every step a public version shipped until that floor passes it.

## Starter rules

A starter rule is a rule of Starter Rules, the tag set that comes with the app,
`web/assets/templates/tag_set/starter-rules.json`. The file is a tag set's, with a template's
`category`, `description`, and `keywords` beside it, and each rule has an `id` before its name,
such as `remux-by-file-name`, which a set's file does not have.
[TITLE_TAG_SYNC.md "Tag sets"](TITLE_TAG_SYNC.md#tag-sets) holds the set's shape. `IncludedTagSets`
takes the rule IDs off and reads the rest as a stranger's set, and a set the reader refuses is left
out and logged. The file of the set that Export and the preset website give carries no rule ID, so
every version of Tabularr reads it. `StarterRuleRepository` lists its twelve rules, each named by its
ID and listed under the group of its first tag. A starter's ID never changes, because a saved copy's
record names it: a later version that renames a starter keeps its ID, so the copies follow it, and a
new starter takes an ID no starter had. `IncludedTagSetsTest` fails when a starter has no ID or two
share one. Each starter names the files
it looks at by the groups its conditions are about: `@video, @disc` for a starter on a video's
tracks, because a disc image holds the same tracks, `@video, @audio, @disc` for Atmos, which a
music file can carry too, `@video` alone for Remux by File Name and Wrong Media Server Match, because a disc
image is no remux and a media server does not match one to an episode, and none for Anime by
Folder and Missing Episodes, which ask about a title's folder and its seasons.

The whole set imports from the Tag Sets view as any set does, with its four groups and its Media
Panel choices. A starter added alone brings its rule and its tag, and no group.

`StarterRuleInstaller` adds one. Its tag is the tag here with the starter's label, compared
without case and brought back when it is archived, or a new one with the starter's color and
icon. Archived tags are searched too, because `tags.label_normalized` is unique across them. Starter Rules on the Auto Tagging
pane saves the rule off and opens its preview dialog, and Start From in the New Auto Tagging Rule dialog fills the
dialog, off, and runs Preview Matches. Start From changes no tag. `fields()` answers the tag here
with `tag_archived`, or the starter's label, color, and icon. The picker holds a missing tag as a
pending token of ID `-1` and an archived one by its own ID, and Save Rule makes or brings it back
through `tagForSave()`, which `TitleTagRuleService::save()` calls inside the rule's own write
transaction, so a save that is refused or fails changes no tag. Add in Starter Rules makes or
brings back its tag the same way. `holdsArchivedTag()` tells the save that the posted IDs hold the
starter's archived tag, so a rule saved without its starter brings no tag back. Start From belongs
to a new rule, so the save of an existing rule ignores a posted starter, and the dialog clears
Start From each time it opens. A rule made from a starter keeps the starter's description, as the
same rule imported with the whole set does. A rule name already taken gets a number. Nothing is
tagged until a person turns the rule on. Each rule is a copy in the database, which keeps a record of
its starter and follows it while nobody changes it, as
[Copies of track templates and starter rules](#copies-of-track-templates-and-starter-rules)
describes, so a fix of a starter is a change of the Starter Rules set's file and nothing else.

A rules file can come from an installation of an earlier version, whose copies had not yet taken a
starter's later form. A title tag configuration, alone or in a settings file, names as
`starter_copies_version` the version of the starters whose forms its install's copies held, and a file
without it counts as version 0. `TitleTagConfigurationTransfer` asks `TitleTagStarterCopies`, which
`StarterRuleCopyUpgrade` implements, for the present form of each rule it adds, and a rule that is
exactly an earlier form of a starter retired after the file's version, which `RetiredStarterRuleForms`
lists, arrives with the starter's present conditions, modes, file extensions, and description. A form
compares with its own file extensions: the forms before version 2 have none, which looked at every
file, and those of version 2 look at `@video`. A rule whose conditions or modes a person changed
arrives as the file holds it, and so does a person's own rule that reads the same as an earlier form
but has neither the starter's description nor its name. A starter that takes the place of another lists
the forms of the one it replaces under its own ID, as Wrong Media Server Match, which reads the
*Episode Match* of Plex, Jellyfin, and Emby, lists both forms of Wrong Plex Match, which read Plex's
alone and which version 4 retires. This version's copies follow their starter, so a file it writes
names version 4, `StarterRuleCopyUpgrade::VERSION`, and a later change of a starter adds nothing to the
list. `StarterRuleCopyUpgradeTest` holds each of the twelve starters as each version shipped them, which
`tests/Fixtures/StarterRules/shipped-forms.json` keeps from the Starter Rules set's history, and updates
an install at each version through step 352 and the follow.

`ShippedStarterRulesTest` runs each starter against an invented library of ten titles, among
them English subtitles tagged `en-US`, a forced-only English track, folders that only hold the
word Anime, an album with no video, a movie that is a disc image, and a cover image and a subtitle file MediaInfo has not read,
and checks the titles each starter tags, that none is left undecided, and that each starter's tag
saves. The No English Subtitles starter's conditions are the No English Subtitles filter
template's rules, which the test holds, and it runs both English filter templates over the same
library, so each reads a subtitle track as the starter does. `IncludedTagSetsTest` holds every
set that comes with the app to the reader, and the Starter Rules set to its twelve rules in four
groups.

## No style preset

No style preset is built in, so an install can have none. The toolbar then reads None, and its menu
lists All Styles and None.

Up to schema 206 an install held an empty, locked style preset named Default. Schema step 207 deletes
it and takes its ID out of `ui.default_style_presets`, the styles the table was last used with, and
the tag workspaces, so a choice that named it keeps its other styles. A locked preset that holds
styles stays under its ID as a hidden preset, because All Styles left it out. Its name gets a number
when another style preset has it.

A settings bundle can still name the deleted preset as the styles last used, and lands on no styles.
A style ID that no preset has, in a link, an open tab, or a saved choice, is left out when the table
or the settings page reads it.
