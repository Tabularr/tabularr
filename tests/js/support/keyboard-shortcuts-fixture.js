/**
 * The layout's `window.mediaUiBootstrap.keyboardShortcuts` with nothing rebound, for the tests
 * of modules that register a shortcut. `KeyboardShortcutBindingsTest` holds the object below
 * equal to `KeyboardShortcutBindings::defaults()`, so a test here presses the keys the app ships.
 */

import {installShortcuts, resetShortcutsForTests} from "app/shortcuts";

export const KEYBOARD_SHORTCUTS = {
    "window.new": [
        "Ctrl+N"
    ],
    "history.back": [
        "Alt+ArrowLeft"
    ],
    "history.forward": [
        "Alt+ArrowRight"
    ],
    "page.reload": [
        "F5",
        "Ctrl+R"
    ],
    "search.focus": [
        "/"
    ],
    "help.shortcuts": [
        "?"
    ],
    "help.open": [
        "F1"
    ],
    "files.copy": [
        "Ctrl+C"
    ],
    "files.cut": [
        "Ctrl+X"
    ],
    "files.paste": [
        "Ctrl+V"
    ],
    "files.rename": [
        "F2"
    ],
    "files.trash": [
        "Delete",
        "Ctrl+Backspace"
    ],
    "table.up": [
        "ArrowUp"
    ],
    "table.down": [
        "ArrowDown"
    ],
    "table.left": [
        "ArrowLeft"
    ],
    "table.right": [
        "ArrowRight"
    ],
    "table.page-up": [
        "PageUp"
    ],
    "table.page-down": [
        "PageDown"
    ],
    "table.first": [
        "Home"
    ],
    "table.last": [
        "End"
    ],
    "table.open": [
        "Enter"
    ],
    "table.details": [
        "Alt+Enter"
    ],
    "table.menu": [
        "Shift+F10",
        "ContextMenu"
    ],
    "table.parent": [
        "Backspace",
        "Alt+ArrowUp"
    ],
    "table.copy-rows": [],
    "selection.extend-up": [
        "Shift+ArrowUp"
    ],
    "selection.extend-down": [
        "Shift+ArrowDown"
    ],
    "selection.extend-left": [
        "Shift+ArrowLeft"
    ],
    "selection.extend-right": [
        "Shift+ArrowRight"
    ],
    "selection.extend-page-up": [
        "Shift+PageUp"
    ],
    "selection.extend-page-down": [
        "Shift+PageDown"
    ],
    "selection.extend-first": [
        "Shift+Home"
    ],
    "selection.extend-last": [
        "Shift+End"
    ],
    "selection.toggle": [
        "Space",
        "Ctrl+Space"
    ],
    "selection.all": [
        "Ctrl+A"
    ],
    "builder.save": [
        "Ctrl+S"
    ],
    "builder.save-close": [
        "Ctrl+Enter"
    ]
};

/**
 * Clears every registered handler and binds the shipped keys, as a page load does.
 *
 * A test that registers a handler at install time calls this first, so one test's handler
 * never answers the next test's key.
 */
export function installShippedShortcuts() {
    resetShortcutsForTests();
    installShortcuts(KEYBOARD_SHORTCUTS);
}
