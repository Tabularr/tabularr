---
covers:
  - src/Realtime/RowMutation
  - src/Library/Scanner/RowUpdatePublisher.php
  - src/Library/Scanner/MercureRowUpdatePublisher.php
  - src/Library/Scanner/NullRowUpdatePublisher.php
  - src/Library/Scanner/RowUpdatePublisherFactory.php
  - src/Tasks/Batch/Progress/TaskRowMutationDispatcher.php
  - src/Web/Presenters/RowLaneState.php
  - web/assets/js/app/row-mutation.js
  - web/assets/js/app/detail-panel.js
  - web/assets/js/app/selection-band.js
  - web/assets/js/app/grid-pending.js
  - web/assets/js/app/grid-removal.js
  - web/assets/js/app/row-status.js
  - web/assets/js/app/row-focus.js
  - web/assets/js/app/folder-task-totals.js
  - web/assets/js/app/title-lanes.js
  - web/assets/css/app/row-status.css
  - src/Web/Presenters/ListRowsRead.php
---

# Live Row Updates

The media table changes its rows in place while a scan or a task runs. The server publishes
row events on the `/media/rows` topic, and the canvas grid fetches the rows that changed or
reloads the rows on screen, and draws each file's task state in its status lane, with no table
render. [VIRTUAL_SCROLL.md](VIRTUAL_SCROLL.md) covers the grid. A row update changes the rows it
names and nothing else, because the page stays where the person left it, as CODING_STANDARDS
"The page stays where the person left it" says for every page.

## Events

| Topic | Event | Payload | Effect |
|---|---|---|---|
| `/media/rows` | `row.mutation` | `action`, `media_file_id`, `media_file_ids`, `old_media_file_id`, `scan_job_id`, `task_job_id`, `left_folder`, `new_folder` | Rows change |
| `/media/rows` | `file.scanning` | `media_file_id`, `task_job_id` | The row turns `scanning` |
| `/media/rows` | `file.status` | `status`, `lane`, `reason` or a task's `reasons` by file ID, `file_ids`, and `task_job_id` or `scan_job_id` | Many rows take one status |
| `/tasks` | `task.progress` | A run's status, percent, log line, and file in flight | The row of the file in flight runs, and a run's end settles its rows |

The browser routes each event to its row by file ID. Every Media Table page subscribes to
`/tasks` and `/media/rows` by exact name, because the Mercure hub drops an update for a
subscriber that names a URI template. [MERCURE_HTMX.md](MERCURE_HTMX.md) holds the full topic
and event map.

## Row actions

`RowAction` names every row change, and `RowMutationEvent` carries one through its factory
methods.

| Action | Change |
|---|---|
| `replace` | The row of `media_file_id` is drawn again |
| `replace_many` | The rows of `media_file_ids` are drawn again |
| `insert` | A new row enters at its sorted position |
| `remove` | The row leaves |
| `add_remove` | A new row replaces the row of `old_media_file_id` |
| `insert_many` | Several new rows enter in one pass |
| `add_remove_many` | Several new rows replace one old row |

`RowMutationPublisher` builds and publishes every row mutation to the topic its caller names,
and logs the result. Status events stay separate from `row.mutation`, because a status changes
a badge and fetches no row.

## Producers

- A library scan publishes through `RowUpdatePublisher`. `LibraryScanner` defaults to
  `NullRowUpdatePublisher`. `LibraryScanSystemTask` and `LibraryScanCliRunner`, which reads
  `--row-updates-job` from `bin/library-scan.php`, install a `MercureRowUpdatePublisher` from
  `RowUpdatePublisherFactory` for every scan job.
- `MercureRowUpdatePublisher` publishes `file.scanning` and each row mutation at once, and
  batches `file.status` into one event every
  `SettingsRegistry::MERCURE_ROW_UPDATE_BATCH_FLUSH_INTERVAL_SECONDS`, 5 s.
- Past `SettingsRegistry::MERCURE_ROW_UPDATE_PER_FILE_THRESHOLD`, 5,000 added or updated
  files in one scan, it sends later updates as `replace_many` and later added files as
  `insert_many` on the same interval, at most 5,000 files an event. A batch that reaches 5,000
  files goes out at once rather than at the end of the interval, so a merge that announces the
  files of a whole library holds no more than one event's files at a time. That bounds a large
  scan's requests to the hub, which a first scan needs most, because it adds every file and
  waits for each publish. A row update never carries a status, because a file whose values changed is not
  a file the scan worked on.
- Files a walk hands over together through `RowUpdatePublisher::publishFilesInserted()` leave as
  `insert_many` at once, whatever the threshold says, and count toward it. One file handed over
  alone is an `insert`. Sent one by one, the first 5,000 files of a first scan kept a scan of
  60,000 files waiting 50 seconds on a machine with 2 cores, and the page reads the table once
  for them either way.
- The walk announces the files it added every `SettingsRegistry::SCAN_WALK_ROW_ANNOUNCE_FILES`,
  2,000, while it still walks, because each file is stored as it is found and a first scan of a
  large library walks for an hour. `LibraryScanner` announces the rest when the walk ends, and no
  file is announced twice, because the announced ones leave `ScanState`'s queue.
- `ScanEnrichmentRunner` publishes `file.scanning` as a file enters mediainfo, and
  `file.status` with what the read came to: `completed`, `failed`, or `idle` for a file that
  was read already or left before the read. `RowUpdatePublisher::STATUS_TEXT` is what the row then
  says the scan did. It runs the targeted media manager sync for the
  touched title folders, and only then publishes each touched file as updated, so the swapped
  row carries current data.
- A media manager, media server, or metadata provider pass, and the scan's merge, record the
  rows whose stored values changed in `ChangedRows`, at the level of the title, volume, entry,
  or file that holds them. A lane child's reach its parent in its closing summary.
  `ScanEnrichmentRunner` resolves them to live files and announces those after the final merge,
  a page of 400 at a time through `ChangedRows::eachLiveFilePage()`, so a merge of a whole
  library never holds the IDs of all its files at once.
  A row that was read again and held the same values announces nothing. A renamed tag or custom
  format counts as a change of the titles or files the pass read that carry it.
- Get Latest from All Plex Libraries and its twins, and Finish Media Server Reads, announce the rows of their
  `ChangedRows` through `ChangedRowsAnnouncer`. Read Missing MediaInfo announces each file it read. All name
  the run's job.
- Rebuild Title Metadata that changed a title publishes one `title.tags.changed` for the catalog, and every
  open Media Table reads its rows again.
- A task records each persisted change as a `MediaMutationFact`.
  `TaskRowMutationDispatcher` maps each fact's `MediaMutationKind` to one publish call in one
  exhaustive match.

| `MediaMutationKind` | Row action |
|---|---|
| `ContentReplaced`, `Renamed`, `Moved` | `replace`, or `add_remove` when the file ID changed |
| `Trashed`, `AuxConsumed` | `remove` |
| `SidecarAdded`, `IndependentAdded` | `insert` |
| `SplitIntoIndependent` | `add_remove_many` |

## Presence gating

`MercurePublisher` asks `CachedMercurePresence` before each POST. A row mutation fails open,
so it is published whenever presence is unknown and suppressed only when no Media Table is
subscribed. A row badge fails closed. A task with no open Media Table therefore sends no row
POSTs. A scan's `MercureRowUpdatePublisher` counts the row mutations and scanning badges
presence suppresses, and logs each count in one debug line per flush rather than one per file.

## Browser handling

`mercure.js` passes `row.mutation` to `handleRowMutation()` in `row-mutation.js`, which hands
it to the grid's executor, `executeGridMutation()`. The grid holds no row element to swap, so a
change fetches rows as JSON.

| Action | What the grid does |
|---|---|
| `replace`, `replace_many` | Fetches each row again when it is on screen, and when it comes into view otherwise |
| `remove` | Drops the file from the selection and takes its row out, with the folders it was the last file of |
| `add_remove`, `add_remove_many` | Moves the old file's selection, focus, and lane to its replacements, then reloads, or takes the old row out where the file left its folder |
| `insert`, `insert_many` | Reloads, and flashes the new rows as their blocks arrive |

- A burst of changes gathers for `GRID_MUTATION_DEBOUNCE_MS`, 150 ms, and runs as one pass.
- A pass fetches each changed row on screen from `GET /ui/media/rows/{id}`, up to
  `GRID_ROW_FETCHES_MAX`, 8. More than that reloads the visible blocks instead, which is one
  or two requests rather than one a row. At most 4 row requests are in flight at once.
- `GET /ui/media/rows/{id}` is `MediaTableController::gridRow()`. It reads the row through
  `MediaTableService::fetchSingleRow()` and builds it with `MediaGridRows`, as a block builds
  its rows, so a fetched row matches a freshly loaded one. A file the library no longer holds
  answers `row: null`.
- A fetched row that no longer exists, or whose filter match changed, reloads instead,
  because the row count, the footer's matches, and the folder's match badge move with it.
- A reload keeps the context menu's row in place while a menu is open, and otherwise the
  hovered, focused, or top visible row, as `grid.reload()` decides.
- A replaced row flashes when it arrives. A folder row does not.
- Rows that arrive while the empty state covers the table, such as "No files match your
  filters", fetch the table, because a reload draws them behind the empty state and only a table
  swap takes it down. `fetchTableIfRowsArrivedUnderEmptyOverlay()` in `table-layout.js` does it
  from the grid's `onRows()`, so rows the filter still does not match leave the empty state as it
  is.
- The tree view's grid lists its rows rather than paging them, so a change there lists the
  folders of the changed rows again.
- A row arriving while the scanning overlay shows fetches the whole table instead, so the
  row does not land behind the overlay.
- `refreshActiveTaskResultRows()` fetches the held rows of a task result view again when a
  `file.status` event belongs to the run that view shows.
- Each time live updates open, the first time included, the grid reloads the rows on screen,
  because the hub replays nothing a tab missed while its connection was down, and a rename that
  ended then would leave the files' old names. A page's first block comes in its own HTML,
  which the server read before the page's live updates opened, and they usually open before the
  grid is built from it, so a grid built after they opened reloads once it is built. The reload
  is one or two block requests, and the rows on screen stay drawn while it runs.

### An emptied folder

A table with folder rows shows a folder for as long as a file of it is listed, and the page may hold
the folder's row and none of its files. So an event of a file that left its folder names that folder in
`left_folder`, the folder of a library it came to in `new_folder`, and the run in `task_job_id`. A
library scan names the folder of each file it found gone, and no run. A file moved to a folder outside
every library has no new row, so it is a `remove`.

While the run works and its folders show how far it is, as [Folder totals](#folder-totals) says, the
files' rows leave and the folders stay: `holdUntilRunEnds()` in `grid-pending.js` gathers the run's
files and folders, and the run's end takes them out in one change. The folders of a run that shows no
totals, because it is too large or the page follows five others, and those of a scan leave at once.

`removeRows()` in `grid-removal.js` makes every such change, and three things hold for it:

- The reader's place stays. A paged grid reloads through `reloadAfterRemoval()`, as
  [VIRTUAL_SCROLL.md](VIRTUAL_SCROLL.md#reconciling-after-a-change) says. The tree lists the emptied
  folders again and, where one holds nothing now, the folder above it, up to the first that still
  holds a row. Past `FOLDERS_LISTED_SINGLY`, 8, it lists the folders above them once for all.
- A focused row that went hands the focus to the next row that stays, or to the nearest one before it.
- No row goes under the person's hand. While rows are dragged, Shift is held to check a range or the
  range's rows load, or the context menu of a row that may go is open, the change waits, and what comes
  meanwhile joins it.

Rows that came, as an undo brings the folders back, go through `removeRows()` too, with nothing to take
out, because two thousand folders that return above the screen move the reader's place as far as those
that went.

What stays is what a page opened now shows, because the server lists the rows again: a folder that
holds a file that failed, was skipped, or lies in a folder inside it keeps its row.

### The media panel

Each pass names, in a `media-rows-redrawn` event on the document, every file the burst changed,
removed, or replaced, with the file that replaced each one, once for the pass however many rows it
names. `detail-panel.js` reads it and fetches the open panel again when the pass names the file the
panel shows, or for a title's panel a row of that title the grid holds or the title's folder in
`leftFolders`, the folders that files left and those above them, so a sync that changes the
selected film's title or lets it go from Radarr shows in the panel without a new click, and a pass
that names only other rows asks for nothing.

- The answer is patched into the panel with `app/dom-morph`, so the panel keeps its open tab, its
  scroll positions, and the focus, and shows no loading state. `carrySheetState()` in
  `media-panel-sheet.js` writes the open tab and the filled parts of the open pane onto the fresh
  render first, and `refreshFilledParts()` then fetches those parts again and patches them in place.
- One refresh runs at a time. The passes that name the row while it runs ask for one more after it,
  so a sync that redraws the row many times asks for the panel once at most for each change.
- A panel the person changed while the request ran, by clicking another row or closing the panel,
  takes no answer. A file replaced by another, as `add_remove` says, moves the panel to the new file.
- A file or title the library no longer holds answers 404, and the panel closes as
  `closeDetailPanel()` closes it. A failed request keeps what the panel shows.
- With several rows checked, the selection band shows and the detail panel is hidden, so the
  detail panel fetches nothing. `selection-band.js` reads the same event and, when the pass names
  a checked file, a file checked by itself, a file inside a checked folder, or any file while every
  matching file is checked, reads the band's count and size again with the summary request the
  selection itself makes, `rereadSelectionSummary()` of `app/selection-summary`, and fetches its
  open Files or Totals tab again. It draws both at once, so the size line and the tab always
  agree, and patches the tab in place with `app/dom-morph`, so the tab keeps its scroll position and
  the focus. It runs one summary request and one tab fetch at a time, with one more of each after
  them for the passes meanwhile, and takes no answer once the selection changed. A failed request
  keeps what the size line or the tab shows, and with no tab open the summary alone is read again. With the media panel hidden, the detail is still brought up to date, so it shows
  what is true when it is shown again.

A rename, a move, or a trash marks its rows pending in the grid's row store as it launches, in
`app/grid-pending`, so a moved or trashed row leaves the table and a renamed one shows its new
name at once. The live update that names a row, or the end of the task, fetches it again, and
the fresh copy ends the mark.

## Status lane

Each file row draws its status lane in its select cell. Folder rows have none.

- The task state lives in the grid's row store, keyed by file ID, as `lane`, `taskJobId`,
  `taskLabel`, `taskIcon`, and `taskReason`. `row-status.js` reads and writes it through `GridLaneRow`,
  under the attribute names a row copy carries. The server's facts arrive in the row's
  `attrs` as `placeholder` and `filter_match`, and every row arrives idle. `missing` and
  `stale` arrive once scrolling rests, from Check Files on Disk, as
  [VIRTUAL_SCROLL.md "Files on disk"](VIRTUAL_SCROLL.md#files-on-disk) describes.
- The lane draws the highest state that applies, in the order `failed`, `running`, `queued`,
  `awaiting-scan`, `missing`, `deferred`, `blocked`, `updated`, `unchanged`, `match`, `stale`.
  `RowLaneState`, `row-status.js`, and `row-status.css` keep the same list, and
  `RowLaneStateTest` holds the three to it.
- A status belongs to the run that reported it. `applyRowStatus()` takes the run's job ID with
  the status, stores both with the run's name, and changes nothing for an event that names no
  run. The hover text and the log a click opens are therefore always that run's.
- Within a run a status only moves forward. `canApplyRowStatusTransition()` refuses a move out
  of a final state, so a late event cannot put a finished row back to running. A later run
  takes the row over, and a run the page saw end takes over none.
- A run that has no result for a file gives the row back what it showed before that run. A row
  a launch queued keeps its earlier result until then.
- `task.progress` runs the row of `current_media_file_id` and no other, because neither a count
  nor the table's order says which files the run has reached. The run's end leaves a row with a
  file result as it is and clears a row the run never reached. The file in flight takes the
  run's own end when it completed or failed, and clears when it was canceled or only some of
  its files failed.
- A task state draws the run's own task icon in every state, from `queued` to `failed`, and the
  state shows in the chip's fill and its hover text, as
  [STYLE_GUIDELINES.md "Task status lane"](STYLE_GUIDELINES.md#task-status-lane) sets out. The
  icon is the task's, which `task.progress` carries as `task_icon`. A state's own glyph is drawn
  only while the page does not know the run's task, and for the states no task draws, `missing`,
  `awaiting-scan`, `match`, and `stale`.
- `blocked` is a file the task would have worked on and something stopped it, apart from one that
  needed nothing or that an option left out. Its hover text starts with "Blocked."
  `BatchItemProcessor` asks `BlockedReasons`, as
  [TASK_FILE_REPORTS.md "Blocked reasons"](TASK_FILE_REPORTS.md#blocked-reasons) describes.
- The lane's hover text lists every state in that order, and `app/grid-tooltips` shows it
  beside the cell. A label grows out of the chip for 1.5 s when a run reaches the file, has done
  something there, or fails there, and when the pointer comes over the chip. It is the task's name
  until the run has a result, and then what the run did, such as "Converted MP4 to MKV". The hover
  text ends with "Select to see what the task did."
- A click on the chip opens a small card beside it, one at a time, which
  `GET /partials/task-file-card/{jobId}?media_file_id=&lane=` draws from the run's own row in its
  file history. `TaskFileCard` says in plain words what the run did to that file: the task, when
  the run ended, the result with its reason, the old and new name of a renamed file, and the
  report's tags. Open the Task Log at its foot opens the run's log, and Open Task Log under the
  row menu's View opens it too.
- While a filter narrows the table, a row whose `filter_match` is false is dimmed. A fetched
  row keeps the old mark when it carries none, which is what the server sends for a season or
  title field. A row that matched and comes back unmatched is marked as one that stopped
  matching, which only the browser can tell. `carryGridFilterMatch()` decides both.
- A card of the Posters view shows the highest state of its title's files. The page holds none of
  their rows, so `title-lanes.js` asks `POST /ui/media/title-folders` which title each file with a
  state belongs to, at most 500 files a request and each file once. A request that fails is asked
  again after 2 s, doubled up to a minute.
- `row-status.js` keeps each file's task state for the page's life, capped at the 20,000
  files it reached last. A page reload starts empty.
- Each time live updates open, `row-status.js` asks `GET /ui/tasks/{id}` about each run that rows
  still show queued or running, and settles the rows of a run that ended meanwhile as its end
  would have, because the hub replays nothing a tab missed. A run that is gone settles as
  canceled.
- `row-focus.js` remembers the focused row by file ID or folder path. A replaced file passes
  its focus and its selection to the files that replaced it. A row that left hands its focus on as
  [An emptied folder](#an-emptied-folder) says.

## Folder totals

`folder-task-totals.js` draws a run's count on each folder row, such as "Edit Tracks 3 of
5", from `POST /ui/tasks/{id}/folder-totals`. The server counts the run's files in
`runtime.job_files` per folder, or per subtree in the tree and Posters views, because a folder row
stands for files the page may never have drawn. The page follows at most 5 runs, asks again at most
every 2 s while a run's events arrive, asks for the folder rows each block adds, and asks each run
that still works again each time live updates open, so an end the page missed reaches the folders. A run
over `SettingsRegistry::FOLDER_TASK_TOTAL_MAX_JOB_FILES`, 20,000 files, shows no totals. A card shortens the
task's name and never the count.

## Lists the server draws

A list the server draws as HTML, such as Staged Files, has no grid to fetch rows into, so a
message that names the rows it is about has the page read only those rows, in a read of the same
partial that sends the IDs of the rows the page holds. The server draws in full each named row and
each row the page does not hold, and stands in for every other row, as
[MERCURE_HTMX.md](MERCURE_HTMX.md) says of `data-morph-same`, so the page keeps the rows it has
and puts each drawn row where the person's search, filter, and sort place it.

- `StagedOutputNotifier::changed()` takes the IDs of the staged rows a run staged, changed, or
  took out, and `staged.outputs.changed` carries them in `ids`. Staging, Reject, Accept, Return to
  Staged Files, and an edited copy name their rows, and a run that ended with an install left
  unfinished names none.
- `mercure.js` gathers the IDs of the messages it holds back into the one event it raises. A message
  that names no rows, and a tab that was hidden, make the event name none.
- `staged-files.js` sends the gathered IDs as `changed` and the page's rows as `shown` with a read
  that a message caused. A filter, a page, a page size, a sort, the connection's return, an answer
  that stood in for a row the page lacks, a message that named no rows, and messages that named
  more rows than the page shows each read the whole list. `ListRowsRead` decides which rows the
  answer draws, and `StagedOutputRepository::waitingPageIds()` reads the page by ID, so only the
  drawn rows are decoded and checked on disk.

The other lists a live message reads again, such as the settings lists and Metadata Matches, read
their whole list, because their messages name no rows and come seldom.

## Scan This Path

`MediaTableService::fetchSearchSuggestions()` adds a `scan_path` suggestion when the search
text is a path that exists and lies inside a library. Picking it posts to
`POST /ui/media/scan-path`, which checks the path again with `PathGuard::isAllowed()` and
launches [Library Scan](../site/content/manual/system-tasks/library-scan.md) for that path. The page stays where it is, because the suggestion
names a scan and not a place, and a toast beside the search box says the scan started. Its Open in
Media Table button opens the tree view at the path, whose rows fill in as the scan's events arrive.
