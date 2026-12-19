/**
 * The New Subtitles page: the toolbar's remembered filters and order, its language rules, the More
 * languages menu, the selection with Select All Shown and its bar, and the buttons that open
 * Edit Subtitles and the Delete dialog, which opens on its own row when a toast's Review led here.
 *
 * The server draws every row. A mark answers with the marked rows crossed out, each of which
 * replaces itself where it was, and Ignore draws the list again. The selection is the checked
 * boxes, or, after Select All Shown, every waiting subtitle that matches the filters on every
 * page, which the bar's actions name by the filters with `all=1`. Only a row that waits has a
 * box to check, so on All the selection leaves the checked and the ignored rows out, and the bar
 * and the line above the list count the rows that wait.
 *
 * Show, Origin, Language, and Sort are remembered in `localStorage`, as `app/task-dashboard-choices`
 * remembers the Task Dashboard's history range, because everybody who signs in shares one
 * account. The status is not, so the page opens at Waiting on every visit.
 */

import {registerActions} from "app/actions";
import {copyTextToClipboard} from "app/clipboard";
import {escapeHtml, optionNameHtml} from "app/core";
import {getComboboxFromElement} from "app/combobox";
import {loadCtxDialog} from "app/context-menus";
import {countText, formatCount} from "app/count-formatter";
import {inlineStatusHtml} from "app/inline-status";
import {parsePayload} from "app/json-payload";
import {requestJson} from "app/json-request";
import {addMercureTopicsFromUrl, onMercureEvent, removeMercureTopics} from "app/mercure-stream";
import {openMenu} from "app/menu-controller";
import {followJob} from "app/restore-job";

/** The localStorage key of each remembered filter, and of the order. */
export const STORAGE_KEYS = Object.freeze({
    show: "new_subtitles_show",
    origin: "new_subtitles_origin",
    sort: "new_subtitles_sort",
    languages: "new_subtitles_languages",
});

/** @returns {HTMLElement | null} */
function page() {
    return document.getElementById("new-subtitles");
}

/** @returns {HTMLFormElement | null} */
function filters() {
    const form = document.getElementById("new-subtitles-filters");
    return form instanceof HTMLFormElement ? form : null;
}

/**
 * @param {string} key
 * @returns {string} the remembered value, or "" when there is none
 */
function remembered(key) {
    try {
        return window.localStorage.getItem(key) ?? "";
    } catch {
        return "";
    }
}

/**
 * @param {string} key
 * @param {string} value
 */
function remember(key, value) {
    try {
        window.localStorage.setItem(key, value);
    } catch {
        // A browser that refuses storage still filters the list for this visit.
    }
}

/**
 * The remembered filters as request parameters: `show`, `origin`, and `sort` as values, and the
 * languages as a list. An empty value is left out, so the server reads its default, and so is one
 * the page's address names, even as empty, because the address keeps what it names and the
 * remembered view fills in only what it leaves out.
 *
 * @returns {Record<string, string | string[]>}
 */
export function rememberedFilters() {
    const address = new URLSearchParams(window.location.search);
    const named = (/** @type {string} */ field) => address.has(field) || address.has(`${field}[]`);
    /** @type {Record<string, string | string[]>} */
    const parameters = {};
    for (const field of ["show", "origin", "sort"]) {
        const value = remembered(STORAGE_KEYS[/** @type {"show"|"origin"|"sort"} */ (field)]);
        if (value !== "" && !named(field)) {
            parameters[field] = value;
        }
    }
    const languages = remembered(STORAGE_KEYS.languages).split(",").filter((code) => /^(?:[a-z]{2,3}|none)$/.test(code));
    if (languages.length > 0 && !named("languages")) {
        parameters["languages[]"] = languages;
    }
    return parameters;
}

/**
 * Adds the remembered filters to the first request of a visit whose address leaves one out,
 * which the page's shell sends as it loads.
 *
 * @param {Event} event `htmx:configRequest`
 */
function addRememberedFilters(event) {
    const detail = /** @type {any} */ (/** @type {CustomEvent} */ (event).detail);
    if (!(detail?.elt instanceof HTMLElement) || !detail.elt.hasAttribute("data-new-subtitles-remembered")) {
        return;
    }
    Object.entries(rememberedFilters()).forEach(([name, value]) => {
        detail.parameters[name] = value;
    });
}

/** Saves the toolbar's Show, Origin, Language, and Sort as they now stand. */
function saveFilters() {
    const form = filters();
    if (!form) {
        return;
    }
    const data = new FormData(form);
    remember(STORAGE_KEYS.show, String(data.get("show") ?? ""));
    remember(STORAGE_KEYS.origin, String(data.get("origin") ?? ""));
    remember(STORAGE_KEYS.sort, String(data.get("sort") ?? ""));
    remember(STORAGE_KEYS.languages, data.getAll("languages[]").map(String).filter((code) => code !== "").join(","));
}

/**
 * Keeps the Language group's rule before the toolbar's change is sent: All is on alone, or one
 * or more languages are on without it, and turning the last language off turns All on.
 *
 * @param {HTMLInputElement} changed
 * @param {HTMLFormElement} form
 */
export function settleLanguages(changed, form) {
    const boxes = /** @type {HTMLInputElement[]} */ (Array.from(form.querySelectorAll('input[name="languages[]"]')));
    const all = boxes.find((box) => box.value === "");
    if (!all) {
        return;
    }
    if (changed === all) {
        boxes.forEach((box) => {
            box.checked = box === all;
        });
    } else if (boxes.some((box) => box !== all && box.checked)) {
        all.checked = false;
    } else {
        all.checked = true;
    }
    syncMoreItems(form);
}

/** @param {ParentNode} root */
function syncMoreItems(root) {
    root.querySelectorAll('[data-action="new-subtitles.more-language"]').forEach((item) => {
        const box = document.getElementById(`ns-languages-${/** @type {HTMLElement} */ (item).dataset.code}`);
        item.setAttribute("aria-checked", box instanceof HTMLInputElement && box.checked ? "true" : "false");
    });
}

// The capture phase runs before the form's own listener, so htmx sends the settled boxes.
document.addEventListener("change", (event) => {
    const input = event.target;
    const form = filters();
    if (!(input instanceof HTMLInputElement) || !form || !form.contains(input)) {
        return;
    }
    if (input.name === "languages[]") {
        settleLanguages(input, form);
    } else if (input.name === "sort") {
        // A menu writes its choice into a hidden input, which carries no action of its own.
        saveFilters();
    }
}, true);

// Registered as this module loads, which is before htmx processes the page and sends that request.
document.addEventListener("htmx:configRequest", addRememberedFilters);

/**
 * Puts the size picked in the pager's per-page menu into the toolbar's form and sends the form,
 * which draws the list again from its first page. The form carries the size, so the filters, a
 * row's button, and the pager keep it.
 *
 * @param {Event} event `change`
 */
function pickPageSize(event) {
    const picked = event.target;
    const form = filters();
    const size = form?.querySelector("[data-new-subtitles-page-size]");
    const htmx = /** @type {any} */ (window).htmx;
    if (!(picked instanceof HTMLInputElement) || picked.name !== "per_page" || !picked.closest("#new-subtitles-pager")
        || !(size instanceof HTMLInputElement) || !htmx) {
        return;
    }
    size.value = picked.value;
    htmx.trigger(form, "submit");
}

document.addEventListener("change", pickPageSize);

/* ------------------------------------------------------------------------------------------
 * The More languages menu.
 * ------------------------------------------------------------------------------------------ */

/** @type {import("app/menu-controller").MenuHandle | null} */
let moreHandle = null;
/** The code of the language last toggled in the menu, so the menu opens again on it after the list is drawn. */
let reopenOn = "";

function closeMore() {
    const menu = document.getElementById("ns-more-menu");
    const button = document.getElementById("ns-more");
    if (menu) {
        menu.hidden = true;
    }
    button?.setAttribute("aria-expanded", "false");
    moreHandle?.release();
    moreHandle = null;
}

/** @param {string} focusCode the language to focus, or "" for the menu's search */
function openMore(focusCode = "") {
    const menu = document.getElementById("ns-more-menu");
    const button = document.getElementById("ns-more");
    if (!menu || !button) {
        return;
    }
    menu.hidden = false;
    button.setAttribute("aria-expanded", "true");
    moreHandle = openMenu({
        element: menu,
        anchor: button,
        dismiss: () => {
            closeMore();
            button.focus();
        },
        close: closeMore,
        returnFocus: button,
    });
    const target = focusCode === ""
        ? menu.querySelector("input[type=search]")
        : menu.querySelector(`[data-code="${CSS.escape(focusCode)}"]`);
    if (target instanceof HTMLElement) {
        target.focus();
    }
}

/**
 * Shows the languages whose name or code holds the text, and hides the others.
 *
 * @param {HTMLElement} menu
 * @param {string} text
 */
export function findLanguage(menu, text) {
    const needle = text.trim().toLowerCase();
    menu.querySelectorAll('[data-action="new-subtitles.more-language"]').forEach((item) => {
        /** @type {HTMLElement} */ (item).hidden = needle !== "" && !String(/** @type {HTMLElement} */ (item).dataset.name || "").includes(needle);
    });
}

/* ------------------------------------------------------------------------------------------
 * The selection and its bar.
 * ------------------------------------------------------------------------------------------ */

/**
 * The boxes of the rows that wait, in one group or on the whole page.
 *
 * @param {ParentNode | null} root
 * @returns {HTMLInputElement[]}
 */
function rowBoxes(root) {
    return root ? /** @type {HTMLInputElement[]} */ (Array.from(root.querySelectorAll("input.ns-select:not(:disabled)"))) : [];
}

/** @returns {boolean} whether Select All Shown is on */
function allShown() {
    const box = document.getElementById("ns-select-all");
    return box instanceof HTMLInputElement && box.checked;
}

/** @returns {HTMLElement | null} the list of rows, which carries its counts and its page */
function list() {
    const element = page()?.querySelector("[data-new-subtitles-list]");
    return element instanceof HTMLElement ? element : null;
}

/** @returns {number} how many subtitles Select All Shown takes, which are the waiting ones that match the filters on every page */
function totalShown() {
    return Number(list()?.dataset.selectable || 0);
}

/** @returns {boolean} whether the list also holds rows Select All Shown cannot take, as it does on All */
function holdsMoreThanItSelects() {
    return Number(list()?.dataset.total || 0) > totalShown();
}

/** @returns {URLSearchParams} the toolbar's filters as a request sends them */
function filterFields() {
    const fields = new URLSearchParams();
    const form = filters();
    if (form) {
        new FormData(form).forEach((value, name) => fields.append(name, String(value)));
    }
    return fields;
}

/** Draws the bar, each group's box, Select All Shown's line, and the rows' highlight from the boxes. */
export function syncSelection() {
    const root = page();
    if (!root) {
        return;
    }
    const boxes = rowBoxes(root);
    boxes.forEach((box) => box.closest("[data-new-subtitle-row]")?.classList.toggle("is-selected", box.checked));
    const checked = boxes.filter((box) => box.checked);
    const everything = allShown();
    const bar = root.querySelector("[data-new-subtitles-bulk]");
    if (bar instanceof HTMLElement) {
        const count = everything ? totalShown() : checked.length;
        bar.hidden = count === 0;
        const label = bar.querySelector("[data-bulk-count]");
        if (label) {
            label.textContent = countText(count, "subtitle selected", "subtitles selected");
        }
        const all = bar.querySelector("#ns-all");
        if (all instanceof HTMLInputElement) {
            all.value = everything ? "1" : "";
        }
        const tracks = checked.some((box) => box.closest("[data-new-subtitle-row]")?.getAttribute("data-track") === "1");
        trashTooltip(bar, tracks);
        if (everything) {
            void selectionHasTracks().then((has) => trashTooltip(bar, has));
        }
    }
    root.querySelectorAll("[data-new-subtitle-group]").forEach((group) => {
        const box = group.querySelector("input.ns-select-group");
        if (!(box instanceof HTMLInputElement)) {
            return;
        }
        const members = rowBoxes(group);
        const on = members.filter((member) => member.checked).length;
        box.disabled = members.length === 0;
        box.checked = members.length > 0 && on === members.length;
        box.indeterminate = on > 0 && on < members.length;
    });
    const notice = document.getElementById("new-subtitles-notice");
    if (notice && (everything || notice.hasAttribute("data-select-all-line"))) {
        notice.toggleAttribute("data-select-all-line", everything);
        notice.innerHTML = everything
            ? inlineStatusHtml(`All ${countText(totalShown(), holdsMoreThanItSelects() ? "waiting subtitle" : "subtitle", holdsMoreThanItSelects() ? "waiting subtitles" : "subtitles")} that match the filters ${totalShown() === 1 ? "is" : "are"} selected, on every page.`)
            : "";
    }
}

/**
 * @param {Element} bar
 * @param {boolean} tracks whether the selection holds a track inside a video
 */
function trashTooltip(bar, tracks) {
    const trash = bar.querySelector("[data-bulk-trash]");
    if (!(trash instanceof HTMLElement)) {
        return;
    }
    if (tracks) {
        trash.dataset.tooltip = String(trash.dataset.tracksTooltip || "");
    } else {
        delete trash.dataset.tooltip;
    }
}

/** @returns {Promise<boolean>} whether the selection by the filters holds a track */
async function selectionHasTracks() {
    const result = await requestJson("/ui/new-subtitles/selection", {form: selectionFields()});
    return result.ok && Number(result.data?.tracks || 0) > 0;
}

/**
 * The fields that name the selection: `all=1` with the filters after Select All Shown, or the
 * checked rows' ids, and the ids of every row on the page, which a mark answers with.
 *
 * @returns {URLSearchParams}
 */
export function selectionFields() {
    const fields = new URLSearchParams();
    const form = filters();
    if (allShown()) {
        fields.set("all", "1");
        if (form) {
            new FormData(form).forEach((value, name) => fields.append(name, String(value)));
        }
    } else {
        rowBoxes(page()).filter((box) => box.checked).forEach((box) => fields.append("ids[]", box.value));
    }
    page()?.querySelectorAll("[data-new-subtitle-row]").forEach((row) => fields.append("shown[]", String(/** @type {HTMLElement} */ (row).dataset.id)));
    return fields;
}

/** @param {HTMLInputElement} box the group's own box */
function selectGroup(box) {
    rowBoxes(box.closest("[data-new-subtitle-group]")).forEach((member) => {
        member.checked = box.checked;
    });
    clearAllShown();
    syncSelection();
}

function clearAllShown() {
    const all = document.getElementById("ns-select-all");
    if (all instanceof HTMLInputElement) {
        all.checked = false;
    }
}

function clearSelection() {
    rowBoxes(page()).forEach((box) => {
        box.checked = false;
    });
    clearAllShown();
    syncSelection();
}

/**
 * Sends one of the bar's actions for the selection. A mark answers with the page's rows in
 * their places, and Ignore with the page drawn again.
 *
 * @param {string} url
 */
function postSelection(url) {
    const htmx = /** @type {any} */ (window).htmx;
    if (!htmx) {
        return;
    }
    const fields = selectionFields();
    const marks = url.endsWith("/check");
    if (marks) {
        // The bar's mark says how many it marked, which a row's own button does not.
        fields.set("bar", "1");
    } else {
        const form = filters();
        if (form && !fields.has("all")) {
            new FormData(form).forEach((value, name) => fields.append(name, String(value)));
        }
    }
    /** @type {Record<string, string | string[]>} */
    const values = {};
    fields.forEach((value, name) => {
        const existing = values[name];
        values[name] = existing === undefined ? value : [...(Array.isArray(existing) ? existing : [existing]), value];
    });
    htmx.ajax("POST", url, {target: marks ? "#new-subtitles-sink" : "#new-subtitles", swap: "innerHTML", values});
    if (marks) {
        clearSelection();
    }
}

/**
 * Opens the Delete dialog on the subtitle files of the selection. A selection that holds no
 * file, such as tracks alone, opens nothing, and the line above the list says why.
 */
export async function trashSelection() {
    const result = await requestJson("/ui/new-subtitles/trash-dialog", {form: selectionFields()});
    const url = result.ok ? String(result.data?.url || "") : "";
    if (url !== "") {
        loadCtxDialog(url);
        return;
    }
    const notice = document.getElementById("new-subtitles-notice");
    const message = String((result.ok ? result.data?.message : result.message) || "");
    if (notice && message !== "") {
        notice.removeAttribute("data-select-all-line");
        notice.innerHTML = inlineStatusHtml(message, result.ok ? {} : {tone: "error"});
    }
}

/**
 * Takes off the list the rows of the subtitle files the Delete dialog sent to the trash, from the
 * bar or from a row's own button, and clears the selection, so the page shows the result at once
 * and in its place, as Ignore does. A season left with no row leaves with its heading, and one
 * that keeps rows counts them again. The run that moves the files ends a little later and tells
 * the page, which then draws the list and the counts again, because the list no longer holds a
 * selection. The page follows the run itself too, because a run that moved nothing tells no
 * page, and a file it could not move comes back with that drawing.
 *
 * The dialog raises `ctx:selectionTrashed` with the ids of the files it sent, which each row of a
 * subtitle file names in `data-file`. A track has no file of its own to send.
 *
 * @param {Event} event `ctx:selectionTrashed`
 */
export function followTrash(event) {
    const root = page();
    const detail = /** @type {any} */ (/** @type {CustomEvent} */ (event).detail) || {};
    const files = new Set((Array.isArray(detail.fileIds) ? detail.fileIds : []).map(String));
    if (!root || files.size === 0 || Number(detail.fileCount || 0) === 0) {
        return;
    }
    const groups = new Set();
    root.querySelectorAll("[data-new-subtitle-row][data-file]").forEach((row) => {
        if (row instanceof HTMLElement && files.has(String(row.dataset.file))) {
            groups.add(row.closest("[data-new-subtitle-group]"));
            row.remove();
        }
    });
    groups.forEach((group) => {
        if (!(group instanceof HTMLElement)) {
            return;
        }
        const left = group.querySelectorAll("[data-new-subtitle-row]").length;
        if (left === 0) {
            group.remove();
            return;
        }
        const count = group.querySelector(".ns-group-count");
        if (count) {
            count.textContent = countText(left, "subtitle", "subtitles");
        }
    });
    clearSelection();
    void followCount(new CustomEvent("new-subtitles-changed", {detail: {}}));
    const jobId = String(detail.jobId || "");
    if (/^[1-9]\d*$/.test(jobId)) {
        followJob(jobId, () => {
            const now = page();
            if (now && redrawWhenIdle(now)) {
                void countArrivals(now);
            }
        });
    }
}

document.addEventListener("ctx:selectionTrashed", followTrash);

/* ------------------------------------------------------------------------------------------
 * The rows whose subtitle was not read yet, which one request reads after the page is drawn.
 * ------------------------------------------------------------------------------------------ */

/**
 * The rows drawn on the page whose request read them, so a row the read could not fill is not
 * asked for again and again. It holds the drawn rows themselves and not their ids, so a row that a
 * later drawing of the list still draws unread is asked for again.
 *
 * @type {WeakSet<Element>}
 */
let answeredRows = new WeakSet();

/**
 * The number of the request that last asked for each row, by the row's id. The rows asked for
 * longest ago go first, so rows the server cannot read yet, which a later drawing of the list draws
 * unread again, never keep the rows below them from their turn.
 *
 * @type {Map<string, number>}
 */
const lastAsked = new Map();

/** How many requests for the facts of rows the page sent. */
let factsRequests = 0;

/** The ids of rows that something changed while a facts request was on its way, whose answer may be older than the change. */
const changedMeanwhile = new Set();

/**
 * Lets an unread row be asked for again, also when the request on its way asked for it already.
 *
 * @param {Element} row
 */
function askAgain(row) {
    answeredRows.delete(row);
    if (factsOnTheirWay) {
        changedMeanwhile.add(String(/** @type {HTMLElement} */ (row).dataset.id));
    }
}

/**
 * The most rows one request asks for. Each row's subtitle may be read and compared with a track
 * inside its video, which takes about a fifth of a second for a subtitle of an episode, so
 * a request of this size answers in about a second and gives its web worker back to the other
 * pages between two requests. The next rows are asked for when the request has ended.
 */
export const FACTS_BATCH = 5;

/** Whether a request for the facts of rows is on its way, so no second one starts beside it. */
let factsOnTheirWay = false;

/** How long the rows wait to be asked for again after a request that did not read them, at first and at most, in milliseconds. */
const FACTS_RETRY_MS = 5000;
const FACTS_RETRY_MOST_MS = 300000;

/**
 * The wait after the next request that does not read its rows, which doubles with each one in a
 * row, its timer, and whether every ask holds until it ends. They hold after the server answered with
 * an error, such as 500 or 503, so a list that is drawn again and again does not ask a busy server
 * each time. After a request that got no answer at all, the end of another request of the page
 * says that the server answers again, so it asks at once.
 */
const factsRetry = {wait: FACTS_RETRY_MS, holds: false, timer: /** @type {ReturnType<typeof setTimeout> | undefined} */ (undefined)};

/** Forgets what the facts requests remember, for the tests. */
export function resetFactsForTests() {
    answeredRows = new WeakSet();
    changedMeanwhile.clear();
    factsOnTheirWay = false;
    clearTimeout(factsRetry.timer);
    factsRetry.wait = FACTS_RETRY_MS;
    factsRetry.holds = false;
    lastAsked.clear();
    factsRequests = 0;
    pageRequestsOnTheirWay = 0;
    stopWaitingForVideoLabels();
}

/**
 * Asks for the next rows that were not read yet, one request at a time. A drawing that settles
 * while a request is on its way starts no second request, because each request holds one of the
 * server's few web workers, and the next rows are asked for when the request ends.
 *
 * The page itself sends the request. HTMX keeps a request waiting while an earlier one from the
 * same element is on its way, and a request without a sender is sent by the body, as a dialog's
 * is, so Review would wait for the facts to arrive before it opened Edit Subtitles.
 *
 * It sends nothing while another request of the page is on its way, such as a drawing of the list,
 * because HTMX keeps only the last request that waits, drops the others without a word, and settles
 * the promise of each at once as if it had ended. The end of that other request asks again. A row
 * counts as asked for only once its request read it, and after a request that got no answer, such as
 * one sent while the connection was lost, or an error, the rows are asked for again after a wait.
 *
 * The request draws each row again in its place, which would uncheck a row a person checked while
 * it was on its way, so the check marks of the rows it asked for are put back once it ends.
 */
export function readUnreadRows() {
    const htmx = /** @type {any} */ (window).htmx;
    if (!htmx || factsOnTheirWay || factsRetry.holds || pageRequestsOnTheirWay > 0) {
        return;
    }
    const ids = Array.from(page()?.querySelectorAll("[data-new-subtitle-row][data-unread]") ?? [])
        .filter((row) => !answeredRows.has(row))
        .map((row) => String(/** @type {HTMLElement} */ (row).dataset.id))
        .sort((a, b) => (lastAsked.get(a) ?? 0) - (lastAsked.get(b) ?? 0))
        .slice(0, FACTS_BATCH);
    if (ids.length === 0) {
        return;
    }
    clearTimeout(factsRetry.timer);
    factsOnTheirWay = true;
    factsRequests++;
    ids.forEach((id) => lastAsked.set(id, factsRequests));
    changedMeanwhile.clear();
    const values = {"ids[]": ids};
    let read = false;
    let refused = false;
    /** @param {Event} event HTMX passes the values object on unchanged, so it tells this request from any other. */
    const hearAnswer = (event) => {
        const detail = /** @type {any} */ (/** @type {CustomEvent} */ (event).detail);
        if (detail?.etc?.values === values) {
            const status = Number(detail.xhr?.status);
            read = status >= 200 && status < 300;
            refused = status > 0 && !read;
        }
    };
    document.addEventListener("htmx:afterRequest", hearAnswer);
    const checkedNow = () => new Set(rowBoxes(page()).filter((box) => box.checked).map((box) => box.value));
    let checked = checkedNow();
    // The check marks are read again right before each drawing, so a check made while the request was
    // on its way is kept too.
    const keepChecks = () => {
        checked = checkedNow();
    };
    document.addEventListener("htmx:beforeSwap", keepChecks);
    const done = () => {
        document.removeEventListener("htmx:beforeSwap", keepChecks);
        document.removeEventListener("htmx:afterRequest", hearAnswer);
        rowBoxes(page()).forEach((box) => {
            if (ids.includes(box.value) && checked.has(box.value)) {
                box.checked = true;
            }
        });
        syncSelection();
        factsOnTheirWay = false;
        if (!read) {
            factsRetry.holds = refused;
            factsRetry.timer = setTimeout(() => {
                factsRetry.holds = false;
                readUnreadRows();
            }, factsRetry.wait);
            factsRetry.wait = Math.min(FACTS_RETRY_MOST_MS, factsRetry.wait * 2);
            return;
        }
        factsRetry.wait = FACTS_RETRY_MS;
        page()?.querySelectorAll("[data-new-subtitle-row]").forEach((row) => {
            const id = String(/** @type {HTMLElement} */ (row).dataset.id);
            if (ids.includes(id) && !changedMeanwhile.has(id)) {
                answeredRows.add(row);
            }
        });
        readUnreadRows();
    };
    Promise.resolve(htmx.ajax("POST", "/ui/new-subtitles/facts", {source: "#new-subtitles", target: "#new-subtitles", swap: "none", values})).then(done, done);
}

/**
 * Draws again the rows of this page whose subtitle manager's history the background has now
 * read, or whose subtitles Read New Subtitles has read, which the event names by their ids, so
 * each says where its subtitle came from and shows its alerts without a reload. Such a row is
 * asked for again only while it still says it was not read, or while it waits for its check
 * against the speech, so a row the page read itself is left as it is. An event that says a check
 * ended names every row of the checked videos, whose timing comparisons may have changed because
 * a track the check found in sync is the other subtitles' reference, so every row it names is
 * asked for again and no other.
 *
 * @param {CustomEvent} event `subtitle-downloads-read` or `new-subtitles-read`
 */
export function followDownloadReads(event) {
    const read = new Set((Array.isArray(event.detail?.rows) ? event.detail.rows : []).map(String));
    const rows = event.detail?.checked === true
        ? "[data-new-subtitle-row]"
        : "[data-new-subtitle-row][data-unread], [data-new-subtitle-row][data-speech-wait]";
    let shown = false;
    page()?.querySelectorAll(rows).forEach((row) => {
        const id = String(/** @type {HTMLElement} */ (row).dataset.id);
        if (read.has(id)) {
            askAgain(row);
            row.setAttribute("data-unread", "");
            shown = true;
        }
    });
    if (shown) {
        readUnreadRows();
    }
}

/** Whether a read of the Alerts menu's counts is on its way, so a second opening asks for nothing more. */
let alertCountsOnTheirWay = false;

/**
 * Reads the counts of the Alerts menu again as it opens, from the address the menu names, and
 * puts them in the open menu, because a live update or a row action changes which alerts the
 * rows hold after the menu was drawn. A menu that a new list replaced meanwhile, which drew its
 * own counts, is left as it is, and a read that fails leaves the counts the menu shows.
 *
 * @param {HTMLElement} menu the `#ns-alerts` container
 */
export async function readAlertCounts(menu) {
    const url = menu.dataset.countsUrl;
    if (!url || alertCountsOnTheirWay) {
        return;
    }
    alertCountsOnTheirWay = true;
    try {
        const response = await fetch(url, {credentials: "same-origin"});
        if (!response.ok || !menu.isConnected) {
            return;
        }
        const template = document.createElement("template");
        template.innerHTML = await response.text();
        const drawn = template.content.querySelector("#ns-alerts");
        const config = parsePayload(drawn?.getAttribute("data-combo") ?? "");
        if (!menu.isConnected || !Array.isArray(config?.options)) {
            return;
        }
        getComboboxFromElement(menu)?.setOptions(config.options);
    } catch {
        // A read that fails leaves the counts the menu shows, which the next opening reads again.
    } finally {
        alertCountsOnTheirWay = false;
    }
}

document.addEventListener("combobox-open", (event) => {
    const menu = /** @type {HTMLElement} */ (event.target);
    if (menu instanceof HTMLElement && menu.id === "ns-alerts") {
        void readAlertCounts(menu);
    }
});

/** What stops the wait for each video whose extraction a track's row waits for, by the video's id. */
const extractionWaits = new Map();

/**
 * Waits for the extraction of each video whose tracks a row could not read yet, which the
 * server names in `data-facts-wait`, and asks for that video's rows again when the extraction's
 * end is published, so a track says "Not read yet" only while its video is being extracted.
 * Nothing polls, and a page without a hub keeps the rows as they are until it is drawn again.
 */
export function waitForTrackReads() {
    const eventName = window.mediaUiBootstrap?.mercure?.events?.EMBEDDED_TEXT_EXTRACTED || "embedded.text.extracted";
    page()?.querySelectorAll("[data-new-subtitle-row][data-facts-wait]").forEach((element) => {
        const row = /** @type {HTMLElement} */ (element);
        const video = String(row.dataset.factsVideo || "");
        if (video === "" || extractionWaits.has(video)) {
            return;
        }
        const key = "new-subtitles-extraction:" + video;
        addMercureTopicsFromUrl(key, String(row.dataset.factsWait));
        const off = onMercureEvent(eventName, (frame) => {
            let payload = frame.data;
            if (typeof payload === "string") {
                try {
                    payload = JSON.parse(payload);
                } catch {
                    return;
                }
            }
            if (String(payload?.media_file_id) !== video) {
                return;
            }
            off();
            removeMercureTopics(key);
            extractionWaits.delete(video);
            page()?.querySelectorAll(`[data-new-subtitle-row][data-facts-video="${video}"]`)
                .forEach(askAgain);
            readUnreadRows();
        });
        extractionWaits.set(video, off);
    });
}

/** What stops the wait for the MediaInfo of the videos named by their file names, or null while none waits. */
let labelWait = null;

/**
 * Waits for the MediaInfo of each video that a row names by its file name, because nothing gave
 * the video a quality or a resolution yet, which the server marks with `data-label-wait`, and
 * draws that row again when the read of its video is stored, so the cell shows the resolution
 * MediaInfo measured without a reload. The page listens only while such a row is on it. Nothing
 * polls, and a page without a hub keeps the rows as they are until it is drawn again.
 */
export function waitForVideoLabels() {
    const waiting = page()?.querySelector("[data-new-subtitle-row][data-label-wait]");
    if (!(waiting instanceof HTMLElement)) {
        stopWaitingForVideoLabels();
        return;
    }
    if (labelWait !== null) {
        return;
    }
    const key = "new-subtitles-video-labels";
    const eventName = window.mediaUiBootstrap?.mercure?.events?.MEDIAINFO_READ || "mediainfo.read";
    addMercureTopicsFromUrl(key, String(waiting.dataset.labelWait));
    const off = onMercureEvent(eventName, (frame) => {
        let payload = frame.data;
        if (typeof payload === "string") {
            try {
                payload = JSON.parse(payload);
            } catch {
                return;
            }
        }
        const read = new Set((Array.isArray(payload?.media_file_ids) ? payload.media_file_ids : []).map(String));
        let named = false;
        page()?.querySelectorAll("[data-new-subtitle-row][data-label-wait]").forEach((element) => {
            const row = /** @type {HTMLElement} */ (element);
            if (read.has(String(row.dataset.labelVideo || ""))) {
                row.setAttribute("data-unread", "");
                askAgain(row);
                named = true;
            }
        });
        if (named) {
            readUnreadRows();
        }
    });
    labelWait = () => {
        off();
        removeMercureTopics(key);
    };
}

/** Stops the wait {@see waitForVideoLabels} started, once no row names its video by its file name. */
function stopWaitingForVideoLabels() {
    if (labelWait !== null) {
        labelWait();
        labelWait = null;
    }
}

/* ------------------------------------------------------------------------------------------
 * A count that another tab, a task, Bazarr, or a scan changed.
 * ------------------------------------------------------------------------------------------ */

/** How many counts requests the page sent, and the number of the latest one whose answer it drew. */
let countsAsked = 0;
let countsAnswered = 0;

/**
 * Follows a change of what New Subtitles lists. The status menu takes its counts again from the
 * server, under the filters the toolbar shows, because the event names only how many subtitles
 * wait in all, which is the top bar's number and not the menu's while a filter is on. A change
 * made in another tab, by a task, or by Bazarr carries that number, and then a list that holds
 * no selection and no row just marked is drawn again, whatever status it shows, so a subtitle
 * that arrives or changes shows without a reload. A mark made with the page's own buttons in
 * this tab carries none and has drawn its own rows.
 *
 * A mark or Ignore made in Edit Subtitles or in another tab names the rows it marked as checked
 * or ignored, and those of them this page shows are drawn checked or ignored at once, each in its
 * place and crossed out, without drawing the whole list again, so a row never moves under the
 * pointer, even while the list holds a selection. A row already drawn crossed out is asked for
 * no more.
 *
 * @param {CustomEvent} event `new-subtitles-changed`
 * @returns {Promise<void>}
 */
export async function followCount(event) {
    const root = page();
    if (!root) {
        return;
    }
    const named = ["checked", "ignored"].flatMap((list) => (Array.isArray(event.detail?.[list]) ? event.detail[list] : [])).map(String);
    const shown = named.map((id) => root.querySelector(`[data-new-subtitle-row][data-id="${CSS.escape(id)}"]`)).filter((row) => row instanceof HTMLElement);
    if (shown.length > 0) {
        drawMarkedRows(shown.filter((row) => !row.classList.contains("is-checked")).map((row) => String(row.dataset.id)));
    } else if (Number.isFinite(Number(event.detail?.count))) {
        redrawWhenIdle(root);
    }
    const status = document.getElementById("ns-status");
    const combo = status ? getComboboxFromElement(status) : null;
    if (!combo) {
        return;
    }
    const held = holdsItsRows(root);
    const heldList = held ? list() : null;
    const asked = ++countsAsked;
    const result = await requestJson("/ui/new-subtitles/counts", {form: held ? withArrivals(filterFields()) : filterFields()});
    // The counts of a later change may come first, and the older ones then say less than is true.
    if (!result.ok || document.getElementById("ns-status") !== status || asked < countsAnswered) {
        return;
    }
    countsAnswered = asked;
    combo.setOptions(combo.getOptions().map((option) => {
        const count = Number(result.data?.[option.value]);
        return Number.isFinite(count) ? {...option, badge: formatCount(count)} : option;
    }));
    recountSelectAllShown(result.data ?? {});
    if (heldList !== null && heldList === list()) {
        drawArrivals(Number(result.data?.arrived), Number(result.data?.arrivedHere));
    }
}

/* ------------------------------------------------------------------------------------------
 * The subtitles that arrived while the list is held, which the line above it counts.
 * ------------------------------------------------------------------------------------------ */

/**
 * The fields that ask the counts how many subtitles arrived after the list was drawn: the time
 * of the drawing the list carries, the page it shows, on which the counts say how many of them
 * land, and the rows it shows, which are left out.
 *
 * @param {URLSearchParams} fields the filters
 * @returns {URLSearchParams}
 */
function withArrivals(fields) {
    const drawnAt = String(list()?.dataset.drawnAt || "");
    if (drawnAt !== "") {
        fields.set("since", drawnAt);
        fields.set("page", String(Number(list()?.dataset.page || 1)));
        page()?.querySelectorAll("[data-new-subtitle-row]").forEach((row) => fields.append("shown[]", String(/** @type {HTMLElement} */ (row).dataset.id)));
    }
    return fields;
}

/**
 * Says above the list how many subtitles that wait arrived after it was drawn, with a button
 * that draws it again, or takes the line away when none did. A list that holds a selection or a
 * row just marked is not drawn again by itself, because the rows would move under the pointer
 * and the selection would be lost.
 *
 * A list of more than one page also says how many of them land on the page that is shown,
 * because Show Them draws that page again and the rest show on the other pages, and it offers
 * no Show Them when none of them lands on it.
 *
 * @param {number} count how many arrived on every page
 * @param {number} [here] how many of them land on the page that is shown
 */
export function drawArrivals(count, here = count) {
    const line = document.getElementById("new-subtitles-arrivals");
    if (!line) {
        return;
    }
    if (!Number.isFinite(count) || count <= 0) {
        line.innerHTML = "";
        return;
    }
    const one = count === 1;
    const arrived = one
        ? "1 more subtitle arrived after this list was drawn, and it waits for a check"
        : `${countText(count, "more subtitle", "more subtitles")} arrived after this list was drawn, and they wait for a check`;
    const onHere = Number.isFinite(here) ? Math.min(Math.max(here, 0), count) : count;
    const pages = Number(list()?.dataset.pages || 1);
    let text = `${arrived}.`;
    if (pages > 1 && onHere === 0) {
        line.innerHTML = inlineStatusHtml(escapeHtml(`${arrived} on ${one ? "another page" : "other pages"} of the list.`));
        return;
    }
    if (pages > 1 && onHere === count) {
        text = `${arrived} on this page.`;
    } else if (pages > 1) {
        const rest = count - onHere;
        text = `${arrived}. ${onHere} of them ${onHere === 1 ? "lands" : "land"} on this page, which Show Them draws again, and ${rest === 1 ? "the other one lands on another page" : `the other ${rest} land on other pages`}.`;
    }
    line.innerHTML = inlineStatusHtml(`${escapeHtml(text)} <button type="button" class="btn btn--link" data-action="new-subtitles.show-arrivals">Show Them</button>`, {markup: true});
}

/**
 * Asks how many subtitles arrived after the held list was drawn and says so, for a change that
 * carries no event of New Subtitles, such as the end of a scan.
 *
 * @param {HTMLElement} root the page
 */
async function countArrivals(root) {
    const shownList = list();
    if (shownList === null) {
        return;
    }
    const asked = ++countsAsked;
    const result = await requestJson("/ui/new-subtitles/counts", {form: withArrivals(filterFields())});
    if (result.ok && page() === root && list() === shownList && asked >= countsAnswered) {
        countsAnswered = asked;
        drawArrivals(Number(result.data?.arrived), Number(result.data?.arrivedHere));
    }
}

/**
 * Draws the list again on Show Them, with the check marks of the rows it still shows and Select
 * All Shown as they were, so a person who asked for the subtitles that arrived keeps the
 * selection they made. A checked row that the new ones pushed onto another page, or that left
 * the list, is no longer selected, and the line above the list says so.
 */
function showArrivals() {
    const root = page();
    if (!root) {
        return;
    }
    const checked = new Set(rowBoxes(root).filter((box) => box.checked).map((box) => box.value));
    const everything = allShown();
    drawList(root, () => {
        const kept = new Set();
        rowBoxes(page()).forEach((box) => {
            if (checked.has(box.value)) {
                box.checked = true;
                kept.add(box.value);
            }
        });
        const moved = checked.size - kept.size;
        const line = notice();
        if (moved > 0 && !everything && line) {
            line.removeAttribute("data-select-all-line");
            const showThem = optionNameHtml("Show Them");
            line.innerHTML = inlineStatusHtml(moved === 1
                ? `1 selected subtitle moved off this page when ${showThem} drew it again, so it is no longer selected.`
                : `${escapeHtml(countText(moved, "selected subtitle", "selected subtitles"))} moved off this page when ${showThem} drew it again, so they are no longer selected.`, {markup: true});
        }
        const all = document.getElementById("ns-select-all");
        if (everything && all instanceof HTMLInputElement && !all.disabled) {
            all.checked = true;
        }
        syncSelection();
    });
}

/**
 * Draws these rows again, each in its place, and puts the check marks of the list back once they
 * are drawn: the rows a mark or Ignore made elsewhere named, and the rows whose requests to the
 * subtitle manager ended.
 *
 * A marked row reads "Checked just now" or "Ignored just now", but it is not a row this tab marked,
 * which {@see redrawWhenIdle} keeps in view by drawing the list no more. Its `data-just-marked` is
 * taken off once it is drawn, so the list still draws the subtitles that arrive later, and the
 * row then leaves a list of the subtitles that wait, as it would after a reload.
 *
 * @param {string[]} ids
 */
function drawMarkedRows(ids) {
    const htmx = /** @type {any} */ (window).htmx;
    if (!htmx || ids.length === 0) {
        return;
    }
    const checked = new Set(rowBoxes(page()).filter((box) => box.checked).map((box) => box.value));
    const done = () => {
        ids.forEach((id) => page()?.querySelector(`[data-new-subtitle-row][data-id="${CSS.escape(id)}"]`)?.removeAttribute("data-just-marked"));
        rowBoxes(page()).forEach((box) => {
            if (checked.has(box.value)) {
                box.checked = true;
            }
        });
        syncSelection();
    };
    Promise.resolve(htmx.ajax("GET", "/partials/new-subtitles/rows", {source: "#new-subtitles", target: "#new-subtitles", swap: "none", values: {"ids[]": ids}})).then(done, done);
}

/**
 * Leaves out of an answer of rows each row that the list no longer shows, because a drawing of
 * the list landed while the answer was on its way. The bar's Ignore with a box checked answers
 * with the list without the ignored row, and the hub's event of the same Ignore asks for that row
 * through {@see drawMarkedRows}, so its answer can find the row gone, and HTMX then logs
 * `htmx:oobErrorNoTarget`. A row the list does not show has nothing to draw.
 *
 * The rows and the facts the page asks for itself are drawn out of band from an answer aimed at
 * the page with no swap of its own, because the page stays while a drawing replaces the sink, and
 * HTMX raises this event on the element it aims at, which only reaches this listener while it is
 * on the page. A row's own buttons answer into the sink, which is on the page while they are.
 *
 * @param {Event} event `htmx:beforeSwap`
 */
export function dropRowsNoLongerShown(event) {
    const detail = /** @type {any} */ (/** @type {CustomEvent} */ (event).detail);
    const answer = detail?.serverResponse;
    const target = detail?.target;
    if (!(target instanceof HTMLElement) || (target.id !== "new-subtitles-sink" && target !== page()) || typeof answer !== "string" || !answer.includes("hx-swap-oob")) {
        return;
    }
    const parsed = document.createElement("template");
    parsed.innerHTML = answer;
    const gone = Array.from(parsed.content.querySelectorAll("[data-new-subtitle-row][hx-swap-oob][id]")).filter((row) => document.getElementById(row.id) === null);
    if (gone.length > 0) {
        gone.forEach((row) => row.remove());
        detail.serverResponse = parsed.innerHTML;
    }
}

document.addEventListener("htmx:beforeSwap", dropRowsNoLongerShown);

/**
 * Where the keyboard focus stood in a row that an answer draws again on its own, out of band,
 * as a live update and a row's own buttons do. HTMX puts the focus back after a swap only on a
 * control with an id, which a row's buttons have none of, so the focus would fall to the page and
 * the next Tab would start from its top.
 *
 * @type {{key: string, group: boolean, control: string, index: number, place: number} | null}
 */
let rowFocus = null;

/**
 * Notes the focus of a row about to be drawn again on its own, when the focus is in that row, and
 * forgets any focus noted before otherwise, because an answer that drew no row in its place left
 * that note behind, and a later redraw of the row would take the focus back from wherever the
 * person moved it since.
 *
 * A row the answer removes, as `hx-swap-oob="delete"` does when its subtitle left the list, raises
 * no `htmx:oobAfterSwap`, so once the answer is swapped the focus goes to the row that took the
 * row's place, as a drawing of the whole list puts it, rather than fall to the page, unless
 * {@see restoreRowFocus} put it back on the row drawn again meanwhile.
 *
 * @param {Event} event `htmx:oobBeforeSwap`
 */
export function keepRowFocus(event) {
    const target = /** @type {any} */ (/** @type {CustomEvent} */ (event).detail)?.target;
    const root = page();
    rowFocus = root && target instanceof HTMLElement && target.matches("[data-new-subtitle-row]") && target.contains(document.activeElement)
        ? focusInList(root)
        : null;
    const noted = rowFocus;
    if (noted !== null) {
        queueMicrotask(() => {
            const now = page();
            if (rowFocus !== noted || !now) {
                return;
            }
            rowFocus = null;
            restoreFocus(now, noted, {preventScroll: true});
        });
    }
}

/**
 * Puts the focus back on the same control of the row drawn again, or on the control in the same
 * place when the row no longer has it, as {@see restoreFocus} does for the whole list, without
 * scrolling, because the row is drawn where it was and the page stays where the person left it.
 *
 * @param {Event} event `htmx:oobAfterSwap`, raised on the row drawn again
 */
export function restoreRowFocus(event) {
    const drawn = event.target;
    const root = page();
    if (!rowFocus || !root || !(drawn instanceof HTMLElement) || !drawn.matches("[data-new-subtitle-row]") || drawn.dataset.id !== rowFocus.key) {
        return;
    }
    const focus = rowFocus;
    rowFocus = null;
    restoreFocus(root, focus, {preventScroll: true});
}

document.addEventListener("htmx:oobBeforeSwap", keepRowFocus);
document.addEventListener("htmx:oobAfterSwap", restoreRowFocus);

/**
 * Counts again what Select All Shown holds. A list that holds a selection is not drawn again, so
 * its line and the bar would keep the count of the moment the box was checked, while the action
 * takes every subtitle that waits when it runs.
 *
 * @param {Record<string, unknown>} counts the counts of the status menu under the filters shown
 */
function recountSelectAllShown(counts) {
    const shown = list();
    const waiting = Number(counts.waiting);
    const total = Number(counts[String(filterFields().get("status") || "waiting")]);
    if (!shown || !allShown() || !Number.isFinite(waiting) || !Number.isFinite(total)) {
        return;
    }
    shown.dataset.selectable = String(waiting);
    shown.dataset.total = String(total);
    syncSelection();
}

/** The paths of the page's own actions, whose answers draw the rows or the list they changed. */
const ACTION_PATH = /^\/ui\/new-subtitles\/(?:check|ignore|stop-ignoring|ask)(?:$|\?)/;

/** How many of the page's own actions are on their way. */
let actionsOnTheirWay = 0;

/** @param {Event} event `htmx:beforeRequest` or `htmx:afterRequest` */
function isAction(event) {
    return ACTION_PATH.test(String(/** @type {any} */ (/** @type {CustomEvent} */ (event).detail)?.requestConfig?.path || ""));
}

/**
 * How many requests the page itself sent are on their way, the facts, the rows, and the list
 * drawings, because HTMX queues a further request of the page behind them, as {@see drawList}
 * says.
 */
let pageRequestsOnTheirWay = 0;

/** @param {Event} event `htmx:beforeRequest` or `htmx:afterRequest` */
function isPageRequest(event) {
    const root = page();
    return root !== null && event.target === root;
}

document.addEventListener("htmx:beforeRequest", (event) => {
    if (isAction(event)) {
        actionsOnTheirWay++;
    }
    if (isPageRequest(event)) {
        pageRequestsOnTheirWay++;
    }
});
document.addEventListener("htmx:afterRequest", (event) => {
    if (isAction(event)) {
        actionsOnTheirWay = Math.max(0, actionsOnTheirWay - 1);
    }
    if (isPageRequest(event)) {
        pageRequestsOnTheirWay = Math.max(0, pageRequestsOnTheirWay - 1);
        // HTMX sends the next request of the page that waits right after this event, so the unread
        // rows are asked for only after that, and only when none was waiting.
        queueMicrotask(readUnreadRows);
    }
});

/** How long a drawing may stay unanswered before a change draws the list anyway, in milliseconds. */
const REDRAW_PATIENCE_MS = 10000;

/** Whether the list is being drawn again, since when, and whether a change arrived meanwhile. */
const redraw = {drawing: false, since: 0, again: false};

/**
 * Where the keyboard focus is in the list, as the row or the group that holds it, the control it
 * is on, and the row's place, or null when the focus is not on a row or a group's heading.
 *
 * @param {HTMLElement} root the page
 * @returns {{key: string, group: boolean, control: string, index: number, place: number} | null}
 */
function focusInList(root) {
    const active = document.activeElement;
    if (!(active instanceof HTMLElement) || !root.contains(active)) {
        return null;
    }
    const row = active.closest("[data-new-subtitle-row]");
    const holder = row ?? active.closest("[data-new-subtitle-group]");
    if (!(holder instanceof HTMLElement)) {
        return null;
    }
    const controls = focusables(holder);
    const siblings = Array.from(root.querySelectorAll(row ? "[data-new-subtitle-row]" : "[data-new-subtitle-group]"));
    return {
        key: row ? String(holder.dataset.id) : String(holder.dataset.newSubtitleGroup),
        group: row === null,
        control: controlName(active),
        index: controls.indexOf(active),
        place: siblings.indexOf(holder),
    };
}

/**
 * @param {Element} holder a row or a group's heading
 * @returns {HTMLElement[]} the controls in it that take the keyboard focus, in their order
 */
function focusables(holder) {
    const scope = holder.matches("[data-new-subtitle-group]") ? holder.querySelector(".ns-group-head") ?? holder : holder;
    return /** @type {HTMLElement[]} */ (Array.from(scope.querySelectorAll("button, a[href], input, [tabindex]:not([tabindex='-1'])")))
        .filter((element) => !(element instanceof HTMLButtonElement || element instanceof HTMLInputElement) || !element.disabled);
}

/**
 * @param {HTMLElement} control
 * @returns {string} what names the control in its row across a redraw, or "" when nothing does
 */
function controlName(control) {
    const row = control.dataset.rowAction;
    if (row) {
        return `[data-row-action="${CSS.escape(row)}"]`;
    }
    const action = control.dataset.action;
    if (action) {
        return `[data-action="${CSS.escape(action)}"]`;
    }
    return control.classList.contains("ns-select-group") ? ".ns-select-group" : control.classList.contains("ns-select") ? ".ns-select" : "";
}

/**
 * Puts the keyboard focus back after the list was drawn again: on the same control of the same
 * row, or, when the row left the list, on that control of the row that took its place, or of the
 * last row when the list is now shorter.
 *
 * @param {HTMLElement} root the page
 * @param {{key: string, group: boolean, control: string, index: number, place: number}} focus
 * @param {FocusOptions} [options] `preventScroll` for a row drawn again in place, so the page
 *     stays where the person scrolled it
 */
function restoreFocus(root, focus, options = {}) {
    const active = document.activeElement;
    if (active instanceof HTMLElement && active !== document.body && root.contains(active)) {
        return;
    }
    const selector = focus.group ? "[data-new-subtitle-group]" : "[data-new-subtitle-row]";
    const holders = /** @type {HTMLElement[]} */ (Array.from(root.querySelectorAll(selector)));
    const holder = holders.find((element) => (focus.group ? element.dataset.newSubtitleGroup : element.dataset.id) === focus.key)
        ?? holders[Math.min(focus.place, holders.length - 1)];
    if (!holder) {
        return;
    }
    const controls = focusables(holder);
    const named = focus.control === "" ? null : controls.find((control) => control.matches(focus.control));
    const target = named ?? controls[Math.min(Math.max(focus.index, 0), controls.length - 1)];
    target?.focus(options);
}

/**
 * Whether the list holds what drawing it again would lose: a selection, a row just marked in
 * this tab, or the answer of an action of this tab on its way. A row just marked in this tab says
 * so, where every row of Checked is drawn checked. An action on its way answers with the rows or
 * the list itself, and the hub's event for it can arrive first, so a drawing sent then would land
 * after that answer and wipe it.
 *
 * @param {HTMLElement} root the page
 * @returns {boolean}
 */
function holdsItsRows(root) {
    return rowBoxes(root).some((box) => box.checked) || allShown() || actionsOnTheirWay > 0
        || root.querySelector("[data-new-subtitle-row][data-just-marked]") !== null;
}

/**
 * Draws the list again when it holds nothing a drawing would lose, whatever status it shows. A
 * list that holds something says above it how many subtitles arrived since it was drawn, which
 * Show Them draws.
 *
 * @param {HTMLElement} root the page
 * @returns {boolean} whether the list holds its rows and was not drawn again
 */
function redrawWhenIdle(root) {
    if (!filters() || !(/** @type {any} */ (window).htmx)) {
        return false;
    }
    if (holdsItsRows(root)) {
        return true;
    }
    drawList(root);
    return false;
}

/**
 * Draws the list again on the page that is shown, so a person who reads a later page stays on
 * it, and keeps the keyboard focus on the row it was on.
 *
 * The page itself sends the request, and never the toolbar's form, because the answer replaces
 * the toolbar. HTMX keeps a request that arrives while the answer of an earlier one is being
 * read waiting on the element that sent it, and drops it when that element has left the page,
 * so the second of two downloads that Bazarr reports in one burst was never drawn. A change that
 * arrives while the list is being drawn is therefore remembered here, and the list is drawn once
 * more when the drawing ends, unless `afterDrawn` is given, which Show Them passes to put the
 * selection back, and which sends its drawing at once.
 *
 * @param {HTMLElement} root the page
 * @param {(() => void) | null} [afterDrawn] what to do once the list is drawn
 */
function drawList(root, afterDrawn = null) {
    const htmx = /** @type {any} */ (window).htmx;
    if (!filters() || !htmx) {
        return;
    }
    // The line an action wrote above the list stays until the next action replaces it, with the
    // requests it waits for, so it still says how they ended when they end after the drawing.
    const line = notice();
    const kept = line && !line.hasAttribute("data-select-all-line") ? line.innerHTML : "";
    const keptRequests = kept === "" ? "" : String(line?.dataset.subtitleRequests || "");
    if (afterDrawn === null && redraw.drawing && Date.now() - redraw.since < REDRAW_PATIENCE_MS) {
        redraw.again = true;
        return;
    }
    /** @type {Record<string, string | string[]>} */
    const values = {page: String(Number(list()?.dataset.page || 1))};
    filterFields().forEach((value, name) => {
        const existing = values[name];
        values[name] = existing === undefined ? value : [...(Array.isArray(existing) ? existing : [existing]), value];
    });
    const focus = focusInList(root);
    const drawn = () => {
        redraw.drawing = false;
        const now = page();
        if (focus && now) {
            restoreFocus(now, focus);
        }
        // A run of Mark New Subtitles as Checked owns the line while it runs and once it ended,
        // so its line wins over the one kept from before the drawing.
        const drawnLine = notice();
        if (kept !== "" && markRun.jobId === "" && markRun.ended === "" && drawnLine && drawnLine.innerHTML.trim() === "") {
            drawnLine.innerHTML = kept;
            if (keptRequests !== "") {
                drawnLine.dataset.subtitleRequests = keptRequests;
                writeEnded(drawnLine);
            }
        }
        afterDrawn?.();
        followMarkRun();
        if (redraw.again && now) {
            redraw.again = false;
            if (redrawWhenIdle(now)) {
                void countArrivals(now);
            }
        }
    };
    // While another request of the page is on its way, such as a facts request, HTMX queues the
    // drawing and settles the promise it gives at once, before the drawing is even sent, so the
    // selection Show Them puts back would land on the old list and be lost. A queued drawing ends
    // when its own `htmx:afterRequest` names its headers object, which HTMX passes on unchanged,
    // or after the patience, because HTMX drops a queued request that a later one replaces.
    const queued = pageRequestsOnTheirWay > 0;
    /** @type {Record<string, string>} */
    const headers = {};
    let ended = false;
    /** @type {ReturnType<typeof setTimeout> | undefined} */
    let patience;
    /** @param {Event} event */
    const endedHere = (event) => {
        if (/** @type {any} */ (/** @type {CustomEvent} */ (event).detail)?.etc?.headers === headers) {
            end();
        }
    };
    const end = () => {
        if (ended) {
            return;
        }
        ended = true;
        document.removeEventListener("htmx:afterRequest", endedHere);
        clearTimeout(patience);
        drawn();
    };
    if (queued) {
        document.addEventListener("htmx:afterRequest", endedHere);
        patience = setTimeout(end, REDRAW_PATIENCE_MS);
    }
    const sent = htmx.ajax("GET", "/partials/new-subtitles", {source: "#new-subtitles", target: "#new-subtitles", swap: "innerHTML", values, headers});
    redraw.drawing = true;
    redraw.since = Date.now();
    Promise.resolve(sent).then(() => {
        if (!queued) {
            end();
        }
    }, end);
}

/* ------------------------------------------------------------------------------------------
 * Mark as Checked that runs as a task, for a selection larger than the request marks at once.
 * ------------------------------------------------------------------------------------------ */

/** The run of Mark New Subtitles as Checked this page follows, the line it shows, and the line to show once the list is drawn again. */
const markRun = {jobId: "", line: "", ended: ""};

/** @returns {HTMLElement | null} the line above the list */
function notice() {
    return document.getElementById("new-subtitles-notice");
}

/**
 * Starts following a run the server's answer named, and puts the run's line back into a list
 * drawn again while it runs, or the line of its end into the first list drawn after it ended.
 */
export function followMarkRun() {
    const line = notice();
    if (!line) {
        return;
    }
    const job = line.querySelector("[data-new-subtitles-job]");
    const jobId = job instanceof HTMLElement ? String(job.dataset.newSubtitlesJob || "") : "";
    if (/^[1-9]\d*$/.test(jobId) && jobId !== markRun.jobId) {
        markRun.jobId = jobId;
        markRun.line = line.innerHTML;
        markRun.ended = "";
        followJob(jobId, ({status, message}) => markRunEnded(jobId, status, message));
        return;
    }
    if (line.innerHTML.trim() !== "") {
        return;
    }
    if (markRun.ended !== "") {
        line.innerHTML = markRun.ended;
        markRun.ended = "";
    } else if (markRun.jobId !== "") {
        line.innerHTML = markRun.line;
    }
}

/**
 * Shows how far the run is, from its task events.
 *
 * @param {Event} event `task-progress-event`
 */
function followMarkProgress(event) {
    if (markRun.jobId === "") {
        return;
    }
    const payload = parsePayload(/** @type {CustomEvent} */ (event).detail, {objectOnly: true});
    const message = String(payload?.message || "");
    // The engine's own words, such as the start of the worker, say nothing of how far it is.
    if (payload === null || String(payload.task_job_id || payload.job_id || "") !== markRun.jobId || String(payload.status || "") !== "running" || !message.startsWith("Marked ")) {
        return;
    }
    markRun.line = inlineStatusHtml(`Mark as Checked runs as a task. ${message.replace(/\.$/, "")}.`);
    const line = notice();
    if (line) {
        line.innerHTML = markRun.line;
    }
}

/**
 * Draws the list again once the run ends, and says how it ended in the line above it.
 *
 * @param {string} jobId
 * @param {string} status
 * @param {string} message
 */
function markRunEnded(jobId, status, message) {
    if (markRun.jobId !== jobId) {
        return;
    }
    markRun.jobId = "";
    markRun.line = "";
    markRun.ended = status === "completed"
        ? inlineStatusHtml(message || "Mark as Checked has ended.", {tone: "success"})
        : inlineStatusHtml(message || "Mark as Checked stopped before it marked every subtitle.", {tone: status === "canceled" ? "warning" : "error"});
    const line = notice();
    if (line) {
        line.innerHTML = markRun.ended;
    }
    const root = page();
    if (root && redrawWhenIdle(root)) {
        void countArrivals(root);
    }
}

window.addEventListener("task-progress-event", followMarkProgress);

/**
 * Follows the end of a scan, which lists the subtitles it found and tells the pages through
 * `scan-state-changed` alone, as the top bar link follows it, so the list shows them without a
 * reload.
 *
 * @param {CustomEvent} event `scan-state-changed`
 */
function followScan(event) {
    const root = page();
    if (root && event.detail?.finished === true && redrawWhenIdle(root)) {
        void countArrivals(root);
    }
}

/* ------------------------------------------------------------------------------------------
 * The line that says Tabularr is asking the subtitle manager, which says what happened once the
 * run that sends the requests ends.
 * ------------------------------------------------------------------------------------------ */

/** How many ended runs are kept for a line drawn after its run ended, which a run left out at once can do. */
const ENDED_KEPT = 20;

/** @type {Map<string, {message: string, done: boolean}>} the sentence of each ended run, by its sorted request ids */
const endedRuns = new Map();

/**
 * The sorted request ids a list names, as one key, or "" when it names none.
 *
 * @param {unknown[]} ids
 * @returns {string}
 */
function requestsKey(ids) {
    return ids.map(Number).filter((id) => Number.isInteger(id) && id > 0).sort((a, b) => a - b).join(" ");
}

/**
 * Writes what happened into the line above the list when it waits for the requests of a run that
 * ended, in the success tone when every request did what it asked and the error tone otherwise,
 * and the line then waits for nothing. A run that ended without a sentence, because the toast of
 * its one failed request said why, empties the line. A line that waits for other requests is
 * left as it is.
 *
 * @param {Element | null} line
 */
function writeEnded(line) {
    if (!(line instanceof HTMLElement)) {
        return;
    }
    const key = requestsKey(String(line.dataset.subtitleRequests || "").split(" "));
    const ended = key === "" ? undefined : endedRuns.get(key);
    if (ended === undefined) {
        return;
    }
    line.removeAttribute("data-subtitle-requests");
    line.innerHTML = ended.message === "" ? "" : inlineStatusHtml(ended.message, {tone: ended.done ? "success" : "error"});
}

/**
 * Keeps how a run of requests to the subtitle manager ended and writes it into the line that
 * waits for that run, so the line never keeps saying that Tabularr is asking after the requests
 * failed or were left out. The run can end before the answer that draws the line arrives, so the
 * line is written when it is drawn too.
 *
 * The rows that wait for those requests are drawn again in their places at the same time, so each
 * says how its own request ended when the line does, even while the list holds a selection and is
 * not drawn again, and a row whose subtitle the request deleted leaves the list.
 *
 * @param {unknown} detail the `subtitle-requests-ended` event's data
 */
export function drawRequestsEnded(detail) {
    const d = detail && typeof detail === "object" ? /** @type {Record<string, unknown>} */ (detail) : {};
    const key = requestsKey(Array.isArray(d.requests) ? d.requests : []);
    const message = typeof d.message === "string" ? d.message.trim() : "";
    if (key === "") {
        return;
    }
    endedRuns.delete(key);
    endedRuns.set(key, {message, done: d.done === true});
    if (endedRuns.size > ENDED_KEPT) {
        endedRuns.delete(String(endedRuns.keys().next().value));
    }
    writeEnded(document.getElementById("new-subtitles-notice"));
    const ended = new Set(key.split(" "));
    const rows = Array.from(page()?.querySelectorAll("[data-new-subtitle-row][data-subtitle-request]") ?? [])
        .filter((row) => ended.has(String(/** @type {HTMLElement} */ (row).dataset.subtitleRequest)))
        .map((row) => String(/** @type {HTMLElement} */ (row).dataset.id));
    drawMarkedRows(rows);
}

document.addEventListener("subtitle-requests-ended", (event) => drawRequestsEnded(/** @type {CustomEvent} */ (event).detail));
document.addEventListener("new-subtitles-changed", (event) => void followCount(/** @type {CustomEvent} */ (event)));
// A change made while live updates were down reached nobody, so the rows and counts are read again.
document.addEventListener("live-updates-opened", () => {
    const root = page();
    if (root) {
        redrawWhenIdle(root);
        void followCount(new CustomEvent("new-subtitles-changed", {detail: {}}));
    }
});
document.addEventListener("subtitle-downloads-read", (event) => followDownloadReads(/** @type {CustomEvent} */ (event)));
document.addEventListener("new-subtitles-read", (event) => followDownloadReads(/** @type {CustomEvent} */ (event)));
document.addEventListener("scan-state-changed", (event) => followScan(/** @type {CustomEvent} */ (event)));

/**
 * Whether a drawing that settled drew the list or rows of it: the page itself, something inside
 * it, such as the sink a mark and the facts answer into, or something around it. A dialog, such
 * as Edit Subtitles after Review, is drawn beside the page and changes no row, so it asks for no
 * facts.
 *
 * @param {Event} event `htmx:afterSettle`
 * @returns {boolean}
 */
export function settledInTheList(event) {
    const root = page();
    const target = /** @type {any} */ (/** @type {CustomEvent} */ (event).detail)?.target ?? event.target;
    return root !== null && target instanceof Node && (root.contains(target) || target.contains(root));
}

document.addEventListener("htmx:afterSettle", (event) => {
    if (!page()) {
        return;
    }
    writeEnded(document.getElementById("new-subtitles-notice"));
    syncSelection();
    if (settledInTheList(event)) {
        readUnreadRows();
    }
    waitForTrackReads();
    waitForVideoLabels();
    followMarkRun();
    if (reopenOn !== "") {
        const code = reopenOn;
        reopenOn = "";
        openMore(code);
    }
});

registerActions({
    "new-subtitles.remember": () => saveFilters(),
    "new-subtitles.select": () => {
        clearAllShown();
        syncSelection();
    },
    "new-subtitles.select-group": (element) => {
        if (element instanceof HTMLInputElement) {
            selectGroup(element);
        }
    },
    "new-subtitles.select-all": (element) => {
        if (element instanceof HTMLInputElement) {
            rowBoxes(page()).forEach((box) => {
                box.checked = element.checked;
            });
            syncSelection();
        }
    },
    "new-subtitles.clear": () => clearSelection(),
    "new-subtitles.show-arrivals": () => showArrivals(),
    // On the New Subtitles page itself, Back to New Subtitles closes Edit Subtitles through its
    // own close button, which asks first when the dialog holds changes. Elsewhere, such as after
    // a toast's Review, the link opens the page.
    "new-subtitles.back": (element, event) => {
        if (page()) {
            event?.preventDefault();
            const close = document.querySelector('#subtitle-manager [data-action="ctx.dismiss"]');
            if (close instanceof HTMLElement) {
                close.click();
            }
        }
    },
    "new-subtitles.review": (element) => {
        const url = String(element.dataset.url || "");
        if (url !== "") {
            loadCtxDialog(url);
        }
    },
    "new-subtitles.review-selection": () => {
        const url = reviewAddress();
        if (url !== "") {
            loadCtxDialog(url);
        }
    },
    "new-subtitles.open": (element) => {
        const url = String(element.dataset.url || "");
        if (url !== "") {
            loadCtxDialog(url);
        }
    },
    "new-subtitles.trash": () => {
        void trashSelection();
    },
    "new-subtitles.copy-path": (element) => {
        copyTextToClipboard(element, String(element.dataset.path || ""));
    },
    "new-subtitles.more": () => {
        if (moreHandle?.isOpen()) {
            closeMore();
        } else {
            openMore();
        }
    },
    "new-subtitles.more-language": (element) => {
        const code = String(element.dataset.code || "");
        const box = document.getElementById(`ns-languages-${code}`);
        if (!(box instanceof HTMLInputElement)) {
            return;
        }
        box.checked = !box.checked;
        element.setAttribute("aria-checked", box.checked ? "true" : "false");
        reopenOn = code;
        box.dispatchEvent(new Event("change", {bubbles: true}));
        saveFilters();
    },
    "new-subtitles.find-language": (element) => {
        const menu = element.closest("#ns-more-menu");
        if (menu instanceof HTMLElement && element instanceof HTMLInputElement) {
            findLanguage(menu, element.value);
        }
    },
});

/**
 * The most rows a Review of a selection opens, which is as many as one page of the list shows,
 * so the dialog loads at most that many videos.
 */
export const REVIEW_MOST = 100;

/**
 * The address of Edit Subtitles for a Review of the checked rows of the page shown, in the order
 * the page lists them: the video of each row once, the folder of a subtitle file that has no
 * video, and the rows themselves, which the dialog walks through from the first of them in its
 * own order. With Select All Shown on, it takes the rows of the page shown.
 *
 * @returns {string} the address, or "" when no row is checked
 */
export function reviewAddress() {
    const rows = rowBoxes(page()).filter((box) => box.checked)
        .map((box) => box.closest("[data-new-subtitle-row]"))
        .filter((row) => row instanceof HTMLElement && String(row.dataset.reviewUrl || "") !== "")
        .slice(0, REVIEW_MOST);
    if (rows.length === 0) {
        return "";
    }
    const files = new Set();
    const folders = new Set();
    const params = new URLSearchParams();
    rows.forEach((element) => {
        const row = /** @type {HTMLElement} */ (element);
        const review = new URL(String(row.dataset.reviewUrl), window.location.origin).searchParams;
        review.getAll("file_ids[]").forEach((id) => files.add(id));
        const folder = review.get("folder_path");
        if (folder) {
            folders.add(folder);
        }
        params.append("new_subtitles[]", String(row.dataset.id));
    });
    files.forEach((id) => params.append("file_ids[]", String(id)));
    folders.forEach((folder) => params.append("folder_paths[]", String(folder)));

    return "/partials/subtitles?" + params.toString().replaceAll("%5B%5D", "[]");
}

/** The query a toast's Review names a row with, which the page drops once it opened the row. */
const REVIEW_QUERY = "review";

/**
 * Opens Edit Subtitles on the row a toast's Review named, when the page carries its address,
 * and drops `review` from the address, so a reload or Back opens nothing again.
 *
 * @returns {boolean} whether it opened a row
 */
export function openReviewOnArrival() {
    const root = page();
    const url = root ? String(root.dataset.openReview || "") : "";
    if (!root || url === "") {
        return false;
    }
    delete root.dataset.openReview;
    const address = new URL(window.location.href);
    address.searchParams.delete(REVIEW_QUERY);
    window.history.replaceState(window.history.state, "", address.toString());
    loadCtxDialog(url);
    return true;
}

openReviewOnArrival();

// A page opened at an address that names a filter is drawn by the server, so nothing settles to
// start these.
readUnreadRows();
waitForTrackReads();
waitForVideoLabels();

document.addEventListener("click", (event) => {
    const button = event.target instanceof Element ? event.target.closest("[data-bulk-post]") : null;
    if (button instanceof HTMLElement && page()?.contains(button)) {
        postSelection(String(button.dataset.bulkPost || ""));
    }
});
