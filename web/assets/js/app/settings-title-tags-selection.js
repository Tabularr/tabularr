/**
 * Row selection, the selection bar and its Set Group and Direction menus on the Title Tags panes.
 *
 * The server renders every pane with its rows unchecked, and the bar's actions are HTMX posts
 * that send the checked boxes. A connection's Imported row holds two boxes, its link's and a
 * hidden one for its tag, which are checked together, so the bar's tag actions and its link
 * actions both reach the row. This module owns what a partial cannot: checking with Shift on
 * checkboxes, the count in the bar, and opening its menus. It keeps the checked rows across a
 * swap of the same view, such as a search or a refresh, and drops the ones the new rows no
 * longer show, so an action never reaches a row out of sight. A pane that answers a selection
 * action carries `data-selection="clear"` and starts empty.
 *
 * It also drags tags onto a group in the left list, from every view that lists tags. A row's
 * `[data-ttag-drag]` handle names its tag, a checked row drags every checked row's tag, and a
 * drop posts the tags to `/ui/tags/groups/assign`. A row with no tag here has no handle.
 */

import {countText, formatCount} from "app/count-formatter";
import {openMenu} from "app/menu-controller";
import {opensTowardStart, pinPopoverToAnchor} from "app/popover-anchor";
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
 * The boxes of a row: a tag's one, or a link's and its tag's.
 *
 * @param {HTMLElement} row
 * @returns {HTMLInputElement[]}
 */
function boxesOf(row) {
    return /** @type {HTMLInputElement[]} */ (Array.from(row.querySelectorAll("input[data-ttag-select]")));
}

/**
 * The id of the tag a row drags onto a group: its handle's `data-ttag-drag`, else the tag id its
 * row menu reads, else its tag box. A connection's row keeps the link's id in `data-tag-id`, so
 * that is never read here. A row with none of them has no tag here and drags nothing.
 *
 * @param {HTMLElement} row
 * @returns {string}
 */
function tagIdOf(row) {
    const handle = row.querySelector("[data-ttag-drag]");
    const box = row.querySelector("input[data-ttag-select][name='tag_ids[]']");
    return (handle instanceof HTMLElement ? handle.dataset.ttagDrag : "")
        || row.dataset.ttagTagId
        || (box instanceof HTMLInputElement ? box.value : "");
}

/** The bar's buttons that act on the checked rows, which stay disabled while none is checked. */
const BAR_ACTIONS = "[data-ttag-set-group], [data-ttag-appearance], [data-ttag-set-direction], [data-ttag-unlink-selected], [data-ttag-archive], [data-ttag-clear-selection]";

/** The bar's menus, by the id each button's `data-ttag-popup` names. */
const POPUPS = ["ttag-set-group", "ttag-set-direction"];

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
        boxesOf(row).forEach((box) => {
            box.checked = on;
        });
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
    pane.querySelectorAll(BAR_ACTIONS).forEach((button) => {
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
    const directionTitle = pane.querySelector("[data-ttag-set-direction-title]");
    if (directionTitle) {
        directionTitle.textContent = "Set Direction for " + countText(count, "link", "links");
    }
    if (count === 0) {
        POPUPS.forEach((id) => closePopup(pane, id));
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
 * @param {string} id
 * @returns {HTMLElement | null}
 */
function popupOf(pane, id) {
    const popup = pane.querySelector("#" + id);
    return popup instanceof HTMLElement ? popup : null;
}

/** @returns {HTMLElement[]} the bar's menus that are open */
function openPopups(/** @type {HTMLElement} */ pane) {
    return POPUPS.map((id) => popupOf(pane, id)).filter((popup) => popup !== null && !popup.hidden);
}

/** @type {WeakMap<HTMLElement, import("app/menu-controller").MenuHandle>} */
const escapeLayers = new WeakMap();

/**
 * Opens one of the bar's menus under its button. It is fixed to the viewport, because the
 * table card clips what overflows it, and held inside the window, opening toward the side with
 * more room, because a button near the bar's right end in a narrow window would otherwise hang
 * its menu past the window's edge.
 *
 * @param {HTMLElement} pane
 * @param {HTMLElement} button
 * @param {string} id
 * @returns {void}
 */
function openPopup(pane, button, id) {
    const popup = popupOf(pane, id);
    if (!popup) {
        return;
    }
    popup.hidden = false;
    pinPopoverToAnchor(button, popup, {below: true, end: opensTowardStart(button)});
    button.setAttribute("aria-expanded", "true");
    // The menu controller closes any other open menu and closes this one on an outside
    // click. Escape closes it alone and returns focus to its button.
    escapeLayers.set(popup, openMenu({
        element: popup,
        anchor: button,
        dismiss: () => closePopup(pane, id, true),
        close: () => closePopup(pane, id),
    }));
    const filter = popup.querySelector("[data-ttag-group-filter]");
    if (filter instanceof HTMLInputElement) {
        filter.value = "";
        filterGroups(popup, "");
        filter.focus();
    } else {
        popup.querySelector(".menu-item")?.focus();
    }
}

/**
 * @param {HTMLElement} pane
 * @param {string} id
 * @param {boolean} [restoreFocus]
 * @returns {void}
 */
function closePopup(pane, id, restoreFocus = false) {
    const popup = popupOf(pane, id);
    if (!popup || popup.hidden) {
        return;
    }
    popup.hidden = true;
    escapeLayers.get(popup)?.release();
    escapeLayers.delete(popup);
    const button = pane.querySelector(`[data-ttag-popup="${id}"]`);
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
 * The click handler of the panes: the boxes, Clear, and the buttons that open the bar's menus.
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
    const opener = target.closest("[data-ttag-popup]");
    if (opener instanceof HTMLElement) {
        const id = opener.dataset.ttagPopup || "";
        const popup = popupOf(pane, id);
        if (popup && !popup.hidden) {
            closePopup(pane, id);
        } else {
            openPopup(pane, opener, id);
        }
        return;
    }
    if (openPopups(pane).some((popup) => popup.contains(target))) {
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
 * Wires the panes once: clicks, Shift without a text selection, the Set Group menu's filter, and the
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
        const row = handle?.closest("tbody tr");
        const pane = paneOf();
        if (!(row instanceof HTMLElement) || !pane || !event.dataTransfer) {
            return;
        }
        const own = tagIdOf(row);
        if (own === "") {
            return;
        }
        // A checked row drags every checked row with it. The selection holds each row's
        // `data-tag-id`, which on a connection's page is the link's id, so each is read back as
        // the tag its row links to.
        const checked = row.closest("table[data-ttag-selectable='1']") !== null && selection.ids.has(row.dataset.tagId || "");
        draggedIds = checked
            ? [...new Set(selectableRows(pane).filter((each) => selection.ids.has(each.dataset.tagId || "")).map(tagIdOf).filter((id) => id !== ""))]
            : [own];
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
    // A scroll would leave a fixed menu behind its button. The page scrolls inside the layout
    // rather than the window, and a scroll event does not bubble, so it is caught on the way
    // down. A menu's own list scrolls without closing it.
    document.addEventListener("scroll", (event) => {
        const pane = paneOf();
        if (!pane) {
            return;
        }
        POPUPS.forEach((id) => {
            const popup = popupOf(pane, id);
            if (popup && !(event.target instanceof Node && popup.contains(event.target))) {
                closePopup(pane, id);
            }
        });
    }, {capture: true, passive: true});
    document.body.addEventListener("htmx:afterSettle", () => {
        syncTagSelection();
    });
}
