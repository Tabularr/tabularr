---
title: Keyboard
description: Keyboard lists every command that has a key, and gives any of them the key you want. A change saves at once.
order: 16
where:
  - Settings → Keyboard
covers:
  - page:Settings.Keyboard
  - src/Web/Views/pages/settings/keyboard.php
  - src/Web/Views/partials/settings/keyboard
  - web/assets/js/app/settings-keyboard.js
  - web/assets/js/app/builder-keys.js
  - src/Web/Config/KeyboardShortcut.php
help:
  - page:Settings.Keyboard
---

Come here when a key clashes with your browser, your screen reader, or your habits, or to look up what a key does. The {page:MediaTable} uses the keys a file manager uses, and you can change any of them.

## The commands

The page lists each command under *Navigation*, *Media Table*, *Selection*, *Files*, *Builders*, or *Window*, with its name, what it does, and its keys. A *Desktop App* badge marks a command that only works in the desktop app's window, such as *New Window* and *Reload*, and in a browser it is dimmed.

On a Mac, hold Cmd where this page says Ctrl, and the page in Tabularr shows Cmd there. The space bar and the page keys stay with Ctrl, because Cmd with the space bar opens Spotlight. A Mac calls Backspace its Delete key, so Ctrl+Backspace is Cmd+Delete there.

| Command | Key on a new install |
|---|---|
| *Back*, *Forward* | Alt+Left, Alt+Right, in the desktop app |
| *Reload* | F5 or Ctrl+R, in the desktop app |
| *Search* | `/`, which on a settings page searches the settings |
| *Show Shortcuts* | `?` |
| *Open Help* | F1, as [Help](../reference/help.md) describes |
| *Move Up*, *Move Down*, *Page Up*, *Page Down*, *First Row*, *Last Row* | The arrow keys, Page Up, Page Down, Home, and End |
| *Move Left*, *Move Right* | The left and right arrow keys, between the titles of *Posters View* |
| *Open*, *Show Details*, *Row Menu*, *Parent Folder* | Enter, Alt+Enter, Shift+F10, or the Menu key, and Backspace or Alt+Up |
| *Extend Up* and the other *Extend* commands | Shift with the movement key |
| *Toggle Row*, *Select All* | Space or Ctrl+Space, and Ctrl+A |
| *Copy Files*, *Cut Files*, *Paste Files* | Ctrl+C, Ctrl+X, Ctrl+V |
| *Rename*, *Move to Trash* | F2, and Delete or Ctrl+Backspace |
| *Save*, *Save & Close* | Ctrl+S, Ctrl+Enter, in the column, filter, style, and tracks preset builders, and Ctrl+S for *Save* in the *Edit* and *Spelling* steps of [Edit Subtitles](/manual/media-table/edit-subtitles) |
| *New Window* | Ctrl+N, in the desktop app |
| *Copy Rows as Text* | None. It copies the selected rows, or the highlighted row, as text with a tab between cells and a first line that names the columns, for pasting into a spreadsheet. Give it a key with *Change*. |

When the focus is on one of a row's buttons, *Row Menu* also opens the right-click menu of a row on these pages:

- *Task Dashboard*
- *Staged Files*
- *Trash*
- *Metadata Matches*
- the settings lists with a menu at the end of each row

In the *Task Monitor*, it opens the copy menu of a file's path when the focus is on the path.

Esc closes the open dialog, menu, or popover, and clears the selection when nothing is open. It is listed but can't be changed.

## Change a key

*Change* on a row opens a box that records the next key you press, along with any Ctrl, Alt, and Shift you hold. Your keys are saved once for every computer, so a key you choose on a Mac with Cmd is the same key with Ctrl on Windows and Linux.

| In the box | What it does |
|---|---|
| A key you press | Shows the key, and says if another command already uses it or a browser uses it too |
| *Save* | Gives the command that key instead of its old ones. Any command that had it loses it. |
| *Remove Key* | Leaves the command with no key |
| *Cancel* or Esc | Changes nothing |

Each change is saved at once, and the list updates every row it affected. *Reset All* in the page header puts every command back to its original keys, after asking.

Some keys can't be used. Alt+F4 belongs to the system, and a browser keeps Ctrl+N, Ctrl+T, Ctrl+W, their Shift versions, Ctrl+Page Up, Ctrl+Page Down, and F11 for itself, so only a desktop app command can have them. A browser on a Mac also keeps Cmd+Alt+Left and Cmd+Alt+Right. Esc and Tab are never recorded.

## Pitfalls

### The browser's own action runs instead

The box warns when a browser also uses the key, such as Ctrl+F, F5, or Ctrl+S. While Tabularr's page has the focus, Tabularr gets the key, which can surprise anyone expecting the browser's action. Choose another key if that matters to you.

### A key does nothing while I type

Most commands are ignored while you are typing in a text box, so typing never runs one. *Open Help*, *Save*, and *Save & Close* are the exceptions, so a builder can save from its name field.
