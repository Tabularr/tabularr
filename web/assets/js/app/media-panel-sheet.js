/**
 * The media panel's sheet, its tabs and the band options.
 *
 * The detail band carries a strip of tabs, and a tab opens the 220 px sheet under the band at
 * its pane. A click on the open tab or the sheet's chevron closes it, and Escape does not, so
 * a key meant for a menu or a field never takes the sheet away. The sheet
 * reopens at the last tab, kept per browser tab in session storage, and a new browser tab
 * starts at the last one any tab chose, kept in local storage. A row click closes it unless
 * Keep Open is on, and a reload of the same row keeps it as it was.
 *
 * The sheet is the panel's one lower part, under whichever band shows. The selection band has
 * tabs of its own, Files and Totals, and under the library band the sheet holds the drawer,
 * which app/library-band shows. All three are the same height, so the table moves only when the user opens or closes it,
 * and one Keep Open pin holds it open for all three. An open sheet stays open as the panel
 * switches between the detail and the selection band, on Files for the selection and on the
 * last tab for the detail, which the selection's tabs never replace. Between the library band
 * and the others it stays open only while Keep Open is on, as for a row click. Each change is
 * announced as a `media-panel:sheet` event on the document.
 *
 * Keep Open lasts across page loads too. Whether the sheet is open is kept per browser in
 * local storage, and with the pin on a page load opens it again, under whichever band the page
 * shows, at the last tab or the drawer's last section, with no animation. Without the pin, or
 * when the browser refuses storage, a page load starts closed.
 *
 * All state is written as attributes, never as styles: the panel shell's `data-sheet` and its
 * band option attributes, a pane's `hidden`, and a tab's `aria-selected`. media-panel.css and
 * media-detail-panel.css react to them. The one exception is an open Columns menu, which
 * app/popover-anchor pins under its button.
 *
 * A pane with `data-pane-src` fetches its body on its first open, through htmx, and one with
 * `data-pane-loader` raises `media-panel:load-pane` for the module that owns it. A pane marked
 * `data-columns` holds a comparison table, whose own row carries its Columns button. A
 * comparison's volume control fetches that volume into the same place, and app/strip-fold folds
 * the volumes that do not fit the row, the chosen one always shown.
 *
 * The detail band's Metadata line stays beside the tabs while it takes two lines at most there,
 * and otherwise the band hides it and the sheet shows it under the tabs as one line, so the
 * tabs, the IDs, and the path never give way to it. The band's `data-metadata-place` says which,
 * and it is measured again whenever the line's size changes.
 *
 * The band options menu and the two Columns menus sit in the panel shell. A Columns menu hangs
 * under the comparison's button and follows it as the pane scrolls, and it closes when the
 * sheet changes tab, which hides the button. Each band option
 * writes its setting through `/settings/save` and mirrors the value onto the shell's data
 * attribute, so the band follows at once and a failed save puts both back. A Columns menu
 * saves its family's choice, named by its `data-columns-setting`, and fetches every open
 * comparison again.
 */

import {registerActions} from "app/actions";
import {postForm} from "app/csrf";
import {openEditTracksDialog} from "app/context-menus";
import {openMenu} from "app/menu-controller";
import {registerPageInit} from "app/page-init";
import {pinPopoverToAnchor, trackAnchor, unpinPopover} from "app/popover-anchor";
import {closeFoldMenu, foldLines, foldStrip, toggleFoldMenu, watchStrip} from "app/strip-fold";
import {morphChildren} from "app/dom-morph";
import {openTitleTagDialog} from "app/title-tag-panel";
import {toast} from "app/toast";

const LAST_TAB_KEY = "mediaPanel.sheetTab";
const DRAWER_SECTION_KEY = "mediaPanel.drawerSection";
const OPEN_KEY = "mediaPanel.sheetOpen";
/** Where a place is kept, this browser tab's own storage first. */
const STORES = /** @type {const} */ (["sessionStorage", "localStorage"]);
const OPTIONS_MENU_ID = "media-panel-options";
const COLUMNS_MENU_ID = "media-panel-columns";
const COLUMNS_SETTING = "ui.media_panel_episode_columns";

/** @type {import("app/menu-controller").MenuHandle|null} */
let menuLayer = null;
/** The id of the shell menu that is open, the band options or the Columns menu. */
let openMenuId = "";
/** Stops the open Columns menu following its button. */
let stopFollowing = /** @type {(() => void)|null} */ (null);
let sheetOpen = false;
/** What the open sheet shows: "band" for a band's tab, or "drawer" for the library's drawer. */
let sheetPlace = "";
/** Whether the next comparison to load takes the focus at its current row. */
let focusCurrentRow = false;

/** @returns {HTMLElement|null} */
function shell() {
    return document.getElementById("media-panel-shell");
}

/**
 * The band the panel shows: the detail, or the selection band while it is shown.
 * @returns {HTMLElement|null}
 */
function detail() {
    return document.querySelector("#media-actions-panel:not([hidden]) .media-detail")
        ?? document.querySelector("#media-detail-panel .media-detail");
}

/**
 * Whether a shell menu is a Columns menu.
 * @param {string} menuId
 */
function isColumnsMenu(menuId) {
    return menuId !== "" && document.getElementById(menuId)?.hasAttribute("data-columns-setting") === true;
}

/**
 * Reads a remembered place of the sheet, this browser tab's own first and then the last
 * one any tab of the browser chose.
 *
 * @param {string} key
 * @returns {string}
 */
function recall(key) {
    for (const store of STORES) {
        try {
            const value = window[store].getItem(key);
            if (value) {
                return value;
            }
        } catch {
            // A browser that refuses storage reopens at the first tab or section.
        }
    }
    return "";
}

/**
 * @param {string} key
 * @param {string} value
 */
function remember(key, value) {
    for (const store of STORES) {
        try {
            window[store].setItem(key, value);
        } catch {
            // As for recall.
        }
    }
}

/** @returns {string} */
function lastTab() {
    return recall(LAST_TAB_KEY);
}

/** @param {string} tab */
function rememberTab(tab) {
    remember(LAST_TAB_KEY, tab);
}

/** The library drawer's last section, which app/library-band opens it at. */
export function drawerSection() {
    return recall(DRAWER_SECTION_KEY);
}

/** @param {string} section */
export function rememberDrawerSection(section) {
    remember(DRAWER_SECTION_KEY, section);
}

/** @param {string} key */
function shellFlag(key) {
    return shell()?.dataset[key] === "1";
}

/**
 * Sets up a freshly rendered detail band. A row click closes the sheet unless Keep open is on,
 * and a reload keeps it as it was, as does a file opened from a comparison row in the sheet,
 * whose comparison then takes the focus at that file's row, so the keyboard keeps its place.
 *
 * A detail that loads behind the selection band, as Enter on a row does while rows are
 * checked, leaves the sheet to the band. The detail takes the sheet back when the selection
 * ends.
 *
 * @param {ParentNode} content
 * @param {{reload?: boolean, keepSheet?: boolean}} [options]
 */
export function initMediaPanelSheet(content, options = {}) {
    syncKeepOpenButtons();
    const band = content.querySelector(".media-detail");
    if (band instanceof HTMLElement) {
        placeMetadataSources(band);
    }
    if (!(band instanceof HTMLElement) || band !== detail()) {
        return;
    }
    const keep = options.reload === true || options.keepSheet === true || shellFlag("keepOpen");
    if (!keep || !sheetOpen || shell()?.dataset.band === "slim") {
        closeSheet();
        return;
    }
    const remembered = lastTab();
    const tab = band.querySelector(`[data-tab="${CSS.escape(remembered)}"]`) ? remembered : firstTab(band);
    if (tab === "") {
        closeSheet();
        return;
    }
    focusCurrentRow = options.keepSheet === true;
    openTab(tab);
}

/** The most lines the Metadata line takes beside the tabs before it moves under them. */
const METADATA_LINES = 2;

/**
 * Places the band's Metadata line beside the tabs while it takes two lines at most there, and
 * under them in the sheet otherwise, and places it again whenever the line's size changes, as
 * the window or the tabs' summaries change the room the tabs leave it. The band keeps the line's
 * box while it is in the sheet, so the line is measured in its place beside the tabs every time.
 *
 * @param {HTMLElement} band
 */
export function placeMetadataSources(band) {
    const line = band.querySelector(".media-detail__metadata-line");
    if (!(line instanceof HTMLElement)) {
        return;
    }
    const place = () => {
        const box = line.getBoundingClientRect();
        const lineHeight = Number.parseFloat(getComputedStyle(line).lineHeight);
        const fits = box.width > 0 && Number.isFinite(lineHeight) && box.height <= lineHeight * METADATA_LINES + 1;
        band.dataset.metadataPlace = fits ? "band" : "sheet";
    };
    place();
    watchStrip(line, place);
}

/** @param {HTMLElement} band */
function firstTab(band) {
    return band.querySelector("[data-tab]")?.getAttribute("data-tab") || "";
}

/** @param {string} tab */
function openTab(tab) {
    const band = detail();
    const sheet = band?.querySelector(".media-detail__sheet");
    if (!band || !(sheet instanceof HTMLElement)) {
        return;
    }
    band.querySelectorAll("[data-tab]").forEach((element) => {
        const selected = element.getAttribute("data-tab") === tab;
        element.setAttribute("aria-selected", selected ? "true" : "false");
        element.classList.toggle("is-active", selected);
    });
    band.querySelectorAll("[data-pane]").forEach((element) => {
        const pane = /** @type {HTMLElement} */ (element);
        pane.hidden = pane.dataset.pane !== tab;
        if (!pane.hidden) {
            loadLazyParts(pane);
        }
    });
    sheet.hidden = false;
    watchFoldedLines(sheet);
    if (isColumnsMenu(openMenuId)) {
        closeMenu();
    }
    closeFoldMenu();
    if (band.dataset.detailView !== "selection") {
        rememberTab(tab);
    }
    sheetPlace = "band";
    setSheetState(true);
}

/**
 * Closes the sheet from inside it, by its chevron. Focus inside the sheet moves to
 * the tab that was open, rather than falling to the page as the sheet hides.
 */
function dismissSheet() {
    const band = detail();
    const sheet = band?.querySelector(".media-detail__sheet");
    const tab = band?.querySelector('[data-tab][aria-selected="true"]');
    const hadFocus = sheet instanceof HTMLElement && sheet.contains(document.activeElement);
    closeSheet();
    if (hadFocus && tab instanceof HTMLElement) {
        tab.focus();
    }
}

/**
 * Writes whether the sheet is open onto the shell, which sizes the frame, and announces it.
 *
 * @param {boolean} open
 */
function setSheetState(open) {
    sheetOpen = open;
    const host = shell();
    if (host) {
        host.dataset.sheet = open ? "open" : "closed";
    }
    try {
        window.localStorage.setItem(OPEN_KEY, open ? "1" : "0");
    } catch {
        // A browser that refuses storage starts each page closed.
    }
    document.dispatchEvent(new CustomEvent("media-panel:sheet", {detail: {open}}));
}

/**
 * Opens the sheet on a page load when Keep Open is on and it was open when the browser
 * last left a page. The library band's drawer takes it, or the band of a row the page opens
 * with, at its last tab. The shell's `data-sheet-instant` holds the frame's animation for the
 * first frames, so the table starts where it stays.
 */
export function restoreSheet() {
    const host = shell();
    let wasOpen = false;
    try {
        wasOpen = window.localStorage.getItem(OPEN_KEY) === "1";
    } catch {
        return;
    }
    if (!host || !wasOpen || sheetOpen || !shellFlag("keepOpen")) {
        return;
    }
    sheetPlace = host.querySelector(".media-panel-frame")?.getAttribute("data-view") === "idle" ? "drawer" : "";
    host.setAttribute("data-sheet-instant", "");
    setSheetState(true);
    window.requestAnimationFrame(() => window.requestAnimationFrame(() => host.removeAttribute("data-sheet-instant")));
}

/** Whether the panel's sheet is open, under whichever band shows. */
export function sheetIsOpen() {
    return sheetOpen;
}

/** Opens the panel's sheet at the library band's drawer, which app/library-band shows. */
export function openDrawerSheet() {
    sheetPlace = "drawer";
    setSheetState(true);
}

/** Closes the sheet and leaves the last tab to reopen at. */
export function closeSheet() {
    sheetPlace = "";
    setSheetState(false);
    hideBandSheet();
}

/** Hides a band's panes and unmarks its tabs, while the drawer may hold the sheet. */
function hideBandSheet() {
    if (isColumnsMenu(openMenuId)) {
        closeMenu();
    }
    focusCurrentRow = false;
    const band = detail();
    if (!band) {
        return;
    }
    const sheet = band.querySelector(".media-detail__sheet");
    if (sheet instanceof HTMLElement) {
        sheet.hidden = true;
    }
    band.querySelectorAll("[data-tab]").forEach((element) => {
        element.setAttribute("aria-selected", "false");
        element.classList.remove("is-active");
    });
}

/**
 * Fetches one comparison into the place it was loaded into, at the volume given or the one it
 * shows now.
 *
 * @param {HTMLElement} comparison
 * @param {string} [volume]
 */
function reloadComparison(comparison, volume) {
    const target = comparison.parentElement;
    const source = comparison.dataset.comparisonSource || "";
    if (!target || source === "" || !window.htmx || typeof window.htmx.ajax !== "function") {
        return;
    }
    const shown = volume ?? comparison.querySelector('[data-action="media-panel.volume"].is-active')?.getAttribute("data-volume") ?? "";
    const url = shown === "" ? source : source + (source.includes("?") ? "&" : "?") + "volume=" + encodeURIComponent(shown);
    void fetchPart(target, url)
        .then(() => {
            revealCurrentRow(target);
            followNewOpener(target);
            watchVolumes(target);
        })
        .catch(() => toast.error("Could not load the files."));
}

/**
 * Folds the volumes of each control in a loaded part to the row's width, and again as the
 * width changes.
 *
 * @param {Element} loaded
 */
function watchVolumes(loaded) {
    loaded.querySelectorAll(".media-detail__volumes").forEach((element) => {
        const control = /** @type {HTMLElement} */ (element);
        foldVolumes(control);
        if (control.parentElement) {
            watchStrip(control.parentElement, () => foldVolumes(control));
        }
    });
}

/**
 * Folds each wrapped list of the sheet past its first lines, and again as its width changes.
 *
 * @param {Element} sheet
 */
function watchFoldedLines(sheet) {
    sheet.querySelectorAll("[data-fold-lines]").forEach((list) => {
        const more = list.querySelector("[data-fold-more]");
        if (more instanceof HTMLElement && list instanceof HTMLElement) {
            const items = /** @type {HTMLElement[]} */ (Array.from(list.children).filter((item) => item !== more));
            const refold = () => foldLines(items, more, Number(list.dataset.foldLines));
            refold();
            watchStrip(list, refold);
        }
    });
}

/**
 * Folds the volumes that do not fit. The chosen volume always stays, so a late season keeps its
 * place.
 *
 * @param {HTMLElement} control
 */
function foldVolumes(control) {
    const items = /** @type {HTMLElement[]} */ (Array.from(control.querySelectorAll('[data-action="media-panel.volume"]')));
    let more = /** @type {HTMLButtonElement|null} */ (control.querySelector(".media-detail__volume-more"));
    if (!more) {
        more = document.createElement("button");
        more.type = "button";
        more.className = "segmented-control__item media-detail__volume-more";
        more.dataset.action = "media-panel.volume-more";
    }
    foldStrip(control, items, more, (item) => item.classList.contains("is-active"));
}

/**
 * Opens the menu of the volumes a +N item folded away, or closes it when it is open.
 *
 * @param {HTMLElement} button
 */
function toggleVolumeMenu(button) {
    const place = /** @type {HTMLElement|null} */ (button.closest(".media-detail__comparison"));
    if (!place) {
        return;
    }
    const items = /** @type {HTMLElement[]} */ (Array.from(button.parentElement?.querySelectorAll('[data-action="media-panel.volume"][hidden]') ?? []));
    toggleFoldMenu(button, place, items, (item) => ({
        label: Array.from(item.childNodes).filter((node) => node.nodeType === Node.TEXT_NODE).map((node) => node.textContent).join("").trim(),
        meta: item.querySelector(".segmented-control__count")?.textContent || "",
    }));
}

/**
 * Hands an open Columns menu to the button a fetched comparison brought in place of the one
 * that opened it, so the menu keeps following the row and the button says it is open.
 *
 * @param {HTMLElement} loaded
 */
function followNewOpener(loaded) {
    const menu = isColumnsMenu(openMenuId) ? document.getElementById(openMenuId) : null;
    const opener = menu ? loaded.querySelector(`[aria-controls="${CSS.escape(openMenuId)}"]`) : null;
    if (menu && opener instanceof HTMLElement) {
        opener.setAttribute("aria-expanded", "true");
        followOpener(menu, opener);
        noteEmptyColumns(menu, opener);
    }
}

/**
 * Says under each chosen column why a narrow view leaves it out: it is empty in every row of the
 * list the button belongs to. The stylesheet shows the line at the widths that leave it out.
 *
 * @param {HTMLElement} menu
 * @param {HTMLElement} button
 */
function noteEmptyColumns(menu, button) {
    const list = /** @type {HTMLElement|null} */ (button.closest("[data-empty-columns]"));
    const empty = new Set((list?.dataset.emptyColumns || "").split(","));
    menu.querySelectorAll("input[data-column]").forEach((element) => {
        const box = /** @type {HTMLInputElement} */ (element);
        const label = box.closest("label")?.querySelector(".menu-item-label");
        label?.querySelector(".media-panel-options__why")?.remove();
        if (label && box.checked && empty.has(box.dataset.column || "")) {
            const why = document.createElement("span");
            why.className = "menu-item-description media-panel-options__why";
            why.textContent = "Not shown while empty";
            label.append(why);
        }
    });
}

/**
 * Pins a Columns menu under its button, its right edge on the button's, and keeps it there as
 * the pane scrolls.
 *
 * @param {HTMLElement} menu
 * @param {HTMLElement} button
 */
function followOpener(menu, button) {
    stopFollowing?.();
    pinPopoverToAnchor(button, menu, {end: true});
    stopFollowing = trackAnchor(button, menu, {end: true});
}

/** A part of a pane that fetches its body on the pane's first open, once it has. */
export const FILLED_PART = "[data-pane-src][data-pane-loaded]";

/**
 * Writes the open tab, the open sheet, and the filled parts of the open pane that the live band
 * shows onto a fresh render of the band, so that a patch of the live band to the render, as a
 * live update makes, leaves them as they are. The server renders every pane hidden and every
 * part empty, because it does not know them.
 *
 * A filled part of the open pane keeps what it shows while {@see refreshFilledParts} fetches it
 * again, so the pane never empties. A part of a closed pane is not carried, so it takes the fresh
 * render's empty place and fetches its body again when its pane next opens.
 *
 * @param {ParentNode} live the panel that holds the live band
 * @param {ParentNode} next the fresh render
 */
export function carrySheetState(live, next) {
    next.querySelectorAll("[data-tab]").forEach((tab) => {
        const shown = live.querySelector(`[data-tab="${CSS.escape(tab.getAttribute("data-tab") || "")}"]`);
        if (shown) {
            tab.setAttribute("aria-selected", shown.getAttribute("aria-selected") || "false");
            tab.classList.toggle("is-active", shown.classList.contains("is-active"));
        }
    });
    next.querySelectorAll("[data-pane]").forEach((element) => {
        const pane = /** @type {HTMLElement} */ (element);
        const shown = live.querySelector(`[data-pane="${CSS.escape(pane.dataset.pane || "")}"]`);
        if (!(shown instanceof HTMLElement)) {
            return;
        }
        pane.hidden = shown.hidden;
        if (shown.hidden) {
            return;
        }
        shown.querySelectorAll(FILLED_PART).forEach((filled) => {
            pane.querySelector(`[data-pane-src="${CSS.escape(filled.getAttribute("data-pane-src") || "")}"]`)?.setAttribute("data-pane-loaded", "1");
        });
    });
    const sheet = live.querySelector(".media-detail__sheet");
    const fresh = next.querySelector(".media-detail__sheet");
    if (sheet instanceof HTMLElement && fresh instanceof HTMLElement) {
        fresh.hidden = sheet.hidden;
    }
}

/**
 * Fetches again each filled part of the open pane and patches it in place, so the pane keeps its
 * scroll position, its folded volumes, and the focus. A part whose fetch fails keeps what it
 * shows, and a part that left the panel while its fetch ran takes nothing.
 *
 * @param {ParentNode} content the detail panel
 * @returns {Promise<void>}
 */
export function refreshFilledParts(content) {
    const parts = Array.from(content.querySelectorAll(FILLED_PART)).filter((part) => {
        const pane = part.closest("[data-pane]");
        return pane instanceof HTMLElement && !pane.hidden;
    });
    return Promise.all(parts.map((element) => {
        const part = /** @type {HTMLElement} */ (element);
        const url = String(part.dataset.paneSrc || "");
        return fetch(url, {method: "GET", credentials: "same-origin", headers: {"HX-Request": "true", "X-Requested-With": "XMLHttpRequest"}})
            .then((response) => response.ok ? response.text() : null)
            .then((html) => {
                if (html === null || !part.isConnected || part.dataset.paneSrc !== url) {
                    return;
                }
                const template = document.createElement("template");
                template.innerHTML = html;
                morphChildren(part, template.content);
                for (const child of Array.from(part.children)) {
                    window.htmx?.process(child);
                }
                watchVolumes(part);
            })
            .catch(() => {
                // The part keeps what it shows, and the next live update asks again.
            });
    })).then(() => undefined);
}

/**
 * Fetches a part of the sheet into its place through htmx.
 *
 * The place is the request's source, so each part has a request of its own. Without one,
 * htmx queues every request on the page behind the one in flight, settles the later promise
 * at once, and drops all but the last one queued. An answer the server marks as an error is
 * swapped in too, because it is the error line the server wrote for this part, and htmx would
 * otherwise leave the part saying it is loading.
 *
 * @param {HTMLElement} target
 * @param {string} url
 * @returns {Promise<void>}
 */
function fetchPart(target, url) {
    const showError = (/** @type {Event} */ event) => {
        const answer = /** @type {CustomEvent} */ (event).detail;
        if (event.target === target && answer?.isError) {
            answer.shouldSwap = true;
        }
    };
    target.addEventListener("htmx:beforeSwap", showError);
    return Promise.resolve(window.htmx.ajax("GET", url, {source: target, target, swap: "innerHTML"}))
        .finally(() => target.removeEventListener("htmx:beforeSwap", showError));
}

/**
 * Scrolls a loaded comparison's current file into sight, since the 220 px sheet opens at the
 * top and a late episode starts below it. Only the pane scrolls, never the page or the table,
 * and a row already in sight stays where it is. The sticky header row covers the pane's top.
 * For a file opened from the comparison, the row's title takes the focus too.
 *
 * @param {Element} loaded
 */
function revealCurrentRow(loaded) {
    const focus = focusCurrentRow;
    focusCurrentRow = false;
    const row = loaded.querySelector("tr.is-selected");
    const pane = row?.closest("[data-pane]");
    if (!(row instanceof HTMLElement) || !(pane instanceof HTMLElement) || pane.hidden) {
        return;
    }
    if (focus) {
        row.querySelector(".media-detail__file-open")?.focus({preventScroll: true});
    }
    const paneTop = pane.getBoundingClientRect().top + pane.clientTop;
    const top = paneTop + (row.closest("table")?.tHead?.offsetHeight ?? 0);
    const bottom = paneTop + pane.clientHeight;
    const box = row.getBoundingClientRect();
    if (box.top < top) {
        pane.scrollTop -= top - box.top;
    } else if (box.bottom > bottom) {
        pane.scrollTop += box.bottom - bottom;
    }
}

/**
 * Saves a Columns menu's choice, then fetches every loaded comparison of the band again. A
 * comparison with no source of its own, as the selection's, is fetched again by its pane. A
 * failed save puts the changed box back.
 *
 * @param {HTMLInputElement} changed
 */
function saveColumns(changed) {
    const menu = /** @type {HTMLElement|null} */ (changed.closest("[data-columns-setting]"));
    if (!menu) {
        return;
    }
    const boxes = /** @type {HTMLInputElement[]} */ (Array.from(menu.querySelectorAll("input[data-column]")));
    const value = boxes.filter((box) => box.checked).map((box) => box.dataset.column || "").join(",");
    void saveSetting(menu.dataset.columnsSetting || COLUMNS_SETTING, value, () => {
        changed.checked = !changed.checked;
    }).then((saved) => {
        if (!saved) {
            return;
        }
        const band = detail();
        band?.querySelectorAll("[data-comparison-source]").forEach((comparison) => {
            reloadComparison(/** @type {HTMLElement} */ (comparison));
        });
        band?.querySelectorAll("[data-pane-loader][data-pane-loaded]").forEach((element) => {
            element.removeAttribute("data-pane-loaded");
            const pane = /** @type {HTMLElement|null} */ (element.closest("[data-pane]"));
            if (pane && !pane.hidden) {
                loadLazyParts(pane);
            }
        });
    });
}

/**
 * Fetches the Tags pane again after Save Tags, as a Columns change fetches its panes again,
 * because the save swaps only the band's title tags. An open pane is fetched at once, and a
 * closed one when it next opens.
 */
function reloadTagsPane() {
    const pane = /** @type {HTMLElement|null} */ (detail()?.querySelector('[data-pane="tags"]') ?? null);
    if (!pane) {
        return;
    }
    pane.querySelectorAll("[data-pane-src][data-pane-loaded]").forEach((element) => {
        element.removeAttribute("data-pane-loaded");
    });
    if (!pane.hidden) {
        loadLazyParts(pane);
    }
}

/** @param {HTMLElement} pane */
function loadLazyParts(pane) {
    pane.querySelectorAll("[data-pane-loader]:not([data-pane-loaded])").forEach((element) => {
        element.setAttribute("data-pane-loaded", "1");
        element.dispatchEvent(new CustomEvent("media-panel:load-pane", {bubbles: true}));
    });
    pane.querySelectorAll("[data-pane-src]:not([data-pane-loaded])").forEach((element) => {
        const target = /** @type {HTMLElement} */ (element);
        target.setAttribute("data-pane-loaded", "1");
        if (!window.htmx || typeof window.htmx.ajax !== "function") {
            return;
        }
        void fetchPart(target, String(target.dataset.paneSrc || ""))
            .then(() => {
                revealCurrentRow(target);
                watchVolumes(target);
            })
            .catch(() => {
                target.textContent = "Could not load this part.";
            });
    });
}

/**
 * Marks one button of a group as chosen.
 *
 * @param {HTMLElement} chosen
 * @param {string} selector
 */
function choose(chosen, selector) {
    chosen.parentElement?.querySelectorAll(selector).forEach((element) => {
        element.classList.toggle("is-active", element === chosen);
        element.setAttribute("aria-pressed", element === chosen ? "true" : "false");
    });
}

/** @param {boolean} on */
function setKeepOpen(on) {
    const host = shell();
    if (host) {
        host.dataset.keepOpen = on ? "1" : "0";
    }
    const box = document.querySelector('#media-panel-options [data-setting-key="ui.media_panel_sheet_keep_open"]');
    if (box instanceof HTMLInputElement) {
        box.checked = on;
    }
    syncKeepOpenButtons();
}

/** Marks every Keep Open pin, the sheet's and the library drawer's, as the shell holds it. */
export function syncKeepOpenButtons() {
    const on = shellFlag("keepOpen");
    document.querySelectorAll('[data-action="media-panel.toggle-keep-open"]').forEach((button) => {
        button.setAttribute("aria-pressed", on ? "true" : "false");
        button.classList.toggle("is-active", on);
    });
}

/**
 * Saves one setting, and puts the previous value back when the save fails.
 *
 * @param {string} key
 * @param {string} value
 * @param {() => void} undo
 * @returns {Promise<boolean>} whether the save went through
 */
async function saveSetting(key, value, undo) {
    try {
        const response = await postForm("/settings/save", {key, value});
        if (!response.ok) {
            throw new Error("Save failed");
        }
        return true;
    } catch {
        undo();
        toast.error(key.endsWith("_columns") ? "Could not save the columns." : "Could not save the band option.");
        return false;
    }
}

/** @param {HTMLInputElement} input */
function saveOption(input) {
    const key = input.dataset.settingKey || "";
    const attribute = input.dataset.shellAttribute || "";
    const host = shell();
    if (key === "" || attribute === "" || !host) {
        return;
    }
    const datasetKey = attribute.replace(/-([a-z])/g, (_match, letter) => letter.toUpperCase());
    const previous = host.dataset[datasetKey] ?? "";
    let shown;
    let stored;
    if (input.type === "radio") {
        shown = input.value;
        stored = input.value;
    } else {
        const on = input.dataset.inverted === "1" ? !input.checked : input.checked;
        shown = input.checked ? "1" : "0";
        stored = on ? "1" : "0";
    }
    host.dataset[datasetKey] = shown;
    if (key === "ui.media_panel_band" && shown === "slim") {
        closeSheet();
    }
    if (key === "ui.media_panel_sheet_keep_open") {
        syncKeepOpenButtons();
    }
    void saveSetting(key, stored, () => {
        host.dataset[datasetKey] = previous;
        if (input.type === "radio") {
            const prior = input.form?.querySelector(`input[name="${input.name}"][value="${CSS.escape(previous)}"]`)
                ?? document.querySelector(`input[name="${input.name}"][value="${CSS.escape(previous)}"]`);
            if (prior instanceof HTMLInputElement) {
                prior.checked = true;
            }
        } else {
            input.checked = !input.checked;
        }
        syncKeepOpenButtons();
    });
}

/** The Location checkbox turns the location off, or back on at Short. */
function toggleLocation(input) {
    const radios = document.querySelectorAll('#media-panel-options input[name="media-panel-location"]');
    radios.forEach((radio) => {
        /** @type {HTMLInputElement} */ (radio).disabled = !input.checked;
    });
    const host = shell();
    if (!host) {
        return;
    }
    const previous = host.dataset.location || "short";
    const checked = Array.from(radios).find((radio) => /** @type {HTMLInputElement} */ (radio).checked);
    const value = input.checked ? (/** @type {HTMLInputElement|undefined} */ (checked)?.value || "short") : "off";
    if (input.checked && !checked && radios[0] instanceof HTMLInputElement) {
        radios[0].checked = true;
    }
    host.dataset.location = value;
    void saveSetting("ui.media_panel_location", value, () => {
        host.dataset.location = previous;
        input.checked = !input.checked;
    });
}

/**
 * Opens one of the shell's menus under the button that asked for it, or closes it when it is
 * the one open. Only one is open at a time. The band options menu keeps its place in the shell,
 * and shows its whole list from a title's or a selection's band and only Band and Sheet from the
 * library band's button, and a Columns menu follows its button in the comparison's row. Focus goes back to the
 * button that shows now, since a fetched comparison replaces the one that opened the menu.
 *
 * @param {HTMLElement} button
 * @param {string} menuId
 */
function toggleMenu(button, menuId) {
    const menu = document.getElementById(menuId);
    if (!menu) {
        return;
    }
    const wasOpen = openMenuId === menuId;
    closeMenu();
    if (wasOpen) {
        return;
    }
    menu.hidden = false;
    openMenuId = menuId;
    button.setAttribute("aria-expanded", "true");
    if (menuId === OPTIONS_MENU_ID) {
        // The library band's button shows only the sections that change the library band, the
        // band's height and Pin Open, because the rest are about a title's band.
        const fromLibrary = button.dataset.optionsScope === "library";
        menu.querySelectorAll("[data-options-detail-only]").forEach((section) => {
            /** @type {HTMLElement} */ (section).hidden = fromLibrary;
        });
    }
    if (isColumnsMenu(menuId)) {
        followOpener(menu, button);
        noteEmptyColumns(menu, button);
    }
    const opener = () => {
        const current = button.isConnected ? button : document.querySelector(`[aria-controls="${CSS.escape(menuId)}"]`);
        return current instanceof HTMLElement ? current : null;
    };
    // The menu controller closes any other open menu and closes this one on a click outside
    // it and every button that controls it, since a fetched comparison replaces the opener.
    menuLayer = openMenu({
        dismiss: closeMenu,
        element: menu,
        anchor: button,
        isInside: (node) => node instanceof Element && node.closest(`[aria-controls="${CSS.escape(menuId)}"]`) !== null,
        returnFocus: opener,
    });
    menu.querySelector("input")?.focus();
}

function closeMenu() {
    const menu = openMenuId === "" ? null : document.getElementById(openMenuId);
    menuLayer?.release();
    menuLayer = null;
    stopFollowing?.();
    stopFollowing = null;
    if (menu) {
        menu.hidden = true;
        unpinPopover(menu);
    }
    document.querySelectorAll(`[aria-controls="${openMenuId}"]`).forEach((button) => {
        button.setAttribute("aria-expanded", "false");
    });
    openMenuId = "";
}

/**
 * Carries an open sheet across a switch of the panel's view. The selection band opens on
 * Files and the detail on its last tab. The library band takes it as its drawer, and a band
 * takes it back from the drawer, only while Keep Open is on. A slim band shuts it. A detail
 * still loading keeps it open for initMediaPanelSheet to open at its tab.
 *
 * @param {string} layout
 */
function followLayout(layout) {
    if (!sheetOpen) {
        return;
    }
    const pinned = shellFlag("keepOpen");
    if (layout === "idle") {
        if (!pinned) {
            closeSheet();
            return;
        }
        sheetPlace = "drawer";
        hideBandSheet();
        return;
    }
    if (layout !== "details" && layout !== "selection") {
        return;
    }
    if ((sheetPlace === "drawer" && !pinned) || shell()?.dataset.band === "slim") {
        closeSheet();
        return;
    }
    const band = detail();
    if (!band) {
        return;
    }
    const remembered = lastTab();
    const tab = band.dataset.detailView !== "selection" && band.querySelector(`[data-tab="${CSS.escape(remembered)}"]`) ? remembered : firstTab(band);
    if (tab === "") {
        closeSheet();
        return;
    }
    openTab(tab);
}

document.addEventListener("htmx:afterRequest", (event) => {
    const form = event.target;
    if (form instanceof Element && form.matches(".title-tag-editor-form") && /** @type {CustomEvent} */ (event).detail?.successful === true) {
        reloadTagsPane();
    }
});

document.addEventListener("media-panel:layout", (event) => {
    followLayout(String(/** @type {CustomEvent} */ (event).detail?.layout || ""));
});

registerPageInit("media-table", restoreSheet);

registerActions({
    "media-panel.tab": (element) => {
        const tab = element.dataset.tab || "";
        if (sheetOpen && element.getAttribute("aria-selected") === "true") {
            closeSheet();
            return;
        }
        openTab(tab);
    },
    "media-panel.close-sheet": () => dismissSheet(),
    "media-panel.toggle-keep-open": () => {
        const on = !shellFlag("keepOpen");
        setKeepOpen(on);
        void saveSetting("ui.media_panel_sheet_keep_open", on ? "1" : "0", () => setKeepOpen(!on));
    },
    "media-panel.toggle-options": (element) => toggleMenu(element, OPTIONS_MENU_ID),
    "media-panel.toggle-columns": (element) => toggleMenu(element, element.getAttribute("aria-controls") || COLUMNS_MENU_ID),
    "media-panel.save-columns": (element) => saveColumns(/** @type {HTMLInputElement} */ (element)),
    "media-panel.volume-more": (element) => toggleVolumeMenu(element),
    "media-panel.volume": (element) => {
        const comparison = /** @type {HTMLElement|null} */ (element.closest("[data-comparison-source]"));
        if (comparison && !element.classList.contains("is-active")) {
            choose(element, "[data-action='media-panel.volume']");
            reloadComparison(comparison, element.dataset.volume || "");
        }
    },
    "media-panel.edit-tags": (element) => {
        openTitleTagDialog(String(element.dataset.titleId || ""), detail()?.dataset.detailView === "file");
    },
    "media-panel.save-option": (element) => saveOption(/** @type {HTMLInputElement} */ (element)),
    "media-panel.location-toggle": (element) => toggleLocation(/** @type {HTMLInputElement} */ (element)),
    "media-panel.overview-source": (element) => {
        choose(element, "[data-action='media-panel.overview-source']");
        const pane = element.closest("[data-pane]");
        pane?.querySelectorAll("[data-overview-source]").forEach((summary) => {
            /** @type {HTMLElement} */ (summary).hidden = summary.getAttribute("data-overview-source") !== element.dataset.source;
        });
    },
    "media-panel.source": (element) => {
        choose(element, "[data-action='media-panel.source']");
        const pane = /** @type {HTMLElement|null} */ (element.closest("[data-pane]"));
        if (!pane) {
            return;
        }
        pane.dataset.source = element.dataset.source || "";
        pane.querySelectorAll("[data-source-body]").forEach((body) => {
            /** @type {HTMLElement} */ (body).hidden = body.getAttribute("data-source-body") !== pane.dataset.source;
        });
    },
    "media-panel.show-every-field": (element) => {
        const body = /** @type {HTMLElement|null} */ (element.closest("[data-source-body]"));
        if (!body) {
            return;
        }
        const every = body.dataset.showEvery !== "1";
        body.dataset.showEvery = every ? "1" : "0";
        element.textContent = every ? "Show Differences Only" : "Show Every Field";
    },
    "media-panel.track-filter": (element) => {
        choose(element, "[data-action='media-panel.track-filter']");
        const pane = /** @type {HTMLElement|null} */ (element.closest("[data-pane]"));
        if (pane) {
            pane.dataset.trackFilter = element.dataset.filter || "all";
        }
    },
    // A folder's Files filter by kind on the list itself, so a fetch of the list starts at All.
    "media-panel.file-filter": (element) => {
        choose(element, "[data-action='media-panel.file-filter']");
        const list = /** @type {HTMLElement|null} */ (element.closest("[data-file-filter]"));
        if (list) {
            list.dataset.fileFilter = element.dataset.filter || "all";
        }
    },
    "media-panel.edit-tracks": (element) => openEditTracksDialog([String(element.dataset.fileId || "")]),
    // A comparison row of the detail band opens its file, which app/detail-panel loads.
    "media-panel.open-file": (element) => {
        const fileId = Number(element.dataset.fileId) || 0;
        if (fileId > 0) {
            document.dispatchEvent(new CustomEvent("media-panel:show-file", {detail: {fileId, reveal: true}}));
        }
    },
});
