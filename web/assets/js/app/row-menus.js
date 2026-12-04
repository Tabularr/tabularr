/**
 * The right-click menus of the rows outside the Media Table, built with its context menu.
 *
 * A right-click on a row opens its actions at the mouse, and the Row Menu shortcut, the Menu
 * key or Shift+F10 unless Settings → Keyboard rebinds it, on a control in the row opens them
 * under the row with the first one focused. Escape closes the
 * menu and gives the focus back. A list joins with one `declareRowMenu()` call, and its rows
 * name the list in `data-row-menu` and themselves in `data-row-name`, the menu's heading.
 *
 * Every item is a control the row already shows, marked with `data-row-action`, so nothing
 * lives in a menu alone. The menu runs an item by clicking its control, and a disabled
 * control gives a disabled item with the control's reason. A row whose actions are a
 * three-dot combobox offers that combobox's options instead. A row that names its paths in
 * `data-row-paths`, or a URL for them in `data-row-paths-url`, gains Copy Full Path and Copy
 * Folder Path, the one pair of items no button carries.
 *
 * A live list can draw a row again while its menu is open. An item finds the row when it runs,
 * by its id, or else by its list and name when one row alone carries them, and clicks that
 * row's control. When no row or control is left, nothing runs and a toast says so. The focus
 * rests on the control the item ran, so a dialog it opens gives the focus back there.
 *
 * A right-click on selected text, a link, a field or a player keeps the browser's menu, and so
 * do Shift with a right-click and a long press on a touch screen.
 */

import {requestJson} from "app/json-request";
import {getComboboxFromElement} from "app/combobox";
import {
    contextMenuClickedItem,
    copyPathEntries,
    ctxGroupHeading,
    ctxItem,
    ctxPathCopyMenuRows,
    ctxSubmenu,
    dismissContextMenu,
    presentContextMenu,
} from "app/context-menus";
import {escapeHtml} from "app/core";
import {hasOpenSurface, topSurfaceElement} from "app/escape-layers";
import {iconClasses} from "app/icons";
import {registerShortcut} from "app/shortcuts";
import {toast} from "app/toast";
import {valueTitleHtml} from "app/value-title";

/**
 * @typedef {object} RowMenuItem
 * @property {string} action the `data-row-action` of the row's control it runs
 * @property {string} [label] the item's name, or the control's own name when absent
 * @property {string} [icon] an `app/icons` key, or the control's own icon when absent
 * @property {boolean} [danger] whether the item removes something. It is red, and amber when the row's own
 *     control is `btn--warning`, because then what it removes comes back, as from the trash.
 */

/**
 * A group of items, which a separator divides from the next, or `"copy"` for the Copy submenu.
 *
 * @typedef {RowMenuItem[] | "copy"} RowMenuGroup
 */

/**
 * @typedef {object} RowMenuDeclaration
 * @property {RowMenuGroup[]} [groups] the row's items, in the Media Table's order
 * @property {boolean} [combo] whether the row's items are its three-dot combobox's options
 */

/**
 * A path a row names, in the server's spelling.
 *
 * @typedef {{path: string, folder: boolean}} RowPath
 */

/** The declaration of each list, by the name its rows carry in `data-row-menu`. @type {Map<string, RowMenuDeclaration>} */
const declarations = new Map();

/** How long the contextmenu event a menu key also fires counts as that key's, in milliseconds. */
const KEY_MENU_WINDOW_MS = 600;

/** When the Menu key or Shift+F10 last opened a menu, so its own contextmenu event opens no second one. */
let keyMenuAt = 0;

/** The control the focus was on when the key opened the menu. @type {Element | null} */
let keyMenuTarget = null;

/** The input types a right-click treats as a control rather than a field. */
const NOT_FIELDS = new Set(["checkbox", "radio", "button", "submit", "reset", "image", "range", "color", "file"]);

/** What a toast says when an item's row, or its control, went while the menu was open. */
const ROW_CHANGED = "Nothing ran, because the row changed while its menu was open.";

/**
 * What an item runs on the row as the page holds it when the item is picked: the control it
 * acts on and the act, or null when that row no longer offers the item.
 *
 * @typedef {(row: HTMLElement) => ({control: HTMLElement, act: () => void} | null)} RowMenuRun
 */

/**
 * Adds a list whose rows open a menu on a right-click.
 *
 * @param {string} list the name its rows carry in `data-row-menu`
 * @param {RowMenuDeclaration} declaration
 */
export function declareRowMenu(list, declaration) {
    declarations.set(list, declaration);
}

/**
 * The innermost row of a declared list that holds `target`, with its declaration, or null.
 *
 * @param {Element} target
 * @returns {{row: HTMLElement, declaration: RowMenuDeclaration} | null}
 */
export function declaredRowAt(target) {
    const row = target.closest("[data-row-menu]");
    const declaration = row instanceof HTMLElement ? declarations.get(row.dataset.rowMenu || "") : undefined;
    return row instanceof HTMLElement && declaration ? {row, declaration} : null;
}

/**
 * Whether a right-click on `target` belongs to the browser: a field, a link, a player, or text
 * the person selected under the pointer.
 *
 * A read-only combobox input is a control, not a field, so the three-dot menu of a row opens
 * the row's menu.
 *
 * @param {Element} target
 * @returns {boolean}
 */
export function keepsBrowserMenu(target) {
    if (target.closest('textarea, select, [contenteditable=""], [contenteditable="true"], a[href], video, audio')) {
        return true;
    }
    const input = target.closest("input");
    if (input instanceof HTMLInputElement && !NOT_FIELDS.has(input.type) && !(input.readOnly && input.closest("[data-combobox]"))) {
        return true;
    }
    const selection = window.getSelection?.();
    if (!selection || selection.isCollapsed || selection.rangeCount === 0 || String(selection).trim() === "") {
        return false;
    }
    for (let i = 0; i < selection.rangeCount; i++) {
        if (selection.getRangeAt(i).intersectsNode(target)) {
            return true;
        }
    }
    return false;
}

/**
 * Whether a row's control is hidden, inside the row or by the row's own folds.
 *
 * @param {Element} control
 * @param {Element} row
 * @returns {boolean}
 */
function isHiddenIn(control, row) {
    for (let node = /** @type {Element | null} */ (control); node !== null && node !== row.parentElement; node = node.parentElement) {
        if (node instanceof HTMLElement && node.hidden) {
            return true;
        }
    }
    return false;
}

/**
 * The control of the row an item runs: the first of the row's own marked with the action,
 * and not one of a row nested inside it.
 *
 * @param {HTMLElement} row
 * @param {string} action
 * @returns {HTMLElement | null}
 */
function rowControl(row, action) {
    const controls = row.querySelectorAll(`[data-row-action="${CSS.escape(action)}"]`);
    for (const control of controls) {
        if (control instanceof HTMLElement && control.closest("[data-row-menu]") === row && !isHiddenIn(control, row)) {
            return control;
        }
    }
    return null;
}

/**
 * The row's own three-dot combobox, and not one of a row nested inside it.
 *
 * @param {HTMLElement} row
 * @returns {HTMLElement | null}
 */
function rowCombobox(row) {
    for (const element of row.querySelectorAll("[data-combobox]")) {
        if (element instanceof HTMLElement && element.closest("[data-row-menu]") === row) {
            return element;
        }
    }
    return null;
}

/**
 * The row as the page holds it now: the row itself, else the row drawn in its place, found by
 * its id, or by its list and name when one row alone carries them. Null when none is.
 *
 * @param {HTMLElement} row
 * @returns {HTMLElement | null}
 */
function liveRow(row) {
    if (row.isConnected) {
        return row;
    }
    const list = row.dataset.rowMenu || "";
    const named = (/** @type {Element | null} */ element) => element instanceof HTMLElement && element.dataset.rowMenu === list;
    if (row.id !== "") {
        const again = document.getElementById(row.id);
        return named(again) ? /** @type {HTMLElement} */ (again) : null;
    }
    const name = row.dataset.rowName || "";
    const same = Array.from(document.querySelectorAll(`[data-row-menu="${CSS.escape(list)}"]`))
        .filter((element) => element instanceof HTMLElement && element.dataset.rowName === name);
    return same.length === 1 ? /** @type {HTMLElement} */ (same[0]) : null;
}

/**
 * Why a control cannot be used now, or "" while it can. A control that cannot says why in its
 * title or tooltip.
 *
 * @param {HTMLElement} control
 * @returns {string | null} null while the control can be used
 */
function controlRefusal(control) {
    const off = (control instanceof HTMLButtonElement && control.disabled)
        || control.getAttribute("aria-disabled") === "true"
        || control.classList.contains("is-inert");
    return off ? (control.getAttribute("title") || control.dataset.tooltip || "") : null;
}

/**
 * The name a control shows: its text, else its accessible name, else its title.
 *
 * @param {HTMLElement} control
 * @returns {string}
 */
function controlName(control) {
    const text = (control.textContent || "").replace(/\s+/g, " ").trim();
    return text || control.getAttribute("aria-label") || control.getAttribute("title") || "";
}

/**
 * The name of an item: the control's `data-row-label`, which a control whose name changes with
 * its state carries, else the declared name, else the control's own name.
 *
 * @param {RowMenuItem} item
 * @param {HTMLElement} control
 * @returns {string}
 */
function itemLabel(item, control) {
    return control.dataset.rowLabel || item.label || controlName(control);
}

/**
 * The icon classes of an item: the control's `data-row-icon`, else the declared icon, both
 * `app/icons` keys, else the control's own glyph.
 *
 * @param {RowMenuItem} item
 * @param {HTMLElement} control
 * @returns {string}
 */
function itemIcon(item, control) {
    const key = control.dataset.rowIcon || item.icon || "";
    if (key !== "") {
        return iconClasses(key);
    }
    const glyph = control.querySelector('i[class*="fa-"]');
    return glyph ? Array.from(glyph.classList).filter((name) => name.startsWith("fa")).join(" ") : "";
}

/**
 * One menu row, with its icon, its name, and its reason when it is off.
 *
 * @param {string} action
 * @param {string} icon
 * @param {string} label
 * @param {{tone?: "danger" | "warning" | "", refusal?: string | null}} [state]
 * @returns {string}
 */
function itemHtml(action, icon, label, state = {}) {
    const off = state.refusal !== null && state.refusal !== undefined;
    const tone = {danger: " menu-item--danger", warning: " menu-item--warning"}[state.tone || ""] || "";
    const classes = tone + (off ? " is-disabled" : "");
    const title = off && state.refusal !== "" ? ` data-tooltip="${escapeHtml(String(state.refusal))}"` : "";
    const glyph = icon !== "" ? `<i class="${escapeHtml(icon)}" aria-hidden="true"></i> ` : "";
    return ctxItem(action, `${glyph}${escapeHtml(label)}`, classes, title);
}

/**
 * The tone of a declared item: none, red for one that removes something, or amber when the
 * row's own control is amber, which marks that what it removes comes back.
 *
 * @param {RowMenuItem} item
 * @param {HTMLElement} control
 * @returns {"danger" | "warning" | ""}
 */
function itemTone(item, control) {
    if (!item.danger) {
        return "";
    }
    return control.classList.contains("btn--warning") ? "warning" : "danger";
}

/**
 * The tone a three-dot option's classes give its menu row.
 *
 * @param {string} optClass
 * @returns {"danger" | "warning" | ""}
 */
function optionTone(optClass) {
    const classes = optClass.split(/\s+/);
    if (classes.includes("menu-item--danger")) {
        return "danger";
    }
    return classes.includes("menu-item--warning") ? "warning" : "";
}

/**
 * Whether a row names paths for the Copy submenu.
 *
 * @param {HTMLElement} row
 * @returns {boolean}
 */
function hasRowPaths(row) {
    if ((row.dataset.rowPathsUrl || "") !== "") {
        return true;
    }
    return readRowPaths(row).length > 0;
}

/**
 * Whether every path a row names inline is a folder, so its Copy Full Path would copy what Copy
 * Folder Path copies. A row whose paths come from its URL can hold files, so it is never one.
 *
 * @param {HTMLElement} row
 * @returns {boolean}
 */
function holdsOnlyFolders(row) {
    if ((row.dataset.rowPathsUrl || "") !== "") {
        return false;
    }
    const paths = readRowPaths(row);
    return paths.length > 0 && paths.every((entry) => entry.folder === true);
}

/**
 * The paths a row names inline, as `[{path, folder}]` JSON in `data-row-paths`.
 *
 * @param {HTMLElement} row
 * @returns {RowPath[]}
 */
function readRowPaths(row) {
    try {
        const parsed = JSON.parse(row.dataset.rowPaths || "[]");
        return Array.isArray(parsed) ? parsed.filter(isRowPath) : [];
    } catch {
        return [];
    }
}

/**
 * @param {unknown} value
 * @returns {value is RowPath}
 */
function isRowPath(value) {
    return typeof value === "object" && value !== null
        && typeof (/** @type {RowPath} */ (value)).path === "string"
        && (/** @type {RowPath} */ (value)).path !== "";
}

/**
 * The paths of a row: the inline ones, or the ones its URL answers with.
 *
 * @param {HTMLElement} row
 * @returns {Promise<RowPath[] | null>} null when the request failed, which a toast reports
 */
async function rowPaths(row) {
    const url = row.dataset.rowPathsUrl || "";
    if (url === "") {
        return readRowPaths(row);
    }
    const response = await requestJson(url);
    if (!response.ok) {
        toast.error(response.message || "The paths could not be read.");
        return null;
    }
    const paths = /** @type {{data?: {paths?: unknown}} | null} */ (response.data)?.data?.paths;
    return Array.isArray(paths) ? paths.filter(isRowPath) : [];
}

/**
 * The menu of a row and what each of its items runs.
 *
 * @param {HTMLElement} row
 * @param {RowMenuDeclaration} declaration
 * @returns {{html: string, runs: RowMenuRun[]}}
 */
export function buildRowMenu(row, declaration) {
    /** @type {RowMenuRun[]} */
    const runs = [];
    const heading = (row.dataset.rowName || "").trim();
    /** @type {string[]} */
    const groups = declaration.combo
        ? comboGroups(row, runs)
        : (declaration.groups || []).map((group) => group === "copy"
            ? (hasRowPaths(row) ? ctxPathCopyMenuRows({foldersOnly: holdsOnlyFolders(row)}) : "")
            : group.map((item) => {
                const control = rowControl(row, item.action);
                if (control === null) {
                    return "";
                }
                runs.push((live) => {
                    const now = rowControl(live, item.action);
                    return now === null || controlRefusal(now) !== null ? null : {control: now, act: () => now.click()};
                });
                return itemHtml(`row-item-${runs.length - 1}`, itemIcon(item, control), itemLabel(item, control), {
                    tone: itemTone(item, control),
                    refusal: controlRefusal(control),
                });
            }).join(""));
    const body = groups.filter((group) => group !== "").join('<div class="menu-sep"></div>');
    const head = heading === "" ? "" : `<div class="menu-heading"${valueTitleHtml(heading)}>${escapeHtml(heading)}</div><div class="menu-sep"></div>`;
    return {html: body === "" ? "" : head + body, runs};
}

/**
 * The groups of a row whose actions are a three-dot combobox: its options, divided where its
 * own menu divides them, with each option's icon, name, danger and reason.
 *
 * @param {HTMLElement} row
 * @param {RowMenuRun[]} runs
 * @returns {string[]}
 */
function comboGroups(row, runs) {
    const combo = getComboboxFromElement(rowCombobox(row));
    if (combo === null) {
        return [];
    }
    const separators = combo.getSeparators();
    /** @type {string[]} */
    const groups = [""];
    let group = "";
    /** @param {import("app/combobox").ComboboxOption} option @returns {string} */
    const optionHtml = (option) => {
        if (Array.isArray(option.children) && option.children.length > 0) {
            const icon = typeof option.icon === "string" ? `<i class="${escapeHtml(option.icon)}"></i> ` : "";
            return ctxSubmenu(`${icon}${escapeHtml(option.label)}`, option.children.map(optionHtml).join(""));
        }
        const value = option.value;
        runs.push((live) => {
            const host = rowCombobox(live);
            const now = getComboboxFromElement(host);
            const offered = now === null ? null : findOption(now.getOptions(), value);
            const input = host?.querySelector("input");
            if (now === null || offered === null || offered.disabled || !(input instanceof HTMLElement)) {
                return null;
            }
            return {
                control: input,
                act: () => {
                    now.setValue("", true);
                    now.setValue(value);
                },
            };
        });
        return itemHtml(`row-item-${runs.length - 1}`, typeof option.icon === "string" ? option.icon : "", option.label, {
            tone: optionTone(option.optClass || ""),
            refusal: option.disabled ? (option.title || "") : null,
        });
    };
    for (const option of combo.getOptions()) {
        const optionGroup = option.group || "";
        if (optionGroup !== group) {
            groups.push(optionGroup === "" ? "" : ctxGroupHeading(optionGroup).replace('<div class="menu-sep"></div>', ""));
            group = optionGroup;
        }
        groups[groups.length - 1] += optionHtml(option);
        if (option.separator || separators.includes(option.value)) {
            groups.push("");
        }
    }
    return groups;
}

/**
 * The option of a three-dot menu with a value, at any depth, or null.
 *
 * @param {import("app/combobox").ComboboxOption[]} options
 * @param {string} value
 * @returns {import("app/combobox").ComboboxOption | null}
 */
function findOption(options, value) {
    for (const option of options) {
        if (Array.isArray(option.children) && option.children.length > 0) {
            const inner = findOption(option.children, value);
            if (inner !== null) {
                return inner;
            }
        } else if (option.value === value) {
            return option;
        }
    }
    return null;
}

/**
 * Opens a row's menu at (x, y). The row stays lit while its menu is open.
 *
 * @param {HTMLElement} row
 * @param {RowMenuDeclaration} declaration
 * @param {number} x
 * @param {number} y
 * @param {boolean} fromKey whether a key opened it, which puts the focus on its first item
 * @returns {boolean} whether the row had a menu to open
 */
export function openRowMenuAt(row, declaration, x, y, fromKey) {
    const {html, runs} = buildRowMenu(row, declaration);
    if (html === "") {
        return false;
    }
    const opener = document.activeElement instanceof HTMLElement && document.activeElement !== document.body
        ? document.activeElement
        : null;
    row.classList.add("is-menu-row");
    const menu = presentContextMenu(html, x, y, {
        focusFirst: fromKey,
        onDismiss: () => row.classList.remove("is-menu-row"),
    });
    // A layer that sits above the menu's own, as the Task Monitor does, carries
    // `data-row-menus-raised`, and a menu opened from one of its rows is raised over it.
    menu.classList.toggle("menu--raised", row.closest("[data-row-menus-raised]") !== null);
    const heading = (row.dataset.rowName || "").trim();
    if (heading !== "") {
        menu.setAttribute("aria-label", heading);
    }
    menu.addEventListener("click", (event) => {
        const item = contextMenuClickedItem(event);
        if (!item) {
            return;
        }
        event.preventDefault();
        event.stopPropagation();
        const action = item.getAttribute("data-action") || "";
        dismissContextMenu();
        const live = liveRow(row);
        if (action.startsWith("copy-")) {
            void rowPaths(live ?? row).then((paths) => paths === null ? false : copyPathEntries(paths, action));
            return;
        }
        const run = runs[Number(action.replace("row-item-", ""))];
        const plan = live !== null && run !== undefined ? run(live) : null;
        if (plan === null) {
            toast.info(ROW_CHANGED);
            return;
        }
        // The focus goes back to the control the key opened the menu from, else to the control
        // the item runs, and a dialog the item opens gives it back there when it closes.
        const back = opener !== null && opener.isConnected && live?.contains(opener) ? opener : plan.control;
        back.focus({preventScroll: true});
        plan.act();
    });
    return true;
}

/**
 * Where a key opens a row's menu: under the row, a little in from its start edge, and inside
 * the window.
 *
 * @param {HTMLElement} row
 * @returns {{x: number, y: number}}
 */
function underRow(row) {
    const rect = row.getBoundingClientRect();
    return {
        x: rect.left + Math.min(40, rect.width / 2),
        y: Math.max(8, Math.min(rect.bottom - 1, window.innerHeight - 8)),
    };
}

/**
 * Whether a contextmenu event comes from a long press on a touch screen, which keeps the
 * browser's own behavior.
 *
 * @param {MouseEvent} event
 * @returns {boolean}
 */
function isTouch(event) {
    return typeof PointerEvent !== "undefined" && event instanceof PointerEvent && event.pointerType === "touch";
}

/** @param {MouseEvent} event */
function onContextMenu(event) {
    // The Menu key and Shift+F10 fire this too after the keydown that opened the menu, at the
    // control that had the focus or at the menu's row that has it now.
    const target = event.target instanceof Element ? event.target : null;
    if (Date.now() - keyMenuAt < KEY_MENU_WINDOW_MS && target !== null
        && (target === keyMenuTarget || target.closest(".ctx-menu") !== null)) {
        keyMenuAt = 0;
        keyMenuTarget = null;
        event.preventDefault();
        return;
    }
    if (event.defaultPrevented || event.shiftKey || isTouch(event)) {
        return;
    }
    if (target === null || keepsBrowserMenu(target)) {
        return;
    }
    const found = declaredRowAt(target);
    if (found !== null && openRowMenuAt(found.row, found.declaration, event.clientX, event.clientY, false)) {
        event.preventDefault();
    }
}

/**
 * Opens the menu of the row that holds the focus, for the Row Menu shortcut. A text field keeps
 * the key, and a checkbox or a three-dot control does not, so the shortcut runs while editing
 * and asks here. It runs over a dialog too, as a right-click does, but only for a row inside the
 * dialog in front, such as a path in the Task Monitor, so a row behind a dialog stays shut.
 *
 * @returns {boolean} whether a row's menu opened
 */
function openFocusedRowMenu() {
    const target = document.activeElement;
    if (!(target instanceof HTMLElement) || target.closest(".ctx-menu")) {
        return false;
    }
    if (hasOpenSurface() && topSurfaceElement()?.contains(target) !== true) {
        return false;
    }
    const input = target.closest("input");
    if (target.closest("textarea, select, [contenteditable]")
        || (input instanceof HTMLInputElement && !NOT_FIELDS.has(input.type) && !(input.readOnly && input.closest("[data-combobox]")))) {
        return false;
    }
    const found = declaredRowAt(target);
    if (found === null) {
        return false;
    }
    const {x, y} = underRow(found.row);
    if (!openRowMenuAt(found.row, found.declaration, x, y, true)) {
        return false;
    }
    keyMenuAt = Date.now();
    keyMenuTarget = target;
    return true;
}

document.addEventListener("contextmenu", onContextMenu);
registerShortcut("table.menu", "row-menus", {whileEditing: true, overSurfaces: true, run: openFocusedRowMenu});
