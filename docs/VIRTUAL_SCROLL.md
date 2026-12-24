---
covers:
  - web/assets/js/app/media-grid.js
  - web/assets/js/app/grid-geometry.js
  - web/assets/js/app/grid-blocks.js
  - web/assets/js/app/grid-rowmap.js
  - web/assets/js/app/grid-probe.js
  - web/assets/js/app/grid-shapes.js
  - web/assets/js/app/core.js
  - web/assets/css/app/media-grid.css
  - src/Web/Models/MediaQueryState.php
  - src/Web/Views/partials/media-table.php
  - src/Web/Presenters/MediaGridRows.php
  - src/MediaTable/Fields/MediaTableMetadata.php
  - web/assets/js/app/disk-check.js
  - src/Web/Services/MediaDiskCheck.php
  - src/Web/Services/ChangedFolderScan.php
  - web/assets/js/app/posters-grid.js
  - web/assets/js/app/poster-queue.js
  - web/assets/js/app/posters-view.js
  - web/assets/css/app/posters-view.css
  - src/Web/Services/TitleCards.php
  - src/Web/Repositories/TitleCardRepository.php
  - src/Web/Query/TitleSetMaterializer.php
  - src/Web/Query/TitleColumnValues.php
  - src/Web/Query/TitleSortValues.php
  - src/Web/Presenters/PostersHeader.php
  - src/Web/Query/PostersViewColumns.php
  - web/assets/js/app/table-layout.js
  - web/assets/js/app/column-room.js
  - web/assets/js/app/table-sort.js
  - web/assets/js/app/folder-sort.js
  - web/assets/js/app/folder-values.js
  - src/Web/Query/PreparedSortFiles.php
  - src/Web/Query/FolderSetMaterializer.php
  - src/Web/Query/FolderColumnValues.php
  - src/Web/Query/MediaTableOrdering.php
  - src/Web/Repositories/FolderValueRepository.php
  - src/Web/Services/FolderValues.php
  - src/ImageCache/PosterFetchLane.php
---

# Virtual Scroll

The media table holds a library of any size in one scroll area by drawing its body on one
canvas. The page holds no row elements, so its size stays the same whatever the row count. The Posters
view holds its cards as elements, and only those near the screen.
`media-grid.js` owns the grid, and the `grid-*` modules beside it hold its parts.

## Shape

`.virtual-table-shell` is the scroll container, so wheel, trackpad, scrollbar, and keyboard
scrolling stay native. A page opened on a filter that could not be applied keeps the shell with
no rows, under the reason and Clear Filter in `[data-filter-refusal]`, and the empty-state overlay
stays away from it. It holds three things.

- The header is the table's DOM `<thead>`. Sorting, resizing, the column menus, and pinned
  header cells work on it as on any table.
- `.media-grid-body` is a box sized to the table's width and its capped height. It gives the
  scrollbars their range and draws nothing. It is wider than the table by `--media-grid-end-gap`,
  the empty strip after the last column, so the view scrolls far enough to show the strip.
- `.media-grid-canvas` sits sticky at the top left of the body. It is the size of the visible
  body in CSS pixels, and its backing store is that size times `devicePixelRatio`.

The shell carries `data-grid="canvas"`, `data-row-height`, `data-view`, `data-total-rows`,
`data-current-page`, and the footer's totals. An empty table of fewer than all libraries with a
filter on also carries `data-all-library-matches`, the number of files the same filters find in
every library, which the empty-state overlay names (docs/FILTERS.md "The libraries chosen"). Its
first block of rows arrives in the page as the JSON of a `script.media-grid-block`, so the first
frame needs no request.

A frame draws only what is visible: the rows from `scrollTop`, the columns from
`scrollLeft`, then the pinned columns at a fixed x. One `requestAnimationFrame` callback
draws, and `invalidate()` asks for it whatever changed: a scroll, a resize, a block arriving,
an image loading, a font loading, a row's state, or the theme.
A resize that changes the canvas's size draws in the same frame instead, through `drawNow()`.
Resizing wipes the canvas, and the canvas is opaque, so it wipes to black, and a draw left to
the next frame shows the table black for every frame of a height change, such as the media
panel's.

## Blocks

The rows come from `GET /ui/media/rows`, one block at a time, for the table's state
parameters and a `page`. A block is one page of the server's result.

- `MediaQueryState` pages every request in `MediaTableMetadata::GRID_BLOCK_ROWS`, 200 rows.
  No setting and no query parameter changes it.
- A block is `{total_rows, total_files, total_matches, counted, page, per_page, column_keys, rows}`.
  A row is `{id, kind, attrs, cells}`, which `MediaGridRows` builds. `kind` is `file`,
  `folder` or, in the tree view, `message`. `cells` is each visible column's HTML, which
  `MediaRowPresenter` renders as the one authority for a cell.
- `GridBlocks` keeps at most `ROWS_KEPT`, 4,000 rows, and evicts the blocks farthest from the
  last page asked for. It never asks for a page it holds, is fetching, or saw fail a moment
  ago.
- `GridBlocks` fetches at most `MAX_FETCHES`, 4, pages at once, in the order the frame names
  them, so the rest of the page keeps a connection to the host. A frame that no longer names a
  page cancels its fetch.
- A failed page waits one second, doubling to 30 s, and `GridBlocks` calls `onRetry` when the
  wait ends, so the grid draws and asks again without a scroll.
- `blocksFor()` asks for the visible blocks first, then blocks ahead in the scroll
  direction. `blocksAhead()` sizes the lookahead from the scroll speed and the measured block
  latency, from one block up to `MAX_BLOCKS_AHEAD`, 6.
- A frame that needs none of the pages the frame before it needed, after a frame that did the
  same, asks for no page. A drag of the scrollbar jumps like that on every frame. The grid
  draws again once the scroll rests `JUMP_REST_MS`, 100 ms, and fetches where it stopped. A
  single jump, such as a click on the scrollbar track, fetches at once.
- A row whose block has not arrived draws as a placeholder, and scrolling never waits on the
  network.
- Each block request sends `known_total_rows`, so the server skips counting again, and the
  block still reads its filter's own index when the total is small, as FILTERS.md
  "The index a filtered page reads" describes. `MediaQueryState` accepts the value only on an HTMX or XMLHttpRequest request, so a
  bookmarked URL cannot pin a total. A block request is abandoned after `BLOCK_TIMEOUT_MS`,
  45 s.
- A Flat view that no index of `media_files` pages, such as one filtered to series or sorted by
  a track's column, keeps its order in `runtime.db`, built once its first block is sent, so every
  later block reads 200 file IDs by position rather than sorting the view again, and the first block
  is read as it was before orders were kept, as CACHING.md "Kept Flat view orders" describes.
- A Folder view table that renders with no count of its view kept shows its first page before
  the view is counted, because the count of a broad filter on a large library takes seconds and
  the first page's folders take a fraction of that. The controller sets
  `MediaQueryState::$countsAfterPage`, and `FolderInterleavedPaginator::fetch()` then lists the
  window's folders alone and reports `counted: false`, with `total_rows` the rows its folders
  reach, so the scroll ends at the first page until the count arrives. The grid starts with
  `recountPending` set and refreshes its blocks, so the frame asks for the first page again with no
  `known_total_rows`, as a reload does. That request counts the view and keeps the count in
  `cache_folder_counts`, and its block sizes the scroll and fills in the footer, which said
  "Tabularr is counting the files." until then. A count that fails or never answers leaves the
  first page drawn and usable, the footer says that Tabularr could not count the files and is
  trying again, and `GridBlocks` asks again after its wait. A first page whose folders end before
  the page does read the whole view, so it reports itself counted, and an Also Show mode counts
  first, because its footer counts the matches beside the files.

The tree view lists its rows instead of paging them. Its first block carries `source: "list"`
and every row the tree shows, and `app/grid-tree` asks `GET /ui/media/tree/rows` for a folder's
children as the folder opens. The grid paints only the rows on screen, so the count of rows it
holds costs a frame nothing.

Expand All asks `GET /ui/media/tree/expand` for a folder and everything under it in parts of at
most `TreeExpansionPlan::PART_ROWS`, 5,000 rows, one request after another, so no request holds
more rows whatever the limit. The server reads the folders below from one structure query, with
how many files each holds, and `TreeExpansionPlan` opens them top down while their rows fit the
Expand All Row Limit, `ui.tree_expand_all_rows`, which `SettingsRegistry::treeExpandAllRows()`
snaps to one of `TREE_EXPAND_ALL_ROW_LIMITS`. The first folder that does not fit opens as far as
its own rows fit, nothing after it opens, and the answer says it stopped. A folder with more than
5,000 files of its own never opens, because its files could not arrive in one part.
`TreeExpansionPlan::parts()` cuts the plan's entries, in the tree's order, into parts of at most
5,000 rows without splitting an entry, and the `part` query names the part an answer carries, so
each request builds the same plan and reads the files of its own part's folders alone.

The page adds each part after the one before with `setRows()`, keeps the row at the top of the
screen in place, and shows a row that two parts repeat once. `stopExpansion()`, which Escape, the
progress toast's Stop button, Collapse All, and closing the folder call, aborts the part in
flight and keeps the parts that arrived. The whole tree's Expand All asks for each root in turn,
within one limit between them. A sort draws the tree again and expands each folder Expand All
opened again, part by part, as far as the rows it had, until a folder inside it closes. An answer
holds about 20 KB of server memory a row whatever the columns, which sets the part size:
verify/folder-rows-2026-11-26 in the private notes has the measurements, and
verify/expand-all-more-2026-11-28 has the times and the page memory of each limit.

Tree Guide Lines (`ui.tree_guide_lines`) draws a line under each open folder's chevron down past
its last row. A row of depth k lies inside one open folder at each depth below k, and the folder
at depth j ends where a row of depth j or less follows, so each row on screen draws its own part
of the lines from its depth and the next row's.

## Files on disk

A block, a tree listing, and a single row ask the disk nothing about its files and folders. Every
row arrives present and unchanged, so no block waits on a share. Check Files on Disk
(`ui.check_file`) fills the status lane afterwards, through `app/disk-check`.

- Once scrolling has rested for `REST_MS`, 300 ms after the last scroll and after the grid's
  own settle, one `POST /ui/media/disk-check` names the file IDs and folder paths of the rows
  in view and `MARGIN_ROWS`, 10, on either side. A row with an answer younger than
  `ANSWER_LIFE_MS`, a placeholder, and a folder with no path are left out.
- A tab has at most one check out, so it holds at most one of the server's PHP threads with
  checks. A check runs to its end when the reader scrolls away or the grid is rebuilt, and
  its answers are kept for the rows they belong to, whether or not those rows are still in
  view. Nothing tells the server that a browser left, so it asks the share for a canceled check
  all the same, and a check is never canceled.
- When a check answers, the grid the page shows is marked, and once scrolling rests the next
  check asks only about the rows in view that still have no answer. A check out for
  `LOST_CHECK_MS`, 15 s, lost its connection, and the tab stops waiting for it so the next can
  go.
- The check is a POST, which the kernel's release of the session lock for GET and HEAD does
  not cover, so `MediaTableController::diskCheck()` closes the session before it asks the
  disk. Held, the lock made each block request from the same browser wait out the check.
- `SelectionRequest::capped()` cuts each list to 400 files and 100 folders before it reads a
  value, and refuses with 422 a body whose list runs past four times its cap, so a body of any
  length costs what a capped one does once decoded. `MediaDiskCheck` asks
  `UnreachableRootGuard` once for the whole check, with `MEDIA_TABLE_CHECK_PATIENCE_SECONDS`,
  1 s. A file reads `missing` when
  nothing is there, `stale` when its size or modification time differs from what the scan
  recorded, and `present` otherwise. A folder outside every library is never asked about. What
  the share did not answer in time has no answer, stays unmarked, and is asked again once the
  reader scrolls and stops, so a slow share is not asked on every answer. A scroll while the
  check was out counts as that scroll. A new grid, after a filter, a sort, or a view change, asks
  about them on its first rest, because it may not scroll.
- The files found missing or changed go to `ChangedFolderScan::queue()`, which queues Auto-Scan
  Folders with Changed Files for their folders. The queue writes the main database, so the
  controller hands it to `Response::afterSend()`, and `WebKernel::runAfterSend()` runs it once the
  client has the answer. A writer holding the main database then delays the PHP thread, up to the
  30 s busy timeout, and never the answer.
- `ChangedFolderScan` queues a folder once for one state of the disk. It leaves out a folder a
  queued or running auto scan targets, and one whose last auto scan ended, until something in it
  changes after that scan started. A finished scan drops every kept answer, so without the second
  rule a file no scan can reconcile queues its folder as long as a page shows it. A link whose
  target is gone, a deletion the bulk-deletion guard refused, a canceled scan, and an unreadable
  folder are such files. What changed is read from the disk: a changed file's own modification
  time, and its folder's, which moves when a file in it is deleted or replaced. A folder that is
  gone takes the time of the nearest folder above it that is on disk. A time to come counts as
  none. The rule ends after `AUTO_SCAN_REPEAT_SECONDS`, a day, or `AUTO_SCAN_FAILED_RETRY_SECONDS`,
  an hour, for a scan that failed.
- `ChangedFolderScanLock`, a file lock in the runtime directory, covers the read of the jobs and
  the launch, so simultaneous checks queue a folder once.
- `app/disk-check` keeps each answer, capped at 20,000, keyed by the file's ID, path, and
  `disk_record`, the size and time the scan recorded. A row scrolled back into view, or arriving
  again in a block, is marked from the kept answer and asks nothing. A row a scan changed carries
  a new `disk_record` and is asked again.
- An answer lasts `ANSWER_LIFE_MS`, 10 minutes. After that its row is asked again at the next
  rest that shows it, and nothing asks about a row out of view. A `scan-state-changed` event
  whose `detail.finished` is true drops every kept answer and asks about the rows in view at the
  next rest, because the push names no folders. A check out as a scan finishes marks its rows and
  asks about them again. So a share that unmounted and came back with
  the same files, or a folder deleted outside the app, reads true again without a reload. A row
  keeps its mark until the new answer comes, and a row the share does not answer keeps it until
  a later check does.
- A file's answer sets its `missing` or `stale` attribute, which the lane draws. A missing
  folder becomes a new row whose cell ends with the Missing badge the answer carries, through
  `replaceRow()`, because the grid caches a folder cell's layout by the row. The row carries
  `disk_missing`, so it is asked again when its answer ages out, and a folder that is back
  becomes a new row without the badge. A folder the server drew as missing is never asked. The tree view's
  model takes the new row through `onReplace()`, so opening or closing a folder keeps the badge.
- A live update replaces a row with the server's copy, which carries no disk status. The
  `onReplace()` handlers see the copy before the grid holds it, and `app/disk-check` marks it
  from the kept answer, so the lane does not go blank.

## Column widths

The grid draws each column where its header cell stands, and the header's `col` widths are what
`app/table-layout` sets. The fits below run only while Auto-Expand Columns
(`ui.table_auto_expand_columns`, on by default) is on, and while it is off every column keeps the
width its column preset sets, and an Auto column the width it opens at. That is the width of its
level in `MediaColumnReferenceCatalog`, or the narrower one `openingWidth()` gives a field of short
values, such as 70 pixels for a count or a year, 100 for a date, and 110 for a size. A date that its
preset writes as the time since it, such as "10 months ago", opens at 140 at most. It changes
nothing about how wide Auto may grow the column, which its level alone sets. A column that holds no
value in any row the fit measured keeps the width it opens at too. A fit measures cells through `MediaGrid.fitWidth()`: `fitColumnsAtOpen()`
measures the rows the grid is built with, `growColumns()` each block of 200 rows a Flat or Folder
view grid loads after that, folder rows included, and each row a live update puts in place through
`MediaGrid.replaceRow()`, which hands it to `onReplace()` before the grid holds it, and
`growColumnsToRows()` the files a tree folder lists. Each stores an Auto column's width as `data-adaptive-base-width` and the width it measured
as `data-fitted-width`, and a fit only raises them, so Auto (up to its maximum) and Fit Content show
what Fit Column to Content shows for the rows the grid holds, wherever the person has scrolled.
When `document.fonts` is still loading as the grid is built, the fit at open runs again once the
fonts are ready, because an icon font that has not loaded measures its marks narrower, so a
column of marks, such as the Default and Forced checks of the audio tracks, would stay narrower
than Fit Column to Content makes it. A part of a font that loads later, such as the Latin Extended
part of IBM Plex Sans the first accented name asks for, widens text the same way, so each
`loadingdone` of `document.fonts` grows the columns again to every row the grid holds.

A cell with Under Number or Above Number under its number needs the number's width, which its
shape op carries as `fit`, and `LINED_ROOM`, 6 pixels, after it, because `drawShape()` draws such a
bar as wide as the cell's room less those 6 pixels when the room is narrower than the bar. A
fitted Overall Bit Rate column is then as wide as its widest number, and every bar in it is as
wide as that number. An Auto File Size column is the exception, because its col carries
`data-auto-bar-width`, its width level's 120 pixels, which `MediaColumnReferenceCatalog::autoBarWidth()`
gives it and `fitWidth()` gives every cell that shows a value, with a bar or without one, so the column
is at least that wide and each bar is as long as the column less the 6 pixels, a bar in a row loaded
after the fit included. In Folder view `fitWidth()` also measures a folder row's own value, such as a
folder's size, in a column the folder's name does not run over, and the table widens a fitted column
again when the folder values arrive, because a folder's size can be wider than every file's. A bar with no number needs its own width, and
a column a person set narrower draws each bar shorter.

`updateTableWidth()` runs at every table swap and 150 ms after a window resize settles, and reads
the stored bases without measuring. `scaleAutoWidth()` in `app/column-room` scales each Auto
column's base by the window's inner width alone: the whole base at `FULL_WIDTH_WINDOW_PX`, 1600,
and wider, and below it the part above `NARROW_AUTO_COLUMN_PX`, 150, shrinks in a straight line
to a quarter at `NARROWEST_WINDOW_PX`, 720. A wider base always draws wider, and a base of 150 or
less keeps its width, and no Auto column draws narrower than its `data-fitted-width`, because the
scaling would cut the cells the fit measured. A TMDB or TheTVDB column carries `data-header-width`, the width
`HeaderLabelWidth` reckons for the header it shows, so it never draws narrower than its whole
header, and `MediaColumnReferenceCatalog::providerAutoWidths()` widens its default width to hold
the "TMDB:" or "TheTVDB:" tag only while another column of its name shows. No Auto column draws
narrower than its whole heading, which `headingWidth()` measures: the label's text, the cell's
padding, and the sort arrow of a sorted column, beside which the label leaves exactly the arrow's
margin and width. Where the columns leave room, the leftmost Auto column takes it. Where they are
wider than the container by no more than that column can give, down to its heading or its fitted
width, whichever is wider, it gives the
difference back, so a window of 1,100 to 1,366 pixels shows Default without scrolling. Where they
are wider still, the table scrolls sideways and the column keeps its width, because narrowing it
would hide names and save no scrolling. `measureTableFrame()` takes the end gap off the container's width, so a table that fills
its container stops the strip short of the edge and the strip makes no scrollbar. A column sized by hand, a fixed width, and a Fit Content column keep their widths. The
grid's resize observer on the header cells reads the new widths, and the pinned offsets follow.

## Cells

`app/grid-cells` compiles a cell's HTML into runs once, in idle time after its block
arrives, or on a short timer in WebKitGTK, the Linux window's engine, which has no
`requestIdleCallback`: text, an icon glyph, an image, a tinted mask image, and the boxes of the elements
around them. `app/grid-probe` reads every size, color, and font a run needs from hidden probe
cells that the table's own CSS styles, inside a hidden `.virtual-table-shell` that carries
`data-virtual-scroll="true"`. The cell rules in `table.css` that match it are what the grid
draws with, so they stay even though no table row uses them. Grid Lines sets
`data-grid-lines` on `#media-table-wrapper`, which changes the row edge the probe reads, and
Folder Row Style sets `data-folder-row-style`, which changes a folder row's text and band. The
grid reads its colors again when either flag changes, without fetching any rows.

A cell whose text runs past its right edge ends with an ellipsis, as `text-overflow: ellipsis`
ends a table cell. `drawLayout()` asks `layoutCut()` whether the text is cut, and cuts the text
run that the ellipsis falls in so the ellipsis fits after it, even where that run's text would
fit, and draws nothing after it. Where not one letter of that run fits beside the ellipsis, as
when the edge falls on the divider between two values of a track column, the ellipsis stands
alone after the text before it, in the cell's own font and color. A flag, an icon, or a mask the
ellipsis falls on gives it its place, as an image in a table cell does, so a cut cell never reads
as whole.

A number a style draws as a shape is one element, as
[PRESET_TEMPLATES.md](PRESET_TEMPLATES.md#number-display) describes. `app/grid-shapes` draws it. Its
level and its color are read off the element and left out of its path, so a page of different
values builds one probe a shape and reads one color a percent. A thin bar under or above the number
is placed once its number is, at the distance from the middle of the line that the probe measures
around a number, because the probe's own element is empty. The wide one runs on to the cell's right
edge, which the grid knows only when it draws the cell, so its op holds no width of its own.

A style's text in a palette color has a shade for each state of its row and for a highlighted column. The compiled op names
where its color came from as `ink`, `textState()` gives the state of the row and the column, and the
probe reads the state's token as the cell draws, so a cell compiles once for all its states. A style's
icon, whether a glyph, a text icon such as a dot, or a mask, carries an `ink` too when a token colors
it, and in every selected state `iconStateCss()` names the color's `-icon-selected` shade with the
color itself as the fallback, so an icon stands out on the selected wash. An icon on a filled pill
has no `ink`, because the fill it is read against does not change with the row. Stars and a meter
are marks too, so their shape op carries its color as `ink`, and `iconColorCss()` gives each color it
mixes its selected shade in the same states. A bar has none, because the number on it is read
against the bar.

## Row height

`MediaTableMetadata::VIRTUAL_SCROLL_ROW_HEIGHT_PX`, 36, is the row height. The shell's
`data-row-height` carries it to the grid, and CSS reads it as `--table-row-height`.
`MirroredConstantsTest` holds the grid's fallback for a shell with no height to it. Every row
has this height, so a row's place is its index times the height.

## Height cap

Browsers cannot lay out an element taller than a fixed limit. Gecko's limit is 17,895,697 px,
which is about 497,000 rows at 36 px, and past it the Firefox scrollbar breaks. Chromium's is
about 33,554,428 px.

`VIRTUAL_SCROLL_MAX_CONTENT_PX`, 15,000,000, caps the body's height in every browser. At
416,666 rows or fewer the cap does not apply and every position is exact.

| Space | Height |
|---|---|
| Theoretical | Row `i` at `i × rowHeight`, total `totalRows × rowHeight` |
| Physical | The theoretical height capped at `VIRTUAL_SCROLL_MAX_CONTENT_PX` |

`app/grid-geometry` maps one space to the other with pure functions, which
`tests/js/grid-geometry.test.js` covers.

- `gridHeights()` reports both heights and whether the cap shortened the body.
- `theoreticalTop()` maps a physical `scrollTop` to the theoretical top in proportion, so the
  first and last physical positions reach the first and last rows.
- `physicalTop()` is its inverse, and `scrollTopToShow()` rounds toward a row, so a row
  scrolled into view under the cap is shown in full.
- `visibleRows()` turns the theoretical top into the first row, the row count, and the first
  row's offset above the viewport.

## Collapsed folders

A collapsed folder in the folder view hides its files, so the grid shows fewer rows than the
server pages. `app/grid-rowmap` keeps each hidden run by its folder's path and maps a row's
place on screen to its place in the server's sequence, which picks its page. Every lookup is a
binary search, so a frame costs the same with one folder collapsed or all of them. A block
that moves a collapsed folder moves its run with it.

A filtered Folder view by name finds its folders with a structure query that walks the grouping
index from the first folder and tests each file against the filter, which costs hundreds of
milliseconds on a large library for every block. `FolderStructureKeeper` keeps the folders read so
far in `runtime.db`, with where each folder's rows end, so a later block and a return to an earlier
one, on either web worker, read their folders from there, as CACHING.md "Shared Media table sets"
describes. A block past the folders read so
far reads on from the last of them with a bound on the grouping key that seeks the index. A view
with Natural sorting, and a statement that leaves the index to the planner, group every match
before they answer the first, so their tables are filled whole at once, and so is a table whose
read on took longer than 40 ms. A table holds while none of the change counts of what it read has
moved, which is checked again after each read on, and three are kept.

A Folder view with no filter walks the same index past no file, so its first blocks answer in a few
milliseconds and keep nothing. A block far down it walks every folder before it, 400 ms for the last
blocks of 74,000 folders, so from the first block that starts at row 20,000 or later one folder in 200
is kept with where its rows end, and each later block seeks the index at the last of those before it
and walks on from there. While a task run writes, each write would leave those folders unread, so
none are kept then, and the block reads the folders of the kept Folder view that CACHING.md "Kept
Folder views" describes, or walks to them. The first such block after a scan or any other change of a
file finds the kept places out of date. It then reads its folders from the kept Folder view too when
that view gave its count, and `FolderStructureKeeper::fillAfterAnswer()` leaves the walk that stores the
places in `MediaQueryState::$afterAnswer`, which runs once the answer is sent, so the next block finds
them. Natural sorting orders the folders by another rule than the kept Folder view, so its first block
walks them before it answers. The order of the folders, the counts, and the paging are the same either
way.

Collapse All asks `GET /ui/media/folders` for every folder of the view, one `[path, file count]`
pair per folder in the order of the pages. `FolderInterleavedPaginator::outline()` reads them
from the kept structure or the same structure query as the pages, or from the held folder order when the folders sort
by a column, so a folder at place p hides the rows from p + 1 on, and `GridRowMap.replaceAll()`
builds every run in one pass. Expand All drops every run and sends no request. `app/grid-folders`
keeps the open or closed state as one choice for the whole view, every folder open or every
folder collapsed, with the folders the reader toggled since as its exceptions, in the browser
tab's session storage. Each grid the page builds applies it: the collapsed choice lists the
folders again, and again whenever the row count changes, and the open choice collapses each
exception as its row arrives.

## Sort order

Every view orders its rows in SQL, and a block reads a window of that order. The site manual's
Views page says what a user sees, and this section says where each rule lives.

`MediaTableContextResolver` settles the files' sort: the one the request names, then the column
preset's, `MediaColumnReferenceCatalog::presetSort()`, then `ui.default_sort_field` and
`ui.default_sort_direction`. The Posters view and Folder view's folders each have a sort apart from
the files'. The URL leaves all three out. `fetchTable()` in `app/presets` records them in the
history entry, so a reload and Back restore them, and a new visit starts from the preset.

| Rows | Opens in | Ties | No value |
|---|---|---|---|
| Files | The preset's sort, else the default setting | `mf.id` against the direction, which the `(col ASC, id DESC)` sort indexes serve both ways. A track column ties by filename, and a result column by path | Last both ways for a library column, which `buildDynamicSortExpression()` reads as NULL and `sortTerms()` orders `NULLS LAST`. The title's name and the duration keep it first ascending |
| Folders | By path, `group_label` | By path | Last both ways |
| Titles | The preset's last sorted column, else the name ascending, as `resolvePostersSort()` decides | By name ascending in both directions, then `mt.id` | Last both ways |

- A file whose value of the sorted column waits, because Tabularr is working it out again, sorts
  after every other file in both directions. `MediaTableService` sets
  `MediaQueryState::$waitingSortSql` only while some file waits for that column, and
  `MediaTableOrdering` then puts the test first in the order and leaves the sort indexes, so the
  order costs what it did before once no file waits. MEDIAINFO_READS.md "Values Tabularr works out"
  lists the columns.
- Text compares under `NOCASE`, or under `NaturalCollation` when `ui.table_natural_sort` is on, for
  files, folder paths, title names, and text values alike. Only the natural collation reads a run of
  digits as a number.
- A title's name is `TitleSetMaterializer::nameSql()`: `media_titles.title` without its leading
  punctuation and then without The, A, or An, or the last segment of `title_path` where no source
  named the title. No source's sort title feeds it. `mediamanager_title.title_sort`,
  `nfo_title.title_sort`, and each media server's `title_sort` are columns of the title, and sort
  titles as any other column does.
- A folder's path keeps its articles, so Folder view and the Posters view can order one library
  differently.
- Inside a title `TitleCards::showsTitles()` is false, so its files show as Folder view does, in
  the preset of the other views, and `folder_sort` applies. The title's own folder sorts first,
  because its path is a prefix of its season folders' paths.
- `file.file_type` sorts by the extension, through `MediaTableOrdering::indexedSortKey()`, because
  the type's name is the extension in capitals and a word, so the two orders agree and the sort reads
  the extension's own sort index rather than working out a name for every file. Only a file with no
  extension differs: its type is File, and it sorts first, as the empty extension does.
- `entry.volume_plus_entry` sorts episodes as one number, `EpisodeOrdinal`, season before episode.
- A coded column, one whose values `FieldValueNames` names, sorts by the names through
  `FieldValueNames::sortSql()`, so TMDB's series types order as Documentary, Miniseries, and Reality
  rather than by their codes.
- `FlatSortPlanBuilder` pages an unfiltered flat table by a key read once per title, volume, entry,
  or file row. A file with no such row takes the key `FlatSortPlan::noSourceSql` reads, which is the
  value the ordinary sort gives it, such as 0 for a count, so the plan's segments place those files
  where that value sorts and the files with no value at all after every value.

## The Posters view

The Posters view shows one card per title that has a file the table's filter, search, libraries,
and path match. `PostersGrid` is a `MediaGrid` that draws cards, so the blocks, the store, the
selection, the keys, and every feature bound to a grid are the same code.

- A card is a folder row whose ID and path are its title's folder, with the title's own values in
  its `attrs`. A selection, a menu, a task, and a run's total therefore read it as Folder view's
  folder, the filter included. Two folders of one title are two cards, and each names the part of its
  folder that differs, which `DifferingFolder` finds.
- `perLine` cards stand side by side in a line. A line is the row of the geometry: `topOf()`
  gives a card's line, and `rowsInView()` the cards of the visible lines. Every card of a list has
  one height, and an album's square stands at the foot of a movie's frame. A list of albums alone
  has square frames. A size is the poster's least width, 104, 144, or 200 pixels.
- A name takes one line or two and the rest of the card follows it, so the spare line stands at the
  foot. `breakName()` gives a word wider than a line a place to break, so no line holds a letter or
  two of one.
- The cards are elements, because the browser decodes and scales a poster better than a canvas
  does. They take no pointer events, and the sticky layer they stand in is the grid's surface. One
  spare line above and below keeps its cards, so about 70 are in the page at 1440 pixels.
- A strip inside the layer moves by one transform a frame. It starts again near the cards when a
  scroll moved more than 400 lines, so no offset grows past what a transform holds exactly.
- A frame that jumps is judged by the cards in view, because the blocks asked for ahead of two
  jumps overlap.

### Its blocks

`view=posters` sets `MediaQueryState::$postersView` and leaves `view` at `folder`, so every statement
but the block's own reads the table as Folder view does. `TitleCards::showsTitles()` decides what a
request shows. A path inside a title shows its files as Folder view, and the chosen view stays
Posters. A library's own folder shows titles, though a title kept loose in it has that folder.

A title kept as one loose file has that file as its path. Its card is marked `loose`, is never asked
about as a folder, and opens through its title's place.

`TitleSetMaterializer` keeps the titles a view shows in TEMP tables of the worker's connection, in
the order they sort by, and a block reads 200 positions of them. `SharedTitleSets` stores each set it
builds in `runtime.cache_title_sets` and `runtime.cache_title_set_positions` as well, so a worker that
has no set of its own reads the stored one rather than building it again. FrankenPHP runs two workers
or more, and the page and the grid's first block often land on two of them, so before the sets were
stored each worker built the set, and a restart or an idle spell left the next visit to build it from
a cold disk. A stored set holds by the same rules as a worker's own, below, which read change counts,
the stamp of the files, and when the set was built, and all of those are the same in every worker.
Runtime.db keeps two sets of each view, the newest of `TITLE_SETS_SHARED`, 8, views, so a block that
read the set a newer build replaced reads its titles to the end.

Both workers often find no set at once, so a worker builds a set under its filter's lock, which
`SharedQuerySets::alone()` takes, and the other waits for it and then reads the set the first one
stored rather than build it too. A request that waits past `FolderCountLock::WAIT_SECONDS` builds the
set itself, because the view has no other way to list its titles. The matches of a filter and the
values of a column a set is ordered by are stored for both workers as well, in `SharedQuerySets`, so
another sort on the other worker orders the stored matches, and the other direction reads the stored
values, as a worker's own set does.

- A set is read while nothing was written to the database, and while a write changed none of the
  tables its fill read, when each of them has a change count, as FILTERS.md "Kept match sets"
  says. A sort that is prepared ahead, as a slow one is, reads values that `PreparedSortFiles`
  stores with the change counts they were read at, so its set is kept on those counts too.
- A block of an open view reads its set for `TITLE_SET_BLOCK_SECONDS` after a write, so a scroll
  keeps its order. A fresh view reads the change at once.
- A view with no filter and no search reads its set for `TITLE_SET_STAMP_SECONDS` while no file of
  its libraries changed, whatever else was written.
- Another sort orders the kept matches again and matches nothing, and the other direction reads no
  value again, on either worker. A worker keeps `TITLE_SETS_KEPT`, 2, sets, and runtime.db the
  matches of `TITLE_SETS_SHARED`, 8, filters and the values of `TITLE_VALUES_SHARED`, 4, columns.
- The first cases of `nameSql()`, whose rules [Sort order](#sort-order) gives, look at a name's
  first letters alone, which keeps the sort as fast as one by the whole name.
- The match that counts each title's live files reads `idx_media_files_item_live`, which holds the
  media item of each live file and the column that makes it live, about 13 MB on a library of more
  than 500,000 files. Without it SQLite read every row of `media_files`, 320 MB, and the first visit after
  an idle spell took 9 seconds where it takes 1. `PostersSetPlansOnLiveStatisticsTest` holds the
  plan of every statement of the build on the statistics of such a library.
- A set built again after a file changed reads its matches from the view `KeptFolderViews` keeps of
  its filter, each title a folder of its files, which is first brought up to date from the files
  the journal of changed files names, so only the order and the store run again, about 0.1 to
  0.15 s on a library of more than 500,000 files where a full match takes 0.35 to 0.57 s with the database
  in memory and 1.1 to 1.2 s with the disk cache dropped. The view is kept as a Folder view is,
  built as a task run starts when a page read it in the last day, or while a run runs, so a view
  no run built is matched as before. A view with a search, a folder, or a rule on a title's own
  fields is not kept, because its filter reads the title a second time, which the journal cannot
  keep. `TitleCardRepositoryTest` holds that a kept set lists what a full match lists after each
  kind of write a scan makes.

On a library of more than 500,000 files, two workers on a Debian guest, the first visit
after a restart with the disk cache dropped takes about 1.8 s when the set is built and 0.8 to 1.2 s
when it is stored, and the grid's first block on the other worker 0.2 to 0.3 s. With the database in
memory the page takes about 0.27 s and a block on the other worker 0.06 s.

### Its strip and its sort

The headers are the five fixed columns of `PostersViewColumns`, Title, Year, Date Added, File Count,
and Total Size, then the column preset's. `posters_column_preset` holds it, apart from `column_preset`,
which a step into a title goes back to. A preset column whose title value is a fixed column's shows
only in the fixed place. `PostersHeader` names them and marks the fixed ones `data-posters-fixed`, which
the header menu and a header drag leave alone. The columns belong to the view, not to the cards, so a
change of what a card draws leaves them as they are. No value is drawn. A preset's change and a sort column that leaves the preset
go on with the preset's own sort, or with the title, which `MediaTableContextResolver` decides.

`TitleColumnValues` gives each title one value of a column. A column of the title has the title's
own. A column of files or tracks has the value all the title's counted files share, and none where
two differ or one has none. Size and duration are the total, and a file's added and changed dates are
the newest. Counted are the live files that carry media and are the title's own, so no subtitle, extra,
or picture makes a value mixed. A filter changes no value. A title with none comes last both ways. A
column that differs from file to file by nature sorts nothing, and its name is gray. So do the columns
`PageResolvedFields` names, the Not Sent by Tabularr columns of the Plex groups, which
`PlexNotSentColumnResolver` fills, and the Title group's Episode Order, which
`TitleEpisodeOrderColumnResolver` fills, because each is filled after the page is read and no SQL has
its value.

- Most columns are read by the request that sorts, once for the set's table of values.
- A column `isSlow()` names takes seconds, because it reads a projection per file. A table request for
  one answers with `X-Table-Sort-Pending` and no rows. `app/table-sort` then posts
  `/ui/media/table-sort` with the table's parameters and fetches the table again.
- `TitleSortValues` reads such a column `TITLE_VALUES_STEP` titles at a time, and `PreparedSortFiles`
  writes the values to `runtime/title-sorts/`, with the change counts of what the steps read on the
  file's second line, so either worker sorts by them and keeps the set it fills from them while
  those counts hold. Between two steps it looks whether the page
  ended the sort, which a new table request and leaving the page do. One such request runs at a time
  across the workers, and a second is told it is busy and asks again, so one of two workers always
  answers the pages.
- A new sort reads the values again once a file changed or after `TITLE_SET_STAMP_SECONDS`. A view
  open in that sort goes on with them for `TITLE_VALUES_KEPT_SECONDS`.

On a large library a sort by a column of a title's row takes 0.2 s and by a track
column 1.7 s the first time. The slowest, a media server's library, takes 8 s on Linux.

### Its posters

A block says where each poster is and whether the artwork cache holds it. `PosterQueue` asks for
the posters of cards that rested on screen, four held ones at once and one the server has to fetch.
A card that leaves the screen cancels its request.

Once no card on screen waits for its poster, `lookAhead()` asks for the next screen's posters, the
screen below or, after a scroll upward, the one above, which `postersAhead()` lists from the
grid's rows. It asks only for held posters, the ones whose address carries a version, so a
poster the server has to fetch from its source never takes a PHP worker for a card nobody sees.
It asks two at a time with `priority: "low"`, after the same rest as the cards on screen, so a
fling asks only where it stops, and a new screen cancels what the last one asked ahead. Each
answer is decoded and kept in the `PosterMemory`, so the card shows it in the frame it is drawn.

The page remembers every poster it has shown in a `PosterMemory`, keyed by the poster's address, so
`showPoster()` shows a remembered one at once, without the queue, the rest, or a request. A card
that scrolls away and comes back therefore shows its poster in the frame it is drawn, and so does a
grid built again in the same page for another library, filter, or sort, because every grid of the
page shares the one memory. A held poster's address carries `&v=` with the time its file was
written, so a changed poster has a new address and the memory never shows the old picture for it.

An address without a version is the address of a poster the server is about to ask its source
about again, and it stays the same when the picture changes. The memory keeps such a poster with
the list of rows that showed it, which `showPoster()` passes as the look, and shows it only for
that list. A card that scrolls back belongs to the same list and shows it at once. Rows the
server sent anew are another list, so their card asks the server, which is how the changed
picture arrives, and the answer replaces the remembered one.

- The memory holds at most `REMEMBERED_BYTES`, 64 MiB. A poster the artwork cache holds is 500 pixels
  high and 63 KB at the median, so that is room for about 1,000. The least recently shown poster is
  given up first, and its object address is revoked only once no card shows it, because revoking it
  under a card would leave a broken picture.
- A retired card and a stopped grid let their posters go and revoke nothing. A picture that was
  still decoding when its card left is given up, and an answer the browser cannot decode is never
  remembered.
- The page gives every poster up on `pagehide`, unless the browser keeps the page for its Back
  button.
- A recorded miss, a 404 whose address carries `&v=n`, is no poster, so a card without one asks again
  when it comes back, and the browser's cache answers it for the miss's lifetime.

`MediaArtworkController` answers an address with a version with `public, max-age=86400`, and
`Response::send()` withdraws the `Expires` and `Pragma` headers PHP's session adds, because Chromium
asks the server again for an answer with `Pragma: no-cache` whatever its max-age says. A poster the
page has given up, or one a new page asks for, then comes from the browser's cache without a request.

A held poster is answered at once. One to fetch takes `PosterFetchLane`, one lock across the
workers that the detail panel's pictures and cast photos take too, and a request that finds it taken answers 503 with
`Retry-After`. Two workers then always leave one for the pages, however slow the source is. A card
asks again after 1.5 s, doubled at each refusal in a row up to 12 s and spread a quarter either way, so
many tabs ask less often and not at once. After a request that got no answer, as while Tabularr starts again, the
page asks for no poster until such a wait is over, and then asks for all of them again. A title with no poster, or none yet, shows its initials on a
tone of its name, and so does a card whose answer the browser cannot decode as a picture, because
the card shows its image only once `decode()` succeeds.

`app/title-lanes` asks which title the files of a run belong to. A request that fails says nothing of
them, so it asks again after 2 s, doubled up to a minute.

### Its place

A step into a title makes the title the place, and the filter and the search stay. It writes the line
in view, the offset into it, and the entered title into the history entry it leaves, and the path
bar's own list keeps the same. The browser's Back and the bar's draw the view at that place with that
card in focus. The bar's list starts with the place the page opened on, and a step of the browser's
own history moves along it. A resize that
changes how many cards stand in a line keeps the first one in view.

## Folders by a column

Folder view opens with the folders by name, whatever the preset's sort. A click on a header sorts the
folders and the files in each by its column, and the next click turns both. `folder_sort` and
`folder_dir` go with the request, and the history entry holds them, as it holds the files' sort. A
column of more than one value for a folder, such as `Filename`, takes the folders back to their
names, and so does the chip of the path bar, which leaves the files' sort. `MediaTableContextResolver`
drops a `folder_sort` the shown preset has no sortable column of.

A folder's value is the one the files it lists share: the live files of exactly that folder that the
filter leaves, which its count pill counts. `FolderColumnValues` gives it by the rules of
[a title's](#its-strip-and-its-sort), so a subtitle, an extra, or a picture makes no value mixed and
has none to give, while the total size counts every listed file. A season's columns count too. A
folder with no value comes last both ways, by name.

- `FolderSetMaterializer` keeps the folders' values and their order in TEMP tables of a worker's
  connection. The order's key is the position of each folder's header, so a block is a seek. It is
  kept and dropped as a title set is. The other direction reads no value again. An order whose
  values were read at change counts is also stored in `runtime.db`, so the other worker reads it
  while none of those counts moved, and one worker puts the folders in order while the other waits.
- The size and the duration are read by the request that sorts. Every other column that is read file
  by file is prepared as a slow title sort is, `FOLDER_VALUES_STEP` files at a time, so the other
  worker's first block reads the file rather than the library.
- The order by name never comes here. It stays the interleaved pager's.

The row's values are no part of a block, so opening and scrolling wait for none. Once scrolling has
rested for 120 ms, `app/folder-values` posts the folders in view to `/ui/media/folder-values`, at most
`FOLDER_VALUES_MAX`, one request at a time. A folder whose rows came again or one of whose files a
live update replaced is asked again, and keeps what it shows until then. `MediaGridRows::folderCells()`
draws each as the cell of one of the folder's files, with the request's styles, in the probe's
`folder-value` context. The name stands in the first column, or in as many as `FOLDER_NAME_MIN` takes,
and never past the view's edge. It gives up its first folders before its own end, and its badges stay.
Show Folder Values (`ui.folder_values`), which is off by default, turns all of this on: the media
table wrapper carries it as `data-folder-values`, and while it is `0` `app/folder-values` binds
nothing to the grid, so no request goes out and the grid's `folderValues` stays null, which draws
each folder's name across the row as Tree view does. The switch fetches the table again, because the grid binds the values as it is built.

A style reads a folder's value as it reads a file's. A style that reads a file beyond the value, by an
Only When group or a date's group, marks the value only when it marks every file the value stands
for: each counted file of a shared value, the counted files with the newest date of a newest one, and
the counted files of a total. The total size adds up every listed file, but a subtitle, a picture, or an
NFO has no media field to match, so the files it stands for are every listed file only in a folder with
no counted file.
`FolderValueRepository::valueFiles()` reads those files when the visible columns carry such a style,
and `StyleEvaluator::valuesStandFor()` takes them. `MediaGridRows::folderCells()` wraps a cell that
holds a style's mark, `.style-deco` or `.style-shape`, in `.folder-value-styled`, and `table.css`
keeps that whole cell, its text included, at a file row's colors under every Folder Row Style, so
only a value no style marks takes the folder's look.

A column can show one word on every folder row in place of what the files share, as File Type shows
Folder. `FolderColumnValues::folderWord()` names it, the header cell carries it as
`data-folder-word`, and the grid draws it on each folder row. Such a column never sorts the folders,
because every folder has the same word. The grid draws a style's text in the shade of the folder row's hover and
selection, as on a file row.

A reload of Folder view keeps the place most rows in view moved to rather than the top row's, because
a changed file moves its whole folder.

On a large library, opening and scrolling by name take as long as without all this. A
first sort takes 0.8 s by size and 2 s to 3.6 s by another column, its other direction 0.3 s, and a
block of it 0.05 s to 0.1 s.

## Reconciling after a change

`grid.reload({anchor})` fetches the visible blocks again and counts the rows again, for rows
that changed. The rows on screen stay drawn until their blocks arrive. One row keeps its place
on screen: the row the caller names, else the hovered row, else the focused row, else the top
visible row. A reader's scroll before the blocks arrive gives the anchor up.
[LIVE_ROW_UPDATES.md](LIVE_ROW_UPDATES.md) covers the events that cause a reload, and the
anchor a live update names.

`grid.reloadAfterRemoval()` serves rows that left or came, because two thousand of them above the screen
put every row on it blocks further up or down, where a plain reload would not find its anchor. It first finds the
block that holds the row to keep, the top visible row or the next one that stayed, and draws nothing
until that block is there, so the page shows no other place in between. Folder view reads the row's
place from the list of its folders. The other views look in the blocks before the old one after rows
left, and after rows came in the block the row is in when all of them came above it and then in those
after the old one, at most `ANCHOR_PAGES_MAX`, 10. When no row of the screen is found, a plain reload takes over.

A reload's total is the server's fresh count, which a removed row shrinks. Between reloads the
grid keeps the larger of its own total and a block's, because a scroll never changes which rows
match.

## Hover, focus, and the mirror

Hover waits until the pointer rests for `HOVER_REST_MS`, 120 ms, so rows sliding under a still
pointer repaint no highlight while the table scrolls. A path crumb under the pointer is drawn
on its pill in the accent color, from the box its compiled link op carries, as table.css drew
the crumb's `:hover`. A right-click on a folder row opens the menu of the row's own folder,
whichever crumb is under the pointer. The focused row is keyed by file ID or
folder path in `app/row-focus`, and the keys move it by index through `app/grid-keys`.
`app/grid-mirror` holds the header and the visible rows as text in an offscreen
`role="grid"`, with `aria-rowcount`, `aria-rowindex`, and `aria-activedescendant`, for screen
readers. It is built again once scrolling settles, never in a frame.
