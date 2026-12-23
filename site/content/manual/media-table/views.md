---
title: Views
description: The Media Table shows the files of your libraries in one scrolling list. A view lays them out flat, by folder, as a tree, or as posters, one for each title, and the path bar decides where the table looks.
order: 1
where:
  - Media Table
  - Settings → Media Table
  - Settings → Libraries
covers:
  - src/Web/Views/pages/media-table.php
  - src/Web/Views/partials/media-table.php
  - src/Web/Presenters/MediaGridRows.php
  - src/Web/Views/partials/media-table/table-options-menu.php
  - src/Web/Views/partials/library-preset-select.php
  - src/Web/Views/partials/path-nav-tags.php
  - src/Web/Views/partials/task-results-list.php
  - src/MediaTable/Presets/MediaControlRegistry.php
  - web/assets/js/app/media-grid.js
  - web/assets/js/app/grid-tree.js
  - web/assets/js/app/grid-folders.js
  - web/assets/js/app/row-mutation.js
  - web/assets/js/app/row-status.js
  - web/assets/js/app/table-options.js
  - web/assets/js/app/posters-grid.js
  - web/assets/js/app/posters-view.js
  - web/assets/js/app/table-sort.js
  - web/assets/js/app/folder-sort.js
  - web/assets/js/app/folder-values.js
  - src/Web/Query/FolderColumnValues.php
  - src/Web/Query/TitleColumnValues.php
  - src/Web/Services/TitleCards.php
  - web/assets/js/app/table-layout.js
  - docs/VIRTUAL_SCROLL.md
  - docs/LIVE_ROW_UPDATES.md
  - docs/MEDIA_CONTROL_REGISTRY.md
  - page:Settings.MediaTable
  - web/assets/js/app/library-view.js
  - src/Web/Services/LibraryViews.php
  - setting:ui.default_view_mode
  - setting:ui.default_sort_field
  - setting:ui.default_sort_direction
  - setting:ui.default_library
  - setting:ui.multiple_library_selection
  - setting:ui.tree_double_click_navigate
  - setting:ui.tree_title_pre_expand_depth
  - setting:ui.tree_expand_all_rows
  - setting:ui.table_row_checkboxes
  - setting:ui.table_natural_sort
  - setting:ui.check_file
  - setting:ui.check_file_auto_scan
  - setting:ui.folder_row_style
  - setting:ui.folder_values
  - setting:ui.tree_guide_lines
  - setting:ui.posters_card_size
  - setting:path_nav.recent_paths_max
  - setting:path_nav.favorites_max
help:
  - page:MediaTable
---

## The four views

The view buttons beside *Run Task* switch between four layouts of the same files. A view only changes how the rows are laid out, not which files the table shows.

| View | Shows |
|---|---|
| *Flat View* | Every file in one list, in the order of the sorted column |
| *Folder View* | A row for each folder, with its files under it and, in its columns, the values they share. The folders are in name order until you click a header |
| *Tree View* | The folders from each library's root down. A folder loads its contents when you expand it, with its files in the order of the sorted column |
| *Posters View* | A card for each movie, series, and album, with its poster |

The table opens in the view you used last. {setting:ui.default_view_mode} on {page:Settings.MediaTable} sets a fixed view instead.

### A library's own view

A library can name the view the table switches to when you pick it, with *Default View* in its dialog on {page:Settings.Libraries}. A movie library holds one file in each folder, so *Folder View* only adds a row for each movie, and *Flat View* suits it. A TV library reads best in *Folder View*, with each season's episodes under their folder.

- When you pick one library that names a view, the table shows that view. The same happens when you open the {page:MediaTable} with that library already picked.
- When you pick several libraries and every one of them names the same view, the table shows that view too.
- Otherwise the table shows your own view, which is the view {setting:ui.default_view_mode} names, or the view you picked last when it is *Last Used*.

While a library's view shows, the view buttons have the colored edge the *Filters* button has while a filter narrows the table, and the chosen button's tooltip names the view and the library, such as "Flat View, set by the Movies library." You can still pick another view. It stays until you pick another library, and the edge goes away as soon as you pick it. A view a library shows, or one you pick while it shows, never becomes your own view, so going from TV Shows in *Folder View* to Movies in *Flat View* and back shows *Folder View* again, and picking *All Libraries* brings back your own view.

{setting:ui.folder_row_style} sets folder rows apart from the files in every view that has them:

- *Normal* draws a folder row as a file row.
- *Dim*, the default, draws its name and values in a quieter color that still reads.
- *Shaded* gives it a slightly different background.
- *Accent* draws its name and values in the accent color.

A value a [style](styles.md) marks keeps the style's look under each of them. File rows never change. A closed tree is all folders, so in *Tree View* the style marks every row until you open one. It is under *Display* in the table options, and on {page:Settings.MediaTable}.

![The Media Table in *Tree View*, with a library open on its title folders and one title open on its season's files](shot:table-tree "Tree View. A library opens on its title folders, and each loads its own when you expand it."){.narrow}

In *Tree View*, double-clicking a folder makes it the table's new root. With *Double Click Navigates into Folder* off, under *Display* in the table options, a double click expands or collapses the folder instead. *Title Folder Auto-Expand Depth* sets how many levels of a title folder open along with it, and 0 opens none.

*Expand All* in the table options opens every folder of the tree, and *Expand All* in a folder's right-click menu opens that folder and every folder inside it. The folders open from the top down until the rows reach {setting:ui.tree_expand_all_rows}, which is 5,000 rows unless you raise it to 10,000, 25,000, or 50,000 in the *Tree View* group of the table options or on {page:Settings.MediaTable}. A higher limit opens more folders and takes longer, because the rows arrive in parts of 5,000, one after another. While the parts arrive, a message shows how many rows are open, and Escape, the message's *Stop* button, or *Collapse All* stops the expansion and keeps the rows that arrived. At the limit, the expansion stops at the first folder that would pass it and says so. A folder that holds more than 5,000 files of its own never opens this way. *Folder View* lists every file with no such limit. *Collapse All* closes every folder.

In *Folder View*, the arrow at the start of a folder row hides or shows that folder's files. *Collapse All* in the *Folder View* group of the table options hides the files of every folder, so each folder shows as one row with its figures, such as how many files it holds and their size, and you can compare the folders at a glance. *Expand All* in the same group shows every file again. *Folder View* keeps your choice while the browser tab stays open, together with the folders you opened or closed one at a time since, so a sort, a filter, or another library shows the folders the same way.

A folder row shows its name across the row, so the folders stand apart from the files. {setting:ui.folder_values}, in the *Folder View* group of the table options and on {page:Settings.MediaTable}, is off by default, because the table looks neater without the values. Turn it on to have each folder row show what the files inside it share in the table's columns, with their total size and duration and their newest dates. While it is off, Tabularr doesn't ask for the values, and sorting the folders by a column still works, because Tabularr sorts them on its side.

{setting:ui.tree_guide_lines}, under *Display* in the table options, draws a thin line from each open folder down to its last row, so you can see which folder a row is in when the tree is open several levels deep.

### Posters View

In *Posters View* each card is one title with its poster, its year, and how many files it has. An album shows its cover as a square, with its artist. A title with no poster, or whose poster does not load, shows its initials.

A click shows the title in the media panel, and a double click opens it. Inside, you see its files as in *Folder View*, with your columns and styles, and the view button still shows *Posters View*. The path bar's *Back* arrow and your browser's back button both return you to the same place in the list.

Filters, searches, tags, and libraries work as in the other views. A title shows when one of its files matches, and its card says how many do, such as 2 of 10 files. In the results of a run that lists removed files, such as {task:f40cb90c}, a card and a *Folder View* row also say how many of their files were removed, and one whose files were all removed is struck through. A task you run on selected titles works on the same files it would in *Folder View*, so a filter leaves out the files it doesn't match.

*Poster Size* in the table options makes the cards small, medium, or large, as does {setting:ui.posters_card_size} on {page:Settings.MediaTable}.

A movie or series kept in two folders has a card for each, and its poster shows the part of the folder that differs, such as Movies 4K. A file that belongs to no title has no card. The footer counts these files, and clicking the count shows them in *Flat View*.

The corner of a card shows what a task is doing to the title's files, picking the state that matters most, such as failed over running. A run's total, such as 3 of 5, is at the bottom of the poster.

Posters load a few at a time when you stop scrolling, so on the first visit a large library fills in over a few minutes while Tabularr stays quick. The posters of the newest titles are often saved already, because {task:a858a242} saves them after a scan. Once the posters on screen have loaded, the page also loads the next screen's posters that Tabularr already keeps, so they appear at once when you scroll on. A poster the page has already shown appears at once when you scroll back to it, or when you choose another library, filter, or sort, without loading again. Next time, a poster you have seen comes from Tabularr's own cache. Tabularr asks the source every week whether a poster changed, and also the next time you look after getting a title's latest data. It shows the poster it has in the meantime, so a changed poster appears the time after.

### Names that show a question mark

On Linux, a name can contain bytes that aren't valid text, most often in files copied from an older computer. Tabularr shows � in place of each one, in the table and everywhere else it shows the file's name. Tasks, *Rename*, *Move to Trash*, and *Restore* work on the file as usual. Several files may look the same, and each task still works on the one you chose.

A folder with such a name opens in *Flat View*, *Folder View*, and *Tree View*, and its files can be selected. The actions that work on a whole folder, such as *Rename Folder* and *Run Task* on its row, aren't offered for it. Select its files instead, or rename the folder outside Tabularr. *Bulk Rename* and [Replace Special Characters in Filenames](/manual/rename-tasks/replace-special-characters-in-filenames) give the files plain names.

## One list for the whole library

The table shows a library of any size in one scrolling list. Rows load as you scroll, and the footer counts every file in the table. On a large library *Folder View* can show its first rows before Tabularr has counted the files of a filter, and the footer says *Tabularr is counting the files.* until the count is ready. Tabularr keeps the count, so the next time the same view opens it shows the count at once.

The footer's left end has a chip for each task that is running or waiting its turn. A chip shows the task's name and progress, and a waiting one has a dashed edge. Click a chip for its current file, its last log line, *Task Monitor*, and *Cancel*. When more chips are open than fit beside the count, the ones that don't fit stand behind a chip that counts them, as in "+3", and lists them with their progress. Choose one to open its card.

To save the table as a spreadsheet, choose [Export Table View as CSV](../export-tasks/export-table-view-as-csv.md) under *Export* in *Run Task*. It saves every row in the view, with its columns, filter, and sort.

Drag the edge of a header to widen a column for this visit, and double-click the edge to fit the rows the table has loaded. Drag the header itself to move the column, and right-click it to add, remove, highlight, or fit a column. [Columns](columns.md#change-columns-from-the-table) covers these and the widths a preset saves.

## How rows sort

Click a column header to sort by it, and click it again to reverse the order. In *Tree View* the folders you have open stay open, with their files in the new order. The order stays when you reload the page or step *Back*. A new visit opens in the sort of the column preset, and with no sort of its own in the preset, the table sorts by {setting:ui.default_sort_field} in {setting:ui.default_sort_direction}, which start as *Filename* from A to Z.

Files with the same value keep one fixed order among themselves, so the list doesn't change as you scroll. A file with no value in the sorted column comes after every value in both directions, so a file with no season number never sits among the seasons as 0 would. Only *Title* and *Duration* still put a file with no value first from A to Z. A faded value, which Tabularr is [working out again](filters.md#a-value-tabularr-is-working-out-again), comes after every other file in both directions, the files with no value included. A column that stores a code, such as *Series Type*, sorts by the names it shows.

Names compare letter by letter, with capitals and small letters alike. A digit is a character like any other, so Season 10 comes before Season 2, and Episode 10 before Episode 9. *Natural Sorting*, under *Display* in the table options, reads the numbers in names by their value, so 2 comes before 10, and makes large libraries load more slowly. Names that pad their numbers with zeros, such as Season 02, sort right either way.

### What the folders sort by

*Folder View* opens with the folders in name order, and your column preset's sort orders the files within each folder. Clicking a header sorts the folders by that column too, as well as the files in each. Click it again to reverse both. The path bar then shows a chip such as *Folders by* *File Size*. Its x puts the folders back in name order and leaves the files as they are, and clicking the *Filename* header does the same for both.

By name means by the folder's whole path, as it is on disk. A series' own folder comes before its season folders, and The Matrix stands under T, because *Folder View* shows folders rather than titles.

A folder's row shows the value all its files share in a column, in lighter text than a file's, and nothing where they differ. Its size and duration are totals, and its added and changed dates are the newest. The size adds every file, while the duration adds each episode or movie once, the longer one where there are two copies. Your [styles](styles.md#where-a-style-shows) mark these values as they mark a file's. Only videos or songs count toward a shared value, so a subtitle, an extra, or a cover doesn't change it, while the total size counts every file. A folder with no value in the sorted column comes last in either direction. Folders with the same value stand by name. The *Not Sent by Tabularr* columns of the Plex groups and the *Episode Order* column stay empty on a folder row, because Tabularr works them out for each title, season, and episode after it reads the page.

The pill beside the folder's name says how many files the row covers: the ones in that folder itself that your filter shows. A folder's values come from those files only, so a filter that hides half of them can give the folder a shared value it wouldn't otherwise have.

An example: you sort by *File Size* and click again, and the folder that takes the most room comes first, with its largest file on top.

Some columns take a few seconds to sort on a large library the first time. The table says *Sorting…* while it works, and clicking another header or leaving the page stops it.

### What the titles sort by

The names above the titles are columns, and clicking one sorts the titles by it. Click it again to reverse the order. Five always come first: *Title*, *Year*, *Date Added*, *File Count*, and *Total Size*. After them come the columns of the [column preset](columns.md) you pick in *Posters View*, which it remembers separately from the other views and which starts as *Built-In Columns*. A preset column that is one of the five shows only once, in its place, and so does one that gives a title the same value, such as *File Size*, which is the title's total size. With *Built-In Columns*, the five are followed by *Resolution*, *Video Codec*, *File Type*, and *File Modified*. *Posters View* opens in the preset's own sort, and *Built-In Columns* has none, so the titles are in name order from A to Z.

When there are more names than fit, the edge of the row of names shows an arrow. Drag one of the preset's names to move its column, or right-click it, as [on a column header](columns.md#change-columns-from-the-table). The five fixed names stay where they are.

*Title* sorts by the title's name. A title sorts by the name its card shows, as Sonarr and Plex sort names: without the punctuation at its start, and then without The, A, or An. The Matrix stands under M, and "Weird Al" Yankovic under W. A title no source has named yet sorts by its folder's name.

Titles with the same value stand by name from A to Z, in either direction, so a click on *Year* puts each year's titles in alphabetical order.

The sort title that Sonarr, Radarr, a media server, or an NFO file gives a title is a column of its own, named *Title Sort* or *Sort Title* in that source's group of columns. Add it to the preset and click it to order the titles the way that source does. The *Title* column never reads it.

<!-- fold What is a sort title? -->
A sort title is a second name a library app keeps only for ordering. It can put a film series in story order, or file a name under the word that matters. Sonarr and Radarr make one from each name, and Plex lets you edit it.
<!-- /fold -->

A column about files gives a title the value all its files share. If they differ, or one has none, the title has no value and comes last in either direction. Only the title's own videos or songs count, so a subtitle, a trailer, or an extra changes nothing, and neither does a filter. Size and duration are the title's totals, and the added and changed dates are the newest. A gray name is a column that differs from file to file, such as *File Path* or an episode's title, so titles can't be sorted by it. *Not Sent by Tabularr* and *Episode Order* are gray too, because Tabularr works them out after it reads the page.

An example: a series' files are all 1080p, so *Resolution* sorts it among the 1080p titles. Once one file is 720p, the series no longer has a single resolution and goes to the end.

A few columns, such as a media server's library or a count of tracks, take a few seconds to sort on a large library. The table says *Sorting…* while it works. Clicking another name or leaving the page stops it.

### Inside a title

A title you open shows its files as *Folder View* does, in the column preset of the other views. Its folders stand by name: the title's own folder first, with any file kept loose in it, then the folders inside it, such as its seasons, discs, and extras, from A to Z. A click on a header sorts those folders by that column, and the files in each, as in *Folder View*.

The files in each folder follow the files' sort, which starts as *Filename* from A to Z. Episodes therefore stand in the order their names give, which is the episode order when each name carries its number, such as S01E02. For files whose names don't, add the column *Season / Disc + Episode / Track* and click it. It sorts by the numbers Tabularr matched to each file, season before episode, so specials in season 0 come first.

## Where the table looks

*Libraries* in the toolbar chooses which libraries the table shows, and *All Libraries* shows all of them. A click on a library switches the table to it and closes the menu. Turn on {setting:ui.multiple_library_selection} to pick several libraries at once instead.

The path bar above the table narrows it to one folder. Its buttons are *Back*, *Forward*, and *Up one level*, and *Refresh* reloads the table. Click part of the path to go to that folder, or click the folder icon at the start to type a path. A title that shares its name with another title, such as a second copy of a series, shows its folder's name as the last part of the path, so the two copies read apart. The buttons at the right end of the bar list your recent paths, your favorite paths, your libraries' *Title tags*, and the *Task results* of recent runs. *Task results* shows each task's newest run, and a line under it, such as "2 earlier runs", opens that task's older runs. Each column of a run's results is wide enough for its header and its values.

| Place | Shows |
|---|---|
| A library | Every file under that library's paths |
| A folder | The files under that folder |
| *Task results* | The files of one task run, with that run's results in their own columns. Some tasks open their results sorted by their own column, and offer a follow-up task above the table for the rows you select, as [Find Renamed Title Folders](/manual/find-tasks/find-renamed-title-folders) does. With no row checked, the follow-up task, *Keep Names*, and *Stop Keeping* act on the row you clicked last. [List Library File History](/manual/find-tasks/list-library-file-history) also lists removed files, struck through |
| A work folder | The files of a folder outside every library that a task worked on |

While the table shows a run's results, a strip under the path bar shows the task, when it ran, and its outcome, and the path bar's *Results* chip names the run. Folders, columns, filters, and the right-click menu all work as usual. The strip's counts are for the whole run, so they don't change inside a folder. *Open Task Monitor* opens the run, and *Run Again* repeats it. *Exit Results* shows all files again and stays in the folder you are in. Choosing a recent path, a favorite path, or a library also leaves the results.

When you go to another folder or library, a filter preset can stay or be cleared. [Filters](filters.md#what-a-change-of-place-keeps) covers what is kept. *Clear Filters* in the path bar returns the table to every library with nothing filtered.

## Selecting rows

Clicking a row opens its details in the media panel, and Ctrl+click, or Cmd+click on a Mac, or Shift+click adds rows to the selection. [The media panel](the-detail-panel.md) covers what the panel shows for one file, a folder, and a selection.

The *Selection* group of the [table options](#the-table-options-menu) has the selection tools:

| Option | Does |
|---|---|
| *Quick Select Mode* | Clicking a row checks it instead of opening its details |
| *Row Checkboxes* | Each row shows a checkbox, and the header has one that selects every row. A folder row's checkbox selects the files of that folder the table has loaded |
| *Select All* | Selects every row the table shows |
| *Select Matching Files* | Selects only the files the filter matches, not the files shown around them |
| *Clear Selection* | Empties the selection |

## The table options menu

The table options button at the left end of the header row opens a menu of groups. Most of its switches are also settings on {page:Settings.MediaTable}, so a change here changes them there too.

| Group | Holds |
|---|---|
| *Selection* | The selection tools in the table above |
| *Tree View* | *Expand All* and *Collapse All*, *Expand All Row Limit*, and *Title Folder Auto-Expand Depth*. The last two each have a minus and a plus button that step through their choices. The group shows in *Tree View* |
| *Folder View* | *Expand All*, *Collapse All*, and {setting:ui.folder_values}. The group shows in *Folder View* |
| *Column Widths* | *Fit All Columns to Content* |
| *Columns* | *Show Comparison Columns* while a filter compares two fields, and *Show Current Values* while the table shows a task's results, as [Columns](columns.md#columns-the-table-adds-for-a-moment) describes |
| *Display* | The settings that change how the table looks: *Folder Row Style*, *Tree Guide Lines*, *Grid Lines*, *Auto-Expand Columns*, *Pinned Columns*, *Slim Table Scrollbars*, *Natural Sorting*, *Check Files on Disk*, and *Double Click Navigates into Folder* |

Point at *Display* or press the Right Arrow on it to open it, and the Left Arrow goes back. In *Posters View* the menu also holds *Poster Size*.

*Reset*, beside *Table Settings* at the bottom of the menu, puts every switch in the menu and in *Display*, *Folder Row Style*, the auto-expand depth, and the row limit back to their defaults. *Table Settings* opens {page:Settings.MediaTable}.

## The right-click menu

Right-clicking a row opens a menu of what you can do with it. The arrow keys move through the menu and into its submenus, Enter runs an item, and Escape closes it. Right-clicking anywhere on a folder row, its path included, opens the menu of the folder the row shows, so *Delete* on a `Season 03` row counts only that season's files. Clicking a part of the path above it opens that folder.

The menu groups what changes or moves the file itself under *File*: *Download File* and *Upload Files Here…* at the top, then *Move to Folder…*, *Copy to Folder…*, and *Rename…*. A folder's *File* has *Upload Files…* and the folder's own moves and renames. *Open Task Log* is under a file's *View*, beside *History* and *Title History*, which the *View* of a title's folder and of the folders inside it has too.

While a filter or a search narrows the table, a folder stands for the files of it the table shows. *Move to Folder…*, *Copy to Folder…*, *Rename Files Inside…*, and the editors under *Edit*, such as *Tracks*, open on those files alone, as [Run Task](/manual/tasks/run-task) runs on them, and a folder none of whose files match opens nothing. *Move to Trash* asks which files to take, and a scan, a rename of the folder itself, and a copied path act on the whole folder.

*Download File* saves the file to the computer you are using, through the browser's downloads. It works in the same folders as *Upload Files…*, which are your libraries' folders. A file in a work folder, or behind a linked folder that leads outside every library, is refused with the reason. *Upload Files Here…* uploads into the file's folder. In the desktop app, *File* imports instead, with *Import Files Here…* and *Import Folders Here…*, and has no download, because Tabularr can already open the file where it is.

The commands under *Edit* that act on the whole title rather than on the selected files sit below the divider in that submenu, and most of them carry *Title* in their names: *Title Metadata Choices…*, *Title Tags…*, and *Title in* each connection that has the title. For one series, whether or not a media server has it, *Open in Episode Matching* follows them and opens the series' card under *Episode Matching* in {page:ReviewMatches}, because a series' order is changed only on its card. For several series that media servers have, *Set Episode Order in Media Servers…* and *Pin to TVDB…* follow them instead and set the order the media servers use for all of them at once, as [Set Episode Order in Media Servers](/manual/system-tasks/set-episode-order-in-media-servers) describes.

*Copy* shows what each item copies. The first items copy the file's name and its *Folder Path* and *Full Path* as the server writes them. When *Client Path Translation* has client mounts set up, a group headed *Client* follows, with the system of the computer running your browser after it, such as Windows, and its items copy the paths as that computer sees them. The title's names and the row's own values follow under their own headings.

<!-- fold Why two paths for one file? -->

A server and the computer you browse from often see the same files under different paths. A Linux server may keep a library at `/media/tv`, while a Windows computer reaches the same folder through a mapped drive as `Z:\tv`. Paste the server's path into Windows Explorer and it finds nothing, which is why the menu offers both.

<!-- /fold -->

## Rows that change while you watch

A row updates in place when a scan or a task changes its file. A new file appears in the table at its sorted position, and a file moved to the trash disappears. The table keeps your selection, and the row under the pointer stays where it was on screen. When the row you selected changes, the [media panel](the-detail-panel.md) beside it shows the change too. When the page loses its connection to Tabularr for a while, it reads the rows on screen again as soon as the connection is back, so the file names and the task marks show what happened in the meantime.

The status lane at the left edge of each file row shows what is happening to the file. While a task is waiting for the file, working on it, or done with it, the mark is that task's icon, and its color says how it went: gray while it waits, blue while it works, green when the task changed the file, pale gray when it left the file as it was, pale orange when it couldn't work on the file, orange when it put the file off for a later run, and red when it failed. The mark expands for a moment to say what was done, such as "Converted MP4 to MKV" or "Read MediaInfo". Hover over it to see every state that applies. Click it to open a small card that says what the task did to this file, such as its old and new name, or why it was left or failed, and the card's *Open the Task Log* link opens the whole log of the run. *Open Task Log* in the row's right-click menu opens the log too.

The result shown is the last one a run gave that file, and the text names the run. A file no run has worked on shows none. A scan only shows one on the files whose media info it read or failed to read, so its other files keep the result they had, and a value it updates changes in place without a mark. When a run ends without reaching a file, the file keeps showing what it showed before.

| Lane | Means |
|---|---|
| Failed | The task failed on this file |
| Running or waiting | The task is working on this file, or will next |
| Awaiting scan | The file is on disk and not in the library yet |
| Missing | The file is not at its path |
| Updated or unchanged | The task finished on this file and changed it, or left it as it was |
| Changed since the scan | The file on disk differs from what the last scan recorded |

*Check Files on Disk*, under *Display* in the table options, checks each row against the disk, which is how a missing or changed file shows up. {setting:ui.check_file_auto_scan} queues a scan of each folder where that check finds one. If that scan leaves the file as it was, as with a link whose target is gone or a scan you canceled, the folder isn't queued again until something in it changes or a day passes. A scan that failed is tried again after an hour, and you can scan the folder yourself at any time.

The rows appear first, and the check comes after. Once you stop scrolling, the table checks the rows on screen and a few around them, and their lanes fill in a moment later. Scrolling never waits for the disk. A check you scroll away from still finishes, so scrolling back shows those rows' lanes at once. A row's answer is kept for 10 minutes, and after that the row is checked again the next time you stop scrolling on it. When a scan finishes, every row is checked again the next time it is on screen, so a share that comes back or a folder deleted outside Tabularr shows up correctly without reloading the page.

Each check reads the file from disk, which takes longer on a network share. The check waits about a second for a share. A row the share hasn't answered for by then shows no *Missing* or *Changed* lane, the same as every row on a share that isn't answering, so a busy share, such as one a scan is reading, doesn't slow the table down. It is checked again the next time you stop scrolling there.

---

## What the table remembers

The table opens with the view, presets, and libraries you used last, in every browser you sign in from. Each one has a default on {page:Settings.MediaTable}, which can stay on *Last Used* or name a fixed choice.

The browser's address includes the title or the folder, the search, a temporary filter, and a task's results, so a copied link opens the same files in another tab. A title's address uses its number in the library, so a bookmark still opens the title after it moves to another folder. {setting:path_nav.recent_paths_max} and {setting:path_nav.favorites_max} set how long the two path lists can get.
