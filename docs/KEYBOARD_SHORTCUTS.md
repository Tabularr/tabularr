---
covers:
  - src/Web/Config/KeyboardShortcut.php
  - src/Web/Config/KeyboardShortcutGroup.php
  - src/Web/Config/KeyboardShortcutScope.php
  - src/Web/Config/KeyboardShortcutSurface.php
  - src/Web/Config/CommandKey.php
  - src/Web/Config/KeyboardChord.php
  - src/Web/Config/KeyboardKeyClaims.php
  - src/Web/Services/KeyboardShortcuts
  - src/Web/Controllers/SettingsKeyboardController.php
  - src/Web/Views/pages/settings/keyboard.php
  - web/assets/js/app/shortcuts.js
  - web/assets/js/app/settings-keyboard.js
  - web/assets/js/app/shortcut-help.js
  - web/assets/js/app/table-keys.js
  - web/assets/js/app/tab-clipboard.js
  - web/assets/js/app/file-clipboard.js
  - web/assets/js/app/row-menu-keys.js
  - web/assets/js/app/key-caps.js
  - web/assets/js/app/escape-layers.js
  - web/assets/js/app/modal-focus.js
  - web/assets/js/app/builder-keys.js
  - tests/js/shortcut-ownership-contract.test.js
  - tests/js/escape-ownership-contract.test.js
  - page:Settings.Keyboard
---

# Keyboard Shortcuts

Every keyboard shortcut runs through one authority, `app/shortcuts`, from a catalog of
commands the server owns. A person rebinds any command on Settings → Keyboard, and the media
table answers the keys Windows Explorer uses.

## The command catalog

`App\Web\Config\KeyboardShortcut` has one case per command. The server owns the catalog,
because Settings → Keyboard renders it and checks every saved binding against it.

| Member | Says |
|---|---|
| value | The command ID a module registers a handler for, such as `files.copy` |
| `label()` and `descriptionHtml()` | The command's name and what it does, on Settings → Keyboard, where the description marks the controls it names. `description()` is the same sentence as plain words, for the settings search |
| `group()` | The section it is listed in: Navigation, Media Table, Selection, Files, Builders, or Window |
| `defaultChords()` | The keys it has until someone changes them |
| `surface()` | `Both`, or `Desktop` for New Window, Back, Forward, and Reload |
| `scope()` | `Global`, `MediaTable` for the table, selection, Rename, and [Move to Trash](../site/content/manual/manage-tasks/move-to-trash.md) commands, or `Builder` for the builder commands |

Two commands may share a key only when their scopes never meet, which
`KeyboardShortcutScope::overlaps()` decides.

| Command | Default | Surface |
|---|---|---|
| New Window | Ctrl+N | Desktop |
| Back, Forward | Alt+Left, Alt+Right | Desktop |
| Reload | F5, Ctrl+R | Desktop |
| Search | `/` | Both |
| Show Shortcuts | `?` | Both |
| Open Help | F1 | Both |
| [Copy Files](../site/content/manual/manage-tasks/copy-files.md), Cut Files, Paste Files | Ctrl+C, Ctrl+X, Ctrl+V | Both |
| Rename | F2 | Both |
| Move to Trash | Delete, Ctrl+Backspace | Both |
| Move Up, Move Down | Up, Down | Both |
| Move Left, Move Right, in the Posters view | Left, Right | Both |
| Page Up, Page Down | Page Up, Page Down | Both |
| First Row, Last Row | Home, End | Both |
| Open | Enter | Both |
| Show Details | Alt+Enter | Both |
| Row Menu | Shift+F10, the Menu key | Both |
| Parent Folder | Backspace, Alt+Up | Both |
| Extend Up, Down, Left, Right, Page Up, Page Down, to First Row, to Last Row | Shift with the movement key | Both |
| Toggle Row | Space, Ctrl+Space | Both |
| Select All | Ctrl+A | Both |
| Save, Save & Close | Ctrl+S, Ctrl+Enter | Both |

Escape is not a command. `KeyboardShortcutGroup::fixedKeys()` lists its two rows, Close and
Clear Selection, so the settings page and the help dialog show them from one place.

Each row on Settings → Keyboard declares `data-setting-key`, which is
`KeyboardShortcut::settingKey()` for a command and the `key` of a fixed key, so the settings
search opens that row. docs/SETTINGS_UI.md "The global search" covers the rest.

## Builder keys

Save, `builder.save`, and Save & Close, `builder.save-close`, run the buttons of the same names
in the column, filter, style, and tracks preset builders. `app/builder-keys` registers both with
`whileEditing` and `overSurfaces`, because a builder is itself a surface and its name field
holds the caret. Save also clicks Save in the Edit step of Edit Subtitles, because a person saves
the cues there from the box they type in. The dialog carries `data-builder-keys` while it shows
that step, because the box with the caret is the top layer then, and the step's Save carries
`data-builder-command="save"`. The step takes what is typed as it comes, so Save is
ready before the box is left.

- The builder in front is the one that holds the topmost open surface, found through
  `topSurfaceElement()` in `app/escape-layers`. A confirm dialog over a builder takes it out
  of front, and a menu inside it does not. With no surface open, the one builder shown is in
  front.
- A builder root carries `data-builder-keys`, and its two buttons `data-builder-command`. The
  key clicks the button, so a button the commit gate holds holds its key too.
- A key that reaches a builder is spent even when it clicks nothing, so Ctrl+S never opens the
  browser's Save Page over a builder.
- Each button's tooltip ends with its first key, read when the tooltip opens.

The Builder scope never meets the media table's, because the table's keys stand down while a
builder is open.

## Chords

A chord is the text `Ctrl+Alt+Shift+Key`, with the modifiers in that order and each one
optional.

- A letter is its upper-case form, as in `Ctrl+A`.
- A named key is its `KeyboardEvent.key` name, such as `ArrowUp`, `Delete`, `F2`, or
  `ContextMenu`. The space bar is `Space`.
- A punctuation key is the character it types, without Shift, because Shift is how the
  character is typed. `?` is a chord, and `Shift+?` is not.

`KeyboardChord::normalize()` checks and normalizes a chord on the server, and
`chordFromEvent()` builds one from a key event.

- Cmd reads as Ctrl on a Mac, and the chord keeps the spelling `Ctrl`, so the saved keys are the
  same on every computer. What a person reads there says Cmd, which `CommandKey` decides. See
  CODING_STANDARDS "The key a command is held with". Elsewhere a press holding the Windows or Super key spells no
  chord, because a chord that dropped the key would run a plain-key binding.
- AltGr, which Windows reports as Ctrl and Alt together, reads as neither, because it types a
  character.
- With Ctrl or Alt held, a letter key on a non-Latin layout takes the Latin letter of
  `KeyboardEvent.code`, so Ctrl+C copies on a Russian keyboard. A Latin layout keeps its own
  letter.
- Option on a Mac types another character on most keys, such as a not sign on L, so with it a
  letter, a digit, or the space bar is read from `KeyboardEvent.code`.
- A Mac names two keys otherwise, which `MAC_KEY_LABELS` in `KeyboardChord` and in `app/key-caps`
  hold: `Backspace` is its Delete key, and `Delete` is Fn with Delete on a laptop's keyboard. So
  `Ctrl+Backspace`, the second key of Move to Trash, reads Cmd+Delete there, which is the key the
  Finder moves a file to the Trash with.
- A menu or a tooltip names one key of a command, which `namedChord()` picks: on a Mac the first
  chord held with Cmd, where the command has one, because a Mac's habit is Cmd+R and Cmd+Delete
  rather than F5 and Del, and elsewhere the first chord.
- A click on a row of a list adds the row to the checked rows, or takes it away, with Cmd on a Mac and
  with Ctrl elsewhere, which `addsToSelection()` in `app/key-caps` reads. A Ctrl+click on a Mac is the
  right-click macOS sends, so the row's click handler leaves it to `opensTheMenu()` and the row's menu,
  and it checks no row, as a right-click on Windows and Linux checks none. The four media views, the
  Edit Subtitles track list, its step rows, the Edit step's rows, and the boxes of its waveform read it.

## Stored bindings

`ui.keyboard_shortcuts` is an internal JSON setting with the default `{}`. It holds only the
commands whose keys differ from the default, as a map from command ID to a list of chords. An
empty list unbinds the command.

`KeyboardShortcutBindings` is the one reader and writer. `effective()` merges the stored map
over the defaults, drops an ID the catalog no longer has and drops a chord that does not
normalize. The layout prints the result as `window.mediaUiBootstrap.keyboardShortcuts`, and
`main.js` passes it to `installShortcuts()`. The generic settings save never writes the
setting, because it would skip the checks below.

## The shortcut authority

`app/shortcuts` holds one `keydown` listener on `window` in the bubble phase, the last stop of
a press. It turns the event into a chord and runs the handlers of the commands bound to it.
A control that handles a key first and calls `preventDefault()` keeps it, as a Tracks Preset
Builder rank handle keeps Alt with an arrow. A listener on `document` would run before that
handle's.

- A module calls `registerShortcut(id, owner, handler)`. A second registration under the
  same owner replaces the first, so an init that runs twice registers once.
- A handler's `run(event)` answers whether it acted, and only then is the browser's own action
  prevented. Ctrl+C with nothing selected still copies the page's text.
- A handler stands down while the caret is in a field, unless it sets `whileEditing`.
- A handler stands down while a dialog, popover, or menu is open, unless it sets
  `overSurfaces`. `hasOpenSurface()` in `app/escape-layers` answers, and ignores background
  layers such as the detail panel and quick select mode.
- A held key runs once, unless the handler sets `repeat`, as the arrow keys do. The repeats
  of a press that ran a command are default-prevented, so the browser's action for the key
  does not run on each one.
- An event another listener already handled, and one still composing text, is left alone.

Open Help sets both `whileEditing` and `overSurfaces`, because F1 types nothing and its job is
the dialog in view. Its handler always acts, so the browser's own help for the key stays shut.
`app/help-panel` registers it, and docs/HELP_PAGES.md says what it opens.

`tests/js/shortcut-ownership-contract.test.js` keeps the authority single. Every catalog ID
has a handler in `web/assets/js/app`, every registered ID is in the catalog, and a new
`keydown` listener on `document` or `window` fails unless the test's allowlist names it with
its reason. Escape belongs to `app/escape-layers` alone, which
`tests/js/escape-ownership-contract.test.js` holds. A dialog that put no layer on its stack,
such as the task log, still closes on Escape: while no surface layer is open, the key clicks
the top dialog's own Close button. Tab inside a dialog belongs to
`app/modal-focus`, which keeps it in the topmost dialog. STYLE_GUIDELINES "Modals (canonical
structure)" has the rule.

## Keys a page can bind

A browser keeps some keys for its tabs and window, and a page never receives them. Others
reach the page first and can be taken, though people expect the browser's behavior.
`KeyboardKeyClaims` holds the lists.

| Group | Keys | A binding |
|---|---|---|
| System | Alt+F4 | Refused for every command |
| Reserved by a browser | Ctrl+N, Ctrl+T, and Ctrl+W, each with or without Shift, Ctrl+Page Up, Ctrl+Page Down, F11 | Refused, except for a desktop command |
| Owned by a browser | Ctrl+F, F3, Ctrl+P, Ctrl+S, Ctrl+D, Ctrl+L, F6, Ctrl+K, Ctrl+H, Ctrl+J, Ctrl+R, F5, Ctrl+Shift+R, Ctrl+U, F1, F7, F10, F12, Ctrl+Shift+I, Ctrl with plus, equals, minus, or 0, Alt+Left, Alt+Right | Allowed with a warning |
| Never a chord | Escape, which `app/escape-layers` owns, and Tab, which moves focus | Not recorded |

The browsers of a Mac use other keys for some of these, so a person there is warned from a list of
their own, with Ctrl+Y for History and Ctrl+[ and Ctrl+Left for Back, and without the function
keys. `KeyboardKeyClaims` holds it in the same spelling. The saved keys are the same on every
computer, so a key refused elsewhere is refused on a Mac too, and the text then says it belongs to
Windows and Linux. A Mac's browser also keeps Ctrl+Alt+Left and Ctrl+Alt+Right for its tabs, which
are refused on a Mac alone.

The desktop app's window has no tabs, so a desktop command may take a key a browser reserves.
Ctrl+F stays the browser's find in page on both surfaces, and `/` is the app's search.

## Rebinding

Settings → Keyboard lists every command by group. A row shows the name, the description, the
keys as key caps, and a Desktop App badge for a desktop command, which a browser shows dimmed.

- Change opens a popover that records the next chord pressed. Escape cancels it.
- The popover asks `GET /settings/keyboard/check` about each chord, so the refusal, warning,
  and conflict rules live on the server in `KeyboardKeyClaims` and
  `KeyboardShortcutBindings::holders()`.
- A chord another command holds in an overlapping scope is named, and saving moves it to this
  command.
- Change replaces the command's keys with the one pressed, Remove Key leaves it with none, and
  Reset gives back every default key, taking each from any command that held it. The page
  has Reset All.
- Each change saves at once through `POST /settings/keyboard/bindings`, which answers with
  the whole list, because a moved key changes another command's row too. The list carries its
  bindings in `data-keyboard-bindings`, and `app/settings-keyboard` hands them to
  `app/shortcuts`, so the saving tab uses the new keys at once. Other tabs use them on their
  next page load.

`?` opens the shortcuts dialog. `app/shortcut-help` loads its list from
`GET /partials/shortcut-help` each time it opens, so a key rebound in another tab shows. The
`KeyCaps` presenter and `keyCapsElement()` in `app/key-caps` draw key caps on both. A row
menu shows an item's key as plain text beside it, from `app/row-menu-keys`.

## Media table keys

`app/table-keys` gives the media table Explorer's keys, and `app/grid-keys` runs them on the
canvas grid by row index. When rows are checked, an action applies to them, and otherwise to
the highlighted row, the key `app/row-focus` owns.

- The table has the keys once a click or the focus lands in it, and keeps them until one
  lands elsewhere. The grid draws its rows on a canvas, so no focused element can say where
  the keys belong.
- A plain move does what a plain click does: it clears the checked rows and shows the row's details
  200 ms after the keys rest, so a held arrow fetches one detail.
- A Shift move replaces the checked rows with the range from the anchor, which stays put, so moving
  back shrinks the range.
- A move to a row whose block has not arrived scrolls there and lands once the block is in.
  A click meanwhile gives the move up, so the next key counts from the clicked row.
- Enter runs the code a double-click runs: a folder opens, and a file opens through
  `openMediaRow()`. Alt+Enter shows details.
- Shift+F10 and the Menu key send a `contextmenu` event to the canvas at the row, so the menu
  is the one a right-click opens.
- Ctrl+A clicks the header checkbox, so above 500,000 rows it asks first, as a click does.
- F2 and Delete run the item of the row's own menu through `runRowMenuItem()`, which opens and
  closes the menu in one task, so it never paints. An item the menu grays out is refused with
  its reason, and the menu's focus goes back to the row. Rename sits under File, and
  `showRowMenuKeys()` writes F2 at its end edge there.
- Delete moves to trash through the menu's confirmation. No key deletes permanently.

## Copy, cut and paste

The commands `files.copy`, `files.cut`, and `files.paste` have one handler per surface.
`selectedEntries()` in `app/file-clipboard` resolves the selection for both.

| Surface | Module | Behavior |
|---|---|---|
| Desktop app | `app/file-clipboard` | Puts real files on the system clipboard through the shell, and pastes them into the open folder. A cut that another program pastes queues a scan of the folders it left |
| Browser | `app/tab-clipboard` | Records `{intent, fileIds, folderPaths}` under `mediaUi.fileClipboard` in `localStorage`, which every tab of the install shares. A copy also puts the paths on the clipboard as text |

A page can put text on the clipboard but never files, which is why the browser keeps its own.

Copy Rows as Text, `table.copy-rows`, ships with no key, because Ctrl+C is Copy Files and the
browser keeps Ctrl+Shift+C for its developer tools. `app/copy-rows` copies the selected rows,
or the highlighted row, as text with a tab between cells and a first line naming the visible
columns, for a spreadsheet. A cell reads as it shows, title tags read as a list joined by ", ",
and a cell that shows only an icon reads as the icon's name, a Unicode icon's included. A
selected folder gives its files and no line of its own. Rows the canvas
grid holds are read where they are. The rest come from `POST /ui/media/rows/selection` as lines
of text in the table's order, up to `SettingsRegistry::SELECTION_PATHS_MAX` files, and
`GridCellText` reads each cell there as the browser reads it. The tree view's grid
holds the rows it lists, so there selected files are read in the order they show, and a
selected folder's files come in the folder view's order, by folder and then the sort.
A browser paste opens Paste into Folder, the dialog a drag of rows onto a folder opens, with
Copy Here first after a copy and Move Here first after a cut, and launches [Copy Files](../site/content/manual/manage-tasks/copy-files.md) or Move
Files. A cut is spent once its paste launches, and a canceled paste keeps it.

## Desktop app

The Windows window is WebView2, which keeps its browser keys: F5 and Ctrl+R reload, Ctrl+F
finds, Ctrl+P prints, and Alt+Left and Alt+Right move in history. They stay on, so the desktop
app's keys match a browser tab's. The shell sets `zoom_hotkeys_enabled`, so Ctrl with plus,
minus, or 0 zooms as in a browser. The window has Back, Forward, and Reload buttons in the top
bar, because it has no browser controls, and `app/desktop-shell` prevents WebView2's own Ctrl+N
so New Window opens one window.

The Linux window is WebKitGTK, which has no reload key of its own. `app/desktop-history` runs
Back, Forward, and Reload on both, and taking F5 or Ctrl+R prevents WebView2's own reload, so a
press reloads once. A reload keeps the address, which carries the media table's folder.
