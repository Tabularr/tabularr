/**
 * The row menu of the Edit Tracks dialog, Select Similar Tracks.
 *
 * Each row's ⋯ button and a right-click on the row open it. It lists the tracks that share the
 * row's language, place, codec or type, each with how many there are, from likeThis() in
 * track-editor-selection.js. Picking an entry replaces the selection, and Ctrl+click adds to
 * it. A right-click on a text field or on selected text keeps the browser's own menu.
 */
import {formatCount} from "app/count-formatter";
import {calloutHtml} from "app/callout";
import {escapeHtml} from "app/core";
import {commandKey} from "app/key-caps";
import {openMenu} from "app/menu-controller";
import {iconClasses} from "app/icons";
import {fixedOriginFor, pinPopoverToAnchor, trackAnchor, unpinPopover} from "app/popover-anchor";
import {languageTagText} from "app/language-field";
import {languageDisplayName} from "app/track-editor-rows";
import {trackOfElement} from "app/track-editor-model";
import {applySelection, describedTrackRow, shownTrackRows, trackSelection} from "app/track-editor-selected";
import {add, likeThis, pick} from "app/track-editor-selection";

/** @typedef {ReturnType<typeof likeThis>[number]} LikeEntry */

/** The icon of each entry, by its key. The entry for every track of a type takes the type's. */
const ENTRY_ICONS = {language: "track-language", place: "track-position", codec: "track-codec"};
const TYPE_ICONS = {video: "track-video", audio: "track-audio", text: "track-text"};

/** How far a menu opened at the pointer keeps from the viewport's edges. */
const EDGE = 8;

/** @type {LikeEntry[]} */
let entries = [];
/** The ⋯ button the menu opened from, or the row's button after a right-click. @type {HTMLElement|null} */
let openButton = null;
/** @type {import("app/menu-controller").MenuHandle|null} */
let escapeLayer = null;
/** @type {(() => void)|null} */
let stopTracking = null;

/** The body-level menu, built once. */
function rowMenu() {
    let el = document.getElementById("et-row-menu");
    if (!(el instanceof HTMLElement)) {
        el = document.createElement("div");
        el.id = "et-row-menu";
        el.className = "menu menu--sm menu--fixed et-like-entries";
        el.setAttribute("role", "menu");
        el.setAttribute("aria-label", "Select similar tracks");
        el.hidden = true;
        el.addEventListener("click", onMenuClick);
        el.addEventListener("keydown", onMenuKeydown);
        document.body.appendChild(el);
    }
    return el;
}

/** @param {string} key */
function languageName(key) {
    return languageDisplayName(key) || languageTagText(key);
}

/** @param {LikeEntry} entry @param {string} type */
function entryIcon(entry, type) {
    const key = entry.key === "type" ? TYPE_ICONS[/** @type {keyof typeof TYPE_ICONS} */ (type)] : ENTRY_ICONS[/** @type {keyof typeof ENTRY_ICONS} */ (entry.key)];
    return iconClasses(key || "track-type");
}

/**
 * The menu's rows for one track.
 *
 * @param {import("app/track-editor-selection").TrackRow} described
 */
function menuHtml(described) {
    const items = entries.map((entry, index) => `<button type="button" class="menu-item" role="menuitem" data-et-like="${index}">`
        + `<i class="${escapeHtml(entryIcon(entry, described.type))} menu-item-icon" aria-hidden="true"></i>`
        + `<span class="menu-item-label">${escapeHtml(entry.label)}</span>`
        + `<span class="menu-item-meta">${formatCount(entry.count)}</span></button>`).join("");
    return '<div class="menu-heading">Select Similar Tracks</div>'
        + items
        + '<div class="menu-sep" role="presentation"></div>'
        + calloutHtml(`Replaces the selection. ${commandKey()}+click adds to it.`, {tone: "guide", icon: "guide", small: true, extra: "et-like-guide"});
}

/**
 * Opens the menu for a row, under its ⋯ button, or at a point for a right-click.
 *
 * @param {HTMLElement} row @param {{x: number, y: number}|null} point
 */
function openRowMenu(row, point) {
    closeRowMenu(false);
    const track = trackOfElement(row);
    const described = track ? describedTrackRow(track) : null;
    const button = row.querySelector(".et-like-this");
    if (described === null || !(button instanceof HTMLElement)) {
        return;
    }
    entries = likeThis(described, shownTrackRows(), languageName);
    const menu = rowMenu();
    menu.innerHTML = menuHtml(described);
    menu.hidden = false;
    openButton = button;
    button.setAttribute("aria-expanded", "true");
    // The menu controller closes any other open menu and closes this one on a click outside
    // it and the row's button. Escape closes it alone and returns focus to that button.
    escapeLayer = openMenu({
        element: menu,
        anchor: button,
        dismiss: () => closeRowMenu(true),
        close: () => closeRowMenu(false),
        returnFocus: button,
    });
    if (point === null) {
        pinPopoverToAnchor(button, menu);
        stopTracking = trackAnchor(button, menu);
    } else {
        placeAtPoint(menu, point);
        // A menu at the pointer has nothing to follow, so a scroll or a resize closes it.
        const close = () => closeRowMenu(false);
        window.addEventListener("scroll", close, {passive: true, capture: true});
        window.addEventListener("resize", close);
        stopTracking = () => {
            window.removeEventListener("scroll", close, {capture: true});
            window.removeEventListener("resize", close);
        };
    }
    const first = menu.querySelector(".menu-item");
    if (first instanceof HTMLElement) {
        first.focus();
    }
}

/** Places the menu with its corner at a point, kept inside the viewport. @param {HTMLElement} menu @param {{x: number, y: number}} point */
function placeAtPoint(menu, point) {
    menu.style.position = "fixed";
    const origin = fixedOriginFor(menu);
    const left = Math.max(EDGE, Math.min(point.x, window.innerWidth - menu.offsetWidth - EDGE));
    const top = point.y + menu.offsetHeight + EDGE > window.innerHeight
        ? Math.max(EDGE, point.y - menu.offsetHeight)
        : point.y;
    menu.style.left = `${Math.floor(left - origin.left)}px`;
    menu.style.top = `${Math.floor(top - origin.top)}px`;
    menu.style.right = "auto";
    menu.style.bottom = "auto";
}

/** @param {boolean} refocus whether focus returns to the row's ⋯ button */
function closeRowMenu(refocus) {
    const button = openButton;
    openButton = null;
    escapeLayer?.release();
    escapeLayer = null;
    entries = [];
    stopTracking?.();
    stopTracking = null;
    const menu = document.getElementById("et-row-menu");
    if (menu instanceof HTMLElement && !menu.hidden) {
        menu.hidden = true;
        menu.innerHTML = "";
        unpinPopover(menu);
    }
    button?.setAttribute("aria-expanded", "false");
    if (refocus && button instanceof HTMLElement && button.isConnected) {
        button.focus();
    }
}

/** @param {MouseEvent} event */
function onMenuClick(event) {
    const item = event.target instanceof Element ? event.target.closest("[data-et-like]") : null;
    const entry = item ? entries[Number(item.getAttribute("data-et-like"))] : undefined;
    if (!entry) {
        return;
    }
    const rows = shownTrackRows();
    const adds = event.ctrlKey || event.metaKey;
    closeRowMenu(true);
    applySelection(adds ? add(trackSelection(), rows, entry.query) : pick(rows, entry.query));
}

/** @param {KeyboardEvent} event */
function onMenuKeydown(event) {
    const items = [...rowMenu().querySelectorAll(".menu-item")];
    const at = items.indexOf(/** @type {Element} */ (document.activeElement));
    if (event.key === "ArrowDown" || event.key === "ArrowUp") {
        event.preventDefault();
        const step = event.key === "ArrowDown" ? 1 : -1;
        const next = items[(at + step + items.length) % items.length];
        if (next instanceof HTMLElement) {
            next.focus();
        }
    } else if (event.key === "Tab") {
        closeRowMenu(false);
    }
}

/** Whether a right-click there belongs to the browser: a text field, or text the reader selected. @param {Element} target */
function keepsBrowserMenu(target) {
    if (target.closest('input:not([type="checkbox"]), textarea, [contenteditable=""], [contenteditable="true"]')) {
        return true;
    }
    const selected = window.getSelection?.();
    return Boolean(selected && !selected.isCollapsed && String(selected).trim() !== "");
}

function installRowMenu() {
    document.addEventListener("click", (event) => {
        const button = event.target instanceof Element ? event.target.closest("#edit-tracks-root .et-file .et-like-this") : null;
        const row = button?.closest(".et-track");
        if (!(button instanceof HTMLElement) || !(row instanceof HTMLElement)) {
            return;
        }
        if (openButton === button) {
            closeRowMenu(true);
        } else {
            openRowMenu(row, null);
        }
    });
    document.addEventListener("contextmenu", (event) => {
        const target = event.target instanceof Element ? event.target : null;
        const row = target?.closest("#edit-tracks-root .et-file .et-track");
        if (!target || !(row instanceof HTMLElement) || keepsBrowserMenu(target)) {
            return;
        }
        event.preventDefault();
        // The keyboard's menu key reports no pointer, so the menu opens under the row's button.
        openRowMenu(row, event.clientX === 0 && event.clientY === 0 ? null : {x: event.clientX, y: event.clientY});
    });
    document.addEventListener("htmx:afterSettle", () => {
        if (openButton !== null && !openButton.isConnected) {
            closeRowMenu(false);
        }
    });
    // A row the list lets go of takes its open menu with it.
    document.addEventListener("edit-tracks:file-undrawn", (event) => {
        const element = /** @type {CustomEvent} */ (event).detail?.element;
        if (openButton && element instanceof Element && element.contains(openButton)) {
            closeRowMenu(false);
        }
    });
}

installRowMenu();

export {closeRowMenu, openRowMenu};
