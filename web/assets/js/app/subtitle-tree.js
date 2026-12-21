/**
 * The Edit Subtitles tree: which subtitles are checked, which one is focused, and what the
 * filters, the columns and the open rows show.
 *
 * The server renders every row with its language chips and its refusals. This module keeps
 * a chip, its `+N` menu entry and its subtitle row checked together through their shared
 * `data-source`, and asks the server for one file's rows again when that file is open and on
 * screen, so the cue counts and "Reads as" arrive after the first paint. `app/subtitle-filters`
 * owns which rows the filters hide and what the modal says about it. A check mark whose row is
 * hidden is kept and left out of every action, so clearing a search brings it back. Every
 * change of the checked set or the focused subtitle is announced on the modal as
 * `subtitles:selection` or `subtitles:focus`, which is how the rest of the modal follows it
 * without importing this module's state.
 */

import {isolate} from "app/core";
import {countText} from "app/count-formatter";
import {createComboBox} from "app/combobox";
import {registerActions} from "app/actions";
import {openMenu} from "app/menu-controller";
import {setCtxDialogDismissGuard} from "app/context-menus";
import {postForm} from "app/csrf";
import {pinPopoverToAnchor, trackAnchor, unpinPopover} from "app/popover-anchor";
import {assignReceived, discardReceived, receiveSubtitle} from "app/received-subtitles";
import {discardEditsBeforeClose} from "app/subtitle-step-table";
import {applyFilterView, filtersShowing, paintStatus, readFilters, SHOW_ALL, trackRows, writeFilters} from "app/subtitle-filters";
import {addsToSelection, opensTheMenu} from "app/key-caps";

/** How many file rows read their subtitles' text at once. */
const DETAIL_READS_IN_FLIGHT = 2;

/**
 * `filters` is this window's filter bar, which a refresh of the tree takes over from the saved
 * one the server draws. `roving` is the row the Tab key reaches, as `rowName()` names it, and
 * `refocus` says that the row held the focus when its block was replaced.
 *
 * @type {{selected: Set<string>, focused: string, filters: import("app/subtitle-filters").FilterView | null, roving: string, refocus: boolean, observer: IntersectionObserver | null, queue: HTMLElement[], inFlight: number}}
 */
const state = {selected: new Set(), focused: "", filters: null, roving: "", refocus: false, observer: null, queue: [], inFlight: 0};

/** Received files remain staged until Upload launches or the modal closes. */
const received = {files: new Map(), pending: new Set(), closing: false, placedVideoId: null};

/** @type {WeakSet<HTMLElement>} */
const wiredReceivedRoots = new WeakSet();

/** @type {{menu: HTMLElement, trigger: HTMLElement, releasePosition: () => void} | null} */
let activeMenu = null;

/** @returns {HTMLElement | null} */
export function managerRoot() {
    return document.getElementById("subtitle-manager");
}

/** @returns {HTMLElement | null} */
function treeRoot() {
    return managerRoot()?.querySelector("[data-subtitle-tree]") ?? null;
}

/**
 * The checked subtitles' rows a person can see, in tree order. An action takes these alone.
 *
 * @returns {HTMLElement[]}
 */
export function selectedRows() {
    return visibleTrackRows(treeRoot()).filter((row) => state.selected.has(String(row.dataset.source || "")));
}

/**
 * The shown checked subtitles' identities, `SubtitleSource::key()`, in tree order.
 * @returns {string[]}
 */
export function selectedSources() {
    return selectedRows().map((row) => String(row.dataset.key || ""));
}

/** The analyzed files that session 4A's Upload panel can put in its plan. */
export function receivedSubtitles() {
    return Array.from(received.files.values());
}

/** Keep launched files staged for the worker, while removing them from close-time discard. */
export function releaseReceivedForUpload(ids) {
    ids.forEach((id) => received.files.delete(id));
    renderReceived();
}

/** @param {string} name @param {Record<string, unknown>} detail */
function announce(name, detail) {
    managerRoot()?.dispatchEvent(new CustomEvent(name, {detail}));
}

/** @param {string} field @param {string} value */
function remember(field, value) {
    void postForm("/ui/subtitles/view", {field, value}).catch(() => {});
}

// Selection.

/**
 * Draws the checked set onto every chip, menu entry, subtitle row and file row, and
 * announces it.
 */
export function syncSelection() {
    const root = managerRoot();
    if (!root) {
        return;
    }
    root.querySelectorAll("[data-source]").forEach((node) => {
        const on = state.selected.has(String(/** @type {HTMLElement} */ (node).dataset.source || ""));
        if (node.classList.contains("sm-row-track")) {
            node.setAttribute("aria-checked", on ? "true" : "false");
            const box = node.querySelector(".sm-check");
            if (box instanceof HTMLInputElement) {
                box.checked = on;
            }
        } else if (node.getAttribute("role") === "menuitemcheckbox") {
            node.setAttribute("aria-checked", on ? "true" : "false");
        } else if (!node.classList.contains("menu-item")) {
            node.classList.toggle("is-on", on);
        }
    });
    root.querySelectorAll("[data-video-block]").forEach((block) => {
        const keys = visibleTrackRows(block).map((row) => String(row.dataset.source || ""));
        const checked = keys.filter((key) => state.selected.has(key)).length;
        const box = block.querySelector(".sm-row-video .sm-check");
        if (box instanceof HTMLInputElement) {
            box.disabled = keys.length === 0;
            box.checked = keys.length > 0 && checked === keys.length;
            box.indeterminate = checked > 0 && checked < keys.length;
        }
        block.querySelector(".sm-row-video")?.setAttribute("aria-checked", checked === 0 ? "false" : checked === keys.length ? "true" : "mixed");
        block.querySelector(".sm-lc--more")?.classList.toggle("has-on", Array.from(block.querySelectorAll(".sm-menu [data-source]:not(.is-filtered)"))
            .some((item) => state.selected.has(String(/** @type {HTMLElement} */ (item).dataset.source || ""))));
    });
    const visible = visibleTrackRows(treeRoot());
    const all = root.querySelector(".sm-tree-head .sm-check");
    if (all instanceof HTMLInputElement) {
        const checked = visible.filter((row) => state.selected.has(String(row.dataset.source || ""))).length;
        all.disabled = visible.length === 0;
        all.checked = visible.length > 0 && checked === visible.length;
        all.indeterminate = checked > 0 && checked < visible.length;
    }
    const checked = trackRows(root).filter((row) => state.selected.has(String(row.dataset.source || "")));
    const rows = checked.filter((row) => !row.hidden);
    announce("subtitles:selection", {rows, hidden: checked.length - rows.length});
}

/** @param {ParentNode | null} tree @returns {HTMLElement[]} */
function visibleTrackRows(tree) {
    return tree ? trackRows(tree).filter((row) => !row.hidden) : [];
}

/** @param {string} key @param {boolean} on */
function setChecked(key, on) {
    if (key === "") {
        return;
    }
    if (on) {
        state.selected.add(key);
    } else {
        state.selected.delete(key);
    }
}

/** Unchecks every subtitle, the hidden ones with the rest. */
export function clearSelection() {
    state.selected.clear();
    syncSelection();
}

// Focus, which is the subtitle the preview column shows.

/** @param {HTMLElement} row */
function focusTrack(row) {
    const id = String(row.dataset.source || "");
    if (id === "" || id === state.focused) {
        return;
    }
    state.focused = id;
    managerRoot()?.querySelectorAll(".sm-row-track.is-focused").forEach((other) => other.classList.remove("is-focused"));
    row.classList.add("is-focused");
    announce("subtitles:focus", {key: String(row.dataset.key || "")});
}

/**
 * The key the preview column loads the focused subtitle by, read from its row as the tree holds
 * it now. When a refreshed tree no longer holds the focused subtitle, as after a step that
 * replaced its file with another, the first subtitle shown takes the focus, which loads its
 * preview, and the answer is empty.
 *
 * @returns {string}
 */
export function focusedPreviewKey() {
    if (state.focused === "") {
        return "";
    }
    const root = managerRoot();
    const row = root?.querySelector(`.sm-row-track[data-source="${CSS.escape(state.focused)}"]`);
    if (row instanceof HTMLElement) {
        return String(row.dataset.key || "");
    }
    state.focused = "";
    const first = root?.querySelector("[data-video-block].is-open .sm-row-track:not(.is-image):not([hidden])");
    if (first instanceof HTMLElement) {
        focusTrack(first);
    }

    return "";
}

/** Marks the focused subtitle again after its row was rendered anew. */
function restoreFocusMark() {
    if (state.focused === "") {
        return;
    }
    const row = managerRoot()?.querySelector(`.sm-row-track[data-source="${CSS.escape(state.focused)}"]`);
    row?.classList.add("is-focused");
}

// Filters and columns.

/** Applies the filter bar to the tree, and keeps its state for a refresh of the tree. */
export function applyFilters() {
    const root = managerRoot();
    const tree = treeRoot();
    if (!root || !tree) {
        return;
    }
    applyFilterView(root, tree);
    state.filters = readFilters(root, tree);
    restoreRovingRow(tree);
    syncSelection();
    observeOpenBlocks();
}

/**
 * Changes the filters of this window alone. Nothing is remembered, so the next opening has the
 * person's saved filters.
 *
 * @param {Partial<import("app/subtitle-filters").FilterView>} view
 */
function setWindowFilters(view) {
    const root = managerRoot();
    const tree = treeRoot();
    if (root && tree) {
        writeFilters(root, tree, view);
        applyFilters();
    }
}

/**
 * Shows these subtitles: turns on what hides them in this window, opens their file rows, and
 * scrolls to the first, which takes the preview and the keyboard.
 *
 * @param {HTMLElement[]} rows
 */
function revealRows(rows) {
    const root = managerRoot();
    const tree = treeRoot();
    if (!root || !tree || rows.length === 0) {
        return;
    }
    setWindowFilters(filtersShowing(root, tree, rows));
    rows.forEach((row) => {
        const block = row.closest("[data-video-block]");
        if (block instanceof HTMLElement && !block.classList.contains("is-open")) {
            setOpen(block, true);
        }
    });
    focusTrack(rows[0]);
    moveFocus(rows[0], {preventScroll: true});
    rows[0].scrollIntoView({block: "center"});
}

// Open and closed file rows.

/** @param {HTMLElement} block @param {boolean} open */
function setOpen(block, open) {
    block.classList.toggle("is-open", open);
    block.querySelector(".sm-row-video")?.setAttribute("aria-expanded", open ? "true" : "false");
    const tracks = block.querySelector(".sm-tracks");
    if (tracks instanceof HTMLElement) {
        tracks.hidden = !open;
    }
    if (open) {
        observeBlock(block);
    }
}

/**
 * Watches every open file row whose text is unread, so each is read once it scrolls into
 * view. An `Expand all` over a season reads only the rows a person can see.
 */
function observeOpenBlocks() {
    managerRoot()?.querySelectorAll('[data-video-block].is-open[data-details="unread"]').forEach((block) => observeBlock(/** @type {HTMLElement} */ (block)));
}

/** @param {HTMLElement} block */
function observeBlock(block) {
    if (block.dataset.details !== "unread" || typeof IntersectionObserver === "undefined") {
        return;
    }
    if (!state.observer) {
        state.observer = new IntersectionObserver((entries) => {
            entries.forEach((entry) => {
                const target = /** @type {HTMLElement} */ (entry.target);
                if (entry.isIntersecting && target.dataset.details === "unread" && target.classList.contains("is-open")) {
                    state.observer?.unobserve(target);
                    target.dataset.details = "queued";
                    state.queue.push(target);
                    drainDetailQueue();
                }
            });
        }, {root: treeRoot()});
    }
    state.observer.observe(block);
}

/**
 * Reads queued file rows, a few at a time, each replacing its block when it answers. The
 * check marks and filters are drawn onto a new block when it settles, in `onTreeSettle`, because
 * htmx resolves the request before the swap settles.
 */
function drainDetailQueue() {
    while (state.inFlight < DETAIL_READS_IN_FLIGHT && state.queue.length > 0) {
        const block = /** @type {HTMLElement} */ (state.queue.shift());
        if (!block.isConnected || !window.htmx) {
            continue;
        }
        state.inFlight += 1;
        const url = "/partials/subtitles/video?" + new URLSearchParams({video_id: String(block.dataset.videoId || ""), open: "1"}).toString();
        Promise.resolve(window.htmx.ajax("GET", url, {source: block, target: block, swap: "outerHTML"}))
            .catch(() => {
                block.dataset.details = "failed";
            })
            .finally(() => {
                state.inFlight -= 1;
                drainDetailQueue();
            });
    }
}

// The menus: a file row's `+N`, the Columns menu and the action bar's More menu.

/** The items of a menu the arrow keys move between, which skip a disabled item. */
const MENU_ITEMS = '[role="menuitemcheckbox"]:not(:disabled), [role="menuitem"]:not(:disabled)';

/** @type {import("app/menu-controller").MenuHandle|null} */
let menuEscapeLayer = null;

/**
 * Opens the menu beside `trigger`, or closes it when it is the open one.
 *
 * @param {HTMLElement} trigger
 */
export function toggleMenu(trigger) {
    const menu = trigger.parentElement?.querySelector(".sm-menu");
    if (!(menu instanceof HTMLElement)) {
        return;
    }
    const wasOpen = activeMenu?.menu === menu;
    closeMenu(false);
    if (wasOpen) {
        return;
    }
    // A manual popover paints in the top layer, above the preview's sticky cue table head,
    // its video and every other stacking context of the modal, as the combobox menu does.
    if (!menu.hasAttribute("popover")) {
        menu.setAttribute("popover", "manual");
    }
    menu.hidden = false;
    menu.showPopover();
    pinPopoverToAnchor(trigger, menu);
    trigger.setAttribute("aria-expanded", "true");
    activeMenu = {menu, trigger, releasePosition: trackAnchor(trigger, menu)};
    const first = menu.querySelector(MENU_ITEMS);
    if (first instanceof HTMLElement) {
        first.focus();
    }
    document.addEventListener("keydown", onMenuKeydown, true);
    // The menu controller closes any other open menu and closes this one on an outside click.
    // Escape closes the open menu and nothing else, and the modal around it stays open.
    menuEscapeLayer = openMenu({element: menu, anchor: trigger, dismiss: () => closeMenu(true), close: () => closeMenu(false)});
}

/**
 * Closes the open menu, if any.
 *
 * @param {boolean} returnFocus
 */
export function closeMenu(returnFocus) {
    if (!activeMenu) {
        return;
    }
    const {menu, trigger, releasePosition} = activeMenu;
    activeMenu = null;
    menuEscapeLayer?.release();
    menuEscapeLayer = null;
    releasePosition();
    menu.hidePopover();
    menu.hidden = true;
    unpinPopover(menu);
    trigger.setAttribute("aria-expanded", "false");
    document.removeEventListener("keydown", onMenuKeydown, true);
    if (returnFocus) {
        trigger.focus();
    }
}

/**
 * The arrow keys walk the open menu's items.
 *
 * @param {KeyboardEvent} event
 */
function onMenuKeydown(event) {
    if (!activeMenu) {
        return;
    }
    if (event.key === "ArrowDown" || event.key === "ArrowUp") {
        const items = /** @type {HTMLElement[]} */ (Array.from(activeMenu.menu.querySelectorAll(MENU_ITEMS)));
        const index = items.indexOf(/** @type {HTMLElement} */ (document.activeElement));
        const next = items[(index + (event.key === "ArrowDown" ? 1 : -1) + items.length) % items.length];
        event.preventDefault();
        event.stopPropagation();
        next?.focus();
    }
}

// Keyboard use of the tree.

/** Whether the tree itself hides `row`. @param {HTMLElement} tree @param {HTMLElement} row */
function isHiddenIn(tree, row) {
    const hidden = row.closest("[hidden]");
    return hidden !== null && tree.contains(hidden);
}

/** @returns {HTMLElement[]} */
function visibleRows() {
    const tree = treeRoot();
    if (!tree) {
        return [];
    }
    // Step 2 hides the whole tree, which says nothing about its rows.
    return /** @type {HTMLElement[]} */ (Array.from(tree.querySelectorAll('[role="treeitem"]')))
        .filter((row) => !isHiddenIn(tree, row));
}

/** A row's name across renderings. @param {Element} row */
function rowName(row) {
    return row.getAttribute("data-source") ?? "video:" + (row.closest("[data-video-block]")?.getAttribute("data-video-id") ?? "");
}

/** @param {HTMLElement} row */
function setRovingRow(row) {
    treeRoot()?.querySelectorAll('[role="treeitem"][tabindex="0"]').forEach((other) => other.setAttribute("tabindex", "-1"));
    row.setAttribute("tabindex", "0");
    state.roving = rowName(row);
}

/** @param {HTMLElement} row @param {FocusOptions} [options] */
function moveFocus(row, options) {
    setRovingRow(row);
    row.focus(options);
}

/**
 * Keeps one shown row in the Tab order, after a filter hid it or its block was replaced: the
 * same row when it shows, else the first that does. A replaced row that held the focus takes
 * it back.
 *
 * @param {HTMLElement} tree
 */
function restoreRovingRow(tree) {
    const current = tree.querySelector('[role="treeitem"][tabindex="0"]');
    if (!(current instanceof HTMLElement) || isHiddenIn(tree, current) || rowName(current) !== state.roving) {
        const rows = visibleRows();
        const row = rows.find((item) => rowName(item) === state.roving) ?? rows[0];
        if (row) {
            setRovingRow(row);
        }
    }
    if (state.refocus) {
        state.refocus = false;
        const row = tree.querySelector('[role="treeitem"][tabindex="0"]');
        if (row instanceof HTMLElement) {
            row.focus({preventScroll: true});
        }
    }
}

/** @param {KeyboardEvent} event */
function onTreeKeydown(event) {
    const row = event.target instanceof HTMLElement ? event.target.closest('[role="treeitem"]') : null;
    if (!(row instanceof HTMLElement) || event.target !== row) {
        return;
    }
    const rows = visibleRows();
    const index = rows.indexOf(row);
    const block = /** @type {HTMLElement | null} */ (row.closest("[data-video-block]"));
    const isVideo = row.classList.contains("sm-row-video");
    const handled = () => {
        event.preventDefault();
        event.stopPropagation();
    };
    switch (event.key) {
        case "ArrowDown":
        case "ArrowUp": {
            const next = rows[index + (event.key === "ArrowDown" ? 1 : -1)];
            if (next) {
                moveFocus(next);
            }
            handled();
            break;
        }
        case "Home":
        case "End": {
            const next = event.key === "Home" ? rows[0] : rows[rows.length - 1];
            if (next) {
                moveFocus(next);
            }
            handled();
            break;
        }
        case "ArrowRight":
            if (isVideo && block && !block.classList.contains("is-open")) {
                setOpen(block, true);
            } else if (isVideo && rows[index + 1]?.classList.contains("sm-row-track")) {
                moveFocus(rows[index + 1]);
            }
            handled();
            break;
        case "ArrowLeft":
            if (isVideo && block?.classList.contains("is-open")) {
                setOpen(block, false);
            } else if (!isVideo && block) {
                const parent = block.querySelector(".sm-row-video");
                if (parent instanceof HTMLElement) {
                    moveFocus(parent);
                }
            }
            handled();
            break;
        case " ":
            if (isVideo && block) {
                checkVideo(block);
            } else {
                const key = String(row.dataset.source || "");
                setChecked(key, !state.selected.has(key));
                syncSelection();
            }
            handled();
            break;
        case "Enter":
            if (isVideo && block) {
                setOpen(block, !block.classList.contains("is-open"));
            } else {
                focusTrack(row);
            }
            handled();
            break;
        default:
    }
}

/**
 * Checks the file's subtitles the filters show, or unchecks them when all are checked.
 *
 * @param {HTMLElement} block
 */
function checkVideo(block) {
    const keys = visibleTrackRows(block).map((row) => String(row.dataset.source || ""));
    const allOn = keys.length > 0 && keys.every((key) => state.selected.has(key));
    keys.forEach((key) => setChecked(key, !allOn));
    syncSelection();
}

/** Checks the visible subtitles in the tree, or unchecks them when all are checked. */
function checkAll() {
    const keys = visibleTrackRows(treeRoot()).map((row) => String(row.dataset.source || ""));
    const allOn = keys.length > 0 && keys.every((key) => state.selected.has(key));
    keys.forEach((key) => setChecked(key, !allOn));
    syncSelection();
}

/** The current modal's file scope, including the videos in its visible tree. */
function receivedScope() {
    const root = managerRoot();
    const params = new URLSearchParams(String(root?.dataset.scope || ""));
    const ids = Array.from(root?.querySelectorAll("[data-video-block]") || [])
        .map((block) => Number(/** @type {HTMLElement} */ (block).dataset.videoId))
        .filter((id) => Number.isSafeInteger(id) && id > 0);
    return {video_ids: ids, folder_path: String(params.get("folder_path") || "")};
}

/** @param {string} message */
function receivedNote(message) {
    const note = managerRoot()?.querySelector("[data-subtitle-note]");
    const text = note?.querySelector("[data-subtitle-note-text]");
    if (note instanceof HTMLElement && text) {
        text.textContent = message;
        note.classList.add("is-warning");
        // Under a New Subtitles strip the note waits hidden until it has something to say.
        note.hidden = false;
    }
}

/**
 * The language a received file is saved under: its name's tag, else its text's when the
 * detector is sure, else `??`, as the server names the file.
 *
 * @param {Record<string, unknown>} data
 */
export function receivedLanguage(data) {
    if (data.name_language) {
        return String(data.name_language);
    }
    return data.text_language_reliable === true && data.text_language ? String(data.text_language) : "??";
}

/**
 * The received bar's sentence.
 *
 * @param {number} received
 * @param {number} matched
 * @param {number} unmatched
 */
export function receivedSummary(received, matched, unmatched) {
    const files = `${countText(received, "file", "files")} received.`;
    const placed = `${countText(matched, "is", "are")} matched and ${countText(unmatched, "needs", "need")} a video.`;
    return `${files} ${placed} None is saved yet.`;
}

/** Turn the server-rendered row into one DOM node. */
function receivedRow(data) {
    const template = document.createElement("template");
    template.innerHTML = String(data.row_html || "").trim();
    const row = template.content.firstElementChild;
    return row instanceof HTMLElement ? row : null;
}

/** Reattach transient rows when htmx refreshes a file or the tree. */
function renderReceived() {
    const root = managerRoot();
    const tree = treeRoot();
    if (!root || !tree) {
        return;
    }
    root.querySelectorAll(".sm-row-received, .sm-received-chip, .sm-received-unmatched").forEach((node) => node.remove());
    tree.querySelectorAll("[data-video-block]").forEach((node) => {
        const block = /** @type {HTMLElement} */ (node);
        delete block.dataset.receivedCount;
    });

    const unmatched = [];
    const matchedCounts = new Map();
    for (const data of received.files.values()) {
        const videoId = Number(data.video_id);
        const block = Number.isSafeInteger(videoId) && videoId > 0
            ? tree.querySelector(`[data-video-block][data-video-id="${videoId}"]`) : null;
        const row = receivedRow(data);
        if (!(block instanceof HTMLElement) || row === null) {
            if (row !== null) {
                unmatched.push(row);
            }
            continue;
        }
        const tracks = block.querySelector(".sm-tracks");
        tracks?.append(row);
        const chip = document.createElement("span");
        chip.className = "sm-lc sm-lc--received sm-received-chip";
        chip.dataset.tooltip = `Received: ${isolate(String(data.name || ""))}`;
        chip.textContent = receivedLanguage(data);
        block.querySelector(".sm-chips")?.append(chip);
        matchedCounts.set(videoId, (matchedCounts.get(videoId) || 0) + 1);
    }
    tree.querySelectorAll("[data-video-block]").forEach((node) => {
        const block = /** @type {HTMLElement} */ (node);
        const count = matchedCounts.get(Number(block.dataset.videoId)) || 0;
        if (count > 0) {
            block.dataset.receivedCount = String(count);
        }
        paintStatus(block);
    });
    if (unmatched.length > 0) {
        const group = document.createElement("div");
        group.className = "sm-unmatched sm-received-unmatched";
        const heading = document.createElement("div");
        heading.className = "sm-unmatched-head";
        heading.textContent = `${countText(unmatched.length, "received file needs", "received files need")} a video. Drag onto a video, or pick one.`;
        group.append(heading);
        const videos = Array.from(tree.querySelectorAll("[data-video-block]"));
        const options = [{value: "", label: "Pick a Video"}, ...videos.map((video) => {
            const value = String(/** @type {HTMLElement} */ (video).dataset.videoId || "");
            const name = video.querySelector(".sm-vn");
            const label = [name?.querySelector(".sm-ep")?.textContent, name?.querySelector(".sm-ttl")?.textContent]
                .map((part) => String(part || "").trim()).filter((part) => part !== "").join(" ") || value;
            return {value, label};
        })];
        unmatched.forEach((row) => {
            const picker = row.querySelector("[data-received-picker]");
            if (picker instanceof HTMLElement && !picker.querySelector(".combobox")) {
                const id = row.getAttribute("data-received-id") || "";
                createComboBox({
                    container: picker,
                    options,
                    selectedValue: "",
                    className: "combobox--sm",
                    ariaLabel: picker.dataset.label || "Pick a Video",
                    searchable: true,
                    searchAbove: 10,
                    onChange: (value) => pickReceivedVideo(id, value),
                });
            }
            group.append(row);
        });
        tree.append(group);
    }

    const bar = root.querySelector("[data-subtitle-received]");
    if (bar instanceof HTMLElement) {
        bar.hidden = received.files.size === 0 && received.pending.size === 0;
        bar.replaceChildren();
        if (!bar.hidden) {
            const status = document.createElement("span");
            status.textContent = received.files.size === 0 && received.pending.size > 0
                ? "Receiving subtitle files…"
                : receivedSummary(received.files.size, Array.from(matchedCounts.values()).reduce((sum, count) => sum + count, 0), unmatched.length);
            const discard = document.createElement("button");
            discard.type = "button";
            discard.className = "btn btn--xs btn--ghost";
            discard.dataset.action = "subtitles.discard-received";
            discard.textContent = "Discard";
            bar.append(status, discard);
            if (received.files.size > 0 && received.pending.size === 0) {
                const review = document.createElement("button");
                review.type = "button";
                review.className = "btn btn--xs btn--primary";
                review.dataset.action = "subtitles.review-upload";
                review.textContent = "Review and Upload";
                bar.append(review);
            }
        }
    }
}

/** @param {CustomEvent<{files: File[], handled: boolean}>} event */
function onReceivedFiles(event) {
    event.detail.handled = true;
    const scope = receivedScope();
    const placedVideoId = received.placedVideoId;
    received.placedVideoId = null;
    for (const file of event.detail.files) {
        const pending = receiveSubtitle(file, scope, placedVideoId, () => received.closing)
            .then((data) => {
                if (typeof data.id !== "string" || !receivedRow(data)) {
                    throw new Error("The server did not describe this subtitle.");
                }
                received.files.set(data.id, data);
            })
            .catch((error) => receivedNote(error instanceof Error ? error.message : "The subtitle could not be received."))
            .finally(() => {
                received.pending.delete(pending);
                renderReceived();
            });
        received.pending.add(pending);
    }
    renderReceived();
}

/**
 * Places a received file on the video picked in its list.
 *
 * @param {string} id the received file
 * @param {string} value the picked video's id, or "" for Pick a Video
 */
function pickReceivedVideo(id, value) {
    const videoId = Number(value);
    if (!received.files.has(id) || !Number.isSafeInteger(videoId) || videoId < 1) {
        return;
    }
    void assignReceived(id, receivedScope(), videoId).then((data) => {
        received.files.set(id, data);
        renderReceived();
    }).catch((error) => receivedNote(error instanceof Error ? error.message : "The video could not be assigned."));
}

/** File drops remember the video row; dragging a received row assigns its video. */
function onReceivedDrop(event) {
    const target = event.target instanceof Element ? event.target.closest("[data-video-block]") : null;
    const videoId = Number(/** @type {HTMLElement | null} */ (target)?.dataset.videoId);
    const internalId = event.dataTransfer?.getData("application/x-subtitle-received") || "";
    if (internalId !== "" && received.files.has(internalId)) {
        event.preventDefault();
        event.stopPropagation();
        target?.classList.remove("is-received-target");
        if (Number.isSafeInteger(videoId) && videoId > 0) {
            void assignReceived(internalId, receivedScope(), videoId).then((data) => {
                received.files.set(internalId, data);
                renderReceived();
            }).catch((error) => receivedNote(error instanceof Error ? error.message : "The video could not be assigned."));
        }
        return;
    }
    received.placedVideoId = target && Number.isSafeInteger(videoId) && videoId > 0 ? videoId : null;
}

/** @param {HTMLElement} root */
function wireReceived(root) {
    if (wiredReceivedRoots.has(root)) {
        return;
    }
    wiredReceivedRoots.add(root);
    root.addEventListener("subtitles:received", (event) => onReceivedFiles(/** @type {CustomEvent} */ (event)));
    root.addEventListener("drop", onReceivedDrop, true);
    root.addEventListener("dragstart", (event) => {
        const row = event.target instanceof Element ? event.target.closest(".sm-received-unmatched-row") : null;
        if (row && event.dataTransfer) {
            event.dataTransfer.setData("application/x-subtitle-received", row.getAttribute("data-received-id") || "");
        }
    });
    root.addEventListener("dragover", (event) => {
        if (!Array.from(event.dataTransfer?.types || []).includes("application/x-subtitle-received")) {
            return;
        }
        const target = event.target instanceof Element ? event.target.closest("[data-video-block]") : null;
        if (target) {
            event.preventDefault();
            target.classList.add("is-received-target");
        }
    });
    root.addEventListener("dragleave", (event) => {
        const target = event.target instanceof Element ? event.target.closest("[data-video-block]") : null;
        if (target && !(event.relatedTarget instanceof Node && target.contains(event.relatedTarget))) {
            target.classList.remove("is-received-target");
        }
    });
    const backdrop = root.closest(".modal-backdrop");
    if (backdrop) {
        setCtxDialogDismissGuard(backdrop, async () => {
            if (!await discardEditsBeforeClose()) {
                return false;
            }
            received.closing = true;
            await Promise.allSettled(Array.from(received.pending));
            try {
                await discardReceived(Array.from(received.files.keys()));
                received.files.clear();
                return true;
            } catch (error) {
                received.closing = false;
                receivedNote(error instanceof Error ? error.message : "Received subtitles could not be discarded.");
                return false;
            }
        });
    }
}

/**
 * Starts the tree after the modal or a refreshed tree region lands. A check mark that names a
 * subtitle the new tree no longer holds is dropped.
 *
 * @param {HTMLElement} tree
 */
function mountTree(tree) {
    const root = managerRoot();
    if (root) {
        wireReceived(root);
    }
    const present = new Set(trackRows(tree).map((row) => String(row.dataset.source || "")));
    Array.from(state.selected).forEach((key) => {
        if (!present.has(key)) {
            state.selected.delete(key);
        }
    });
    state.observer?.disconnect();
    state.observer = null;
    state.queue = [];
    tree.addEventListener("keydown", onTreeKeydown);
    tree.addEventListener("htmx:beforeSwap", onTreeBeforeSwap);
    tree.addEventListener("htmx:afterSettle", onTreeSettle);
    if (root && state.filters !== null) {
        writeFilters(root, tree, state.filters);
    }
    applyFilters();
    restoreFocusMark();
    renderReceived();
    openOnFiles(tree);
    if (state.focused === "") {
        const row = tree.querySelector("[data-video-block].is-open .sm-row-track:not(.is-image):not([hidden])");
        if (row instanceof HTMLElement) {
            focusTrack(row);
        }
    }
}

/**
 * Checks and shows the subtitle files the modal was opened on, which the server names in
 * `data-opened` on the first tree alone, previews the one it names first, which is where the
 * walk of a Review starts, and announces `subtitles:opened` once they are checked. A file no
 * video claims has only its row to scroll to.
 *
 * @param {HTMLElement} tree
 */
function openOnFiles(tree) {
    const opened = String(tree.dataset.opened || "").split(" ").filter((id) => id !== "");
    const rank = (/** @type {HTMLElement} */ row) => opened.indexOf(String(row.dataset.source || ""));
    const rows = trackRows(tree).filter((row) => rank(row) >= 0).sort((a, b) => rank(a) - rank(b));
    if (rows.length === 0) {
        tree.querySelector(".sm-unmatched-row.is-opened")?.scrollIntoView({block: "center"});
        return;
    }
    rows.forEach((row) => setChecked(String(row.dataset.source || ""), true));
    revealRows(rows);
    announce("subtitles:opened", {});
}

/**
 * Shows one subtitle in the preview, with its file row open and scrolled to, and leaves what is
 * checked as it is, because the selection is the person's. The walk of Checked moves on this way.
 *
 * @param {string} source the row's `data-source`
 */
export function showSource(source) {
    const tree = treeRoot();
    const row = tree ? trackRows(tree).find((track) => String(track.dataset.source || "") === source) : undefined;
    if (row) {
        revealRows([row]);
    }
}

/** @param {Event} event */
function onTreeBeforeSwap(event) {
    const active = document.activeElement;
    if (event.target instanceof HTMLElement && active instanceof HTMLElement && active.getAttribute("role") === "treeitem" && event.target.contains(active)) {
        state.refocus = true;
    }
}

/** Draws the check marks, the filters and the focus onto a file row the server sent again. */
function onTreeSettle() {
    applyFilters();
    restoreFocusMark();
    renderReceived();
}

/** Forgets the last modal's check marks and focus, for a new opening. */
export function resetTree() {
    closeMenu(false);
    state.selected.clear();
    state.focused = "";
    state.filters = null;
    state.roving = "";
    state.refocus = false;
    state.observer?.disconnect();
    state.observer = null;
    state.queue = [];
    received.files.clear();
    received.pending.clear();
    received.closing = false;
    received.placedVideoId = null;
}

registerActions({
    "subtitles.mount-tree": (element) => mountTree(element),
    "subtitles.discard-received": () => {
        received.closing = true;
        void Promise.allSettled(Array.from(received.pending)).then(async () => {
            await discardReceived(Array.from(received.files.keys()));
            received.files.clear();
        }).catch((error) => receivedNote(error instanceof Error ? error.message : "Received subtitles could not be discarded."))
            .finally(() => {
                received.closing = false;
                renderReceived();
            });
    },
    "subtitles.check-track": (element) => {
        const row = element.closest(".sm-row-track");
        if (row instanceof HTMLElement) {
            setChecked(String(row.dataset.source || ""), element instanceof HTMLInputElement && element.checked);
            syncSelection();
        }
    },
    "subtitles.check-chip": (element) => {
        const key = String(element.dataset.source || "");
        if (element.classList.contains("is-filtered")) {
            closeMenu(false);
            revealRows(trackRows(treeRoot() ?? element).filter((row) => row.dataset.source === key));
            return;
        }
        setChecked(key, !state.selected.has(key));
        syncSelection();
    },
    "subtitles.show-all": () => {
        setWindowFilters(SHOW_ALL);
        const row = treeRoot()?.querySelector('[role="treeitem"][tabindex="0"]');
        if (row instanceof HTMLElement) {
            row.focus({preventScroll: true});
        }
    },
    "subtitles.check-video": (element) => {
        const block = element.closest("[data-video-block]");
        if (block instanceof HTMLElement) {
            checkVideo(block);
        }
    },
    "subtitles.check-all": () => checkAll(),
    "subtitles.toggle-video": (element) => {
        const block = element.closest("[data-video-block]");
        if (block instanceof HTMLElement) {
            setOpen(block, !block.classList.contains("is-open"));
        }
    },
    "subtitles.focus-track": (element, event) => {
        if (event.target instanceof Element && event.target.closest(".checkbox-hit-area")) {
            return;
        }
        // A Ctrl+click on a Mac is a right-click, which checks and focuses nothing.
        if (event instanceof MouseEvent && opensTheMenu(event)) {
            return;
        }
        if (event instanceof MouseEvent && addsToSelection(event)) {
            event.preventDefault();
            const key = String(element.dataset.source || "");
            setChecked(key, !state.selected.has(key));
            syncSelection();
            return;
        }
        focusTrack(element);
    },
    "subtitles.expand-all": () => managerRoot()?.querySelectorAll("[data-video-block]").forEach((block) => setOpen(/** @type {HTMLElement} */ (block), true)),
    "subtitles.collapse-all": () => managerRoot()?.querySelectorAll("[data-video-block]").forEach((block) => setOpen(/** @type {HTMLElement} */ (block), false)),
    "subtitles.open-more": (element) => toggleMenu(element),
    "subtitles.open-columns": (element) => toggleMenu(element),
    "subtitles.toggle-kind": (element) => {
        const on = element.getAttribute("aria-pressed") !== "true";
        element.setAttribute("aria-pressed", on ? "true" : "false");
        applyFilters();
        remember(String(element.dataset.kind || ""), on ? "1" : "0");
    },
    "subtitles.language": (element, event) => {
        const tree = treeRoot();
        const value = event.target instanceof HTMLInputElement ? event.target.value : "";
        if (!tree || !element.contains(/** @type {Node} */ (event.target))) {
            return;
        }
        tree.dataset.language = value;
        applyFilters();
        remember("language", value);
    },
    "subtitles.filter-text": () => applyFilters(),
    "subtitles.toggle-column": (element) => {
        const tree = treeRoot();
        const column = String(element.dataset.column || "");
        if (!tree || column === "") {
            return;
        }
        const shown = element.getAttribute("aria-checked") !== "true";
        element.setAttribute("aria-checked", shown ? "true" : "false");
        tree.classList.toggle(`sm-hide-${column}`, !shown);
        const columns = Array.from(element.closest(".sm-menu")?.querySelectorAll('[role="menuitemcheckbox"][aria-checked="true"]') ?? [])
            .map((item) => String(/** @type {HTMLElement} */ (item).dataset.column || ""));
        remember("columns", columns.join(","));
    },
});
