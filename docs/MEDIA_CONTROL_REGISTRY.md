---
covers:
  - src/MediaTable/Presets/MediaControlRegistry.php
  - src/Web/Models/MediaQueryState.php
  - src/Web/Controllers/MediaTableController.php
  - src/Web/Presenters/JumpLinks.php
  - web/assets/js/app/control-registry.js
  - web/assets/js/app/library-view.js
  - src/Web/Services/LibraryViews.php
  - web/assets/js/app/bootstrap.js
  - web/assets/js/app/filters.js
  - web/assets/js/app/presets.js
  - web/assets/js/app/temp-filter.js
  - tests/Unit/MediaTable/Presets/MediaControlRegistryTest.php
  - tests/PHPStan/Rules/MediaTableStateMustUseRegistryRule.php
  - setting:ui.jump_keeps_filter_preset
  - setting:ui.jump_keeps_search
  - setting:ui.jump_keeps_temp_filter
  - setting:ui.top_search_all_libraries
  - setting:ui.tags_all_libraries
  - setting:ui.multiple_library_selection
---

# Media Table control state (`MediaControlRegistry`)

Every Media Table control is declared once in
`App\MediaTable\Presets\MediaControlRegistry::descriptors()`, and nothing else is the source of
truth. CODING_STANDARDS "Media Table control state (`MediaControlRegistry`)" states the
binding rule, and `MediaTableStateMustUseRegistryRule` enforces it. This document covers the
descriptor fields, the scopes, the state flow, the clearing rules, the steps to add a control,
and the traps of each control.

The controls are the detail panel, the view mode, the column, filter, and style presets, the
unsaved change to the column preset, the library, the search, the path, the page, the task
results, the work folder, the temporary filter, the Also Show mode, the comparison columns, the
task context columns, and the per-page count. Persistence is database-only, through the
`app_settings` keys `media_table.last_*` and `media_table.detail_shell_visible`. There is no
cookie or browser storage layer for a remembered control. An unsaved change to the column
preset is not one, and `column_draft` below says how the tab keeps it.

### Descriptor fields

Each descriptor is an array with these keys:

| Field | Type | Meaning |
|---|---|---|
| `key` | `string` | The unique ID `applyControl()`, the JS helpers, and the tests use |
| `domId` | `string` | The ID of the HTML element that holds the value |
| `queryParam` | `string` | The query string and POST body parameter |
| `settingKey` | `string\|null` | The `app_settings` key that remembers the value, starting `media_table.`. A `persistent` control has one, and no other does |
| `scope` | `ephemeral\|persistent` | See the scopes below |
| `gate` | `string\|null` | The `ui.*` setting that decides whether the value is remembered. A `persistent` control has one, and no other does |
| `multiValue` | `bool` | True for `library` and `styles`, whose comma-separated lists are stored as one string and persisted even when empty |
| `inShareableUrl` | `bool` | Whether `history.pushState` writes it into the URL. Only an `ephemeral` control may say true |
| `default` | `string` | The value applied when the gate is off or nothing was saved. An ephemeral control's default is also its neutral value, left out of fetch and shareable URLs. Persistent controls are always sent in fetches |

### Scope semantics

- `persistent` is remembered across sessions in `app_settings`. It is loaded by
  `applyUiSettingsToState()` on a fresh full-page load and saved by the `rememberedState()`
  POST. It requires `settingKey` and `gate`.
- `ephemeral` is session-only and is restored from the URL on page load through
  `restoreStateFromUrl()`. It is never written to the database, and its `settingKey` and
  `gate` are `null`. Only an ephemeral control may have `inShareableUrl: true`.

### How state flows (read this before changing anything)

The server load path is `MediaTableController::applyUiSettingsToState()`.

This restore runs only for a fresh full-page load, and never for an HTMX or JSON request. A
partial fetch describes an already-rendered page and uses the state carried in its request,
because reading shared database state during one would let another tab change the result
mid-session.

1. Iterates `MediaControlRegistry::descriptors()`, skips non-`persistent`.
2. Skips any control whose `queryParam` is already present in the request (user-explicit value wins).
3. Reads the gate setting. With the gate on, at `last_used`, it loads from
   `app_settings[settingKey]` and falls back to `default` when nothing was ever saved. With
   the gate off, the gate's own value is the choice, so it is applied directly, falling back
   to `default` only when it is blank. A `default` of `""` means apply nothing at all, which
   is right only for a control with no sensible first-visit value, as the `view` trap below
   describes.
4. Calls `$state->applyControl($key, $value)`. Only keys that are `MediaQueryState`
   properties are handled, and `detail_visible` is skipped here, because `index()` handles
   it separately.

The server save path is `MediaTableController::rememberedState()`.

1. A POST arrives at `/ui/media/remembered-state`.
2. It iterates the `persistent` descriptors and skips a control whose gate is off.
3. `detail_visible` is normalized to `'1'` or `'0'`. A `multiValue` control is always
   written, even when empty, and every other control skips empty input.
4. It upserts through `AppSettingsRepository::upsertRaw($settingKey, $value, 'string', 'ui')`.

The client-side `saveRememberedState()` snapshot makes these POSTs diff-based, so only keys
changed since the last save or full-page load are sent. The endpoint stays safe for a
partial payload and skips absent controls.

The JS read path is `control-registry.js`.

- `readControlValue(descriptor)` reads from the DOM element identified by `domId`. There are
  two special cases: `detail_visible` reads the `hidden` attribute, and a multi-value control
  such as `library` or `styles` reads the hidden input's raw comma-separated value.
- `writeControlValue(descriptor, value)` writes to the DOM. `detail_visible` sets or removes
  `hidden`, and `library` maps the `__all__` sentinel to `""`.

The JS collect helpers are imported from `app/control-registry`.

- `collectPersistedPayload()` builds the candidate POST body for
  `/ui/media/remembered-state`. It covers `persistent` controls whose gate is on, and
  always includes a `multiValue` control even when empty. `saveRememberedState()` compares
  it with the last known saved snapshot and posts only the changed keys. `fetchTable()` in
  `presets.js` triggers it.
- `collectRequestParams()` builds `URLSearchParams` for a table fetch. A persistent control
  is present whenever it holds a value, including a sentinel such as `__none__` and, for a
  multi-value control, the empty string, which is an explicit cleared or all state. A
  single-value control that reads `""` is omitted, because that means its DOM element is
  missing or uninitialized, and the server's settings-driven fallback has to apply. An
  ephemeral control is elided when it is empty or equal to its descriptor default. An XHR
  fetch is therefore self-describing and never relies on a server-side database restore.
- `collectShareableUrlParams()` builds the params for `history.pushState`. It covers only
  `inShareableUrl: true` controls and skips an empty or default value.
- A table fetch whose URL matches the current entry replaces it rather than pushing one. A
  switch of a control outside the URL, such as the library, a style, or a column preset,
  therefore adds no Back step that restores nothing.
- A table fetch uses `collectFilterParams()` from `app/presets` rather than
  `collectRequestParams()` directly, because it also strips `detail_shell_visible`,
  `preset_id`, and `_view_mode`, which are not table-query params.

### Multi-tab semantics

Remembered state is last-writer-wins on explicit control changes. Routine table fetches neither
read shared remembered state nor effectively write it, so one tab cannot alter another tab's
in-flight view. Reloading a tab or opening a fresh one still adopts the last saved state by
design.

A table fetch describes its own state, and both sides hold that.

- The client sends every persistent control on every fetch, so a tab at No
  Preset sends `filter_preset_id=__none__` rather than leaving the server to fill in what
  another tab saved.
- The server restores remembered controls only on a full page load. A fetch that left out a
  control and relied on the restore would show another tab's preset in this tab's rows.
- The selection routes keep the `library_ids` a request sends, and an empty one is every
  library. They are `/ui/media/ids`, `/ui/media/ids-in-range`, the all-matching
  `/ui/media/selection/paths`, and every route that reads its body through `SelectionRequest`.
  Only a request that names no library takes the remembered one.
- `saveRememberedState()` keeps the last saved snapshot and posts only the keys that differ,
  so a tab that only moves between folders writes nothing.

Each side alone closes the bleed between tabs. Both stay, so the next control whose neutral
value equals its default cannot reopen it. The fix for a tab-specific state is never a
per-tab store, because database-only persistence is a standing decision. `column_draft` is the
one exception. It holds an edit nothing has saved, which no other tab may see.

`applyDescriptorsToDom()` in `control-registry.js` writes every descriptor's default over
the DOM, and nothing calls it. Calling it at boot would overwrite the values the server
rendered from the remembered state.

### Places, lenses and view settings

Every Media Table control is a place, a lens, or a view setting, and each kind has its own
clearing rule. A place says where the table looks. A lens says what the table looks for. A
view setting says how the result is shown.

| Kind | Controls | What it answers |
|---|---|---|
| Place | `path` or `title`, `library`, `work_folder`, `task_results` | Where the table looks |
| Lens | `filter_preset`, `q`, `temp_filters`, and `additional_files`, which belongs to them | What the table looks for |
| View setting | `view`, `column_preset`, `posters_column_preset`, `column_draft`, `styles`, sort, `posters_sort`, `folder_sort`, `page`, `detail_visible`, `comparison_columns`, `task_context_columns` | How the result is shown |

A title shares one place with the path. While a title is the place, `path` holds the
title's folder and `title` holds its ID, and the address names the title as
`/media/title/{id}/{name}` in place of both. The server resolves the ID to the folder the title
holds now on every request, so a link to a title survives a move. Going to any other folder
empties the title, and nothing but a title link sets it.

The table matches a file only when every place and every lens agree, so one control of
either kind can make a populated folder look empty. That is why clearing exists. Treating
the two kinds as one is what forces an order on the user: when a library switch clears the
preset and a preset pick clears the library, the two can never be combined.

A change to what any control clears follows these rules.

- A control replaces only its own value. Picking a preset changes the preset, and picking a
  library changes the library.
- A lens never clears a place, and a lens never clears another lens. A user can therefore
  narrow any place with any lens, in any order.
- Two places can contradict each other, because a folder outside the chosen libraries
  matches no file. The place just set wins, and the other gives way.
- Back and Forward restore the folder alone, because the library stays outside the URL.
  When the restored folder lies outside the chosen libraries, `followFolderLibrary()` moves
  the library to the one whose root holds the folder, the deepest root first, and to All
  libraries when no single library holds it. All libraries, and a library that already
  holds the folder, stay as they are.
- A filter preset is a lens the user chose on purpose and survives going elsewhere. A search
  text and a temporary filter answer a question about one place and may be dropped when the
  user goes elsewhere.
- Moving within the current folder tree is a step and clears nothing. A breadcrumb, Up, a
  subfolder, a tree double click, Back, and Forward are steps.
- Going somewhere else is a jump. A typed path, a recent or favorite path, a library switch,
  a title, a work folder, and a task's results are jumps.
- Opening a title is a jump with its own Keep switches, because a title link reads as "show me
  this title" rather than "go to this folder". It always drops the search, which the title
  answers. Going to a folder inside the title is a step that turns the title into that path,
  and Back returns to the title.
- A top search or a tag that is set to look in all libraries makes a jump to every library
  first and then applies its lens. The jump is the search's scope, so the lens rule above
  still holds.
- No filter action clears a view setting.
- The Clear all button is the one action that clears every place and every lens at once.

### What clearing all filters resets

`clearAllFilters()` in `app/filters` is the one full clear. The Clear all button and the
empty-state link call it, and nothing else resets every filter.

| Resets | Keeps |
|---|---|
| path, search text, filter preset to No Preset, library to All, temporary filter, task results view, work folder, Additional files to Matching files | view mode, column preset, style presets, sort, per-page count, detail panel visibility |

A jump calls `beginJump(target)` beside it, which drops less. It drops the search text, the
temporary filter, and the filter preset, each unless its Keep setting is on, and resets
Additional files to Matching files when it dropped one of them. The target `"title"` reads
the two `ui.title_keeps_*` settings in place of their `ui.jump_keeps_*` twins and always drops
the search. It empties the work folder
and leaves the task results view unless the target is `"task_results"`. The targets
`"all_libraries"` and `"task_results"` also empty the folder and the library.
`reconcilePlaces(changed)` then settles a folder outside every chosen library: a new folder
sets the library to All, and a new library empties a folder outside it.

| Setting | Default | Rule |
|---|---|---|
| `ui.jump_keeps_filter_preset` | on | a jump keeps the filter preset |
| `ui.jump_keeps_search` | off | a jump keeps the search text |
| `ui.jump_keeps_temp_filter` | off | a jump keeps the temporary filter |
| `ui.title_keeps_filter_preset` | off | opening a title keeps the filter preset |
| `ui.title_keeps_temp_filter` | off | opening a title keeps the temporary filter |
| `ui.top_search_all_libraries` | on | a top search with text, or a person or artist, jumps to every library first. Every menu shows it inverted, as Search Only Current Library and Folder, which is off while the key is on |
| `ui.tags_all_libraries` | on | a tag from the path bar's Tags list jumps to every library first |

| Caller | What it runs |
|---|---|
| Clear all button and the empty-state link | `clearAllFilters()` |
| A path typed in the path bar, when it changed | `beginJump("path")`, the path, `reconcilePlaces("path")` |
| Recent Paths and Favorite Paths | the same as a typed path |
| A library switch | the chosen library, `beginJump("library")`, `reconcilePlaces("library")` |
| The path bar's Tags list | with `ui.tags_all_libraries`, `beginJump("all_libraries")`, then the tag replaces the temporary filter |
| Top search text: Enter, the search row, or leaving an edited box | with `ui.top_search_all_libraries`, `beginJump("all_libraries")` keeping the typed query |
| Top search person or artist suggestion | with `ui.top_search_all_libraries`, `beginJump("all_libraries")`, then the suggestion replaces the temporary filter and the typed query |
| Top search title suggestion, a library band poster, the peek card's Open in the Table | `pathNavOpenTitle()`: `beginJump("title")`, the title and its folder, `reconcilePlaces("path")` |
| Top search episode, track, or file suggestion | the same, and the file selected inside the title |
| Opening a task's results view | `beginJump("task_results")`, then the results view |
| A breadcrumb, Up, a subfolder, a tree double click, Back, and Forward | nothing, because a step clears nothing |
| Picking a filter preset | the preset alone |

- An empty top search never jumps. Emptying the box removes the search and nothing else.
- Every top search with text jumps while its setting is on, a repeat of the same text included.
- With a setting off the tag or the search narrows the current places, task results
  included. A suggestion's or a tag's rules replace the temporary filter rather than adding
  to it.
- A dropped preset and a changed library are also the remembered ones, because
  `fetchTable()` saves every changed persisted control. A dropped filter does not return on
  the next visit.
- Across a page load the URL names what the jump dropped, `filter_preset_id=__none__` with
  Keep Filter Preset off and `library_ids=__all__` for a jump to every library, because the
  server restores each remembered control a request does not name. A full page load that
  names a path sets the library to All when no chosen library's root holds it, in
  `MediaTableController::applyUiSettingsToState()`. A full page load that names a task's
  results or a work folder is a jump too, so the same method drops the remembered preset with
  Keep Filter Preset off, and drops the remembered library for task results. The path and the
  temporary filter are never restored.
- A full page load that names a title is a jump too, so `applyUiSettingsToState()` drops the
  remembered preset with the title's Keep Filter Preset off, and sets the library to All when
  no chosen library's root holds the title's folder.
- A title link names the file it selects in `select_file`, the file's ID, and the server
  selects it only when it lies inside the title's folder. A row the table has not drawn yet,
  in a large title, opens its details from the ID instead.
- A link a new tab can open lands where its left click does. The Recent, Favorites, and Tags
  lists and the top search's suggestions are built on the server, so each request for them
  sends the tab's places and lenses, `collectTabState()` in `app/control-registry`, under
  `tab_` and the URL name. `App\Web\Presenters\JumpLinks` writes into each href what the
  click keeps: a jump the folder, title, or library it goes to, the preset unless Keep Filter Preset
  is off, and the search, the temporary filter, and Also Show as their rules above say. A lens
  writes everything the tab holds inside its places. A request from another page sends nothing, and
  the href names only what the click sets.
- A link that applies a temporary filter in place, such as a tag chip or a count in the
  library panel, leaves the folder, the search, and the task results view, because the count
  it quotes ignores them and a new tab from it never restores them. In a work folder view the
  browser follows the link instead, because only a page load leaves that view. The path bar's
  Tags list is the exception, a lens that replaces the temporary filter alone.

### Adding a new control — checklist

1. Add one descriptor array entry to `MediaControlRegistry::descriptors()`, with all nine
   fields, and choose the correct `scope`. A `persistent` control also carries `settingKey`,
   spelled `media_table.last_*`, and `gate`. Set `default` to the fallback used when the
   gate is off or nothing was saved. For an ephemeral control it also matches what
   `readControlValue()` returns at the control's neutral state.

2. Add a `match` arm to `MediaQueryState::applyControl()` when the control maps to a
   `MediaQueryState` property. When it does not, as `detail_visible` does not, note the skip
   in `applyUiSettingsToState()`.

3. Update the expected count in `MediaControlRegistryTest::testExpectedControlCount()`. No other
   test changes are needed unless the new control has unusual scope or gate rules.

4. Add a named `if (descriptor.key === "…")` branch to the JS `readControlValue` or
   `writeControlValue` when the control's value does not live in a standard form element,
   such as a `hidden` attribute, an `appState` property, or a sentinel mapping.

5. Add a `params.delete(queryParam)` call to `collectFilterParams()` in `presets.js` when
   the param must not appear in a table fetch URL, as a panel-state flag must not.

6. No other file needs changing. `applyUiSettingsToState()`, `rememberedState()`,
   `collectPersistedPayload()`, `collectRequestParams()`, `collectShareableUrlParams()` and
   `restoreStateFromUrl()` all iterate the registry.

### Per-control gotchas

- `additional_files` holds the Also Show choice in the `#additional-files` hidden input.
  Its values are `folder`, `title`, and an empty string for Only Matching Files.
  A full page load without it opens in the filter preset's default.
  A partial fetch without it shows only matching files.
  The menu appears beside the filter preset dropdown while a filter or search narrows the table.
  The choice adds no files without a match.
  The menu names Only Matching Files `matches`, because a combobox reads an empty value as no selection.
  `app/filters` writes `matches` when the preset's default adds files, so a reload keeps the choice.
  Saved presets, exports, and templates store the default in `config.additional_files`.
  [FILTERS.md](FILTERS.md) "Also Show" describes the modes.

- `task_results` replaces the current content scope when selected from the task-results
  list. The client clears the other content filters before setting the task ID and fetching
  page one. A full-page task-results link skips remembered library and filter presets;
  explicitly supplied filters still apply. Path jumps clear the task scope when their
  clear-filters preference is enabled.

- `detail_visible` keeps its value on the `hidden` attribute of `#media-panel-shell` rather
  than in a form input. `readControlValue` returns `"1"` or `"0"`. While no library holds a
  file, the full page renders the shell hidden with `data-awaits-files="1"`, and
  `readControlValue` reads that shell as `"1"`, the preference it stands for. The first table
  swap with rows opens it through `openMediaPanelAwaitingFiles()`, and a click on the panel
  button ends the wait as the user's own choice.
  `applyUiSettingsToState()` skips it, because the controller reads it separately.
  `collectFilterParams()` strips `detail_shell_visible`, because it is not a table query
  param.

- `library` is a `multiValue: true` control with the descriptor default `__all__`. The
  `#filter-library-ids` hidden input holds a comma-separated library-id list, and `""` means
  All Libraries. `readControlValue()` returns that raw hidden-input value, and
  `writeControlValue()` maps the `__all__` sentinel to `""` in the DOM.

  `ui.multiple_library_selection` defaults to off and controls the library menu's selection mode.
  When disabled, a fresh page keeps the first active library and each selection replaces it and closes the menu.
  The hidden input retains the same format in both modes, and All Libraries remains available.
  Partial requests retain their supplied scope so another tab's preference change cannot alter an open view.

- `view` is `flat`, `folder`, `tree`, or `posters`, the keys of `MediaControlRegistry::VIEWS`. A
  `posters` request is read as `folder` with `MediaQueryState::$postersView` set, and `viewName()`
  writes `posters` back, so a step into a title keeps the choice. An address with `view=titles`, the
  view's earlier name, which a bookmark or a link kept elsewhere can still hold, opens the Posters
  view too. `posters_sort`, a column's key, and `posters_dir` go with the request as the sort
  of the other views does, and the history entry holds them. `folder_sort` and `folder_dir`, the order
  of Folder view's folders, go the same way. No preset and no setting names one, so a page opens with
  the folders by name.

- `posters_column_preset` is the column preset of the Posters view, whose columns follow the view's
  five fixed ones, `PostersViewColumns`. It has no gate, so it is always remembered. Its default is
  empty, and the view then opens with `Built-In Columns`. An ID that names no preset, such as
  the ID of a preset that was deleted, reads the same way. The toolbar's field
  `#column-preset-id` holds the preset of what is on screen. `parkShownColumnPreset()` writes it into the control of that view before a
  request reads the controls, and `followShownColumnPreset()` puts the other one in the field when a
  table swap goes from titles to files or back.

- `view` follows the library selection too. Each library can name a Default View, which the library's
  row keeps as its `default_view` and `App\Config\Model\LibraryDefaultView` reads. When one
  library is picked and it names a view, or several are picked and every one names the same view,
  the table shows that view. Otherwise it shows the person's own view, which is the gate's view when
  `ui.default_view_mode` names one and the remembered `media_table.last_view` when it is
  `last_used`. `App\Web\Services\LibraryViews::forSelection()` holds the rule, and
  `MediaTableController::index()` applies it after `applyUiSettingsToState()` on a full page load
  that names no `view`, so a view the address names wins. `app/library-view` applies the same rule
  in the browser with the map `mediaUiBootstrap.libraryView` carries: `fetchTable()` calls
  `settleLibraryView()` before every request, so every way the selection changes reaches it, and it
  changes the view only when the selection differs from the one it last settled. A library's view
  is never the person's own. While one is in force, `holdPersistedValue("view", ownView)` in
  `app/control-registry` puts the person's own view in `collectPersistedPayload()` in place of the
  one on screen, so `saveRememberedState()` never writes a library's view to `media_table.last_view`,
  and `rememberedState()` is the only server write of the key. A view picked by hand inside a
  library's view counts until the next selection and changes nothing remembered, and one picked
  outside becomes the person's own view for the tab, which the gate then remembers or not. The view
  buttons' frame takes the `--modified` edge while a library's view shows.

- `view` defaults to `folder`, and that value is load-bearing rather than cosmetic. The gate
  ships as `last_used`, so a first visit has nothing saved to restore and falls through to
  it. A default of `""` reads to `applyUiSettingsToState()` as apply nothing, the state then
  keeps `MediaQueryState`'s request-shaped `flat`, and every fresh install opens on the flat
  file list while no setting says so. Leave `default` empty only when the server has a
  fallback of its own downstream, as `column_preset` does. When the request-shaped default
  is the one that wins, name the value here.

- `filter_preset` defaults to `__none__`, the Show All sentinel, rather than to `__all__` or
  `""`.

- `column_preset` defaults to `""` deliberately. It means no opinion, and the server's own
  fallback chain in `MediaTableContextResolver` resolves it to the built-in layout through
  the `__none__` sentinel. Unlike `view` there is nothing to name here, because the built-in
  is not a preset row. Nothing is seeded into `ui_presets` for a column or filter preset;
  see `UiPresetDefaults`.

- A hidden preset is a value like any other. `ui_presets.is_hidden` says only that the toolbar's
  Columns, Filters, or Styles menu leaves the preset out unless the table is showing it, and
  `UiPresetRepository` filters no read on it. The one exception is `__all__` in `styles`, which
  means every style the menu lists, so `MediaTableContextResolver` leaves hidden styles out of
  it. A hidden style is an `outsideAll` option of the combobox, so checking every style beside it
  does not consolidate to `__all__`.

- `styles` is the only other `multiValue: true` control. Its value is a comma-separated
  string stored in a hidden input. `collectPersistedPayload()` always sends it, even when
  empty, so that a clear is persisted, and `rememberedState()` always writes it when the
  gate is on.

- `temp_filters` is the ad-hoc temporary filter, which [FILTERS.md](FILTERS.md) "Temporary
  filter" covers. Its value is a JSON
  array of filter rules, in the same shape a filter preset stores its config, held in a
  plain hidden input, so it needs no `readControlValue` or `writeControlValue` special case.
  It is ephemeral and `inShareableUrl`, like `task_results`, so a shared link reproduces the
  view and it is never remembered, because saving a temporary filter means graduating it
  into a real preset rather than persisting the ad-hoc rules. It has no `applyControl()`
  arm, because only `persistent` controls are applied from settings, so the `match`'s
  `default => null` arm covers it. It is not stripped in `collectFilterParams()`, because
  unlike `detail_shell_visible` it is a table-query param. The server decodes it in
  `TempFilterRuleParser` and merges it into the resolved filter rules. The chips that
  display it are not a control. `tempFilterChips()` in `filter-chips.js` makes one for each rule, and
  `pathNavRenderCrumbs()` draws them in the path bar with the other filter chips.

  A temporary filter is a scope rather than an extra condition. Every caller means show me
  these rows, and the count each one quotes, whether a stats tooltip's number or a search
  hit, is computed with no folder and no text search. `applyTempFilterScope()` in
  `temp-filter.js` therefore clears `path` and `q` when it applies one, and the reverse
  holds too, so a jump drops the temporary filter while Keep Temporary Filter is off. With
  that setting on the two scopes combine by choice: pick an artist from the search dropdown,
  then pick an album, and the album's folder comes back as "Showing 0 files" with both
  chips lit. The path bar's Tags list is the exception that applies a tag as a lens alone,
  through `lensOnly`, after any jump its setting asks for.

- `work_folder` shows one work folder's files, which the table hides everywhere else but a
  task's results. It is ephemeral and `inShareableUrl`, like `task_results`, so a link from
  the work folder list reproduces the view and a fresh visit is the normal table. Its value
  is a `libraries.id` in a plain hidden input, so it needs no `readControlValue` or
  `writeControlValue` case and no `applyControl()` arm. It replaces the library scope rather
  than combining with it. `MediaTableContextResolver` drops an ID that names no work folder
  and removes a work folder ID from `library_ids`. The path navigator, the tree, and the
  library dropdown read libraries only, so a path jump from this view lands on library
  paths. [LIBRARY_ACCESS.md](LIBRARY_ACCESS.md) covers work folders.

- `column_draft` is the tab's unsaved change to its column preset, which the column header's
  menu and drag make. It names every column in order, each led by `^` when pinned, `-` when
  hidden, and `*` when highlighted, led by the preset's ID and a `:`. The Posters view's preset and
  the other views' can have a draft each, joined by `;`, and `ColumnDraft` applies the one of the
  preset shown. A draft of a preset that is gone applies to nothing. The form is short because
  every block of rows sends it in the URL. It is the one ephemeral control no URL carries, so
  Back and Forward leave it alone. `app/column-draft` keeps it in session storage, so a reload
  of the tab keeps it and another tab never sees it, and boot fetches the table again for it.
  Saving in the column builder, Revert Changes, and switching presets end it.

- `comparison_columns` and `task_context_columns` are ephemeral, shareable flags in the
  hidden inputs `#show-comparison-columns` and `#hide-task-context-columns`.
  `comparison_columns` adds the compared fields as columns, and its toggle shows only while
  a Field Comparisons rule is active. `task_context_columns` is inverted, `1` hiding the
  task result's context columns, so an ordinary URL stays clean. Its toggle shows only in a
  task results view. Each toggle empties its input when it hides.

### Sort and direction

The sort is not a registry control. It travels as `sort` and `dir`, read from the
`#filter-sort` and `#filter-dir` hidden inputs by `collectFilterParams()`, and one sort
applies in this order:

| Order | Source | Where it applies |
|---|---|---|
| 1 | A `sort` the request names, which is how a header click travels | `MediaQueryState::$sortExplicit` is true, and nothing replaces it. |
| 2 | The active column preset's sort | `MediaTableContextResolver` writes it into the state when the request named none. |
| 3 | The saved `ui.default_sort_field` and `ui.default_sort_direction` | `MediaTableController::applyDefaultQueryParams()` fills them in before the state is built. |
| 4 | The registry defaults, file name ascending | `MediaQueryState::fromRequest()`. |

A column preset stores its sort as `sort: "asc"` or `sort: "desc"` on one column config.
`MediaColumnReferenceCatalog::normalizePresetColumns()` keeps it on the first enabled
column that has a sort key and drops every other one, and `presetSort()` reads it back as
that column's sort key.

Once the page has loaded, every table fetch names its sort, so rows 2 to 4 decide only a
full-page load. The client repeats the choice when the column preset changes.
`applyColumnPresetSort()` in `column-builder.js` writes the preset's sort, or the saved
default from `mediaUiBootstrap.defaultSort`, into the hidden inputs before the fetch. A
preset switch therefore replaces a header click. A builder save does too when it switches
presets or changes the applied preset's sort, and any other save keeps the clicked sort.

The URL leaves the sort out, so `fetchTable()` records `sort` and `dir` in the state of the
history entry it pushes or replaces. A header click replaces the current entry, and Back and
Forward restore the sort each entry recorded, through `restoreSortFromHistory()`. A page that
Back, Forward, or a reload builds again starts with the saved sort, and
`initMediaTablePersistence()` fetches the table again in the entry's sort. A sort the URL
names comes before the entry's.

A video, audio, or subtitle track column sorts by the stored track values, not by the
friendly labels a cell may show. A text or flag column orders files by their values joined
in stream order, so the first track decides first. A number column reads the first track
that has a value, and resolution reads the first video track's width, then its height. Files
that tie keep file name order in both directions.
`MediaColumnReferenceCatalog::multiTrackSortExpression()` builds each form.

The tree view sorts by the same choice. `MediaTreeService` orders the files of the folder the
tree opens on by the state's sort, and `app/grid-tree` asks for a folder's children with the
table's parameters, `sort` and `dir` among them, so `MediaTreeController` orders each deeper
folder the same way. A header click in
the tree view records which folders are open, and the tree it draws opens them again with
their files in the new order.

### Invariants enforced by `MediaControlRegistryTest`

- All `key`, `domId`, `queryParam` values are unique across descriptors.
- `persistent` controls must have both `settingKey` and `gate`.
- `ephemeral` controls must have `settingKey === null` and `gate === null`.
- Only `ephemeral` controls may have `inShareableUrl === true`.
- Only `library` and `styles` are `multiValue: true`.
- The descriptor count must match the expected total, so this test is updated when a
  control is added or removed.

The PHPStan rule `MediaTableStateMustUseRegistryRule` flags any `media_table.last_*` or
`media_table.detail_shell_visible` string literal outside
`App\MediaTable\Presets\MediaControlRegistry`, and `MediaTableStateMustUseRegistryRuleTest`
covers it.
