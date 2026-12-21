/**
 * The row menu items a key runs, and the key each one names at its end edge, as Explorer's do.
 *
 * Rename and Move to Trash run their item through the menu, in `app/table-keys`, so the key
 * acts on the rows the item would, and Rename's key shows on it under File. Open runs what a
 * double-click runs, which is the menu's top Open item, so Open's key shows only on an item in
 * the menu itself: Open With's own Open items are not what the key does. The key is the first
 * one bound on Settings → Keyboard.
 */

import {chordText, namedChord} from "app/key-caps";
import {shortcutChords} from "app/shortcuts";

/**
 * The `data-action` names of the items each command runs, in the order a key looks for them.
 * A menu offers one of each list at most: one file, several files, one folder, or both.
 *
 * @type {Readonly<Record<string, readonly string[]>>}
 */
export const ROW_MENU_ITEMS = Object.freeze({
    "table.open": Object.freeze(["preview", "desktop-open", "folder-open"]),
    "files.rename": Object.freeze(["rename", "bulk-rename", "folder-rename", "bulk-rename-selected"]),
    "files.trash": Object.freeze(["trash", "folder-trash", "trash-mixed"]),
    "table.copy-rows": Object.freeze(["copy-rows-text"]),
});

/** The commands whose key names only an item in the menu itself, never one in a submenu. */
const MENU_ITSELF_ONLY = new Set(["table.open"]);

/**
 * Writes each command's key at the end of its item in an open row menu.
 *
 * @param {HTMLElement|null} menu the `.ctx-menu` a right-click or the Menu key opened
 */
export function showRowMenuKeys(menu) {
    if (!menu) {
        return;
    }
    Object.entries(ROW_MENU_ITEMS).forEach(([command, actions]) => {
        const chord = namedChord(shortcutChords(command));
        const item = actions
            .map((action) => menu.querySelector(MENU_ITSELF_ONLY.has(command)
                ? `:scope > .menu-item[data-action="${action}"]`
                : `.menu-item[data-action="${action}"]`))
            .find((found) => found !== null);
        if (!chord || !(item instanceof HTMLElement) || item.querySelector("[data-menu-key]")) {
            return;
        }
        const key = menu.ownerDocument.createElement("span");
        key.className = "menu-item-meta";
        key.dataset.menuKey = "";
        key.textContent = chordText(chord);
        item.append(key);
    });
}
