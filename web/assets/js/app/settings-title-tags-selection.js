/**
 * Row selection, the bulk bar and the Set Group popup of the Title Tags panes.
 *
 * The server renders every pane with its rows unchecked, and Set Group and Archive are HTMX
 * posts that send the checked boxes. This module owns what a partial cannot: checking with
 * Shift on checkboxes, the count in the bulk bar, and opening the popup. It keeps the checked
 * tag ids across a swap of the same view, such as a search or a refresh, and drops the ones
 * the new rows no longer show, so an action never reaches a row out of sight. A pane that
 * answers a selection action carries `data-selection="clear"` and starts empty.
 */

import {countText, formatCount} from "app/count-formatter";
import {openMenu} from "app/menu-controller";
import {postToPane} from "app/settings-title-tags-dialogs";

/** The class a checked row wears. */
const SELECTED_CLASS = "is-selected";

/** @type {{view: string, ids: Set<string>, anchor: string | null}} */
const selection = {view: "", ids: new Set(), anchor: null};

/** @type {string[]} */
let draggedIds = [];

let bound = false;

/**
 * @param {ParentNode} [root]
 * @returns {HTMLElement | null}
 */
function paneOf(root = document) {
    const pane = root.querySelector("#ttag-pane");
    return pane instanceof HTMLElement ? pane : null;
}

/**
 * The rows of a pane that can be checked, in table order.
 *
 * @param {HTMLElement} pane
 * @returns {HTMLElement[]}
 */
function selectableRows(pane) {
    return /** @type {HTMLElement[]} */ (Array.from(pane.querySelectorAll("table[data-ttag-selectable='1'] tbody tr[data-tag-id]")));
}

/**
 * @param {HTMLElement} row
 * @returns {HTMLInputElement | null}
 */
function boxOf(row) {
    const box = row.querySelector("input[data-ttag-select]");
    return box instanceof HTMLInputElement ? box : null;
}

/**
 * Checks or unchecks every row between two tag ids, both included.
 *
 * @param {HTMLElement} pane
 * @param {string} fromId
 * @param {string} toId
 * @param {boolean} on
 * @returns {void}
 */
function setRange(pane, fromId, toId, on) {
    const ids = selectableRows(pane).map((row) => row.dataset.tagId || "");
    const from = ids.indexOf(fromId);
    const to = ids.indexOf(toId);
    if (from === -1 || to === -1) {
        setOne(toId, on);
        return;
    }
    for (let index = Math.min(from, to); index <= Math.max(from, to); index++) {
        setOne(ids[index], on);
    }
}

/**
 * @param {string} id
 * @param {boolean} on
 * @returns {void}
 */
function setOne(id, on) {
    if (on) {
        selection.ids.add(id);
    } else {
        selection.ids.delete(id);
    }
}

/**
 * Draws the selection onto the pane: the boxes, the row marks, the master box, the bulk
 * bar and the popup title. Ids the pane no longer shows are dropped.
 *
 * @param {ParentNode} [root]
 * @returns {void}
 */
export function applyTagSelection(root = document) {
    const pane = paneOf(root);
    if (!pane) {
        return;
    }
    const rows = selectableRows(pane);
    /** @type {Set<string>} */
    const shown = new Set();
    rows.forEach((row) => {
        const id = row.dataset.tagId || "";
        const on = selection.ids.has(id);
        if (on) {
            shown.add(id);
        }
        row.classList.toggle(SELECTED_CLASS, on);
        const box = boxOf(row);
        if (box) {
            box.checked = on;
        }
    });
    selection.ids = shown;
    const count = shown.size;

    // Read before the buttons are disabled, which takes the focus from them.
    const leavesFocus = count === 0 && pane.querySelector("[data-ttag-bulk]")?.contains(document.activeElement) === true;
    const master = pane.querySelector("input[data-ttag-select-all]");
    if (master instanceof HTMLInputElement) {
        master.checked = count > 0 && count === rows.length;
        master.indeterminate = count > 0 && count < rows.length;
    }
    pane.querySelectorAll("[data-ttag-set-group], [data-ttag-appearance], [data-ttag-link-direction], [data-ttag-archive], [data-ttag-clear-selection]").forEach((button) => {
        if (button instanceof HTMLButtonElement) {
            button.disabled = count === 0;
        }
    });
    const label = pane.querySelector("[data-ttag-bulk-count]");
    if (label) {
        label.textContent = formatCount(count) + " selected";
    }
    // Below 960px the bar stands in the search line's place while something is selected.
    pane.classList.toggle("is-selecting", count > 0);
    if (leavesFocus && master instanceof HTMLInputElement) {
        master.focus();
    }
    const title = pane.querySelector("[data-ttag-set-group-title]");
    if (title) {
        title.textContent = "Set Group for " + countText(count, "tag", "tags");
    }
    if (count === 0) {
        closeSetGroup(pane);
    }
}

/**
 * Keeps or drops the selection after a pane settles in. Another view, or a pane that
 * answers a selection action, starts empty.
 *
 * @param {ParentNode} [root]
 * @returns {void}
 */
export function syncTagSelection(root = document) {
    const pane = paneOf(root);
    if (!pane) {
        return;
    }
    const view = pane.dataset.view || "";
    if (pane.dataset.selection === "clear" || view !== selection.view) {
        selection.ids.clear();
        selection.anchor = null;
    }
    // Read once, so the settle of another island does not clear a selection made since.
    pane.removeAttribute("data-selection");
    selection.view = view;
    applyTagSelection(root);
}

/**
 * @param {HTMLElement} pane
 * @returns {HTMLElement | null}
 */
function popupOf(pane) {
    const popup = pane.querySelector("#ttag-set-group");
    return popup instanceof HTMLElement ? popup : null;
}

/** @type {WeakMap<HTMLElement, import("app/menu-controller").MenuHandle>} */
const escapeLayers = new WeakMap();

/**
 * Opens the Set Group popup under its button. It is fixed to the viewport, because the table
 * card clips what overflows it.
 *
 * @param {HTMLElement} pane
 * @param {HTMLElement} button
 * @returns {void}
 */
function openSetGroup(pane, button) {
    const popup = popupOf(pane);
    if (!popup) {
        return;
    }
    const rect = button.getBoundingClientRect();
    popup.style.top = Math.round(rect.bottom + 4) + "px";
    popup.style.left = Math.round(rect.left) + "px";
    popup.hidden = false;
    button.setAttribute("aria-expanded", "true");
    // The menu controller closes any other open menu and closes the popup on an outside
    // click. Escape closes it alone and returns focus to its button.
    escapeLayers.set(popup, openMenu({
        element: popup,
        anchor: button,
        dismiss: () => closeSetGroup(pane, true),
        close: () => closeSetGroup(pane),
    }));
    const filter = popup.querySelector("[data-ttag-group-filter]");
    if (filter instanceof HTMLInputElement) {
        filter.value = "";
        filterGroups(popup, "");
        filter.focus();
    }
}

/**
 * @param {HTMLElement} pane
 * @param {boolean} [restoreFocus]
 * @returns {void}
 */
function closeSetGroup(pane, restoreFocus = false) {
    const popup = popupOf(pane);
    if (!popup || popup.hidden) {
        return;
    }
    popup.hidden = true;
    escapeLayers.get(popup)?.release();
    escapeLayers.delete(popup);
    const button = pane.querySelector("[data-ttag-set-group]");
    if (button instanceof HTMLElement) {
        button.setAttribute("aria-expanded", "false");
        if (restoreFocus) {
            button.focus();
        }
    }
}

/**
 * Shows the groups whose name holds the typed text, ignoring letter case.
 *
 * @param {HTMLElement} popup
 * @param {string} text
 * @returns {void}
 */
function filterGroups(popup, text) {
    const needle = text.trim().toLowerCase();
    popup.querySelectorAll("[data-ttag-group-name]").forEach((item) => {
        if (item instanceof HTMLElement) {
            item.hidden = needle !== "" && !(item.dataset.ttagGroupName || "").toLowerCase().includes(needle);
        }
    });
}

function clearTextSelection() {
    const selected = window.getSelection ? window.getSelection() : null;
    if (selected && selected.rangeCount > 0) {
        selected.removeAllRanges();
    }
}

/**
 * The click handler of the panes: the boxes, Clear, and the Set Group button.
 *
 * @param {MouseEvent} event
 * @returns {void}
 */
export function handleTagSelectionClick(event) {
    const target = event.target instanceof Element ? event.target : null;
    const pane = target ? /** @type {HTMLElement | null} */ (target.closest("#ttag-pane")) : null;
    if (!target || !pane) {
        return;
    }
    const popup = popupOf(pane);
    const setGroup = target.closest("[data-ttag-set-group]");
    if (setGroup instanceof HTMLElement) {
        if (popup && !popup.hidden) {
            closeSetGroup(pane);
        } else {
            openSetGroup(pane, setGroup);
        }
        return;
    }
    if (popup && popup.contains(target)) {
        return;
    }

    if (target.closest("[data-ttag-clear-selection]")) {
        selection.ids.clear();
        selection.anchor = null;
        applyTagSelection();
        return;
    }
    const master = target.closest("input[data-ttag-select-all]");
    if (master instanceof HTMLInputElement) {
        selectableRows(pane).forEach((row) => setOne(row.dataset.tagId || "", master.checked));
        applyTagSelection();
        return;
    }
    const row = /** @type {HTMLElement | null} */ (target.closest("table[data-ttag-selectable='1'] tbody tr[data-tag-id]"));
    if (!row) {
        return;
    }
    const id = row.dataset.tagId || "";
    const box = target.closest("input[data-ttag-select]");
    if (box instanceof HTMLInputElement) {
        // The browser has already flipped the box.
        if (event.shiftKey && selection.anchor !== null) {
            setRange(pane, selection.anchor, id, box.checked);
            clearTextSelection();
        } else {
            setOne(id, box.checked);
        }
        selection.anchor = id;
        applyTagSelection();
        return;
    }
}

/**
 * Wires the panes once: clicks, Shift without a text selection, the popup's filter, and the
 * selection kept across every swap.
 *
 * @returns {void}
 */
export function initTitleTagSelection() {
    if (bound || !document.getElementById("ttag-pane")) {
        return;
    }
    bound = true;
    syncTagSelection();
    document.addEventListener("click", handleTagSelectionClick);
    document.addEventListener("dragstart", (event) => {
        const target = event.target instanceof Element ? event.target : null;
        const handle = target?.closest("#ttag-pane [data-ttag-drag]");
        const row = handle?.closest("table[data-ttag-selectable='1'] tbody tr[data-tag-id]");
        if (!(row instanceof HTMLElement) || !event.dataTransfer) {
            return;
        }
        const id = row.dataset.tagId || "";
        draggedIds = selection.ids.has(id) ? [...selection.ids] : [id];
        event.dataTransfer.effectAllowed = "move";
        event.dataTransfer.setData("text/plain", draggedIds.join(","));
    });
    document.addEventListener("dragover", (event) => {
        const target = event.target instanceof Element ? event.target : null;
        const group = target?.closest("#ttag-nav [data-ttag-drop-group]");
        if (!(group instanceof HTMLElement) || draggedIds.length === 0) {
            return;
        }
        event.preventDefault();
        if (event.dataTransfer) {
            event.dataTransfer.dropEffect = "move";
        }
        document.querySelectorAll("#ttag-nav [data-ttag-drop-group]").forEach((item) => {
            item.classList.toggle("is-drop-target", item === group);
        });
    });
    document.addEventListener("drop", (event) => {
        const target = event.target instanceof Element ? event.target : null;
        const group = target?.closest("#ttag-nav [data-ttag-drop-group]");
        if (!(group instanceof HTMLElement) || draggedIds.length === 0) {
            return;
        }
        event.preventDefault();
        void postToPane("/ui/tags/groups/assign", {group_id: group.dataset.ttagDropGroup || "", "tag_ids[]": draggedIds});
        draggedIds = [];
        document.querySelectorAll("#ttag-nav .is-drop-target").forEach((item) => item.classList.remove("is-drop-target"));
    });
    document.addEventListener("dragend", () => {
        draggedIds = [];
        document.querySelectorAll("#ttag-nav .is-drop-target").forEach((item) => item.classList.remove("is-drop-target"));
    });
    document.addEventListener("input", (event) => {
        const target = event.target instanceof HTMLInputElement ? event.target : null;
        const popup = target ? target.closest("#ttag-set-group") : null;
        if (target && popup instanceof HTMLElement && target.matches("[data-ttag-group-filter]")) {
            filterGroups(popup, target.value);
        }
    });
    // A scroll would leave the fixed popup behind its button. The page scrolls inside the
    // layout rather than the window, and a scroll event does not bubble, so it is caught on
    // the way down. The popup's own list scrolls without closing it.
    document.addEventListener("scroll", (event) => {
        const pane = paneOf();
        const popup = pane ? popupOf(pane) : null;
        if (pane && popup && !(event.target instanceof Node && popup.contains(event.target))) {
            closeSetGroup(pane);
        }
    }, {capture: true, passive: true});
    document.body.addEventListener("htmx:afterSettle", () => {
        syncTagSelection();
    });
}
