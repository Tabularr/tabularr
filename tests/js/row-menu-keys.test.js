/**
 * Tests for row-menu-keys.js, which writes the key of Open, Rename and Move to Trash at the
 * end of their items in a row menu.
 *
 * Mirrors: web/assets/js/app/row-menu-keys.js
 */

import {afterEach, beforeEach, describe, expect, it} from "vitest";

import {ROW_MENU_ITEMS, showRowMenuKeys} from "app/row-menu-keys";
import {setShortcutBindings} from "app/shortcuts";
import {KEYBOARD_SHORTCUTS, installShippedShortcuts} from "./support/keyboard-shortcuts-fixture.js";

describe("row menu keys", () => {
    /** @param {string} items @returns {HTMLElement} */
    function menu(items) {
        document.body.innerHTML = `<div class="menu menu--fixed ctx-menu">${items}</div>`;
        return /** @type {HTMLElement} */ (document.querySelector(".ctx-menu"));
    }

    /** @param {HTMLElement} root @param {string} action @returns {string|null} */
    function keyOf(root, action) {
        return root.querySelector(`[data-action="${action}"] [data-menu-key]`)?.textContent ?? null;
    }

    beforeEach(() => {
        installShippedShortcuts();
    });

    afterEach(() => {
        document.body.innerHTML = "";
        delete document.documentElement.dataset.commandKey;
    });

    it("names Move to Trash with Cmd+Delete on a Mac, as the Finder does", () => {
        document.documentElement.dataset.commandKey = "Cmd";
        const root = menu(`
            <div class="menu-item" data-action="rename">Rename…</div>
            <div class="menu-item" data-action="trash">Move to Trash</div>`);

        showRowMenuKeys(root);

        expect(keyOf(root, "trash")).toBe("Cmd+Delete");
        expect(keyOf(root, "rename")).toBe("F2");
    });

    it("writes the shipped keys at the end of a file's items", () => {
        const root = menu(`
            <div class="menu-heading">Episode.mkv</div>
            <div class="menu-item" data-action="preview">Open</div>
            <div class="menu-item" data-action="rename">Rename…</div>
            <div class="menu-item" data-action="trash">Move to Trash</div>`);

        showRowMenuKeys(root);

        expect(keyOf(root, "preview")).toBe("Enter");
        expect(keyOf(root, "rename")).toBe("F2");
        expect(keyOf(root, "trash")).toBe("Del");
        expect(root.querySelector('[data-action="rename"]')?.lastElementChild?.className).toBe("menu-item-meta");
    });

    it("names Open only on the menu's own item, not on Open With's", () => {
        const root = menu(`
            <div class="menu-item" data-action="desktop-open">Play in Desktop Player</div>
            <div class="menu-item ctx-submenu-parent">Open With
                <div class="menu menu--fixed ctx-submenu" hidden>
                    <div class="menu-item" data-action="preview">Preview in App</div>
                </div>
            </div>`);

        showRowMenuKeys(root);

        expect(keyOf(root, "desktop-open")).toBe("Enter");
        expect(keyOf(root, "preview")).toBeNull();
    });

    it("names Rename's key on its item under File", () => {
        const root = menu(`
            <div class="menu-item ctx-submenu-parent">File
                <div class="menu menu--fixed ctx-submenu" hidden>
                    <div class="menu-item" data-action="move">Move to Folder…</div>
                    <div class="menu-item" data-action="rename">Rename…</div>
                </div>
            </div>
            <div class="menu-item" data-action="trash">Move to Trash</div>`);

        showRowMenuKeys(root);

        expect(keyOf(root, "rename")).toBe("F2");
        expect(keyOf(root, "trash")).toBe("Del");
    });

    it("writes a folder's and a mixed selection's items", () => {
        const folder = menu(`
            <div class="menu-item" data-action="folder-open">Open</div>
            <div class="menu-item" data-action="folder-rename">Rename Folder…</div>
            <div class="menu-item" data-action="folder-trash">Move to Trash</div>`);
        showRowMenuKeys(folder);
        expect([keyOf(folder, "folder-open"), keyOf(folder, "folder-rename"), keyOf(folder, "folder-trash")]).toEqual(["Enter", "F2", "Del"]);

        const mixed = menu(`
            <div class="menu-item" data-action="bulk-rename-selected">Rename Selected Files…</div>
            <div class="menu-item" data-action="trash-mixed">Move to Trash</div>`);
        showRowMenuKeys(mixed);
        expect([keyOf(mixed, "bulk-rename-selected"), keyOf(mixed, "trash-mixed")]).toEqual(["F2", "Del"]);
    });

    it("shows the first key bound on Settings → Keyboard, and none for a command with no key", () => {
        setShortcutBindings({...KEYBOARD_SHORTCUTS, "files.rename": ["Ctrl+Shift+R", "F2"], "files.trash": []});
        const root = menu(`
            <div class="menu-item" data-action="rename">Rename…</div>
            <div class="menu-item" data-action="trash">Move to Trash</div>`);

        showRowMenuKeys(root);

        expect(keyOf(root, "rename")).toBe("Ctrl+Shift+R");
        expect(keyOf(root, "trash")).toBeNull();
    });

    it("writes each key once when the menu is shown again", () => {
        const root = menu('<div class="menu-item" data-action="rename">Rename…</div>');

        showRowMenuKeys(root);
        showRowMenuKeys(root);

        expect(root.querySelectorAll("[data-menu-key]")).toHaveLength(1);
    });

    it("names a key for every command a row menu item runs", () => {
        expect(Object.keys(ROW_MENU_ITEMS).every((command) => command in KEYBOARD_SHORTCUTS)).toBe(true);
    });
});
