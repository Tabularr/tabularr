/**
 * The preset browser of the column, filter, and style builders: Tabularr's own presets under
 * Included and people's under Online, as cards that fill the dialog, and one preset's details.
 *
 * The lists are read once a page. Searching, narrowing, sorting, and changing the view ask for
 * nothing, and a preset's details are asked of this server alone, so the preset website never
 * learns what was looked at.
 */
import {createComboBox} from "app/combobox";
import {escapeHtml, nameHtml} from "app/core";
import {escapeHtml as escapeText} from "app/core";
import {postFormBeacon} from "app/csrf";
import {countText, formatCount} from "app/count-formatter";
import {dom} from "app/dom";
import {emptyLineHtml, emptyStateHtml, loadingStateHtml} from "app/empty-state";
import {requestJson} from "app/json-request";
import {drawOnlineImport, holdOnlinePreview, onlineView} from "app/online-presets";
import {browsePresets, categoryCounts, categoryOf, RATING_OPTIONS, sortOptions} from "app/preset-browser-list";
import {compactCardHtml, expandedCardHtml, listHtml, listRowsHtml, railHtml} from "app/preset-browser-cards";
import {detailsHtml, detailsPartHtml, searchWords} from "app/preset-browser-details";
import {appState} from "app/state";
import {templateImportIsBusy} from "app/template-import";
import {failedAgainText} from "app/tried-again";
import {valueTitleHtml} from "app/value-title";

/**
 * @typedef {"column"|"filter"|"style"|"tag_set"} PresetKind
 * @typedef {"expanded"|"compact"|"list"} BrowserView
 * @typedef {import("app/preset-browser-cards").BrowsedPreset} BrowsedPreset
 * @typedef {import("app/preset-browser-details").Details} Details
 * @typedef {import("app/preset-browser-details").DetailsTab} DetailsTab
 * @typedef {{status: "loading"|"ready"|"failed", data: Details|null, message: string}} HeldDetails
 * @typedef {{found: number, total: number, table_html: string, milliseconds: number, more?: boolean, rules?: Array<{name: string, found: number, titles: string[]}>}} Yours
 * @typedef {{status: "loading"|"ready"|"failed", data: Yours|null, message: string}} HeldYours
 * @typedef {{key: string, drawId: string, controller: AbortController}} Drawing
 * @typedef {{openId: string|null, category: string, rating: number, sort: {included: string, online: string}, onlyWorking: boolean,
 *     details: Map<string, HeldDetails>, yours: Map<string, HeldYours>, tab: DetailsTab, query: string,
 *     sortCombo: import("app/combobox").ComboboxApi|null, ratingCombo: import("app/combobox").ComboboxApi|null, sortOrigin: string,
 *     drawn: number, drawnFor: string, problem: string, failedAgainAt: number, drawing: Drawing|null, drawSoon: ReturnType<typeof setTimeout>|null}} BrowserState
 * @typedef {(kind: "column"|"filter"|"style", holder: HTMLElement, config: *) => void} RowsDrawer
 */

const VIEW_STORAGE_KEY = "media_ui_preset_browser_view";
const VIEWS = /** @type {const} */ (["expanded", "compact", "list"]);

/** The cards or rows drawn at once. A longer list draws this many more each time it scrolls near its end. */
const DRAWN_AT_ONCE = 60;

/** How near its end, in pixels, a list draws its next cards. */
const DRAW_MORE_WITHIN = 800;

/** Where a page asks for a preset drawn on the person's library, and where it drops one it no longer waits for. */
const YOURS_URL = "/ui/media/presets/browse/yours";
const DROP_URL = "/ui/media/presets/browse/yours/drop";

/**
 * How long Preview waits, in milliseconds, before it asks for a drawing, so stepping through presets
 * with Preview open asks only for the one the person stops on.
 */
const DRAW_AFTER = 250;

/** This page's own token, which every drawing it asks for carries, so the server knows a newer drawing of the same page. */
const PAGE_TOKEN = Array.from(crypto.getRandomValues(new Uint8Array(8)), (byte) => byte.toString(16).padStart(2, "0")).join("");

/** How many drawings this page has asked for, which numbers the next one. */
let drawCount = 0;

/** The builder dialogs whose closing is watched, so a drawing nobody waits for is dropped. @type {WeakSet<HTMLElement>} */
const watchedDialogs = new WeakSet();

/**
 * Drops the kind's drawing once its builder dialog closes or leaves the Templates view, however that
 * happens: the Close button, Escape, or a save. The Title Tags page has no dialog to watch.
 * @param {PresetKind} kind
 */
function dropOnClose(kind) {
    const dialog = document.getElementById(kind + "-builder-modal");
    if (!(dialog instanceof HTMLElement) || watchedDialogs.has(dialog)) {
        return;
    }
    watchedDialogs.add(dialog);
    new MutationObserver(() => {
        if (dialog.hidden || dialog.dataset.view !== "templates") {
            dropLibraryDrawing(kind);
        }
    }).observe(dialog, {attributes: true, attributeFilter: ["hidden", "data-view"]});
}

/**
 * What draws a column, filter, or style preset's rows read-only in its details, which the Templates
 * view sets, because the builders draw their own rows. Without one, the rows tab stays empty.
 * @type {RowsDrawer|null}
 */
let rowsDrawer = null;

/** Sets what draws a preset's rows in its details. @param {RowsDrawer|null} drawer */
export function setDetailsRowsDrawer(drawer) {
    rowsDrawer = drawer;
}

/** What each kind's presets are called. */
const PLURALS = Object.freeze({column: "column presets", filter: "filters", style: "styles", tag_set: "tag sets"});

/** @returns {BrowserState} */
function freshState() {
    return {
        openId: null, category: "", rating: 0, sort: {included: "name", online: "best"}, onlyWorking: true, details: new Map(), yours: new Map(),
        tab: "does", query: "", sortCombo: null, ratingCombo: null, sortOrigin: "", drawn: 0, drawnFor: "", problem: "", failedAgainAt: 0, drawing: null, drawSoon: null,
    };
}

/** @type {Record<PresetKind, BrowserState>} */
const states = {column: freshState(), filter: freshState(), style: freshState(), tag_set: freshState()};

/** Forgets what the browsers hold, for a test. */
export function resetPresetBrowsers() {
    for (const kind of /** @type {PresetKind[]} */ (Object.keys(states))) {
        if (states[kind].drawSoon !== null) {
            clearTimeout(states[kind].drawSoon);
        }
        states[kind] = freshState();
    }
}

/** The view every builder's browser shows, which the browser keeps. @returns {BrowserView} */
export function storedBrowserView() {
    try {
        const view = localStorage.getItem(VIEW_STORAGE_KEY);
        return VIEWS.includes(/** @type {BrowserView} */ (view)) ? /** @type {BrowserView} */ (view) : "expanded";
    } catch {
        // Expanded also works when browser storage is unavailable.
        return "expanded";
    }
}

/** @param {BrowserView} view */
function storeBrowserView(view) {
    try {
        localStorage.setItem(VIEW_STORAGE_KEY, view);
    } catch {
        // The view still applies to every builder on this page.
    }
}

/** Whether Tabularr's own presets of a kind were read, so they can be counted. @param {PresetKind} kind */
function includedRead(kind) {
    return appState[kind + "TemplatesLoaded"] === true;
}

/**
 * Says what failed when Tabularr's own presets of a kind could not be read, or "" while they are read again.
 * @param {PresetKind} kind
 * @param {string} message
 */
export function setIncludedProblem(kind, message) {
    states[kind].problem = message;
    if (message === "") {
        states[kind].failedAgainAt = 0;
    }
}

/**
 * Notes that a Try Again pressed at `at` failed again, which the failure then says under its sentence.
 * @param {PresetKind} kind
 * @param {number} at the press, in milliseconds since 1970
 */
export function setIncludedFailedAgain(kind, at) {
    if (includedFailed(kind)) {
        states[kind].failedAgainAt = at;
    }
}

/** Whether reading Tabularr's own presets of a kind failed, which the browser says in place of them. @param {PresetKind} kind */
function includedFailed(kind) {
    return !includedRead(kind) && states[kind].problem !== "";
}

/** @param {PresetKind} kind */
function isOnline(kind) {
    return onlineView(kind).isOnline;
}

/**
 * The presets of the origin shown, each as the browser reads it.
 * @param {PresetKind} kind
 * @returns {BrowsedPreset[]}
 */
function originPresets(kind) {
    if (isOnline(kind)) {
        return /** @type {BrowsedPreset[]} */ (onlineView(kind).presets);
    }
    return /** @type {BrowsedPreset[]} */ (appState.presetTemplates[kind] || []);
}

/**
 * The presets the search and every narrowing keep, in the order shown, which the details step through.
 * @param {PresetKind} kind
 * @returns {BrowsedPreset[]}
 */
export function shownPresets(kind) {
    return browsePresets(originPresets(kind), narrowing(kind, true));
}

/** @param {PresetKind} kind @param {boolean} withCategory */
function narrowing(kind, withCategory) {
    const state = states[kind];
    const online = isOnline(kind);
    return {
        query: appState.templateSearch[kind] || "",
        category: withCategory ? state.category : "",
        rating: online ? state.rating : 0,
        sort: online ? state.sort.online : state.sort.included,
        onlyWorking: online && state.onlyWorking,
    };
}

/**
 * The file of the open preset as its details hold it, or "" until they are read.
 * @param {PresetKind} kind
 * @returns {string}
 */
export function openPresetFile(kind) {
    const id = states[kind].openId;
    const held = id === null ? undefined : states[kind].details.get(detailsKey(kind, id));
    return held?.status === "ready" && held.data !== null ? held.data.file : "";
}

/** Which preset's details are open, or null. @param {PresetKind} kind */
export function openPresetId(kind) {
    return states[kind].openId;
}

// Drawing.

/** @param {PresetKind} kind @param {string} part @param {boolean} isShown */
function show(kind, part, isShown) {
    const element = dom.templateEl(kind, part);
    if (element instanceof HTMLElement) {
        element.hidden = !isShown;
    }
}

/**
 * Draws the browser as it stands: the bar, the rail, the results or one preset, and the footer.
 * @param {PresetKind} kind
 */
export function drawBrowser(kind) {
    const browser = dom.templateEl(kind, "browser");
    if (!(browser instanceof HTMLElement)) {
        return;
    }
    const online = onlineView(kind);
    const mode = states[kind].openId !== null ? "details" : online.isOnline && online.phase !== "list" ? "empty" : online.isOnline && online.presets.length === 0 ? "empty"
        : !online.isOnline && includedFailed(kind) ? "empty" : "browse";
    dropOnClose(kind);
    browser.dataset.origin = online.isOnline ? "online" : "included";
    browser.dataset.view = storedBrowserView();
    browser.dataset.mode = mode;
    drawBar(kind);
    show(kind, "main", mode === "browse");
    show(kind, "bar", mode === "browse" || mode === "empty");
    show(kind, "details", mode === "details");
    show(kind, "empty", mode === "empty");
    if (!online.isOnline) {
        show(kind, "note", false);
        drawIncludedProblem(kind, mode === "empty");
    }
    if (mode === "browse") {
        drawResults(kind);
    } else if (mode === "empty") {
        dom.templateEl(kind, "list")?.replaceChildren();
    } else if (mode === "details") {
        drawDetails(kind);
    }
    drawFooter(kind, mode);
}

/**
 * What stands in place of Tabularr's own presets when they could not be read: what failed, and Try Again.
 * @param {PresetKind} kind
 * @param {boolean} failed
 */
function drawIncludedProblem(kind, failed) {
    const holder = dom.templateEl(kind, "empty");
    if (!holder) {
        return;
    }
    if (!failed) {
        holder.replaceChildren();
        return;
    }
    const again = states[kind].failedAgainAt;
    holder.innerHTML = emptyStateHtml(states[kind].problem, {icon: "error-alert", plain: true, error: true, hint: `Tabularr’s own ${PLURALS[kind]} could not be read from this server.`})
        + (again > 0 ? `<p class="preset-browser-instead-line">${escapeText(failedAgainText(again))}</p>` : "")
        + '<div class="preset-browser-instead-actions"><button class="btn btn--secondary" type="button" data-recheck="preset-templates" data-action="builder.template-retry"><i class="fa-solid fa-rotate" aria-hidden="true"></i> Try Again</button></div>';
}

/** The origin's counts, the controls each origin has, and the view. @param {PresetKind} kind */
function drawBar(kind) {
    const state = states[kind];
    const online = isOnline(kind);
    const view = storedBrowserView();
    const counts = {included: includedRead(kind) ? (appState.presetTemplates[kind] || []).length : -1, online: onlineView(kind).phase === "list" ? onlineView(kind).presets.length : -1};
    for (const button of dom.templateEl(kind, "origin")?.querySelectorAll("button") ?? []) {
        const origin = String(button.dataset.origin || "");
        const isActive = (origin === "online") === online;
        button.classList.toggle("is-active", isActive);
        button.setAttribute("aria-pressed", String(isActive));
        const count = button.querySelector(".preset-browser-origin-count");
        if (count) {
            const value = counts[/** @type {"included"|"online"} */ (origin)];
            count.textContent = value < 0 ? "" : formatCount(value);
        }
    }
    for (const button of dom.templateEl(kind, "views")?.querySelectorAll("button") ?? []) {
        const isActive = button.dataset.viewName === view;
        button.classList.toggle("is-active", isActive);
        button.setAttribute("aria-pressed", String(isActive));
    }
    const search = dom.templateEl(kind, "search");
    if (search instanceof HTMLInputElement && search.value !== (appState.templateSearch[kind] || "")) {
        search.value = appState.templateSearch[kind] || "";
    }
    drawSort(kind);
    show(kind, "rating", online);
    if (online && state.ratingCombo === null) {
        const holder = dom.templateEl(kind, "rating");
        if (holder instanceof HTMLElement) {
            state.ratingCombo = createComboBox({
                container: holder, options: [...RATING_OPTIONS], selectedValue: String(state.rating), title: "Rating", className: "combobox--sm",
                ariaLabel: "Rating", onChange: (value) => setBrowserRating(kind, Number(value) || 0),
            });
        }
    }
    show(kind, "works-control", online);
    const works = dom.templateEl(kind, "works");
    if (works instanceof HTMLInputElement) {
        works.checked = state.onlyWorking;
    }
}

/** The sorts of the origin shown. @param {PresetKind} kind */
function drawSort(kind) {
    const state = states[kind];
    const origin = isOnline(kind) ? "online" : "included";
    const holder = dom.templateEl(kind, "sort");
    if (!(holder instanceof HTMLElement)) {
        return;
    }
    const value = state.sort[origin];
    if (state.sortCombo === null) {
        state.sortCombo = createComboBox({
            container: holder, options: sortOptions(origin), selectedValue: value, title: "Sort", className: "combobox--sm",
            ariaLabel: "Sort", onChange: (chosen) => setBrowserSort(kind, chosen),
        });
    } else if (state.sortOrigin !== origin) {
        state.sortCombo.setOptions(sortOptions(origin), value);
    } else if (state.sortCombo.getValue() !== value) {
        state.sortCombo.setValue(value, true);
    }
    state.sortOrigin = origin;
}

/** The rail, the summary, and the cards or rows. @param {PresetKind} kind */
function drawResults(kind) {
    const state = states[kind];
    const online = isOnline(kind);
    const unnarrowed = browsePresets(originPresets(kind), narrowing(kind, false));
    if (state.category !== "" && !unnarrowed.some((preset) => categoryOf(preset) === state.category)) {
        state.category = "";
    }
    const shown = shownPresets(kind);
    const isRead = online || includedRead(kind);
    const rail = dom.templateEl(kind, "rail");
    if (rail) {
        rail.innerHTML = isRead ? railHtml(categoryCounts(unnarrowed), unnarrowed.length, state.category, online ? "" : `The ${PLURALS[kind]} that come with Tabularr have no stars or saves.`) : "";
    }
    if (isRead) {
        drawSummary(kind, shown.length);
    } else {
        dom.templateEl(kind, "summary")?.replaceChildren();
    }
    const list = dom.templateEl(kind, "list");
    if (!(list instanceof HTMLElement)) {
        return;
    }
    const view = storedBrowserView();
    const options = cardOptions(kind);
    const scrollTop = list.scrollTop;
    drawMoreOnScroll(kind, list);
    // A new narrowing starts again at the first page, and the open preset's card is always drawn.
    const drawnFor = JSON.stringify([online, view, narrowing(kind, true)]);
    if (state.drawnFor !== drawnFor) {
        state.drawn = DRAWN_AT_ONCE;
        state.drawnFor = drawnFor;
    }
    state.drawn = Math.max(state.drawn, shown.findIndex((preset) => preset.id === state.openId) + 1);
    const first = shown.slice(0, state.drawn);
    if (!isRead) {
        list.innerHTML = loadingStateHtml("Reading the presets…");
    } else if (shown.length === 0) {
        list.innerHTML = emptyLineHtml(originPresets(kind).length === 0 ? "No presets here." : `No ${PLURALS[kind]} match.`);
    } else if (view === "list") {
        list.innerHTML = listHtml(first, options, online ? state.sort.online : state.sort.included);
    } else {
        list.innerHTML = `<div class="preset-browser-grid preset-browser-grid--${escapeHtml(view)}">${cardsHtml(first, view, options)}</div>`;
    }
    list.scrollTop = scrollTop;
}

/** What each card and row of the results shows of its state. @param {PresetKind} kind */
function cardOptions(kind) {
    const online = isOnline(kind);
    return {kind, online, selectedId: states[kind].openId, checkedIds: online ? [] : appState.templateImportIds[kind], multiple: !online && appState.templateMultiSelect[kind], busy: templateImportIsBusy(kind)};
}

/**
 * @param {BrowsedPreset[]} presets
 * @param {BrowserView} view
 * @param {import("app/preset-browser-cards").CardOptions} options
 */
function cardsHtml(presets, view, options) {
    const cardHtml = view === "compact" ? compactCardHtml : expandedCardHtml;
    return presets.map((preset) => cardHtml(preset, options)).join("");
}

/** Draws the next page of a long list once it scrolls near its end, which a list binds once. @param {PresetKind} kind @param {HTMLElement} list */
function drawMoreOnScroll(kind, list) {
    if (list.dataset.drawsMore === "1") {
        return;
    }
    list.dataset.drawsMore = "1";
    list.addEventListener("scroll", () => drawMore(kind, list), {passive: true});
}

/** @param {PresetKind} kind @param {HTMLElement} list */
function drawMore(kind, list) {
    const state = states[kind];
    const shown = shownPresets(kind);
    if (dom.templateEl(kind, "browser")?.getAttribute("data-mode") !== "browse" || shown.length <= state.drawn
        || list.scrollTop + list.clientHeight < list.scrollHeight - DRAW_MORE_WITHIN) {
        return;
    }
    const next = shown.slice(state.drawn, state.drawn + DRAWN_AT_ONCE);
    state.drawn += next.length;
    const view = storedBrowserView();
    const holder = view === "list" ? list.querySelector(".preset-browser-list tbody") : list.querySelector(".preset-browser-grid");
    holder?.insertAdjacentHTML("beforeend", view === "list" ? listRowsHtml(next, cardOptions(kind)) : cardsHtml(next, view, cardOptions(kind)));
}

/**
 * How many presets show, of how many, and where.
 * @param {PresetKind} kind
 * @param {number} shown
 */
function drawSummary(kind, shown) {
    const state = states[kind];
    const line = dom.templateEl(kind, "summary");
    if (!line) {
        return;
    }
    const plural = PLURALS[kind];
    const total = originPresets(kind).length;
    const narrowed = shown !== total;
    const where = state.category === "" ? "" : ` in ${state.category}`;
    const whose = isOnline(kind) ? " made by people" : "";
    line.replaceChildren();
    const count = document.createElement("b");
    count.textContent = formatCount(shown);
    line.append(count, narrowed ? ` of ${formatCount(total)} ${plural}${whose}${where}` : ` ${shown === 1 ? plural.replace(/s$/, "") : plural}${whose}`);
}

/** One preset's details, asked for once a page. @param {PresetKind} kind */
function drawDetails(kind) {
    const state = states[kind];
    const holder = dom.templateEl(kind, "details");
    const id = state.openId;
    if (!(holder instanceof HTMLElement) || id === null) {
        return;
    }
    const preset = originPresets(kind).find((candidate) => candidate.id === id);
    if (!preset) {
        closePreset(kind);
        return;
    }
    wantYours(kind);
    const held = state.details.get(detailsKey(kind, id));
    const problem = held?.status === "failed" ? held.message : "";
    holder.innerHTML = detailsHtml(preset, held?.status === "ready" ? held.data : null, {...detailsOptions(kind), problem});
    drawRows(kind);
}

/**
 * Draws a column, filter, or style preset's rows into the rows tab, read-only, as its builder draws
 * them, and keeps the rows the search finds.
 * @param {PresetKind} kind
 */
function drawRows(kind) {
    const state = states[kind];
    const holder = dom.templateEl(kind, "detail-rows");
    const held = state.openId === null ? undefined : state.details.get(detailsKey(kind, state.openId));
    if (kind === "tag_set" || !(holder instanceof HTMLElement) || rowsDrawer === null || held?.status !== "ready" || held.data === null) {
        return;
    }
    rowsDrawer(kind, holder, configOf(held.data.file));
    narrowRows(kind);
}

/**
 * The config of a preset's file, or null when the file is not one.
 * @param {string} file
 * @returns {*}
 */
function configOf(file) {
    try {
        return JSON.parse(file)?.config ?? null;
    } catch {
        // A file that does not read as JSON draws no rows.
        return null;
    }
}

/**
 * Hides the rows a search leaves out: a row stays when its text and its fields' values hold every word.
 * @param {PresetKind} kind
 */
function narrowRows(kind) {
    const holder = dom.templateEl(kind, "detail-rows");
    if (!(holder instanceof HTMLElement)) {
        return;
    }
    const words = searchWords(states[kind].query);
    let kept = 0;
    const rows = [...holder.querySelectorAll(".shared-builder-row")];
    for (const row of rows) {
        const values = [...row.querySelectorAll("input, select, textarea")].map((field) => /** @type {HTMLInputElement} */ (field).value);
        const text = [row.textContent || "", ...values].join(" ").toLocaleLowerCase();
        const keep = words.every((word) => text.includes(word));
        /** @type {HTMLElement} */ (row).hidden = !keep;
        kept += keep ? 1 : 0;
    }
    const none = holder.parentElement?.querySelector('[data-role="no-match"]');
    if (none instanceof HTMLElement) {
        none.hidden = kept > 0 || rows.length === 0;
    }
}

/** @param {PresetKind} kind @param {string} id */
function detailsKey(kind, id) {
    return (isOnline(kind) ? "online:" : "included:") + id;
}

/** @param {PresetKind} kind */
function detailsOptions(kind) {
    const state = states[kind];
    const shown = shownPresets(kind);
    const preset = originPresets(kind).find((candidate) => candidate.id === state.openId);
    const position = shown.findIndex((candidate) => candidate.id === state.openId) + 1;
    return {
        kind, online: isOnline(kind), tab: state.tab, query: state.query,
        position: Math.max(position, 1), total: Math.max(shown.length, 1), page: String(/** @type {*} */ (preset)?.page || ""),
        yoursHtml: yoursHtml(kind),
    };
}

/**
 * The style presets the Media page has on, as its Styles menu sends them, which a column or filter preset's
 * drawing is drawn with, so it looks as the person's table would. A style preset is drawn with its own styles.
 * @param {PresetKind} kind
 * @returns {string}
 */
function pageStyles(kind) {
    return kind === "column" || kind === "filter" ? appState.activeStylePresetIds.join(",") : "";
}

/**
 * What the style presets the page has on hold as the page knows them, which the style builder replaces
 * with the server's list after each save, so a style changed and saved gives another stamp. All Styles
 * has every style preset on.
 * @returns {string}
 */
function pageStylesStamp() {
    const saved = new Map(appState.stylePresets.map((preset) => [String(preset?.id), JSON.stringify(preset?.styles ?? null)]));
    const ids = appState.activeStylePresetIds.includes("__all__") ? [...saved.keys()] : appState.activeStylePresetIds;
    return ids.map((id) => saved.get(String(id)) ?? "").join("|");
}

/**
 * The drawing of a preset on the person's library, which for a column or filter preset is also of the
 * styles the page has on, as they were saved, so turning a style on or off, or changing and saving one
 * that is on, draws it again.
 * @param {PresetKind} kind
 * @param {string} id
 */
function yoursKey(kind, id) {
    const styles = pageStyles(kind);
    const key = detailsKey(kind, id);
    return styles === "" ? key : key + "|" + styles + "|" + pageStylesStamp();
}

/** Where the files a drawing found are, which is nowhere when it found none. @param {number} found */
function drawnHere(found) {
    return found === 0 ? "" : found === 1 ? " It is drawn here." : " The first of them are drawn here.";
}

/**
 * What a style's drawing says: how many files meet its conditions, and which files are drawn. Past the
 * count's cap the drawing is of the library's first files, with the style on them.
 * @param {Yours} yours
 */
function styleLead(yours) {
    if (yours.more === true) {
        return `More than ${countText(yours.found, "file", "files")} of ${formatCount(yours.total)} in your library meet its conditions. The first files of your library are drawn here with its styles.`;
    }
    return `${countText(yours.found, "file", "files")} of ${formatCount(yours.total)} in your library ${yours.found === 1 ? "meets" : "meet"} its conditions.${drawnHere(yours.found)}`;
}

/**
 * What each kind's drawing on the person's library says it shows. A style's count is of the files that meet its
 * conditions, which is not how many it draws, because the table leaves some of those cells as they are.
 */
const YOURS_LEADS = Object.freeze({
    filter: (/** @type {Yours} */ yours) => `${countText(yours.found, "file", "files")} of ${formatCount(yours.total)} in your library ${yours.found === 1 ? "matches" : "match"}.${drawnHere(yours.found)}`,
    style: styleLead,
    column: (/** @type {Yours} */ yours) => `The first of the ${countText(yours.total, "file", "files")} in your library, under these columns.`,
    tag_set: (/** @type {Yours} */ yours) => `What each rule would tag, as if it were on, of the ${countText(yours.total, "title", "titles")} in your library that Auto Tagging judges.`,
});

/**
 * What a drawing on the person's library says it shows, for a preset of the kind given.
 * @param {PresetKind} kind
 * @param {Yours} yours
 * @returns {string}
 */
export function yoursLead(kind, yours) {
    return YOURS_LEADS[kind](yours);
}

/** Each rule of a tag set with how many titles it would tag, and some of them. @param {Yours} yours */
function setYoursHtml(yours) {
    return '<div class="preset-browser-detail-frame"><table class="preset-browser-marks preset-browser-marks--details"><tbody>' + (yours.rules || []).map((rule) => `<tr><td class="preset-browser-mark-columns"><b>${nameHtml(rule.name)}</b></td>`
        + `<td class="preset-browser-mark-sample">${escapeText(`${formatCount(rule.found)} of ${formatCount(yours.total)}`)}</td>`
        + `<td class="preset-browser-mark-condition"${valueTitleHtml(rule.titles.join(", "))}>${escapeText(rule.titles.length === 0 ? "" : "Such as " + rule.titles.join(", "))}</td></tr>`).join("") + "</tbody></table></div>";
}

/**
 * Preview: the preset drawn on the person's own library, which this server does as soon as the tab
 * opens, and what failed, with Try Again, when it could not.
 * @param {PresetKind} kind
 */
function yoursHtml(kind) {
    const state = states[kind];
    const held = state.openId === null ? undefined : state.yours.get(yoursKey(kind, state.openId));
    if (held?.status === "ready" && held.data !== null) {
        const seconds = (held.data.milliseconds / 1000).toFixed(1);
        return `<div class="preset-browser-yours"><p class="preset-browser-detail-lead">${escapeText(yoursLead(kind, held.data))}</p>`
            // The server draws each cell with the table's own presenter, which escapes each value.
            + (kind === "tag_set" ? setYoursHtml(held.data) : `<div class="preset-browser-yours-frame">${held.data.table_html}</div>`)
            + `<p class="preset-browser-detail-note">Drawn by this server in ${escapeText(seconds)} s. Nothing about your library is sent anywhere.</p></div>`;
    }
    if (held?.status === "failed") {
        return `<div class="preset-browser-yours">${emptyLineHtml(held.message, {error: true})}`
            + '<div><button class="btn btn--secondary" type="button" data-recheck="preset-templates-yours" data-action="builder.template-yours"><i class="fa-solid fa-rotate" aria-hidden="true"></i> Try Again</button></div></div>';
    }
    return `<div class="preset-browser-yours">${loadingStateHtml("Drawing it on your library…")}</div>`;
}

/**
 * Starts drawing the open preset on the person's library when Preview shows and nothing is held for
 * it yet. It asks a moment later, so stepping through presets asks only for the one the person stops on.
 * @param {PresetKind} kind
 */
function wantYours(kind) {
    const state = states[kind];
    const id = state.openId;
    if (id === null || state.tab !== "looks") {
        return;
    }
    const key = yoursKey(kind, id);
    if (state.yours.has(key)) {
        return;
    }
    state.yours.set(key, {status: "loading", data: null, message: ""});
    if (state.drawSoon !== null) {
        clearTimeout(state.drawSoon);
    }
    state.drawSoon = setTimeout(() => {
        state.drawSoon = null;
        if (state.openId === id && state.yours.get(key)?.status === "loading" && state.drawing?.key !== key) {
            void askForDrawing(kind, id);
        }
    }, DRAW_AFTER);
}

/**
 * Draws the open preset on the person's own library again, which Try Again does after a drawing failed.
 * @param {PresetKind} kind
 * @returns {Promise<void>}
 */
export async function drawOnYours(kind) {
    const state = states[kind];
    const id = state.openId;
    if (id === null || state.drawing?.key === yoursKey(kind, id)) {
        return;
    }
    state.yours.set(yoursKey(kind, id), {status: "loading", data: null, message: ""});
    drawDetailsPart(kind);
    await askForDrawing(kind, id);
}

/**
 * Asks this server to draw a preset on the person's library, with this page's ID of the drawing, so the
 * page can drop it. An answer to a drawing the page dropped is not drawn.
 * @param {PresetKind} kind
 * @param {string} id
 * @returns {Promise<void>}
 */
async function askForDrawing(kind, id) {
    const state = states[kind];
    const key = yoursKey(kind, id);
    drawCount += 1;
    const drawing = {key, drawId: `${PAGE_TOKEN}-${drawCount}`, controller: new AbortController()};
    state.drawing = drawing;
    const form = {type: kind, origin: isOnline(kind) ? "online" : "included", id, draw_id: drawing.drawId};
    const styles = pageStyles(kind);
    const result = await requestJson(YOURS_URL, {form: styles === "" ? form : {...form, style_preset_ids: styles},
        headers: {"HX-Request": "true"}, signal: drawing.controller.signal});
    if (state.drawing !== drawing) {
        return;
    }
    state.drawing = null;
    const data = result.data?.data;
    state.yours.set(key, result.ok && data ? {status: "ready", data, message: ""} : {status: "failed", data: null, message: result.message || "It could not be drawn on your library."});
    if (state.openId === id) {
        drawDetailsPart(kind);
    }
}

/**
 * Drops the drawing a browser waits for, because the person stepped to another preset, went back to
 * the list, or closed the dialog: the page stops waiting, and the server stops drawing at its next
 * step, so it holds no worker for a page that moved on. A preset whose drawing was dropped is drawn
 * again when its Preview shows again.
 * @param {PresetKind} kind
 */
export function dropLibraryDrawing(kind) {
    const state = states[kind];
    if (state.drawSoon !== null) {
        clearTimeout(state.drawSoon);
        state.drawSoon = null;
    }
    for (const [key, held] of state.yours) {
        if (held.status === "loading") {
            state.yours.delete(key);
        }
    }
    const drawing = state.drawing;
    state.drawing = null;
    if (drawing !== null) {
        drawing.controller.abort();
        postFormBeacon(DROP_URL, {draw_id: drawing.drawId});
    }
}

/** Redraws the part under the tabs alone, so the search keeps its focus and caret. @param {PresetKind} kind */
function drawDetailsPart(kind) {
    const state = states[kind];
    const part = dom.templateEl(kind, "details")?.querySelector(".preset-browser-detail-part");
    const held = state.openId === null ? undefined : state.details.get(detailsKey(kind, state.openId));
    if (!(part instanceof HTMLElement) || held?.status !== "ready" || held.data === null) {
        drawBrowser(kind);
        return;
    }
    wantYours(kind);
    part.innerHTML = detailsPartHtml(held.data, detailsOptions(kind));
    drawRows(kind);
}

/**
 * The footer each moment has: the selection and Customize for Tabularr's own, Import… for a
 * person's preset, and the list's age while Online shows.
 * @param {PresetKind} kind
 * @param {"browse"|"details"|"empty"} mode
 */
function drawFooter(kind, mode) {
    const online = isOnline(kind);
    const busy = templateImportIsBusy(kind);
    const multiple = !online && appState.templateMultiSelect[kind];
    const ids = appState.templateImportIds[kind];
    const isDetails = mode === "details";
    const switcher = dom.templateEl(kind, "selection-mode");
    if (switcher instanceof HTMLInputElement) {
        switcher.checked = multiple;
        switcher.disabled = busy;
    }
    const count = dom.templateEl(kind, "count");
    if (count) {
        count.textContent = `${formatCount(ids.length)} selected`;
        count.hidden = !(multiple && mode === "browse");
    }
    const isSet = kind === "tag_set";
    const included = !online && !isSet && (isDetails || multiple);
    show(kind, "selection-control", !online && !isSet && mode === "browse");
    show(kind, "back", !isSet || mode !== "browse");
    show(kind, "customize", !online && !isSet && isDetails);
    show(kind, "add", included);
    show(kind, "import", included || ((online || isSet) && isDetails));
    show(kind, "kept", online && mode === "browse" && onlineView(kind).phase === "list");
    const customize = dom.templateEl(kind, "customize");
    if (customize instanceof HTMLButtonElement) {
        customize.disabled = busy;
    }
    const add = dom.templateEl(kind, "add");
    if (add instanceof HTMLButtonElement) {
        add.disabled = busy || (isDetails ? false : ids.length === 0);
    }
    if (online) {
        drawOnlineImport(kind);
    } else {
        const label = dom.templateEl(kind, "import-label");
        if (label && !busy) {
            label.textContent = isSet ? "Import…" : !isDetails && multiple ? "Import Selected" : "Import Template";
        }
        const button = dom.templateEl(kind, "import");
        if (button instanceof HTMLButtonElement) {
            button.disabled = busy || (isDetails ? false : ids.length === 0);
        }
    }
    const back = dom.templateEl(kind, "back");
    if (back instanceof HTMLButtonElement) {
        back.disabled = busy;
    }
}

// Choosing.

/**
 * Opens one preset's details in the whole dialog, asking this server for them once a page.
 * @param {PresetKind} kind
 * @param {string} id
 * @returns {Promise<void>}
 */
export async function openPreset(kind, id) {
    const state = states[kind];
    if (!originPresets(kind).some((preset) => preset.id === id)) {
        return;
    }
    const isNew = state.openId !== id;
    if (isNew) {
        dropLibraryDrawing(kind);
        state.query = "";
    }
    state.openId = id;
    if (!isOnline(kind)) {
        appState._selectedTemplateId[kind] = id;
    }
    const origin = isOnline(kind) ? "online" : "included";
    const key = detailsKey(kind, id);
    const held = state.details.get(key);
    if (held && held.status !== "failed") {
        drawBrowser(kind);
        return;
    }
    state.details.set(key, {status: "loading", data: null, message: ""});
    drawBrowser(kind);
    const result = await requestJson("/ui/media/presets/browse/details", {form: {type: kind, origin, id}, headers: {"HX-Request": "true"}});
    const data = result.data?.data?.details;
    state.details.set(key, result.ok && data ? {status: "ready", data, message: ""} : {status: "failed", data: null, message: result.message || "The preset could not be read."});
    if (origin === "online" && result.ok && result.data?.data?.preview) {
        holdOnlinePreview(kind, id, result.data.data.preview);
    }
    if (state.openId === id) {
        drawBrowser(kind);
    }
}

/** Goes back from a preset to the results it was opened from. @param {PresetKind} kind */
export function closePreset(kind) {
    const state = states[kind];
    const id = state.openId;
    // The way back draws the card of the preset that was open, however far down the list it is.
    state.drawn = Math.max(state.drawn, shownPresets(kind).findIndex((preset) => preset.id === id) + 1);
    dropLibraryDrawing(kind);
    state.openId = null;
    if (!isOnline(kind)) {
        appState._selectedTemplateId[kind] = null;
    }
    drawBrowser(kind);
    if (id !== null) {
        const card = dom.templateEl(kind, "list")?.querySelector(`[data-template-id="${CSS.escape(id)}"] .preset-browser-open`);
        if (card instanceof HTMLElement) {
            card.scrollIntoView({block: "nearest"});
            card.focus({preventScroll: true});
        }
    }
}

/** Opens the preset before or after the open one in the results. @param {PresetKind} kind @param {number} step */
export function stepPreset(kind, step) {
    const shown = shownPresets(kind);
    const at = shown.findIndex((preset) => preset.id === states[kind].openId);
    const next = shown[at + step];
    if (at >= 0 && next) {
        void openPreset(kind, next.id);
    }
}

/** Forgets the open preset, as leaving the view does. @param {PresetKind} kind */
export function forgetOpenPreset(kind) {
    dropLibraryDrawing(kind);
    states[kind].openId = null;
}

// Narrowing.

/** @param {PresetKind} kind @param {string} view */
export function setBrowserView(kind, view) {
    if (!VIEWS.includes(/** @type {BrowserView} */ (view))) {
        return;
    }
    storeBrowserView(/** @type {BrowserView} */ (view));
    drawBrowser(kind);
}

/** @param {PresetKind} kind @param {string} category */
export function setBrowserCategory(kind, category) {
    states[kind].category = category;
    const list = dom.templateEl(kind, "list");
    if (list) {
        list.scrollTop = 0;
    }
    drawBrowser(kind);
}

/** @param {PresetKind} kind @param {string} sort */
export function setBrowserSort(kind, sort) {
    const origin = isOnline(kind) ? "online" : "included";
    if (!sortOptions(origin).some((option) => option.value === sort)) {
        return;
    }
    states[kind].sort[origin] = sort;
    drawBrowser(kind);
}

/** @param {PresetKind} kind @param {number} rating */
export function setBrowserRating(kind, rating) {
    states[kind].rating = rating;
    drawBrowser(kind);
}

/** @param {PresetKind} kind @param {boolean} onlyWorking */
export function setBrowserWorks(kind, onlyWorking) {
    states[kind].onlyWorking = onlyWorking;
    drawBrowser(kind);
}

/** Shows what one author shared, by searching for the name. @param {PresetKind} kind @param {string} author */
export function browseAuthor(kind, author) {
    appState.templateSearch[kind] = author;
    states[kind].category = "";
    closePreset(kind);
}

/** @param {PresetKind} kind @param {string} tab */
export function setDetailsTab(kind, tab) {
    if (tab !== "does" && tab !== "looks" && tab !== "file") {
        return;
    }
    states[kind].tab = tab;
    drawBrowser(kind);
}

/**
 * Narrows a big preset to the words. A preset's rows are hidden and shown where they are drawn, and a
 * tag set's table is drawn again.
 * @param {PresetKind} kind
 * @param {string} query
 */
export function searchDetails(kind, query) {
    states[kind].query = query;
    if (kind === "tag_set") {
        drawDetailsPart(kind);
    } else {
        narrowRows(kind);
    }
}
