/**
 * The selector strip of the Edit Tracks dialog: facet chips built from the tracks on screen.
 *
 * It renders the facets from `facetOptions()` during the dialog's swap, before the first
 * paint, folds the Language and Track chips that do not fit into their facet's menu so the
 * strip stays on two lines, and turns a chip click into a selection through the model. Bulk
 * Select in the preset row shows or hides the strip. The `ui.edit_tracks_selector_shown`
 * setting keeps that choice, so the dialog arrives already shown or hidden.
 */
import {formatCount} from "app/count-formatter";
import {escapeHtml} from "app/core";
import {postForm} from "app/csrf";
import {openMenu} from "app/menu-controller";
import {iconClasses} from "app/icons";
import {pinPopoverToAnchor, trackAnchor, unpinPopover} from "app/popover-anchor";
import {searchFieldHtml} from "app/search-field";
import {toast} from "app/toast";
import {languageTagText} from "app/language-field";
import {languageDisplayName} from "app/track-editor-rows";
import {
    clickChip,
    emptyQuery,
    facetOptions,
    isChosen,
    pick,
    withTitleContains,
} from "app/track-editor-selection";
import {SELECTION_CHANGED, applySelection, clearTrackSelection, shownTrackRows, trackSelection} from "app/track-editor-selected";

/** @typedef {import("app/track-editor-selection").Query} Query */
/** @typedef {ReturnType<typeof facetOptions>} FacetOptions */

/** The pending visibility saves, chained so they reach the server in click order. */
let shownSave = Promise.resolve();
let shownRevision = 0;
let savedShown = true;

/** @type {Record<string, string>} */
const TYPE_ICONS = {video: "track-video", audio: "track-audio", text: "track-text"};

/** @type {Record<string, string>} */
const PROPERTY_ICONS = {
    forced: iconClasses("forced-track"),
    default: iconClasses("default-track"),
    hearing_impaired: iconClasses("hearing-impaired-track"),
    commentary: iconClasses("commentary-track"),
    visual_impaired: "fa-solid fa-universal-access",
    original: "fa-solid fa-crown",
    disabled: "fa-solid fa-toggle-off",
};

/** The colors of the Flags chips' icons, as the rows draw the flags. @type {Record<string, string>} */
const PROPERTY_TONES = {forced: "et-selector-icon--forced", default: "et-selector-icon--default"};

/** The tallest a menu grows, as menu.css caps a menu that hangs from its parent. */
const MENU_MAX_HEIGHT = 320;

/** The lines the strip keeps while a Language or Track chip can still fold. */
const MAX_LINES = 2;

/** How many Language and Track chips show before the rest fold into the facet's menu. */
const fold = {language: Infinity, track: Infinity};

/** The options and the width the fold was fitted to, so a narrower strip folds further. */
let foldKey = "";
let foldWidth = -1;

/** The strip's markup as last drawn, so an unchanged render touches nothing. */
let drawnHtml = "";

/** The open menu: "", language, track, other, codec, channels or title. */
let openMenuKind = "";
/** @type {import("app/menu-controller").MenuHandle|null} */
let escapeLayer = null;

/** Stops the open menu following its chip. @type {(() => void)|null} */
let stopTracking = null;

/** @type {ResizeObserver|null} */
let resizeObserver = null;

/** The dialog the strip was set up for, so a swap inside it keeps the open menu and the fold. @type {Element|null} */
let selectorModal = null;

function strip() {
    return document.getElementById("et-selector");
}

function facetsEl() {
    return document.getElementById("et-selector-facets");
}

function menuEl() {
    return document.getElementById("et-selector-menu");
}

/** @param {string} key @returns {string} */
function languageLabel(key) {
    return key === "" ? "None" : (languageDisplayName(key) || languageTagText(key));
}

/** @param {string} label @param {string} chipsHtml @returns {string} */
function facetHtml(label, chipsHtml) {
    return `<span class="et-selector-facet" role="group" aria-label="${escapeHtml(label)}">`
        + `<span class="et-selector-facet-name" aria-hidden="true">${escapeHtml(label)}</span>${chipsHtml}</span>`;
}

/**
 * @param {Query} query
 * @param {import("app/track-editor-selection").Facet} facet
 * @param {string|number} value
 * @param {string} label
 * @param {string} [leadHtml]
 * @param {string} [tooltip]
 * @returns {string}
 */
function chipHtml(query, facet, value, label, leadHtml = "", tooltip = "") {
    const pressed = isChosen(query, facet, value) ? "true" : "false";
    return `<button type="button" class="chip chip--sm" data-facet="${escapeHtml(facet)}" data-value="${escapeHtml(String(value))}"`
        + ` aria-pressed="${pressed}"${tooltip !== "" ? ` data-tooltip="${escapeHtml(tooltip)}"` : ""}>`
        + `${leadHtml}${escapeHtml(label)}</button>`;
}

/**
 * A chip that opens one of the strip's menus. It reads pressed while the menu holds a chosen value.
 *
 * @param {string} menu @param {string} label @param {boolean} pressed @param {string} [tooltip]
 * @returns {string}
 */
function menuChipHtml(menu, label, pressed, tooltip = "") {
    return `<button type="button" class="chip chip--sm" data-selector-menu="${escapeHtml(menu)}" aria-haspopup="menu"`
        + ` aria-expanded="${openMenuKind === menu ? "true" : "false"}" aria-pressed="${pressed ? "true" : "false"}"`
        + `${tooltip !== "" ? ` data-tooltip="${escapeHtml(tooltip)}"` : ""}>${escapeHtml(label)}`
        + '<i class="fa-solid fa-caret-down" aria-hidden="true"></i></button>';
}

/** @param {string} classes @param {string} [extra] @returns {string} */
function iconTagHtml(classes, extra = "") {
    return `<i class="${escapeHtml(classes + (extra !== "" ? " " + extra : ""))}" aria-hidden="true"></i>`;
}

/** @param {number[]} numbers @returns {string} */
function rangeLabel(numbers) {
    return numbers.length === 1 ? String(numbers[0]) : numbers[0] + "–" + numbers[numbers.length - 1];
}

/**
 * The strip's facets, which flow onto lines: Type, Language, Track, Flags and the menus.
 *
 * @param {FacetOptions} options
 * @param {Query} query
 * @returns {string}
 */
function stripHtml(options, query) {
    const typeHtml = options.type.map((type) => chipHtml(query, "type", type.value, type.label,
        iconTagHtml(iconClasses(TYPE_ICONS[type.value] || "track-type"), "et-type"))).join("");

    const languages = options.language;
    const shownLanguages = languages.slice(0, fold.language);
    const foldedLanguages = languages.slice(fold.language);
    let languageHtml = shownLanguages.map((key) => chipHtml(query, "language", key, languageLabel(key), "", key)).join("");
    if (foldedLanguages.length > 0) {
        languageHtml += menuChipHtml("language", "+" + formatCount(foldedLanguages.length) + " more",
            foldedLanguages.some((key) => isChosen(query, "language", key)));
    }

    const tracks = options.track;
    const foldedTracks = tracks.slice(fold.track);
    let trackHtml = tracks.slice(0, fold.track).map((place) => chipHtml(query, "track", place, String(place))).join("");
    if (foldedTracks.length > 0) {
        trackHtml += menuChipHtml("track", rangeLabel(foldedTracks), foldedTracks.some((place) => isChosen(query, "track", place)));
    }

    const mainProperties = options.properties.filter((property) => !property.other);
    const propertyHtml = mainProperties.map((property) => chipHtml(query, "properties", property.value, property.label,
        iconTagHtml(PROPERTY_ICONS[property.value] || "", PROPERTY_TONES[property.value] || ""))).join("")
        + menuChipHtml("other", "Other", options.properties.some((property) => property.other && isChosen(query, "properties", property.value)));
    const title = query.titleContains.trim();
    const moreHtml = menuChipHtml("codec", "Codec", query.codec.size > 0)
        + menuChipHtml("channels", "Channels", query.channels.size > 0)
        + menuChipHtml("title", "Title contains", title !== "", title !== "" ? "Title contains " + title : "");

    return facetHtml("Type", typeHtml)
        + (languages.length > 0 ? facetHtml("Language", languageHtml) : "")
        + (tracks.length > 0 ? facetHtml("Track", trackHtml) : "")
        + facetHtml("Flags", propertyHtml) + facetHtml("More", moreHtml);
}

/** @param {FacetOptions} options @returns {string} */
function optionsKey(options) {
    return JSON.stringify([options.type.map((type) => type.value), options.language, options.track]);
}

/** Whether the facets take more lines than the strip keeps, or one is wider than the strip. */
function overflows() {
    const facets = facetsEl();
    const boxes = facets ? [...facets.querySelectorAll(".et-selector-facet")].map((facet) => facet.getBoundingClientRect()) : [];
    const right = facets?.getBoundingClientRect().right ?? 0;
    return new Set(boxes.map((box) => Math.round(box.top))).size > MAX_LINES || boxes.some((box) => box.right > right + 1);
}

/**
 * Folds one more Language or Track chip, from whichever facet shows more.
 *
 * @param {FacetOptions} options
 * @returns {boolean} false once both facets show a single chip
 */
function foldOnce(options) {
    const languages = Math.min(fold.language, options.language.length);
    const tracks = Math.min(fold.track, options.track.length);
    if (languages <= 1 && tracks <= 1) {
        return false;
    }
    if (languages >= tracks) {
        fold.language = languages - 1;
    } else {
        fold.track = tracks - 1;
    }
    return true;
}

/** A focused chip's identity, so focus lands on its replacement after a redraw. @param {Element|null} el */
function chipKey(el) {
    if (!(el instanceof HTMLElement) || !facetsEl()?.contains(el)) {
        return "";
    }
    const menu = el.getAttribute("data-selector-menu");
    return menu !== null ? "menu:" + menu : (el.getAttribute("data-facet") || "") + ":" + (el.getAttribute("data-value") || "");
}

/** @param {string} key */
function focusChip(key) {
    const chip = [...(facetsEl()?.querySelectorAll(".chip") || [])].find((el) => chipKey(el) === key);
    if (chip instanceof HTMLElement) {
        chip.focus();
    }
}

/** @param {FacetOptions} options @param {Query} query */
function draw(options, query) {
    const facets = facetsEl();
    const html = stripHtml(options, query);
    if (!facets || html === drawnHtml) {
        return;
    }
    const focused = chipKey(document.activeElement);
    facets.innerHTML = html;
    drawnHtml = html;
    if (focused !== "") {
        focusChip(focused);
    }
}

/** Renders the chips for the shown tracks, and folds them while they take more lines than the strip keeps. */
function renderStrip() {
    const facets = facetsEl();
    if (!facets) {
        return;
    }
    const query = trackSelection().query ?? emptyQuery();
    const options = facetOptions(shownTrackRows(), query);
    const key = optionsKey(options);
    const optionsChanged = key !== foldKey;
    if (optionsChanged) {
        fold.language = Infinity;
        fold.track = Infinity;
    }
    draw(options, query);
    const width = facets.clientWidth;
    if (!optionsChanged && width > foldWidth) {
        fold.language = Infinity;
        fold.track = Infinity;
        draw(options, query);
    }
    foldKey = key;
    foldWidth = width;
    while (overflows() && foldOnce(options)) {
        draw(options, query);
    }
    syncMenu(options, query);
}

/**
 * One menu row that toggles a facet value.
 *
 * @param {Query} query
 * @param {import("app/track-editor-selection").Facet} facet
 * @param {string|number} value
 * @param {string} label
 * @param {string} [metaHtml]
 * @param {string} [iconHtml]
 * @returns {string}
 */
function menuItemHtml(query, facet, value, label, metaHtml = "", iconHtml = "") {
    return `<button type="button" class="menu-item" role="menuitemcheckbox" data-facet="${escapeHtml(facet)}"`
        + ` data-value="${escapeHtml(String(value))}" aria-checked="${isChosen(query, facet, value) ? "true" : "false"}">`
        + `<i class="${escapeHtml(iconClasses("selected-check"))} menu-item-check" aria-hidden="true"></i>${iconHtml}`
        + `<span class="menu-item-label">${escapeHtml(label)}</span>${metaHtml}</button>`;
}

/** @param {string} text @returns {string} */
function noteHtml(text) {
    return `<div class="menu-note">${escapeHtml(text)}</div>`;
}

/**
 * The open menu's rows.
 *
 * @param {string} kind
 * @param {FacetOptions} options
 * @param {Query} query
 * @returns {string}
 */
function menuHtml(kind, options, query) {
    if (kind === "language") {
        const rowsHtml = options.language.slice(fold.language).map((key) => menuItemHtml(query, "language", key,
            languageLabel(key), key !== "" ? `<span class="menu-item-meta">${escapeHtml(languageTagText(key))}</span>` : "")).join("");
        return '<div class="menu-search">' + searchFieldHtml({small: true, fill: true, attributes: {
            "class": "et-selector-menu-find", "placeholder": "Find a language", "aria-label": "Find a language",
            "autocomplete": "off", "spellcheck": "false",
        }}) + '</div><div class="menu-scroll">' + rowsHtml + "</div>";
    }
    if (kind === "track") {
        return options.track.slice(fold.track).map((place) => menuItemHtml(query, "track", place, String(place))).join("");
    }
    if (kind === "other") {
        return options.properties.filter((property) => property.other).map((property) => menuItemHtml(query,
            "properties", property.value, property.label, "", iconTagHtml(PROPERTY_ICONS[property.value] || "")))
            .join("") + noteHtml("Commentary also matches a track with \"commentary\" in its title.");
    }
    if (kind === "codec") {
        const groupsHtml = options.codec.map((group) => `<div class="menu-heading">${escapeHtml(group.label)}</div>`
            + group.values.map((codec) => menuItemHtml(query, "codec", codec, codec)).join("")).join("");
        return groupsHtml !== "" ? groupsHtml + (query.type.size > 0 ? noteHtml("Only the codecs of the chosen types.") : "")
            : noteHtml("No codec is known for these tracks.");
    }
    if (kind === "channels") {
        return options.channels.length > 0
            ? options.channels.map((channels) => menuItemHtml(query, "channels", channels, channels)).join("")
            : noteHtml("Channels describe audio tracks, and none is among the chosen types.");
    }
    if (kind === "title") {
        return '<div class="menu-search">' + searchFieldHtml({small: true, fill: true, attributes: {
            "class": "et-selector-menu-title", "placeholder": "Title contains", "aria-label": "Title contains",
            "value": query.titleContains, "autocomplete": "off", "spellcheck": "false",
        }}) + "</div>" + noteHtml("Selects the tracks whose title contains this text.");
    }
    return "";
}

/**
 * Pins the menu under its chip, at most the menu's own 320 px tall, and keeps it there while
 * the dialog moves.
 *
 * @param {HTMLElement} anchor @param {HTMLElement} menu
 */
function pinMenu(anchor, menu) {
    stopTracking?.();
    pinPopoverToAnchor(anchor, menu, {maxHeight: MENU_MAX_HEIGHT});
    stopTracking = trackAnchor(anchor, menu, {maxHeight: MENU_MAX_HEIGHT});
}

/** Closes the open menu. @param {boolean} [refocus] whether focus returns to its chip */
function closeMenu(refocus = false) {
    const menu = menuEl();
    const anchor = openMenuKind !== "" ? facetsEl()?.querySelector(`[data-selector-menu="${openMenuKind}"]`) : null;
    openMenuKind = "";
    escapeLayer?.release();
    escapeLayer = null;
    stopTracking?.();
    stopTracking = null;
    if (menu instanceof HTMLElement) {
        menu.hidden = true;
        menu.innerHTML = "";
        unpinPopover(menu);
    }
    anchor?.setAttribute("aria-expanded", "false");
    if (refocus && anchor instanceof HTMLElement) {
        anchor.focus();
    }
}

/**
 * Opens a menu under its chip.
 *
 * @param {string} kind
 * @param {{focusFirst?: boolean}} [options]
 */
function openMenuFor(kind, options = {}) {
    const menu = menuEl();
    const anchor = facetsEl()?.querySelector(`[data-selector-menu="${kind}"]`);
    if (!(menu instanceof HTMLElement) || !(anchor instanceof HTMLElement)) {
        return;
    }
    closeMenu();
    openMenuKind = kind;
    const query = trackSelection().query ?? emptyQuery();
    menu.innerHTML = menuHtml(kind, facetOptions(shownTrackRows(), query), query);
    menu.hidden = false;
    anchor.setAttribute("aria-expanded", "true");
    pinMenu(anchor, menu);
    // The menu controller closes any other open menu and closes this one on a click outside
    // it and the menu chips, since a redraw replaces the chip. Escape closes the menu and goes
    // no further, and focus returns to the chip on the page when the key arrives.
    escapeLayer = openMenu({
        element: menu,
        anchor,
        isInside: (node) => node instanceof Element && node.closest("#et-selector-facets [data-selector-menu]") !== null,
        dismiss: () => closeMenu(true),
        close: () => closeMenu(),
        returnFocus: () => /** @type {HTMLElement|null} */ (facetsEl()?.querySelector(`[data-selector-menu="${kind}"]`) ?? null),
    });
    const field = menu.querySelector("input");
    const first = field || (options.focusFirst ? menu.querySelector(".menu-item") : null);
    if (first instanceof HTMLElement) {
        first.focus();
    }
}

/**
 * Keeps an open menu in step after a redraw: its rows' check marks, and its place under the new chip.
 *
 * @param {FacetOptions} options
 * @param {Query} query
 */
function syncMenu(options, query) {
    const menu = menuEl();
    if (openMenuKind === "" || !(menu instanceof HTMLElement)) {
        return;
    }
    const anchor = facetsEl()?.querySelector(`[data-selector-menu="${openMenuKind}"]`);
    if (!(anchor instanceof HTMLElement)) {
        closeMenu();
        return;
    }
    anchor.setAttribute("aria-expanded", "true");
    menu.querySelectorAll(".menu-item[data-facet]").forEach((item) => {
        const facet = /** @type {import("app/track-editor-selection").Facet} */ (item.getAttribute("data-facet") || "");
        item.setAttribute("aria-checked", isChosen(query, facet, item.getAttribute("data-value") || "") ? "true" : "false");
    });
    if (options.track.length === 0 && openMenuKind === "track") {
        closeMenu();
        return;
    }
    pinMenu(anchor, menu);
}

/** Hides the language rows that do not match the find field. @param {string} text */
function filterLanguageMenu(text) {
    const needle = text.trim().toLowerCase();
    menuEl()?.querySelectorAll(".menu-item[data-facet]").forEach((item) => {
        if (item instanceof HTMLElement) {
            item.hidden = needle !== "" && !String(item.textContent || "").toLowerCase().includes(needle);
        }
    });
}

/** Selects by Title contains, narrowed by the chips already on. @param {string} text */
function applyTitleContains(text) {
    applySelection(pick(shownTrackRows(), withTitleContains(trackSelection().query ?? emptyQuery(), text)));
}

/**
 * Saves the strip's visibility. When the latest change fails, the strip returns to the last
 * saved state and a toast says so.
 *
 * @param {boolean} shown
 */
function rememberShown(shown) {
    const revision = ++shownRevision;
    const el = strip();
    shownSave = shownSave.then(async () => {
        try {
            const response = await postForm("/settings/save", {key: "ui.edit_tracks_selector_shown", value: shown ? "1" : "0"});
            if (response.ok) {
                savedShown = shown;
                return;
            }
        } catch { /* The failed request uses the same recovery as a refused save. */ }
        if (revision === shownRevision && strip() === el) {
            setShown(savedShown, false);
        }
        toast.error("Could not save the Bulk Select preference.");
    });
}

/**
 * Shows or hides the strip and saves the choice when asked.
 *
 * @param {boolean} shown
 * @param {boolean} remember
 */
function setShown(shown, remember) {
    const el = strip();
    const toggle = document.getElementById("et-selector-toggle");
    if (!(el instanceof HTMLElement)) {
        return;
    }
    el.hidden = !shown;
    if (toggle instanceof HTMLElement) {
        toggle.setAttribute("aria-expanded", shown ? "true" : "false");
        toggle.setAttribute("aria-pressed", shown ? "true" : "false");
        const caret = toggle.querySelector(".et-selector-toggle-caret");
        caret?.classList.toggle("fa-chevron-up", shown);
        caret?.classList.toggle("fa-chevron-down", !shown);
    }
    if (remember) {
        rememberShown(shown);
    }
    if (shown) {
        renderStrip();
    } else {
        closeMenu();
    }
}

/** @param {MouseEvent} event */
function handleClick(event) {
    const target = event.target instanceof Element ? event.target : null;
    if (!target) {
        return;
    }
    if (target.closest("#et-selector-toggle")) {
        setShown(strip()?.hidden === true, true);
        return;
    }
    if (target.closest("#et-selector-clear")) {
        closeMenu();
        clearTrackSelection();
        return;
    }
    const menuChip = target.closest("#et-selector-facets [data-selector-menu]");
    if (menuChip instanceof HTMLElement) {
        const kind = menuChip.getAttribute("data-selector-menu") || "";
        if (openMenuKind === kind) {
            closeMenu();
        } else {
            openMenuFor(kind);
        }
        return;
    }
    const chip = target.closest("#et-selector [data-facet][data-value]");
    if (chip instanceof HTMLElement) {
        const facet = /** @type {import("app/track-editor-selection").Facet} */ (chip.getAttribute("data-facet") || "");
        if (!chip.closest("#et-selector-menu")) {
            closeMenu();
        }
        applySelection(clickChip(trackSelection(), shownTrackRows(), facet, chip.getAttribute("data-value") || "",
            {add: event.ctrlKey || event.metaKey}));
        return;
    }
}

/**
 * Moves focus among the chips of one facet with the arrow keys, and among a menu's rows.
 *
 * @param {KeyboardEvent} event
 */
function handleKeydown(event) {
    const target = event.target instanceof HTMLElement ? event.target : null;
    if (!target || !strip()?.contains(target)) {
        return;
    }
    const menu = target.closest("#et-selector-menu");
    if (menu && (event.key === "ArrowDown" || event.key === "ArrowUp")) {
        const items = [...menu.querySelectorAll(".menu-item")].filter((item) => item instanceof HTMLElement && !item.hidden);
        const index = items.indexOf(target);
        const next = items[event.key === "ArrowDown" ? index + 1 : (index < 0 ? items.length - 1 : index - 1)];
        if (next instanceof HTMLElement) {
            event.preventDefault();
            next.focus();
        }
        return;
    }
    const facet = target.closest(".et-selector-facet");
    if (!facet || !target.classList.contains("chip")) {
        return;
    }
    if (event.key === "ArrowRight" || event.key === "ArrowLeft") {
        const chips = [...facet.querySelectorAll(".chip")];
        const next = chips[chips.indexOf(target) + (event.key === "ArrowRight" ? 1 : -1)];
        if (next instanceof HTMLElement) {
            event.preventDefault();
            next.focus();
        }
    } else if (event.key === "ArrowDown" && target.hasAttribute("data-selector-menu")) {
        event.preventDefault();
        openMenuFor(target.getAttribute("data-selector-menu") || "", {focusFirst: true});
    }
}

/** Starts a fresh dialog with its rendered visibility, no menu and a full fold. */
function initForCurrentModal() {
    const facets = facetsEl();
    const modal = document.querySelector(".modal-content.et-modal");
    if (!facets || !(modal instanceof HTMLElement)) {
        selectorModal = null;
        resizeObserver?.disconnect();
        return;
    }
    if (modal === selectorModal) {
        return;
    }
    selectorModal = modal;
    closeMenu();
    drawnHtml = "";
    foldKey = "";
    foldWidth = -1;
    resizeObserver?.disconnect();
    if (typeof ResizeObserver === "function") {
        resizeObserver = new ResizeObserver(() => {
            if (strip()?.hidden === false && facets.clientWidth !== foldWidth) {
                renderStrip();
            }
        });
        resizeObserver.observe(facets);
    }
    savedShown = strip()?.hidden !== true;
    setShown(savedShown, false);
}

function installSelector() {
    document.addEventListener("click", handleClick);
    document.addEventListener("keydown", handleKeydown);
    document.addEventListener("input", (event) => {
        const target = event.target instanceof HTMLInputElement ? event.target : null;
        if (target?.classList.contains("et-selector-menu-find")) {
            filterLanguageMenu(target.value);
        } else if (target?.classList.contains("et-selector-menu-title")) {
            applyTitleContains(target.value);
        }
    });
    document.addEventListener(SELECTION_CHANGED, () => {
        if (strip()?.hidden === false && selectorModal === document.querySelector(".modal-content.et-modal")) {
            renderStrip();
        }
    });
    document.addEventListener("htmx:afterSwap", initForCurrentModal);
}

installSelector();

export {PROPERTY_ICONS, renderStrip};
