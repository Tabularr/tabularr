---
title: Styles
description: A style marks a value in the Media Table with an icon and colors when it matches a rule, so a lossless track or a missing subtitle stands out as you scroll. Turn on any number of style presets at once.
order: 4
where:
  - Media Table, Styles
  - Settings → Media Table
covers:
  - src/Web/Views/partials/style-preset-select.php
  - src/Web/Views/partials/media-table/style-builder-modal.php
  - src/Web/Services/StyleEvaluator.php
  - src/Web/Repositories/FolderValueRepository.php
  - src/Web/Services/StyleConditionEvaluator.php
  - src/Web/Models/StyleDecoration.php
  - src/Web/Presenters/MediaRowPresenter.php
  - src/Web/Services/AutomaticIcon.php
  - src/Web/Services/StyleScale.php
  - src/Web/Services/StyleRangeSuggestion.php
  - src/MediaTable/Fields/NumberColumns.php
  - src/MediaTable/Presets/StyleDisplay.php
  - src/Core/Utils/LanguageFlags.php
  - web/assets/js/app/style-builder.js
  - web/assets/js/app/preset-merge.js
  - web/assets/js/app/preset-merge-rules.js
  - web/assets/js/app/template-add.js
  - docs/PRESET_MERGE.md
  - web/assets/js/app/column-picker.js
  - web/assets/js/app/style-when.js
  - web/assets/js/app/style-display.js
  - web/assets/js/app/style-display-picker.js
  - web/assets/js/app/automatic-icons.js
  - web/assets/js/app/icon-picker.js
  - web/assets/js/app/color-picker.js
  - page:Settings.MediaTable
  - setting:ui.default_style_presets
  - setting:ui.table_styled_dividers
help:
  - dialog:style-preset-builder#build-a-preset
---

## Turn styles on

*Styles* in the toolbar lists your style presets, and you can have as many on at once as you like. The menu stays open while you check them. *All Styles* turns on every preset in the menu, and *None* turns them all off.

A style changes how a value looks, not which files the table shows. The table opens with the styles you used last, and {setting:ui.default_style_presets} on {page:Settings.MediaTable} can name a fixed set instead.

## Build a preset

*Edit Style Presets* at the bottom of the *Styles* menu opens the *Style Preset Builder*. Each row of the builder is one style: a rule on the left, and the look it gives a matching value on the right.

| Field | Sets |
|---|---|
| *Columns* | The columns the style marks, from the same list as the [column sources](columns.md#sources-and-fields) |
| *Track* | *Any* track, one numbered track, or the *Last* one. Only video, audio, and subtitle columns have it |
| *Operator* and *Value* | The test a value must pass, using the [operators of a filter rule](../reference/filter-conditions.md#operators) |
| *When* | *Always*, or *Only When* other conditions match the file |
| *Style* | The icon and colors a matching value gets |

A style reads a value as a filter with the same rule reads it, so it marks the values the filter finds. `=` compares the text exactly, capital letters included, *contains* makes no difference between a capital and a small letter from A to Z alone, and empty text counts as no value. [Capital letters and spaces](filters.md#capital-letters-and-spaces) says more.

A value that is one of a fixed set, such as a *Status*, is listed by the name its column shows. A *Library* is picked by its name and a *Library Folder* by its path, as in a filter.

A video, audio, or subtitle *Format* has two names when Tabularr shows a common one, such as *MP3* for *MPEG Audio* or *SRT* for *UTF-8*. A style matches a track by either name, whichever {setting:ui.mediainfo_friendly_labels} shows, so a style on *MPEG Audio* marks the tracks that read *MP3*, and a filter with the same rule finds the same files.

A size, a bitrate, a duration, or a date takes the same units as a filter value, so `40GB`, `2Mbps`, `1h30m`, and `7 days ago` all work, a year field takes `5 years ago` as [a filter does](filters.md#dates), and a relative date is counted from each page load. A date with no time means [the whole day, month, or year](filters.md#dates), as in a filter. A style on *File Path*, *Folder Path*, or *Root Folder* reads the path as the server stores it, as a filter does, so it marks the same files even when {setting:ui.path_display} shows paths as your computer names them. A style can't be saved without a value, or with a value one of its columns can't read, such as `garbage` for a size, and the message names the style. If an earlier version saved such a style, it marks nothing in that column.

### Choose columns

*Columns* opens a list with every source on the left and the chosen source's columns on the right. Check as many columns as you like, from as many sources as you like, and the style marks all of them. *Selected* at the top of the list shows every column you checked, under the name of its source, and the number beside a source says how many of its columns are checked.

*Only*, which appears on a column when you point at it, sets the style to just that column and closes the list. You can also type to search every source's columns at once.

A style on several columns offers only the operators they all support. A column that has none in common with the checked ones is grayed out.

### Apply a style only when

*Always* under *When* opens the same conditions a [filter](filters.md) uses, joined with *AND* and *OR*, and the button then says *Only When* with the number of conditions. The style only marks a value when the conditions match that value's file. The columns the conditions use don't have to be in the table.

A condition on the value's own source starts on the track *Same*, meaning the track the value belongs to. For example, a style on Audio Language that applies only when Audio Default is Yes on track *Same* marks the language of the default track and leaves the others alone. On any other source, *Same* and *Any* both mean any track, unless two conditions on one source say *Same*, in which case they must match the same track. A condition on *No Track* asks about every track of the value's file, never only the value's own track, so *Only When* *Subtitle* *Language Normalized* `=` English on *No Track* marks a value in a file with no English subtitles. A style's own *Track* has no *Same* or *No Track*, because it marks one value at a time.

*Remove* deletes the conditions and sets the style back to *Always*.

### The look

The controls under *Style* each change one part, and the sample in the row shows the result.

| Control | Changes |
|---|---|
| *Choose icon* | The icon drawn before the value. Search for what the icon shows, such as *block* or *film*, or type an icon's name. The icons whose names hold the word come first, then the icons it describes, then the icons a word with the same meaning finds |
| The icon's color | The color of that icon. The button is disabled until you choose an icon, because the color has nothing to color without one |
| The pill's colors | A *Fill* behind the value, *Soft* or *Solid*, and a *Border* around it, each chosen separately |
| The text color | The color of the value itself |
| *Show As* | What a number is drawn as: the value, a bar, stars, or a meter |
| The icon only button | Shows the icon instead of the value. Hover over the icon to see the value |

### Colors

The color picker has two groups. A color under *Adapts to the Theme* is slightly different in the light and dark themes, so it is easy to read in both. In the light theme it is also darker as text than as an icon, a border, or a bar, because thin letters need more contrast, and a little darker again on a hovered or selected row and in a highlighted column. *White* and *Black* under *Same in Every Theme* never change, and neither does a color you type in the field, as a HEX value such as `#7c3aed` or a CSS name such as `navy`. If you type `contrast` in the field, the text is black in the light theme and white in the dark one, which is the strongest text either theme has and reads well on a bar.

The field and a color's tooltip name a theme color the way you read it, such as *amber (deeper)* for the amber that the icons and meters of the style templates use, which is deeper than the amber of the palette so it reads on every row. You can type that name or the color's own name, such as `warning-icon`, which is what a preset file stores.

A new pill starts *Soft*: a muted shade of its color behind the theme's normal text. *Solid* is the full color. A *Solid* color that adapts to the theme has white text in the light theme, and black text in the dark one for every color except black. Both accept any color you type, and a typed *Solid* color gets white or black text, whichever is easier to read on it.

With a fill on, the text and the icon offer *Automatic*, *White*, *Black*, and the color field. *Automatic* picks whichever color is readable on the fill, so leave it unless you want one color in both themes. Turning a fill on switches a text or icon color that adapts to the theme to *Automatic*.

### Show a number as a shape

*Show As* draws a number as a shape, so a long column of sizes, ratings, or percentages can be read at a glance. It works when every column of the style holds a number.

| Shape | Draws |
|---|---|
| *Value* | The number as it is |
| *Bar* | A bar that is longer for a higher number. Its *Bar Form* says where the bar sits, as the table under this one describes |
| *Stars* | Five gold stars filled to the number, to a tenth of a star and finer |
| *Meter* | Five segments, like a battery. Only a full value lights all five |

A bar's *Bar Form* is one of six, and the *Show As* popover says under the choice what the chosen one draws:

| Bar Form | Draws |
|---|---|
| *Before Number* | A bar in the style's color in front of the number |
| *Behind Number* | A soft fill of the style's color in a box behind the number |
| *Tint Behind Number* | A light tint in a box behind the number, with a line of the style's full color along the bottom of the box |
| *Under Number* | A thin bar in the style's full color under the number, which keeps the row's own text color. In a column narrower than the bar, the bar is as wide as the cell, so no part of it is cut off. A *File Size* column whose width is *Auto* is at least 120 pixels wide, and its bars are as long as the column less a small gap at its end. Another column whose width is *Auto*, such as *Overall Bit Rate*, fits its widest number while *Auto-Expand Columns* is on, and its bars are then as wide as that number |
| *Wide Under Number* | The same thin bar across the whole width of the cell, so a small value still shows a bar you can see |
| *Above Number* | A thin bar in the style's full color above the number, as wide as *Under Number* is |

![The Style Preset Builder on a preset of bars and meters](shot:style-bars "Bars behind the file sizes and meters for the ratings, each with a sample of its look at the end of its row.")

A shape needs to know where it is empty and where it is full. *From* is the empty end and *To* is the full one, and both take the same units as a filter, such as `20GB` or `1h30m`. A number beyond either end draws full or empty, and an empty cell draws nothing.

- A rating and a percentage have their own range, such as 0 to 10 or 0 to 100, so *From* and *To* fill themselves in. Leave an end blank to keep the column's own.
- *Suggest* fills them in for any other number. It looks at the library the table is showing, once, and takes the range that nine values in ten fall into, so one huge file doesn't flatten every other bar. On a very large library that takes a few seconds. The table never works out a range by itself.
- The shape isn't drawn while *From* or *To* is missing, or when the column can't read one of them, and the field says so. The style's icon and colors still show.
- *From* can be the larger number. A style from `100` to `0` fills up as the number falls, which suits a number that is better when it is low.

*Show the Number* shows the number beside the shape. A bar shows it, while stars and a meter show it in the hover text. Copying, exporting, sorting, and screen readers always get the number.

![Media Table rows with bars behind their sizes and meters for their ratings](shot:styled-bars "The same preset in the table, where the bars compare the sizes and the meters the ratings at a glance.")

### Color on a scale

*Scale* under *Color* runs from one color at *From* to another at *To*, with an optional third in the middle. A new scale starts with red, the deeper amber of the style templates' meters in the middle, and green. Click a color to change it. The button at the end adds or removes the middle color, and a middle color added again starts in that amber.

A scale colors a bar, stars, or a meter. With *Value*, *Colors The* chooses between the *Text* and a soft *Pill* around it.

### Automatic icons

*Automatic* in the icon list has icons that each value picks for itself, so one style covers every value.

| Icon | Draws |
|---|---|
| *Language Flag* | The flag of the language a value names, as a code (`EN`), a three-letter code (`eng`), a tag (`pt-BR`), or an English name (`English`) |
| *Country Flag* | The flag of the country a two-letter code names, such as `US` |
| *File Type* | The *Filename* column's icon for an extension, such as `mkv` |

A tag gets its language's flag, except `pt-BR`, which gets Brazil's, `es-419` Mexico's, and `nl-BE` Belgium's. A value with no flag, such as `und`, is left to the next style in the list. To give one value a different icon, put a style for it above the automatic one.

### Order and save

The *Description* field beside the preset's *Name* holds a sentence that says what the styles are for, which the *Styles* menu shows when you point at the preset, as in the [Column Preset Builder](columns.md#build-a-preset).

The checkbox at the start of a row turns a style off without removing it. The buttons at the end remove the style, duplicate it, or add one below, and the handle drags it somewhere else. *Save* keeps the changes and leaves the builder open, *Save & Close* keeps them and closes it, and the menu beside *Preset* has *New Preset*, *Duplicate Preset*, *Merge Presets*, *Hide Preset*, *Export*, *Import*, *Share*, and *Templates*. [Import a preset](columns.md#import-a-preset) says what is checked in a file from someone else.

A preset holds up to 500 styles.

## Merge presets

*Merge Presets* in the menu beside *Preset* combines several presets into one, so styles you always use together take up one line of the *Styles* menu. The preset in the builder starts checked. Check the others, name the new preset, and check the result on the right before you press *Merge Presets*.

A merged preset draws exactly what its parts drew together, in that order. Where two of them mark the same column, the first one decides how a value both match looks, so the order can change the result. The note above the result names each such pair, or says the order makes no difference. It also says when the merged preset changes places with a style preset you didn't merge, such as under *All Styles*, which tries the newest preset last. To reorder, drag a checked preset by its handle, or press Alt and an arrow key on the handle.

The originals stay as they are. *Hide the Originals*, on at first, [takes them off the *Styles* menu](#hide-a-preset), the message after the merge names each preset it hid, and *Show Preset* brings each one back. A table that shows any of the originals switches to the merged preset. A default set on {page:Settings.MediaTable} and a tag's workspace keep the presets they name.

Filters can't be merged, because there is no telling whether two of them should combine with *AND* or *OR*.

## Hide a preset

*Hide Preset* in the menu beside *Preset* takes the open preset off the *Styles* menu and out of *All Styles*, without deleting it. The builder's *Preset* list still has it, at the end under a *Hidden* heading, and *Show Preset* puts it back in both.

A hidden preset that you checked yourself stays on. The *Styles* menu lists it with a *Hidden* badge until you uncheck it, and checking every other style as well doesn't turn the choice into *All Styles*, which would turn the hidden one off. A default set on {page:Settings.MediaTable} and a tag's workspace that name it keep it on too. [Hide a preset](columns.md#hide-a-preset) covers copies, exports, and settings bundles, which work the same for columns, filters, and styles.

## Where a style shows

A style marks values in its own columns, so a column has to be in the [column preset](columns.md) for the style to show. A style on the audio language marks the cells of an audio language column and nothing else.

A style on a column of a media manager, a media server, or a metadata provider marks nothing while Tabularr has no connection to that service it can use, just as a [filter's rule on it](filters.md#a-service-with-no-connection) matches nothing, but the column still shows the values Tabularr stored. A notice above the table then names the service, such as "Not connected: Media Manager. The styles on its columns mark nothing." It names only the services of the columns the table shows.

A style on a media manager column reads each file's values from the file's own manager, as a filter does. While Radarr can be used and Sonarr is turned on but can't be, because its API key or its address is blank, Sonarr's files take no marks from the values Sonarr stored earlier, and Radarr's files keep theirs. The notice then names Sonarr, as in "Not connected: Sonarr. The styles on the media manager columns mark none of its files."

![Media Table rows with their language values styled as flags](shot:styled-cells "Styles at work. Each value that matches a style takes its icon and colors.")

An audio or subtitle column shows a value for each track, and a style checks each one separately. A style on *Any* track marks every value it matches. A style on track 2 marks only the second value in the cell.

A list column, such as genres, shows a value for each name. `=` and *contains* check each one separately, while `≠` and *does not contain* look at the whole list, so `≠` "Drama" marks nothing in a list that includes Drama. They do mark an empty cell, just as a [filter keeps it](filters.md#files-with-no-value).

A value Tabularr is working out again after an update, such as a video's bitrate or a track's *Language Normalized*, shows faded, with the tooltip "Tabularr is working this value out again, and it may change." A style that looks at that value doesn't mark it until Tabularr has worked it out, just as a [filter leaves it out](filters.md#a-value-tabularr-is-working-out-again). A style's icon and shape still show on it, but its text color gives way to the faded one, except on a filled pill, which keeps the text color of its fill so it stays readable.

When two styles match the same value, the first one decides how it looks. Within a preset the rows are tried from the top, so put a narrow style above a broad one.

In *Folder View* a folder's row shows what its files share, and a style marks those values as it marks a file's. A folder's total size or duration and its newest date are values of their own, so a style on *File Size* can mark a folder's total while its files stay plain. A style that looks at more than the value, such as one with *Only When* conditions or one on a date, marks a folder's value only when it would mark every file behind that value. When those files differ, the folder's value stays plain. The files behind a total are the folder's media files, so a subtitle, a picture, or an NFO beside them leaves the mark alone, though the total size still adds them up.

A value a style marks looks the same on a folder row as on a file row under every *Folder Row Style*, its colors, its icon, and its text included. Only the values no style marks take the folder row's look, so under *Dim* a folder row's codec in a style's color stays bright while its plain year is dimmed.

## Icon names

*Icon Prefix Reference* under the builder's rows lists the icon collections. The prefix before an icon's name picks the collection.

| Prefix | Collection | Example |
|---|---|---|
| `fa-` | Font Awesome Solid | `fa-star` |
| `md-` or `mdi-` | Material Design Icons | `md-home` |
| `si-` | Simple Icons | `si-github` |
| `so-` | Solar Icons | `so-sun` |
| `ti-` | Tabler Icons | `ti-cube` |
| `ph-` | Phosphor Icons | `ph-star` |
| `sh-` | Icons of self-hosted apps | `sh-lidarr` |
| `auto:` | Automatic icons | `auto:language-flag` |
| `utf:` | One character | `utf:★` |

Tabularr downloads an icon from the `md-`, `si-`, `so-`, `ti-`, `ph-`, or `sh-` collections the first time it draws one, from api.iconify.design or cdn.jsdelivr.net, and keeps a copy. The preset's author isn't told anything.

The icon's color comes from the color control, not from its name.

---

## Start from a template

*Templates* in the preset menu opens [the preset browser](columns.md#browse-presets) on the style presets that come with Tabularr, such as colors for each video codec, bars for file sizes, stars for ratings, and flags for languages and countries. Each card shows a preset's first styles as the table draws them. Open one to see every style, and *Preview* draws it on your own files. *Import Template* saves the open one as your own preset, and *Customize* opens it as a draft to change before you save it. With *Select Multiple* on, *Import Selected* saves every template you check. *Add to Preset* adds the template you choose, or every one you check, to the end of the preset in the builder, and nothing is saved until you save the preset. The preset's own styles come first, so they win when both match a value. *Online* in *Templates* shows [presets from the website](columns.md#presets-from-the-website).

A template in the Packs category styles several kinds of column in one preset. Essentials has rating stars, file size bars, language flags, and a completion meter. Video Quality, Audio and Subtitles, and Collection Health each do the same for one job, and Tabularr Default combines all four, with colors for certifications, pills for tags, and meters for match scores. None of them puts an icon before a file's extension, and the File Type Icons template adds one.

A new install starts with Tabularr Default saved as a preset and turned on. It is yours like any other preset: change it, or delete it and it stays deleted, and *Templates* can add it again. It follows its template until you change it, as [the column presets a new install starts with](columns.md#the-presets-a-new-install-starts-with) do. A table that uses a deleted preset loses that preset's styles, and the delete can't be undone. With no style preset on, *Styles* says *None*.

An install that was updated keeps its own presets, and can only get Tabularr Default from *Templates*.

To put an icon before a file's extension in Tabularr Default:

1. Open *Edit Style Presets* at the bottom of the *Styles* menu.
2. Choose *Templates* in the menu beside *Preset*.
3. Open File Type Icons and use *Add to Preset*.
4. Save the preset.

Tabularr Default draws the bars of the *File Size* and *Overall Bit Rate* columns as *Under Number*, a thin bar under the number, and the number keeps the row's own text color, as the numbers beside it do. Its marks for a forced track, a commentary track, an interlaced video, a variable frame rate, and a missing ID are a deeper orange, and its mark for a subtitle for the deaf and hard of hearing is blue, because the lighter amber, orange, and cyan are hard to see on the light theme's white rows. To draw a bar of your own under its number:

1. Open *Edit Style Presets*.
2. Click the *Show As* button in the row of the bar's style.
3. Choose *Under Number* under *Bar Form*.
