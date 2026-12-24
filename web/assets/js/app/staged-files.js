/**
 * The Staged Files page: its filters, selection, row panels, and Accept and Reject.
 *
 * The server applies the task, run and search filters and the sort, and renders one page of
 * rows. A filter or a sort here writes the content's hidden `data-staged-param` inputs,
 * resets the page to the first, and asks the page root for its content again, so a filter,
 * a sort, a page, a page size and a live refresh all fetch the same way. The selection covers the rows on the page and
 * is pruned to them after every swap.
 *
 * One row is open at a time, on its Outputs or its Changes, so a person always sees which file a panel
 * is about. Opening a panel closes the one of the row open before, and the row pressed stays where it
 * is on the screen.
 *
 * The page is patched in place rather than replaced, because a run stages files while the
 * person works on it. A row still shown stays the same element, so its focus and what plays
 * from it carry on, and its open panel and the open run menu are drawn again after the patch,
 * which writes the rendered markup's closed state over them. A row that left takes its panel
 * with it, and its panel stays closed if the row comes back. When the row that held the keyboard
 * focus leaves, or its own Accept starts accepting it, the focus goes to the same control of the
 * row that takes its place, as on New Subtitles, so a keyboard user goes on from there rather
 * than from the top of the page.
 *
 * A read that the messages of a run cause names the rows they named and the rows the page shows,
 * so the server draws only the named rows and the rows the page does not hold, and stands in for
 * the rest, which the patch keeps as they are. Any other read draws the whole list.
 */

import {requestJson} from "app/json-request";
import {extractErrorMessage} from "app/core";
import {countText, formatCount} from "app/count-formatter";
import {registerActions} from "app/actions";
import {format, formatStaged} from "app/byte-formatter";
import {confirmAsk} from "app/confirm";
import {openStagedOutputPreview} from "app/preview-modals";
import {toast} from "app/toast";
import {openMenu} from "app/menu-controller";
import {openStagedRerun} from "app/task-picker";
import {runEnded} from "app/mercure";
import {parsePayload} from "app/json-payload";

/** How long typing rests before the search fetches, in ms. */
const SEARCH_DELAY_MS = 250;

/**
 * The rows selected, by row id, and the row that is open with its panel, or null while none is.
 *
 * @type {{selected: Set<string>, open: {id: string, panel: string}|null}}
 */
const state = {selected: new Set(), open: null};

/** @type {number | null} */
let searchTimer = null;

/** @returns {HTMLElement | null} */
function page() {
    return document.getElementById("staged-files");
}

/** @returns {HTMLElement[]} */
function rows() {
    const root = page();
    return root ? /** @type {HTMLElement[]} */ (Array.from(root.querySelectorAll("[data-staged-row]"))) : [];
}

/**
 * The rows that can still take a decision. A row an Accept run covers is left out, because
 * the server refuses a second decision on it.
 *
 * @returns {HTMLElement[]}
 */
function selectableRows() {
    return rows().filter((row) => !row.classList.contains("is-accepting"));
}

/**
 * Writes one filter into the content's hidden inputs, returns to the first page, and fetches
 * the content for it.
 *
 * @param {Record<string, string>} values Input name to value, such as `{task: "split"}`.
 */
function refilter(values) {
    const root = page();
    if (!root) {
        return;
    }
    Object.entries({...values, page: "1"}).forEach(([name, value]) => {
        const input = root.querySelector(`[data-staged-param][name="${CSS.escape(name)}"]`);
        if (input instanceof HTMLInputElement) {
            input.value = value;
        }
    });
    window.htmx?.trigger(root, "staged-refilter");
}

/** Checks the selected rows' boxes, sets the header box, and shows the bulk bar. */
function syncSelection() {
    const root = page();
    if (!root) {
        return;
    }
    const selectable = selectableRows();
    let original = 0;
    let output = 0;
    rows().forEach((row) => {
        const id = String(row.dataset.id || "");
        const box = row.querySelector(".sf-row .sf-check");
        const on = state.selected.has(id);
        if (box instanceof HTMLInputElement) {
            box.checked = on;
        }
        row.classList.toggle("is-selected", on);
        if (on) {
            original += Number(row.dataset.originalBytes || 0);
            output += Number(row.dataset.outputBytes || 0);
        }
    });
    const all = root.querySelector(".sf-list-head .sf-check");
    if (all instanceof HTMLInputElement) {
        const count = selectable.filter((row) => state.selected.has(String(row.dataset.id || ""))).length;
        all.checked = selectable.length > 0 && count === selectable.length;
        all.indeterminate = count > 0 && count < selectable.length;
    }
    const bulk = root.querySelector("[data-staged-bulk]");
    if (bulk instanceof HTMLElement) {
        bulk.hidden = state.selected.size === 0;
        const count = bulk.querySelector("[data-bulk-count]");
        if (count) {
            count.textContent = state.selected.size + " selected";
        }
        const size = bulk.querySelector("[data-bulk-size]");
        if (size) {
            size.textContent = sizeChange(original, output);
        }
        // Run Again with Other Options runs one task, so it shows while the selection holds one.
        const rerun = bulk.querySelector("[data-action='staged.rerun-selected']");
        if (rerun instanceof HTMLElement) {
            const tasks = new Set(rows().filter((row) => state.selected.has(String(row.dataset.id || ""))).map((row) => String(row.dataset.task || "")));
            rerun.hidden = tasks.size !== 1;
        }
    }
}

/**
 * Whether Reject moves every one of these rows' outputs to the trash rather than deleting any.
 * A row whose trash is not set has its outputs deleted.
 *
 * @param {string[]} ids
 * @returns {boolean}
 */
function rejectGoesToTrash(ids) {
    return ids.every((id) => page()?.querySelector(`[data-staged-row][data-id="${CSS.escape(id)}"]`)?.hasAttribute("data-trashed") === true);
}

/**
 * Reject's question, which says where the outputs go: to the trash, or deleted and why, and for a
 * selection of both kinds how many go each way.
 *
 * @param {string[]} ids
 * @returns {string}
 */
function rejectMessage(ids) {
    const deleted = ids.filter((id) => !rejectGoesToTrash([id])).length;
    const one = ids.length === 1;
    if (deleted === 0) {
        return one
            ? "The staged output goes to the trash. The original stays as it is."
            : "The staged outputs go to the trash. The originals stay as they are.";
    }
    const why = deleted === 1
        ? "deleted rather than moved to the trash, because no trash folder is set for it, or its trash folder is missing, not answering, or cannot be written."
        : "deleted rather than moved to the trash, because no trash folder is set for them, or their trash folder is missing, not answering, or cannot be written.";
    if (one) {
        return "The staged output is " + why + " The original stays as it is.";
    }
    if (deleted === ids.length) {
        return "The staged outputs are " + why + " The originals stay as they are.";
    }
    const kept = ids.length - deleted;
    return (deleted === 1 ? "The output of 1 of these staged files is " : "The outputs of " + formatCount(deleted) + " of these staged files are ")
        + why + " The other " + formatCount(kept) + (kept === 1 ? " goes" : " go") + " to the trash, and the originals stay as they are.";
}

/**
 * What Skip on Later Runs does to these rows, for Reject's question: which task passes over them,
 * and where Allow Again takes the skip back, which is each file's row in the run that staged it.
 *
 * @param {string[]} ids
 * @returns {string}
 */
function skipDetail(ids) {
    const chosen = rows().filter((row) => ids.includes(String(row.dataset.id || "")));
    const tasks = new Set(chosen.map((row) => row.dataset.task));
    const runs = new Set(chosen.map((row) => row.dataset.job));
    const name = chosen[0]?.querySelector(".sf-task-name")?.textContent?.trim() || "";
    const one = ids.length === 1;
    const where = one ? "on its row in the run that made it." : "on each file's row in the run that made " + (runs.size > 1 ? "it." : "them.");
    return "With Skip on Later Runs, " + (tasks.size > 1 ? "their tasks pass over " : name + " passes over ") + (one ? "this file" : "these files")
        + " until you choose Allow Again " + where;
}

/**
 * The selection's size change, as the header states the page's: "5.51 GB → 3.65 GB, 66%, −1.86 GB".
 *
 * @param {number} original
 * @param {number} output
 * @returns {string}
 */
export function sizeChange(original, output) {
    if (original <= 0) {
        return "";
    }
    const diff = output - original;
    return format(original) + " → " + format(output)
        + ", " + Math.round(output / original * 100) + "%"
        + ", " + (diff < 0 ? "−" : "+") + formatStaged(Math.abs(diff));
}

/** @param {Element} element @returns {HTMLElement | null} */
function rowOf(element) {
    const row = element.closest("[data-staged-row]");
    return row instanceof HTMLElement ? row : null;
}

/**
 * Where the keyboard focus is among the rows: the row that holds it, the control it is on, and
 * the rows after and before that row, nearest first, so the focus can go to the row that takes
 * its place when it leaves.
 *
 * @typedef {{id: string, control: string, after: string[], before: string[]}} RowFocus
 */

/**
 * Where the focus was on a row when a live refresh began, or null when it was on no row.
 *
 * @type {RowFocus | null}
 */
let focusBeforeSwap = null;

/**
 * @param {Element | null} active the element that has the focus
 * @returns {RowFocus | null} where it is among the rows, or null when it is on no row
 */
function focusOnRow(active) {
    if (!(active instanceof HTMLElement)) {
        return null;
    }
    const row = rowOf(active);
    const ids = rows().map((element) => String(element.dataset.id || ""));
    const place = row === null ? -1 : ids.indexOf(String(row.dataset.id || ""));
    if (place < 0) {
        return null;
    }
    const action = active.dataset.rowAction;
    const control = action ? `[data-row-action="${CSS.escape(action)}"]` : active.classList.contains("sf-check") ? ".sf-check" : "";
    return {id: ids[place], control, after: ids.slice(place + 1), before: ids.slice(0, place).reverse()};
}

/** @returns {boolean} whether the focus is on nothing the person can use, as after its element left or was disabled */
function focusLost() {
    const active = document.activeElement;
    return !(active instanceof HTMLElement) || active === document.body || !active.isConnected || active.matches(":disabled");
}

/**
 * Puts the focus on the same control of the row it was on, or, when that row left or is being
 * accepted, of the nearest row after it that still takes a decision, or else the nearest before it.
 *
 * @param {RowFocus} focus
 */
function focusRowControl(focus) {
    const open = new Map(selectableRows().map((row) => [String(row.dataset.id || ""), row]));
    const row = [focus.id, ...focus.after, ...focus.before].map((id) => open.get(id)).find((element) => element !== undefined);
    if (row === undefined) {
        return;
    }
    const controls = /** @type {HTMLElement[]} */ (Array.from(row.querySelectorAll(".sf-row button, .sf-row input, .sf-row a[href]")))
        .filter((control) => !control.matches(":disabled"));
    const named = focus.control === "" ? undefined : controls.find((control) => control.matches(focus.control));
    (named ?? controls[0])?.focus();
}

/**
 * Draws a row with the panel `name` open and the other closed, or with both closed when `name`
 * is empty.
 *
 * @param {HTMLElement} row
 * @param {string} name
 */
function drawPanel(row, name) {
    row.querySelectorAll(".sf-toggle").forEach((toggle) => {
        const on = name !== "" && toggle instanceof HTMLElement && toggle.dataset.panel === name;
        toggle.setAttribute("aria-expanded", on ? "true" : "false");
        toggle.classList.toggle("btn--active", on);
    });
    row.querySelectorAll(".sf-fold").forEach((fold) => {
        if (fold instanceof HTMLElement) {
            fold.hidden = !(name !== "" && fold.dataset.panel === name);
        }
    });
    row.classList.toggle("is-open", name !== "");
}

/**
 * Runs `change` and scrolls the page by as much as it moved `element`, so the element stays where it
 * is on the screen. The page cannot scroll above its top, so an element near the top still moves up
 * when what stood above it closes.
 *
 * @param {HTMLElement} element
 * @param {() => void} change
 */
function keepInPlace(element, change) {
    const before = element.getBoundingClientRect().top;
    change();
    const moved = element.getBoundingClientRect().top - before;
    const scroller = element.closest(".app-layout");
    if (moved !== 0 && scroller !== null) {
        scroller.scrollTop += moved;
    }
}

/**
 * Opens one of a row's panels and closes the panel open before, on this row or another. A second
 * click closes it. Changes is fetched the first time it opens. The class `is-loaded` marks the fetch, because a live
 * refresh keeps the classes of what it fetched and compares every other attribute.
 *
 * @param {HTMLElement} button
 */
function togglePanel(button) {
    const row = rowOf(button);
    if (!row || button.getAttribute("aria-disabled") === "true") {
        return;
    }
    const id = String(row.dataset.id || "");
    const name = button.getAttribute("aria-expanded") !== "true" ? String(button.dataset.panel || "") : "";
    state.open = name === "" ? null : {id, panel: name};
    keepInPlace(button, () => {
        rows().filter((other) => other !== row && other.classList.contains("is-open")).forEach((other) => drawPanel(other, ""));
        drawPanel(row, name);
    });
    if (name === "changes") {
        const inner = row.querySelector("[data-changes-url]");
        if (inner instanceof HTMLElement && !inner.classList.contains("is-loaded") && window.htmx) {
            inner.classList.add("is-loaded");
            window.htmx.ajax("GET", String(inner.dataset.changesUrl || ""), {target: inner, swap: "innerHTML"});
        }
    }
}

/** @param {HTMLElement} button */
function toggleRunMenu(button) {
    const menu = button.parentElement?.querySelector(".sf-runs-menu");
    if (!(menu instanceof HTMLElement)) {
        return;
    }
    if (!menu.hidden) {
        closeRunMenu();
        return;
    }
    menu.hidden = false;
    button.setAttribute("aria-expanded", "true");
    // The menu controller closes any other open menu and closes the run menu on a click
    // outside the run filter. Escape closes it and returns focus to its button.
    runMenuEscapeLayer = openMenu({element: menu, anchor: button.parentElement ?? button, dismiss: closeRunMenu, returnFocus: button});
}

/** @type {import("app/menu-controller").MenuHandle|null} */
let runMenuEscapeLayer = null;

function closeRunMenu() {
    runMenuEscapeLayer?.release();
    runMenuEscapeLayer = null;
    const root = page();
    const menu = root?.querySelector(".sf-runs-menu");
    if (menu instanceof HTMLElement && !menu.hidden) {
        menu.hidden = true;
        root?.querySelector(".sf-runs .search-field-toggle")?.setAttribute("aria-expanded", "false");
    }
}

/**
 * Tells the page and the top bar to read the list again, naming the rows that changed when they
 * are known, so the page reads only those.
 *
 * @param {string[]} [ids]
 */
function refresh(ids) {
    document.body.dispatchEvent(new CustomEvent("staged-outputs-changed", {bubbles: true, detail: ids === undefined ? {} : {ids: ids.map(Number)}}));
}

/**
 * The rows the messages since the page's last read named, and whether one of them named none,
 * which has the next read read the whole list.
 *
 * @type {{ids: Set<number>, whole: boolean}}
 */
const named = {ids: new Set(), whole: false};

/** The rows the read in flight asks about, which a read that replaces it before its answer asks about again. */
let asked = /** @type {Set<number> | null} */ (null);

// Every message, from the server or from this page, says which rows changed or that it does not know.
document.addEventListener("staged-outputs-changed", (event) => {
    const ids = /** @type {CustomEvent} */ (event).detail?.ids;
    if (Array.isArray(ids)) {
        ids.forEach((id) => named.ids.add(Number(id)));
    } else {
        named.whole = true;
    }
});

// A read of the list for a message sends the rows it is about and the rows the page shows. It reads
// the whole list instead after a message that named no rows, for every other cause, such as a filter
// or an answer that stood in for a row the page lacks, and when the messages named more rows than the
// page shows, because then a whole read costs no more.
document.addEventListener("htmx:configRequest", (event) => {
    const detail = /** @type {CustomEvent} */ (event).detail;
    if (!(detail?.elt instanceof HTMLElement) || detail.elt.id !== "staged-files" || !detail.parameters) {
        return;
    }
    const ids = new Set([...(asked ?? []), ...named.ids]);
    const whole = named.whole || detail.triggeringEvent?.type !== "staged-outputs-changed";
    named.ids = new Set();
    named.whole = false;
    const shown = rows().map((element) => String(element.dataset.id || ""));
    if (whole || ids.size === 0 || ids.size > shown.length) {
        asked = null;
        return;
    }
    asked = ids;
    detail.parameters.changed = [...ids].sort((a, b) => a - b).join(",");
    detail.parameters.shown = shown.join(",");
});

// A read that failed leaves the page as it was, so the next read reads the whole list.
document.addEventListener("htmx:afterRequest", (event) => {
    const detail = /** @type {CustomEvent} */ (event).detail;
    if (detail?.elt instanceof HTMLElement && detail.elt.id === "staged-files") {
        if (!detail.successful && asked !== null) {
            named.whole = true;
        }
        asked = null;
    }
});

/**
 * The response's error message, or `fallback` when it has none.
 *
 * @param {import("app/json-request").JsonResult} response
 * @param {string} fallback
 * @returns {Promise<{ok: boolean, data: Record<string, unknown>, error: string}>}
 */
async function readReply(response, fallback) {
    /** @type {{ok?: boolean, data?: Record<string, unknown>, error?: {message?: string} | string}} */
    let body = {};
    try {
        body = response.data || {};
    } catch {
        body = {};
    }
    const error = extractErrorMessage(body, "");
    return {ok: response.ok && body.ok === true, data: body.data || {}, error: error !== "" ? error : fallback};
}

/** @param {string[]} ids */
async function accept(ids) {
    if (ids.length === 0) {
        return;
    }
    const reply = await readReply(await requestJson("/ui/staged/accept", {form: {ids: ids.join(",")}}), "The files were not accepted.");
    if (!reply.ok) {
        toast.error(reply.error);
        return;
    }
    const jobs = Array.isArray(reply.data.job_ids) ? reply.data.job_ids : [];
    toast.success("Accepting " + countText(ids.length, "file", "files")
        + (jobs.length === 1 ? " as task #" + jobs[0] + "." : " in " + formatCount(jobs.length) + " tasks."));
    const focus = focusOnRow(document.activeElement);
    ids.forEach((id) => {
        state.selected.delete(id);
        const row = page()?.querySelector(`[data-staged-row][data-id="${CSS.escape(id)}"]`);
        if (row instanceof HTMLElement) {
            row.classList.add("is-accepting");
            row.querySelectorAll(".sf-check, .sf-accept, .sf-reject").forEach((control) => control.setAttribute("disabled", ""));
        }
    });
    syncSelection();
    // An Accept pressed on a row disables itself, so a keyboard user goes on from the next row.
    if (focus !== null && ids.includes(focus.id) && focusLost()) {
        focusRowControl(focus);
    }
}

/**
 * Asks once for the whole selection, with Skip on Later Runs unchecked, then rejects.
 *
 * @param {string[]} ids
 */
async function reject(ids) {
    if (ids.length === 0) {
        return;
    }
    // Red marks every destructive action, so a Reject to the trash is red too.
    const tone = "danger";
    const answer = await confirmAsk({
        title: "Reject " + countText(ids.length, "staged file", "staged files"),
        message: rejectMessage(ids),
        detail: skipDetail(ids),
        variant: tone,
        okLabel: "Reject",
        okVariant: tone,
        checkbox: {label: "Skip on Later Runs", checked: false},
    });
    if (!answer.confirmed) {
        return;
    }
    const reply = await readReply(
        await requestJson("/ui/staged/reject", {form: {ids: ids.join(","), skip: answer.checkboxChecked ? "1" : "0", trash_only: rejectGoesToTrash(ids) ? "1" : "0"}}),
        "The files were not rejected.",
    );
    if (!reply.ok) {
        toast.error(reply.error);
        refresh();
        return;
    }
    ids.forEach((id) => state.selected.delete(id));
    toast.success("Rejected " + countText(ids.length, "file.", "files."));
    refresh(ids);
}

/** @returns {string[]} */
function selectedIds() {
    return [...state.selected];
}

/**
 * Keeps the selection and the open panel to the rows on the page and draws them, and keeps the
 * run menu open when it was, on load and after each swap.
 */
function installStagedFiles() {
    const shown = rows();
    const ids = new Set(shown.map((row) => String(row.dataset.id || "")));
    state.selected = new Set([...state.selected].filter((id) => ids.has(id)));
    if (state.open !== null && !ids.has(state.open.id)) {
        state.open = null;
    }
    shown.forEach((row) => {
        const name = state.open?.id === String(row.dataset.id || "") ? state.open.panel : "";
        if (name !== "" || row.classList.contains("is-open")) {
            drawPanel(row, name);
        }
    });
    syncSelection();
    if (focusBeforeSwap !== null && focusLost()) {
        focusRowControl(focusBeforeSwap);
    }
    focusBeforeSwap = null;
    const menu = page()?.querySelector(".sf-runs-menu");
    if (runMenuEscapeLayer !== null && menu instanceof HTMLElement) {
        menu.hidden = false;
        page()?.querySelector(".sf-runs .search-field-toggle")?.setAttribute("aria-expanded", "true");
    }
}

// The window's capture phase runs before the live morph's listener on the document patches the
// rows, so it reads where the focus was while the row that held it is still on the page.
window.addEventListener("htmx:beforeSwap", (event) => {
    const target = /** @type {CustomEvent} */ (event).detail?.target;
    if (target instanceof HTMLElement && target.id === "staged-files") {
        focusBeforeSwap = focusOnRow(document.activeElement);
    }
}, true);

document.addEventListener("htmx:afterSwap", (event) => {
    const target = /** @type {CustomEvent} */ (event).detail?.target;
    if (target instanceof HTMLElement && target.id === "staged-files") {
        installStagedFiles();
    }
});

/**
 * The rows being installed that the page asked about again, each with the file its run worked on
 * then, so the many messages of one file ask once.
 *
 * @type {Set<string>}
 */
const askedAfterInstall = new Set();

/**
 * Reads the list again once the run of a row shown as being installed went on to another file or
 * ended. An install that succeeds removes its row without a message of its own, so a page that read
 * the list during the install would keep the row for good.
 */
window.addEventListener("task-progress-event", (event) => {
    const installing = rows().filter((row) => row.dataset.installing !== undefined);
    if (installing.length === 0) {
        askedAfterInstall.clear();
        return;
    }
    const tick = parsePayload(/** @type {CustomEvent} */ (event).detail, {objectOnly: true});
    const file = runEnded(tick) ? "ended" : String(tick?.current_media_file_id || "");
    const over = installing
        .filter((row) => file !== "" && row.dataset.job === String(tick?.task_job_id || "") && row.dataset.installing !== file)
        .map((row) => row.dataset.id + " " + file)
        .filter((key) => !askedAfterInstall.has(key));
    if (over.length > 0) {
        over.forEach((key) => askedAfterInstall.add(key));
        refresh();
    }
});

/**
 * Opens the adjustment a staged row's task declares, by its kind: the timeline of Adjust Cuts,
 * the list of Choose Items, or the editor of Open Editor, Edit Subtitles or Edit Tracks, on the
 * original. Each loads when it is first opened, so the page fetches it only then.
 *
 * @param {HTMLElement} element
 */
function openAdjustment(element) {
    const id = String(element.dataset.id || "");
    const kind = String(element.dataset.kind || "");
    if (kind === "open-editor" && element.dataset.editor === "edit-subtitles") {
        // A new subtitle file's own Edit Cues button names the file, which the dialog opens alone.
        const params = new URLSearchParams({staged_id: id});
        if (element.dataset.file !== undefined) {
            params.set("file", String(element.dataset.file));
        }
        // Check Spelling opens the same file on its own step.
        if (element.dataset.step !== undefined) {
            params.set("step", String(element.dataset.step));
        }
        void import("app/context-menus").then((menus) => menus.loadCtxDialog("/partials/subtitles", params));
    } else if (kind === "open-editor" && element.dataset.editor === "track-editor") {
        void import("app/context-menus").then((menus) => menus.loadCtxDialog("/partials/ctx-dialog/edit-tracks", new URLSearchParams({staged_id: id})));
    } else if (kind === "choose-items") {
        void import("app/choose-items").then((choose) => choose.openStagedItems(id, element, String(element.dataset.focusItem || "")));
    } else {
        void import("app/timeline-adjust").then((timeline) => timeline.openStagedTimeline(id, element));
    }
}

registerActions({
    "staged.adjust": (element) => openAdjustment(element),
    // Keep This Track on the Changes panel opens Choose Items with that track checked, which is
    // the person's own choice, and nothing runs until Apply.
    "staged.keep-item": (element) => void import("app/choose-items").then((choose) => choose.openStagedItems(
        String(element.dataset.id || ""), element, String(element.dataset.focusItem || ""), true,
    )),
    "staged.filter-task": (element) => refilter({task: String(element.dataset.task || "")}),
    "staged.filter-run": (element, event) => {
        event.preventDefault();
        closeRunMenu();
        refilter({job: String(element.dataset.job || "")});
    },
    "staged.toggle-runs": (element) => toggleRunMenu(element),
    "staged.sort": (element) => refilter({sort: String(element.dataset.sort || ""), dir: String(element.dataset.dir || "")}),
    "staged.search": () => {
        if (searchTimer !== null) {
            window.clearTimeout(searchTimer);
        }
        searchTimer = window.setTimeout(() => {
            searchTimer = null;
            refilter({});
        }, SEARCH_DELAY_MS);
    },
    "staged.select": (element) => {
        const row = rowOf(element);
        const id = String(row?.dataset.id || "");
        if (id !== "" && element instanceof HTMLInputElement) {
            if (element.checked) {
                state.selected.add(id);
            } else {
                state.selected.delete(id);
            }
        }
        syncSelection();
    },
    "staged.select-all": (element) => {
        const on = element instanceof HTMLInputElement && element.checked;
        selectableRows().forEach((row) => {
            const id = String(row.dataset.id || "");
            if (on) {
                state.selected.add(id);
            } else {
                state.selected.delete(id);
            }
        });
        syncSelection();
    },
    "staged.clear": () => {
        state.selected.clear();
        syncSelection();
    },
    "staged.toggle-panel": (element) => togglePanel(element),
    "staged.accept": (element) => void accept([String(rowOf(element)?.dataset.id || "")].filter((id) => id !== "")),
    "staged.reject": (element) => void reject([String(rowOf(element)?.dataset.id || "")].filter((id) => id !== "")),
    "staged.accept-selected": () => void accept(selectedIds()),
    "staged.rerun": (element) => void openStagedRerun([String(rowOf(element)?.dataset.id || "")].filter((id) => id !== ""), element),
    "staged.rerun-selected": (element) => void openStagedRerun(selectedIds(), element),
    "staged.reject-selected": () => void reject(selectedIds()),
    "staged.play": (element) => openStagedOutputPreview(
        Number(element.dataset.id || 0),
        Number(element.dataset.index || 0),
        String(element.dataset.ext || ""),
        String(element.dataset.label || ""),
        Number(element.dataset.offset || 0),
    ),
});

export {installStagedFiles, state as stagedFilesState, SEARCH_DELAY_MS};
